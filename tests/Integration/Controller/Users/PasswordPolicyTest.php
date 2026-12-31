<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Users;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\UserSet;
use Akeeba\Panopticon\Controller\Users;
use Akeeba\Panopticon\Model\Setup;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The same password rules apply wherever a password is chosen.
 */
class PasswordPolicyTest extends AbstractControllerIntegrationTestCase
{
	use AccountFlowTrait;

	private const OLD = 'Qw8!zk4#Vn2@pL7$rTx9';

	private User $user;

	private array $originalPost;

	public static function badPasswords(): array
	{
		return [
			'short'             => ['Ab1!x', 'PANOPTICON_USERS_ERR_PASSWORD_TOOSHORT'],
			'one character'     => [str_repeat('a', 40), 'PANOPTICON_USERS_ERR_PASSWORD_REPETITIVE'],
			'repeated unit'     => [str_repeat('Ab1!', 8), 'PANOPTICON_USERS_ERR_PASSWORD_REPETITIVE'],
			'long run'          => ['Zr5$mB8!aaaaaaaaqW3#', 'PANOPTICON_USERS_ERR_PASSWORD_REPETITIVE'],
		];
	}

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpAccountFlow([]);
		$this->originalPost = $_POST;
		$this->user         = $this->createUser(['password' => self::OLD]);
		$this->loginAs(0);
	}

	protected function tearDown(): void
	{
		$_POST = $this->originalPost;
		$this->tearDownAccountFlow();

		parent::tearDown();
	}

	private function unchanged(): bool
	{
		return password_verify(
			self::OLD, $this->container->userManager->getUser($this->user->getId())->getPassword()
		);
	}

	private function pendingReset(): string
	{
		$secret = random_bytes(64);
		$user   = $this->container->userManager->getUser($this->user->getId());
		$user->getParameters()->set('pwreset.secret', base64_encode($secret));
		$user->getParameters()->set('pwreset.timestamp', time());
		$this->container->userManager->saveUser($user);

		return hash_hmac('sha1', implode(':', [$user->getEmail(), $user->getUsername(), $user->getPassword()]), $secret);
	}

	private function reset(string $token, string $password): array
	{
		return $this->outcome(
			$this->dispatch(
				Users::class, 'confirmreset', [
					'view' => 'users', 'id' => $this->user->getId(), 'token' => $token, 'password' => $password,
					$this->csrfToken() => 1,
				]
			)
		);
	}

	#[DataProvider('badPasswords')]
	public function testResetWithAValidTokenSaysWhyAndStaysPending(string $password, string $key): void
	{
		$token = $this->pendingReset();

		[$url, $message] = $this->reset($token, $password);

		$this->assertSame($this->container->language->text($key), $message);
		$this->assertStringContainsString($token, $url);
		$this->assertTrue($this->unchanged());
		$this->assertNotEmpty(
			$this->container->userManager->getUser($this->user->getId())->getParameters()->get('pwreset.secret')
		);
	}

	public function testResetWithAWrongTokenStaysNeutral(): void
	{
		$this->pendingReset();

		[, $message] = $this->reset(str_repeat('0', 40), 'Ab1!x');

		$this->assertSame($this->container->language->text('PANOPTICON_USERS_LBL_PWRESET_NOT_RESET'), $message);
	}

	#[DataProvider('badPasswords')]
	public function testAccountEditRefuses(string $password): void
	{
		$this->loginAs((int) $this->user->getId());
		$_POST = [
			'view' => 'users', 'id' => $this->user->getId(), 'name' => 'Person', 'email' => $this->user->getEmail(),
			'password' => $password, 'password2' => $password,
		];

		$this->dispatch(Users::class, 'apply', $_POST);

		$this->assertTrue($this->unchanged());
	}

	#[DataProvider('badPasswords')]
	public function testRegistrationRefuses(string $password): void
	{
		$name = 'weak_' . bin2hex(random_bytes(4));

		$this->dispatch(
			Users::class, 'register', [
				'view' => 'users', 'username' => $name, 'email' => $name . '@example.test', 'name' => 'Person',
				'password' => $password, 'password2' => $password, $this->csrfToken() => 1,
			]
		);

		$this->assertSame([], $this->rowsFor($name));
	}

	#[DataProvider('badPasswords')]
	public function testUserSetRefuses(string $password): void
	{
		$application = new Application('Akeeba Panopticon CLI', 'test');
		$application->setAutoExit(false);
		$application->add(new UserSet());
		$tester = new CommandTester($application->find('user:set'));
		$status = $tester->execute(
			['id' => (string) $this->user->getId(), '--password' => $password], ['interactive' => false]
		);

		$this->assertSame(1, $status);
		$this->assertTrue($this->unchanged());
	}

	#[DataProvider('badPasswords')]
	public function testSetupRefuses(string $password, string $key): void
	{
		$name   = 'setup_' . bin2hex(random_bytes(4));
		$values = [
			'setup_user_username' => $name, 'setup_user_password' => $password, 'setup_user_password2' => $password,
			'setup_user_email'    => $name . '@example.test', 'setup_user_name' => 'Setup Admin',
		];

		foreach ($values as $k => $value)
		{
			$this->container->segment->set($k, $value);
		}

		try
		{
			/** @var Setup $model */
			$model = $this->container->mvcFactory->makeTempModel('Setup');
			$model->createAdminUser();
			$this->fail('The password must be refused');
		}
		catch (RuntimeException $e)
		{
			$this->assertSame($this->container->language->text($key), $e->getMessage());
		}
		finally
		{
			foreach (array_keys($values) as $k)
			{
				$this->container->segment->remove($k);
			}
		}

		$this->assertSame([], $this->rowsFor($name));
	}
}
