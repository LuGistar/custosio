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
use Akeeba\Panopticon\CliCommand\UserDelete;
use Akeeba\Panopticon\CliCommand\UserSet;
use Akeeba\Panopticon\Controller\Userconsent;
use Akeeba\Panopticon\Controller\Users;
use Akeeba\Panopticon\Library\User\AccountLock;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Changes which decide who can administer the installation.
 */
class SuperUserSafetyTest extends AbstractControllerIntegrationTestCase
{
	private int $originalTimeout = 10;

	private ?\mysqli $other = null;

	private User $admin;

	private User $victim;

	protected function setUp(): void
	{
		parent::setUp();

		if (!($this->container->application instanceof \Akeeba\Panopticon\Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new \Awf\Application\ApplicationServiceProvider();
		}

		$this->originalTimeout = AccountLock::$timeout;
		AccountLock::$timeout  = 1;

		$db = $this->container->db;
		$db->setQuery('DELETE FROM #__users WHERE ' . $this->container->accessPolicy->superuserCondition())->execute();

		$this->admin  = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->victim = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
	}

	protected function tearDown(): void
	{
		$this->other?->close();
		$this->other          = null;
		AccountLock::$timeout = $this->originalTimeout;
		$this->loginAs(0);
		$this->container->segment->clear();

		parent::tearDown();
	}

	private function holdLockElsewhere(): void
	{
		$config      = $this->container->appConfig;
		$this->other = new \mysqli(
			$config->get('dbhost'), $config->get('dbuser'), $config->get('dbpass'), $config->get('dbname')
		);
		$name        = (new AccountLock($this->container))->getName();

		$this->assertSame('1', (string) $this->other->query("SELECT GET_LOCK('$name', 1)")->fetch_row()[0]);
	}

	/** The stored account is changed by another request; the objects in this one do not know. */
	private function changeElsewhere(User $user, array $parameters): void
	{
		$db = $this->container->db;
		$db->setQuery(
			'UPDATE #__users SET parameters = ' . $db->q(json_encode((object) $parameters))
			. ' WHERE id = ' . (int) $user->getId()
		)->execute();
	}

	private function row(User $user): ?array
	{
		$db = $this->container->db;

		return $db->setQuery('SELECT * FROM #__users WHERE id = ' . (int) $user->getId())->loadAssoc() ?: null;
	}

	private function post(string $controller, string $task, array $input): void
	{
		$post  = $_POST;
		$_POST = $input;

		try
		{
			$this->dispatch($controller, $task, $input);
		}
		catch (\Akeeba\Panopticon\Exception\AccessDenied)
		{
		}
		finally
		{
			$_POST = $post;
		}
	}

	private function demotion(): array
	{
		return [
			'view'        => 'users',
			'id'          => (int) $this->victim->getId(),
			'cid'         => [(int) $this->victim->getId()],
			'username'    => $this->victim->getUsername(),
			'name'        => 'Demoted',
			'email'       => $this->victim->getEmail(),
			'permissions' => [],
		];
	}

	private function remove(): void
	{
		$this->post(Users::class, 'remove', ['view' => 'users', 'cid' => [(int) $this->victim->getId()]]);
	}

	public static function profileChanges(): array
	{
		return ['valid session' => [false], 'password changed elsewhere' => [true]];
	}

	#[DataProvider('profileChanges')]
	public function testProfileSaveRequiresTheOriginalSession(bool $changed): void
	{
		$id = (int) $this->victim->getId();
		$this->loginAs($id);
		$this->container->segment->set('user_id', $id);
		$guard = new \Akeeba\Panopticon\Library\User\SessionGuard($this->container);
		$guard->stamp($this->container->userManager->getUser());
		$current = $this->container->userManager->getUser($id);

		if ($changed)
		{
			$current->setPassword(bin2hex(random_bytes(16)));
			$this->container->userManager->saveUser($current);
		}

		$password = 'Test-Only_9!' . bin2hex(random_bytes(12));
		$input    = array_replace($this->demotion(), [
			'permissions' => ['panopticon.super' => 1],
			'password'    => $password,
			'password2'   => $password,
			'name'        => 'Updated Profile',
		]);
		$this->post(Users::class, 'apply', $input);
		$row = $this->row($this->victim);
		$this->assertSame(!$changed, password_verify($password, $row['password']));
		$this->assertSame($changed ? $current->getName() : 'Updated Profile', $row['name']);

		if ($changed)
		{
			$this->assertSame($current->getPassword(), $row['password']);
		}
	}

	public function testDeletingWaitsForOtherAccountChanges(): void
	{
		$this->loginAs((int) $this->admin->getId());
		$this->holdLockElsewhere();

		$this->remove();

		$this->assertNotNull($this->row($this->victim));
	}

	public function testThePasswordIsCheckedBeforeWaitingForTheAccountLock(): void
	{
		$this->loginAs((int) $this->admin->getId());
		$this->holdLockElsewhere();
		$post  = $_POST;
		$_POST = $this->demotion() + ['password' => 'Ab1!x', 'password2' => 'Ab1!x'];

		try
		{
			$controller = $this->dispatch(Users::class, 'save', $_POST);
		}
		finally
		{
			$_POST = $post;
		}

		$this->assertSame(
			$this->container->language->text('PANOPTICON_USERS_ERR_PASSWORD_TOOSHORT'),
			(new \ReflectionProperty(\Awf\Mvc\Controller::class, 'message'))->getValue($controller)
		);
	}

	public function testABusyProfileSaveLeadsBackToTheProfile(): void
	{
		$user = $this->createUser();
		$id   = (int) $user->getId();
		$this->loginAs($id);
		$this->holdLockElsewhere();

		$input = ['view' => 'users', 'id' => $id, 'name' => 'Changed', 'email' => $user->getEmail()];
		$post  = $_POST;
		$_POST = $input;

		try
		{
			$controller = $this->dispatch(Users::class, 'save', $input);
		}
		finally
		{
			$_POST = $post;
		}

		$read = fn(string $name) => (new \ReflectionProperty(\Awf\Mvc\Controller::class, $name))->getValue($controller);
		$this->assertStringContainsString('task=edit&id=' . $id, html_entity_decode((string) $read('redirect')));
		$this->assertSame($this->container->language->text('PANOPTICON_USERS_ERR_BUSY'), $read('message'));
	}

	public function testAFormerSuperUserCanNotDelete(): void
	{
		$this->loginAs((int) $this->admin->getId());
		// An ordinary account, so that "last Super User" is not what protects it.
		$this->victim = $this->createUser();
		$this->changeElsewhere($this->admin, []);

		$this->remove();

		$this->assertNotNull($this->row($this->victim));
	}

	public function testSavingWaitsForOtherAccountChanges(): void
	{
		$this->loginAs((int) $this->admin->getId());
		$before = $this->row($this->victim);
		$this->holdLockElsewhere();

		$this->post(Users::class, 'save', $this->demotion());

		$this->assertSame($before, $this->row($this->victim));
	}

	public function testAFormerSuperUserCanNotDemote(): void
	{
		// A third one, so that "last Super User" is not what protects the target.
		$this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $this->admin->getId());
		$before = $this->row($this->victim);
		$this->changeElsewhere($this->admin, []);

		$this->post(Users::class, 'save', $this->demotion());

		$this->assertSame($before, $this->row($this->victim));
	}

	public function testASuperUserCanStillDemoteAnother(): void
	{
		$this->loginAs((int) $this->admin->getId());

		$this->post(Users::class, 'save', $this->demotion());

		$this->assertSame('Demoted', $this->row($this->victim)['name']);
		$this->assertStringNotContainsString('"super":true', $this->row($this->victim)['parameters']);
	}

	public function testABlockedSuperUserCanNotBlock(): void
	{
		$this->loginAs((int) $this->admin->getId());
		$this->victim = $this->createUser();
		$this->changeElsewhere($this->admin, ['acl' => ['panopticon' => ['super' => true]], 'block' => true]);

		try
		{
			$this->container->mvcFactory->makeTempModel('Users')->setBlocked((int) $this->victim->getId(), true);
			$this->fail('Blocked by an account which can no longer log in');
		}
		catch (\RuntimeException $e)
		{
			$this->assertSame(403, $e->getCode());
		}
	}

	private function command(Command $command, array $input): int
	{
		$application = new Application('Akeeba Panopticon CLI', 'test');
		$application->setAutoExit(false);
		$application->add($command);

		return (new CommandTester($application->find($command->getName())))->execute($input);
	}

	public function testTheCommandLineWaitsToChangeAnAccount(): void
	{
		$before = $this->row($this->victim);
		$this->holdLockElsewhere();

		$status = $this->command(new UserSet(), ['id' => (string) $this->victim->getId(), '--name' => 'Changed']);

		$this->assertSame(Command::FAILURE, $status);
		$this->assertSame($before, $this->row($this->victim));
	}

	public static function waysToLoseTheLastSuperUser(): array
	{
		return [
			'blocking'                  => ['block', 'true'],
			'dropping the super flag'   => ['acl.panopticon.super', '0'],
			'spelled out as not super'  => ['acl.panopticon.super', 'false'],
			'replacing the permissions' => ['acl', ''],
		];
	}

	#[DataProvider('waysToLoseTheLastSuperUser')]
	public function testTheCommandLineKeepsOneActiveSuperUser(string $key, string $value): void
	{
		$input = fn(User $user) => ['id' => (string) $user->getId(), 'key' => $key, 'value' => $value];

		$this->assertSame(Command::SUCCESS, $this->command(new UserConfigSet(), $input($this->victim)));
		$before = $this->row($this->admin);
		$this->assertSame(Command::FAILURE, $this->command(new UserConfigSet(), $input($this->admin)));
		$this->assertSame($before, $this->row($this->admin));
	}

	public function testTheCommandLineKeepsTheLastSuperUser(): void
	{
		$this->assertSame(Command::SUCCESS, $this->command(new UserDelete(), ['id' => (string) $this->victim->getId()]));
		$this->assertSame(Command::FAILURE, $this->command(new UserDelete(), ['id' => (string) $this->admin->getId()]));
		$this->assertNotNull($this->row($this->admin));
	}

	public function testDeletingOneselfWhileAccountsAreBusyIsSaidSo(): void
	{
		$this->loginAs((int) $this->admin->getId());
		$this->container->segment->set('panopticon.mfa_checked', 1);
		$this->holdLockElsewhere();

		$post  = $_POST;
		$_POST = ['confirm_username' => $this->admin->getUsername()];

		try
		{
			$controller = $this->dispatch(Userconsent::class, 'deleteaccount', ['view' => 'userconsent'] + $_POST);
		}
		finally
		{
			$_POST = $post;
		}

		$this->assertSame(
			$this->container->language->text('PANOPTICON_USERS_ERR_BUSY'),
			(new \ReflectionProperty(\Awf\Mvc\Controller::class, 'message'))->getValue($controller)
		);
		$this->assertNotNull($this->row($this->admin));
	}
}
