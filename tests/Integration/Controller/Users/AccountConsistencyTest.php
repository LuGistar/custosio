<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Users;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\UserConfigSet;
use Akeeba\Panopticon\Controller\Userconsent;
use Akeeba\Panopticon\Controller\Users;
use Akeeba\Panopticon\Library\Password\PasswordStrength;
use Akeeba\Panopticon\Library\User\AccountLock;
use Akeeba\Panopticon\Library\User\SessionGuard;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

/**
 * Account changes stay consistent when they happen at the same time, or when something goes wrong.
 */
class AccountConsistencyTest extends AbstractControllerIntegrationTestCase
{
	use AccountFlowTrait;

	private const PASSWORD = 'Qw8!zk4#Vn2@pL7$rTx9';

	private int $originalTimeout = 10;

	private ?\mysqli $other = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpAccountFlow([]);

		if (class_exists(AccountLock::class))
		{
			$this->originalTimeout = AccountLock::$timeout;
			AccountLock::$timeout  = 1;
		}
	}

	protected function tearDown(): void
	{
		$this->other?->close();
		$this->other = null;

		if (class_exists(AccountLock::class))
		{
			AccountLock::$timeout = $this->originalTimeout;
		}

		foreach (['user_id', 'panopticon.auth_key', 'panopticon.auth_fingerprint', 'panopticon.mfa_checked'] as $key)
		{
			$this->container->segment->remove($key);
		}

		$this->tearDownAccountFlow();

		parent::tearDown();
	}

	/** Another request is changing accounts. */
	private function holdLockElsewhere(): void
	{
		$config      = $this->container->appConfig;
		$this->other = new \mysqli(
			$config->get('dbhost'), $config->get('dbuser'), $config->get('dbpass'), $config->get('dbname')
		);
		$name        = (new AccountLock($this->container))->getName();

		$this->assertSame('1', (string) $this->other->query("SELECT GET_LOCK('$name', 1)")->fetch_row()[0]);
	}

	private function register(string $username): array
	{
		return $this->outcome(
			$this->dispatch(
				Users::class, 'register', [
					'view'      => 'users',
					'username'  => $username,
					'email'     => $username . '@example.test',
					'name'      => 'New Person',
					'password'  => self::PASSWORD,
					'password2' => self::PASSWORD,
					$this->csrfToken() => 1,
				]
			)
		);
	}

	public function testRegistrationWaitsForOtherAccountChanges(): void
	{
		$this->holdLockElsewhere();

		[, , $type] = $this->register('parallel_user');

		$this->assertSame('error', $type);
		$this->assertSame([], $this->rowsFor('parallel_user'));
		$this->assertSame([], $this->mails());
	}

	public function testBlockingWaitsForOtherAccountChanges(): void
	{
		$admin  = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$victim = $this->createUser();
		$this->loginAs((int) $admin->getId());
		$this->holdLockElsewhere();

		$model = $this->container->mvcFactory->makeTempModel('Users');

		try
		{
			$model->setBlocked((int) $victim->getId(), true);
			$this->fail('Blocked while another change was in progress');
		}
		catch (RuntimeException)
		{
			$this->assertEmpty($this->rowsFor($victim->getUsername())[$victim->getId()]['block'] ?? false);
		}
	}

	public function testBlockingAPendingSelfRegistrationStopsItsActivationLink(): void
	{
		$this->register('waiting_user');
		$id    = (int) array_key_first($this->rowsFor('waiting_user'));
		$token = $this->mails('registration_activate')[0]['email_variables']['TOKEN'];
		$admin = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $admin->getId());

		$model = $this->container->mvcFactory->makeTempModel('Users');
		$model->setBlocked($id, true);

		$user = $this->container->userManager->getUser($id);
		$this->assertFalse($model->validateActivationToken($user, 'waiting_user', self::PASSWORD, $token));
		$this->assertTrue((bool) $this->rowsFor('waiting_user')[$id]['block']);
	}

	public function testTheLastActiveSuperUserCannotDeleteTheirAccount(): void
	{
		$db = $this->container->db;
		$db->setQuery('DELETE FROM #__users WHERE ' . $this->container->accessPolicy->superuserCondition())->execute();
		$admin = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $admin->getId());
		$this->container->segment->set('panopticon.mfa_checked', 1);
		$original = $_POST;
		$_POST    = ['confirm_username' => $admin->getUsername()];

		try
		{
			[, , $type] = $this->outcome(
				$this->dispatch(Userconsent::class, 'deleteaccount', ['view' => 'userconsent'] + $_POST)
			);
		}
		finally
		{
			$_POST = $original;
		}

		$this->assertSame('error', $type);
		$this->assertCount(1, $this->rowsFor($admin->getUsername()));
	}

	public function testDeletingAnAccountNeedsTheCsrfToken(): void
	{
		$user = $this->createUser();
		$this->loginAs((int) $user->getId());
		$this->container->segment->set('panopticon.mfa_checked', 1);

		try
		{
			$this->dispatch(Userconsent::class, 'deleteaccount', ['view' => 'userconsent'], false);
			$this->fail('Accepted without the token');
		}
		catch (Throwable)
		{
			$this->assertCount(1, $this->rowsFor($user->getUsername()));
		}
	}

	public static function blockValues(): array
	{
		return [
			'false' => ['false', 0, false],
			'zero'  => ['0', 0, false],
			'true'  => ['true', 0, true],
			'maybe' => ['maybe', 1, true],
		];
	}

	#[DataProvider('blockValues')]
	public function testUserConfigSetStoresBlockAsABoolean(string $value, int $status, bool $blocked): void
	{
		$user        = $this->createUser(['parameters' => ['block' => true]]);
		$application = new Application('Akeeba Panopticon CLI', 'test');
		$application->setAutoExit(false);
		$application->add(new UserConfigSet());
		$tester = new CommandTester($application->find('user:config:set'));

		$this->assertSame(
			$status, $tester->execute(['id' => (string) $user->getId(), 'key' => 'block', 'value' => $value])
		);

		$stored = $this->rowsFor($user->getUsername())[$user->getId()]['block'];
		$this->assertSame($blocked, $stored === true || $stored === 1);
		$this->assertNotSame('false', $stored);
	}

	public function testAFailingDatabaseRefusesTheRequestButKeepsTheSession(): void
	{
		$user  = $this->createUser();
		$guard = new SessionGuard($this->container);
		$this->container->segment->set('user_id', $user->getId());
		$guard->stamp($user);
		$database = $this->container->db;
		$broken   = new class {
			public function __call(string $name, array $arguments): never
			{
				throw new RuntimeException('The database has gone away');
			}
		};
		unset($this->container['db']);
		$this->container['db'] = fn() => $broken;

		try
		{
			$guard->enforce();
			$this->fail('The request must be refused');
		}
		catch (RuntimeException $e)
		{
			$this->assertSame(503, $e->getCode());
		}
		finally
		{
			unset($this->container['db']);
			$this->container['db'] = fn() => $database;
		}

		$this->assertSame((int) $user->getId(), (int) $this->container->segment->get('user_id', 0));
		$this->assertTrue($guard->enforce());
	}

	public static function unusablePasswords(): array
	{
		return [
			'too long' => [str_repeat('Qw8!zk4#Vn2@pL7$rTx9', 14), 'toolong'],
			'NUL byte' => ["Qw8!zk4#Vn2@pL7\0rTx9", 'invalid'],
		];
	}

	#[DataProvider('unusablePasswords')]
	public function testUnusablePasswords(string $password, string $problem): void
	{
		$this->assertSame($problem, PasswordStrength::getProblem($password));
	}

	public function testAHugePasswordIsRejectedQuickly(): void
	{
		$start = microtime(true);

		$this->assertNotNull(PasswordStrength::getProblem(str_repeat('Qw8!zk4#Vn2@pL7$rTx9', 1000)));
		$this->assertLessThan(1.0, microtime(true) - $start);
	}

	public function testLoginRejectsANulByteAndKeepsLongExistingPasswordsWorking(): void
	{
		$long = str_repeat('Qw8!zk4#Vn2@pL7$rTx9', 20);
		$user = $this->createUser(['password' => $long]);

		$this->assertTrue($user->verifyPassword($long));
		$this->assertFalse($user->verifyPassword($long . "\0anything"));
		$this->assertFalse($user->verifyPassword(str_repeat('Q', 5000)));
	}

	public function testTheLockBelongsToOneInstallation(): void
	{
		$config   = $this->container->appConfig;
		$lock     = new AccountLock($this->container);
		$original = [$config->get('dbname'), $config->get('prefix')];
		$name     = $lock->getName();

		try
		{
			$config->set('dbname', 'another_database');
			$this->assertNotSame($name, $lock->getName());
			$config->set('dbname', $original[0]);
			$config->set('prefix', 'another_');
			$this->assertNotSame($name, $lock->getName());
		}
		finally
		{
			$config->set('dbname', $original[0]);
			$config->set('prefix', $original[1]);
		}
	}

	public static function rivals(): array
	{
		return [
			'same name'    => ['raced_user', 'someone-else@example.test'],
			'same address' => ['someone_else', 'raced_user@example.test'],
		];
	}

	#[DataProvider('rivals')]
	public function testAnAccountCreatedMeanwhileIsNotDuplicated(string $username, string $email): void
	{
		$manager = $this->container->userManager;
		// Appears after the first checks: when the new account object is made.
		$racing = new class($manager, fn() => $this->createUser(['username' => $username, 'email' => $email])) {
			private bool $done = false;

			public function __construct(private object $manager, private \Closure $rival) {}

			public function __call(string $name, array $arguments): mixed
			{
				return $this->manager->$name(...$arguments);
			}

			public function getUser($id = null)
			{
				if ($id === 0 && !$this->done)
				{
					$this->done = true;
					($this->rival)();
				}

				return $this->manager->getUser($id);
			}
		};

		unset($this->container['userManager']);
		$this->container['userManager'] = fn() => $racing;

		try
		{
			$this->container->mvcFactory->makeTempModel('Users')
				->createRegistration('raced_user', 'raced_user@example.test', self::PASSWORD, 'Racer');
			$this->fail('A second account was made');
		}
		catch (RuntimeException)
		{
			$db = $this->container->db;
			$this->assertSame(
				1, (int) $db->setQuery(
					'SELECT COUNT(*) FROM #__users WHERE username = ' . $db->q('raced_user')
					. ' OR email = ' . $db->q('raced_user@example.test')
					. ' OR username = ' . $db->q($username)
				)->loadResult()
			);
		}
		finally
		{
			unset($this->container['userManager']);
			$this->container['userManager'] = fn() => $manager;
		}
	}

	public function testThePasswordLimitCountsCharactersNotBytes(): void
	{
		$password = str_repeat('Ü8!zk4#Vö', 25) . 'Ä7$qxB';

		$this->assertSame(256 - 0, mb_strlen($password . str_repeat('é', 256 - mb_strlen($password)), 'UTF-8'));
		$this->assertNotSame(
			'toolong', PasswordStrength::getProblem($password . str_repeat('é', 256 - mb_strlen($password)))
		);
	}

	public function testLoginRefusesOverlongInputWhichTheHashWouldCutOff(): void
	{
		$prefix = str_repeat('Qw8!zk4#Vn2@pL7$rTx9', 4);
		$user   = $this->createUser(['password' => $prefix]);

		$this->assertFalse($user->verifyPassword($prefix . str_repeat('x', 5000)));
	}
}
