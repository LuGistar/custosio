<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Users;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Login;
use Akeeba\Panopticon\Controller\Users;
use Akeeba\Panopticon\Library\User\SessionGuard;
use Akeeba\Panopticon\Model\Passkeys;
use Akeeba\Panopticon\Model\Setup;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\User\User;

/**
 * A password change ends the sessions which were opened with the old password.
 */
class SessionPasswordTest extends AbstractControllerIntegrationTestCase
{
	use AccountFlowTrait;

	private const PASSWORD = 'Qw8!zk4#Vn2@pL7$rTx9';

	private const NEW_PASSWORD = 'Zr5$mB8!qW3#nK6@yHd1';

	private const SEGMENT_KEYS = ['user_id', 'panopticon.auth_key', 'panopticon.auth_fingerprint'];

	private User $user;

	private array $originalPost;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpAccountFlow([]);
		$this->originalPost = $_POST;
		$this->user         = $this->createUser(['password' => self::PASSWORD]);
		$this->loginAs(0);
		$this->forgetSession();
	}

	protected function tearDown(): void
	{
		$_POST = $this->originalPost;
		$this->forgetSession();
		$this->tearDownAccountFlow();

		parent::tearDown();
	}

	private function forgetSession(): void
	{
		foreach (self::SEGMENT_KEYS as $key)
		{
			$this->container->segment->remove($key);
		}
	}

	private function guard(): SessionGuard
	{
		return new SessionGuard($this->container);
	}

	private function logIn(): void
	{
		$this->dispatch(
			Login::class, 'login',
			['view' => 'login', 'username' => $this->user->getUsername(), 'password' => self::PASSWORD]
		);
	}

	private function session(): array
	{
		return array_combine(
			self::SEGMENT_KEYS, array_map(fn($k) => $this->container->segment->get($k), self::SEGMENT_KEYS)
		);
	}

	private function changePasswordElsewhere(): void
	{
		$user = $this->container->userManager->getUser($this->user->getId());
		$user->setPassword(self::NEW_PASSWORD);
		$this->container->userManager->saveUser($user);
	}

	private function saveOwnAccount(string $password): void
	{
		$this->loginAs((int) $this->user->getId());
		$_POST = [
			'view' => 'users', 'id' => $this->user->getId(), 'name' => 'Same Person',
			'email' => $this->user->getEmail(), 'password' => $password, 'password2' => $password,
		];
		$this->dispatch(Users::class, 'apply', $_POST);
	}

	public function testALoginSessionGoesOnAndStoresNoPartOfTheHash(): void
	{
		$this->logIn();

		$this->assertTrue($this->guard()->enforce());

		$hash = $this->container->userManager->getUser($this->user->getId())->getPassword();

		foreach ($this->session() as $value)
		{
			$this->assertStringNotContainsString(substr($hash, 7, 12), (string) $value);
		}
	}

	public function testAPasswordChangeEndsTheSession(): void
	{
		$this->logIn();
		$this->changePasswordElsewhere();

		$this->assertFalse($this->guard()->enforce());
		$this->assertSame(0, (int) $this->container->segment->get('user_id', 0));
	}

	public function testASessionWithoutFingerprintIsEnded(): void
	{
		$this->container->segment->set('user_id', $this->user->getId());

		$this->assertFalse($this->guard()->enforce());
	}

	public function testASelfServiceChangeKeepsThisSessionAndEndsTheOthers(): void
	{
		$this->logIn();
		$other = $this->session();

		$this->saveOwnAccount(self::NEW_PASSWORD);

		$this->assertTrue(
			password_verify(
				self::NEW_PASSWORD, $this->container->userManager->getUser($this->user->getId())->getPassword()
			)
		);
		$this->assertTrue($this->guard()->enforce());

		foreach ($other as $key => $value)
		{
			$this->container->segment->set($key, $value);
		}

		$this->assertFalse($this->guard()->enforce());
	}

	public function testAPasskeyLoginStampsTheSession(): void
	{
		$method = new \ReflectionMethod(Passkeys::class, 'loginUser');
		$method->invoke($this->container->mvcFactory->makeTempModel('Passkeys'), (int) $this->user->getId());

		$this->assertTrue($this->guard()->enforce());
	}

	public function testTheSetupAdministratorStaysLoggedIn(): void
	{
		$name   = 'setup_' . bin2hex(random_bytes(4));
		$values = [
			'setup_user_username'  => $name, 'setup_user_password' => self::PASSWORD,
			'setup_user_password2' => self::PASSWORD, 'setup_user_email' => $name . '@example.test',
			'setup_user_name'      => 'Setup Admin',
		];

		foreach ($values as $key => $value)
		{
			$this->container->segment->set($key, $value);
		}

		try
		{
			/** @var Setup $model */
			$model = $this->container->mvcFactory->makeTempModel('Setup');
			$model->createAdminUser();

			$this->assertTrue($this->guard()->enforce());
			$this->assertSame($name, $this->container->userManager->getUser()->getUsername());
		}
		finally
		{
			foreach (array_keys($values) as $key)
			{
				$this->container->segment->remove($key);
			}
		}
	}

	public function testResetAndOwnChangeMentionThatApiTokensStayValid(): void
	{
		$this->createApiToken((int) $this->user->getId());
		$notice = $this->container->language->text('PANOPTICON_USERS_LBL_TOKENS_STILL_VALID');
		$secret = random_bytes(64);
		$user   = $this->container->userManager->getUser($this->user->getId());
		$user->getParameters()->set('pwreset.secret', base64_encode($secret));
		$user->getParameters()->set('pwreset.timestamp', time());
		$this->container->userManager->saveUser($user);
		$token = hash_hmac('sha1', implode(':', [$user->getEmail(), $user->getUsername(), $user->getPassword()]), $secret);

		$controller = $this->dispatch(
			Users::class, 'confirmreset', [
				'view' => 'users', 'id' => $user->getId(), 'token' => $token, 'password' => self::NEW_PASSWORD,
				$this->csrfToken() => 1,
			]
		);

		$this->assertStringContainsString($notice, (string) $this->outcome($controller)[1]);
	}

	public function testChangingTheOwnPasswordSaysThatApiTokensStillWork(): void
	{
		$this->createApiToken((int) $this->user->getId());
		$queue    = new \ReflectionProperty(\Awf\Application\Application::class, 'messageQueue');
		$original = $this->container->application;
		$application = new class($this->container) extends \Akeeba\Panopticon\Application {};
		unset($this->container['application']);
		$this->container['application'] = fn() => $application;

		try
		{
			$this->saveOwnAccount(self::NEW_PASSWORD);
			$messages = array_column($queue->getValue($application), 'message');
		}
		finally
		{
			unset($this->container['application']);
			$this->container['application'] = fn() => $original;
		}

		$this->assertContains(
			$this->container->language->text('PANOPTICON_USERS_LBL_TOKENS_STILL_VALID'), $messages
		);
	}
}
