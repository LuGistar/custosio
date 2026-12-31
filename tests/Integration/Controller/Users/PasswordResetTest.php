<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Users;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Users;
use Akeeba\Panopticon\Library\User\User;
use Akeeba\Panopticon\Model\Users as UsersModel;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\Controller\RedirectCaptureTrait;
use ArrayObject;
use Awf\Mvc\Controller;
use Awf\Uri\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use RuntimeException;

/**
 * The self-service password reset and self-registration activation flows.
 *
 * The queues are replaced with an in-memory recorder, which also notes whether anything tried to process them.
 * tearDown() still deletes every user a test created, in case something committed the test transaction.
 */
class PasswordResetTest extends AbstractControllerIntegrationTestCase
{
	use RedirectCaptureTrait;

	private const OPTIONS = [
		'pwreset', 'pwreset_maxfails', 'pwreset_mintime', 'pwreset_superuser', 'immediate_email', 'user_registration',
		'live_site',
	];

	private const NEW_PASSWORD = 'Qw8!zk4#Vn2@pL7$rTx9';

	private array $original = [];

	/** @var User[] */
	private array $users = [];

	/** @var ArrayObject Items pushed to any queue, as [queue name, decoded data] */
	private ArrayObject $queued;

	/** @var ArrayObject Names of the queues something tried to process */
	private ArrayObject $popped;

	private mixed $originalQueueFactory;

	private mixed $originalLoggerFactory = null;

	private bool $failQueue = false;

	private array $originalServer;

	protected function setUp(): void
	{
		parent::setUp();

		foreach (self::OPTIONS as $key)
		{
			$this->original[$key] = $this->container->appConfig->get($key);
		}

		$this->queued               = new ArrayObject();
		$this->popped               = new ArrayObject();
		$this->failQueue            = false;
		$this->originalServer       = $_SERVER;
		$this->originalQueueFactory = $this->container->queueFactory;

		unset($this->container['queueFactory']);
		$this->container['queueFactory'] = new class ($this->queued, $this->popped, $this->failQueue) {
			public function __construct(private ArrayObject $queued, private ArrayObject $popped, private bool &$fail) {}

			public function makeQueue(string $type): object
			{
				return new class ($this->queued, $this->popped, $this->fail, $type) {
					public function __construct(
						private ArrayObject $queued, private ArrayObject $popped, private bool $fail,
						private string $type
					) {}

					public function push(object $item, mixed $time = null): void
					{
						if ($this->fail)
						{
							throw new \RuntimeException('The queue is unavailable.');
						}

						$this->queued[] = [$this->type, json_decode($item->getData(), true)];
					}

					public function pop(): ?object
					{
						$this->popped[] = $this->type;

						return null;
					}
				};
			}
		};

		$this->container->appConfig->set('pwreset', true);
		$this->container->appConfig->set('pwreset_superuser', false);
		$this->container->appConfig->set('live_site', 'https://panel.example.test/pp');
		Uri::reset();
		$this->container->appConfig->set('pwreset_maxfails', 3);
		$this->container->appConfig->set('pwreset_mintime', 0);
		$this->container->appConfig->set('immediate_email', false);
		$this->container->appConfig->set('user_registration', 'self');
		$this->loginAs(0);
	}

	protected function tearDown(): void
	{
		$db = $this->container->db;

		unset($this->container['queueFactory']);
		$this->container['queueFactory'] = $this->originalQueueFactory;

		if ($this->originalLoggerFactory !== null)
		{
			unset($this->container['loggerFactory']);
			$this->container['loggerFactory'] = $this->originalLoggerFactory;
			$this->originalLoggerFactory      = null;
		}

		$_SERVER = $this->originalServer;
		Uri::reset();

		foreach ($this->users as $user)
		{
			$db->setQuery(
				$db->getQuery(true)->delete($db->qn('#__users'))->where($db->qn('id') . ' = ' . (int) $user->getId())
			)->execute();
			$db->setQuery(
				$db->getQuery(true)->delete($db->qn('#__queue'))
					->where($db->qn('item') . ' LIKE ' . $db->quote('%' . $user->getUsername() . '%'))
			)->execute();
		}

		foreach ($this->original as $key => $value)
		{
			$this->container->appConfig->set($key, $value ?? ($key === 'user_registration' ? 'disabled' : $value));
		}

		parent::tearDown();
	}

	private function makeResetUser(array $parameters = []): User
	{
		$user = $this->createUser();

		foreach ($parameters as $key => $value)
		{
			$user->getParameters()->set($key, $value);
		}

		$this->container->userManager->saveUser($user);

		return $this->users[] = $user;
	}

	/** Give the user a pending reset request and return the matching token. */
	private function makePendingReset(int $age = 0): array
	{
		$secret = random_bytes(64);
		$user   = $this->makeResetUser(
			['pwreset.secret' => base64_encode($secret), 'pwreset.timestamp' => time() - $age]
		);

		$token = hash_hmac('sha1', implode(':', [$user->getEmail(), $user->getUsername(), $user->getPassword()]), $secret);

		return [$user, $token];
	}

	private function reload(User $user): User
	{
		return $this->container->userManager->getUser($user->getId());
	}

	private function param(User $user, string $key): mixed
	{
		return $this->reload($user)->getParameters()->get($key);
	}

	private function confirm(int|string $id, string $token, string $password = self::NEW_PASSWORD): Controller
	{
		return $this->dispatch(
			Users::class, 'confirmreset', ['view' => 'users', 'id' => $id, 'token' => $token, 'password' => $password, $this->csrfToken() => 1]
		);
	}

	private function outcome(Controller $controller): array
	{
		$read = fn(string $name) => (new \ReflectionProperty(Controller::class, $name))->getValue($controller);

		return [$read('redirect'), $read('message'), $read('messageType')];
	}

	private function passwordChanged(User $user): bool
	{
		return password_verify(self::NEW_PASSWORD, $this->reload($user)->getPassword());
	}

	public function testWrongTokensNeverDiscardAPendingReset(): void
	{
		// A value stored by an earlier version must not have any effect.
		$this->container->appConfig->set('pwreset_maxfails', 1);
		[$user, $token] = $this->makePendingReset();

		for ($i = 0; $i < 10; $i++)
		{
			$this->confirm($user->getId(), str_repeat((string) $i, 40));
		}

		$this->assertFalse($this->passwordChanged($user));
		$this->assertNotEmpty($this->param($user, 'pwreset.secret'));

		$this->confirm($user->getId(), $token);

		$this->assertTrue($this->passwordChanged($user));
	}

	public function testARejectedPasswordKeepsThePendingReset(): void
	{
		[$user, $token] = $this->makePendingReset();

		$this->confirm($user->getId(), $token, '     ');

		$this->assertNotEmpty($this->param($user, 'pwreset.secret'));
	}

	public function testTheResetRulesAreCheckedAgainWhenThePasswordIsSet(): void
	{
		[$user, $token] = $this->makePendingReset();
		$this->container->appConfig->set('pwreset', false);

		try
		{
			(new UsersModel($this->container))->passwordReset($this->reload($user), $token, self::NEW_PASSWORD);
			$this->fail('The reset must be refused');
		}
		catch (RuntimeException)
		{
		}

		$this->assertFalse($this->passwordChanged($user));
	}

	public function testTokenWorksExactlyOnce(): void
	{
		[$user, $token] = $this->makePendingReset();

		[, , $type] = $this->outcome($this->confirm($user->getId(), $token));
		$this->assertSame('success', $type);
		$this->assertTrue($this->passwordChanged($user));
		$this->assertEmpty($this->param($user, 'pwreset.secret'));

		[, , $type] = $this->outcome($this->confirm($user->getId(), $token, 'Another!9xPassw0rd#Zz'));
		$this->assertSame('error', $type);
		$this->assertTrue($this->passwordChanged($user));
	}

	public function testTokenExpiresAfterOneHour(): void
	{
		[$user, $token] = $this->makePendingReset(3601);

		$this->confirm($user->getId(), $token);

		$this->assertFalse($this->passwordChanged($user));
	}

	public function testTokenIsStillValidShortlyBeforeExpiry(): void
	{
		[$user, $token] = $this->makePendingReset(3500);

		$this->confirm($user->getId(), $token);

		$this->assertTrue($this->passwordChanged($user));
	}

	public function testFailedSubmissionsLookTheSameForExistingAndMissingAccounts(): void
	{
		[$user]      = $this->makePendingReset();
		$noRequest   = $this->makeResetUser();
		$wrong       = str_repeat('0', 40);
		$existing    = $this->outcome($this->confirm($user->getId(), $wrong));
		$idle        = $this->outcome($this->confirm($noRequest->getId(), $wrong));
		$nonexistent = $this->outcome($this->confirm(999999999, $wrong));

		$this->assertSame('error', $existing[2]);
		$this->assertSame($existing, $idle);
		$this->assertSame($existing, $nonexistent);
	}

	public function testTheFormIsShownForAnyAccountId(): void
	{
		ob_start();

		try
		{
			$controller = $this->dispatch(Users::class, 'confirmreset', ['view' => 'users', 'id' => 999999999]);
		}
		finally
		{
			$html = ob_get_clean();
		}

		$this->assertNull($this->pendingRedirect($controller));
		$this->assertStringContainsString('name="id" value="999999999"', $html);
	}

	private function request(User $user): void
	{
		(new UsersModel($this->container))->createPasswordResetRequest($user->getUsername(), $user->getEmail());
	}

	private function mails(string $template): array
	{
		return array_values(
			array_map(
				fn(array $x) => $x[1],
				array_filter(
					$this->queued->getArrayCopy(),
					fn(array $x) => $x[0] === 'mail' && ($x[1]['template'] ?? '') === $template
				)
			)
		);
	}

	public function testARequestWithinTheMinimumTimeIsIgnored(): void
	{
		$this->container->appConfig->set('pwreset_mintime', 600);
		$user = $this->makeResetUser();

		$this->request($user);
		$secret = $this->param($user, 'pwreset.secret');
		$this->request($user);

		$this->assertNotEmpty($secret);
		$this->assertSame($secret, $this->param($user, 'pwreset.secret'));
		$this->assertCount(1, $this->mails('pwreset'));
	}

	public function testANewRequestReplacesTheEarlierToken(): void
	{
		$user = $this->makeResetUser();

		$this->request($user);
		$this->request($user);
		[$first, $second] = array_map(fn(array $x) => $x['email_variables']['TOKEN'], $this->mails('pwreset'));

		$this->confirm($user->getId(), $first);
		$this->assertFalse($this->passwordChanged($user));

		$this->confirm($user->getId(), $second);
		$this->assertTrue($this->passwordChanged($user));
	}

	public function testTheMailedLinkUsesTheConfiguredAddressOnly(): void
	{
		$_SERVER['HTTP_HOST']   = 'attacker.example.test';
		$_SERVER['SERVER_NAME'] = 'attacker.example.test';
		Uri::reset();
		$user = $this->makeResetUser();

		$this->request($user);

		$variables = $this->mails('pwreset')[0]['email_variables'];
		$this->assertStringStartsWith('https://panel.example.test/pp/', $variables['RESET_URL']);
		$this->assertStringContainsString($variables['TOKEN'], $variables['RESET_URL']);
		$this->assertStringContainsString('confirmreset', $variables['RESET_URL']);
		$this->assertStringNotContainsString('attacker', json_encode($variables));
		$this->assertArrayHasKey('SITENAME', $variables);
	}

	public static function unusableAddressProvider(): array
	{
		return [[''], ['panel.example.test'], ['ftp://panel.example.test']];
	}

	#[DataProvider('unusableAddressProvider')]
	public function testNothingIsMailedWithoutAConfiguredAddress(string $address): void
	{
		$this->container->appConfig->set('live_site', $address);
		Uri::reset();
		$user = $this->makeResetUser();
		$log  = $this->captureLog();

		$this->request($user);

		$this->assertCount(0, $this->queued);
		$this->assertEmpty($this->param($user, 'pwreset.secret'));
		$this->assertStringContainsString('live_site', implode("\n", array_column($log->getArrayCopy(), 1)));
		$this->assertContains('error', array_column($log->getArrayCopy(), 0));
	}

	public function testTheResetMailIsNotSentWithinTheRequest(): void
	{
		$this->container->appConfig->set('immediate_email', true);
		$user = $this->makeResetUser();

		$this->request($user);

		$this->assertCount(1, $this->mails('pwreset'));
		$this->assertSame([], $this->popped->getArrayCopy(), 'No queue may be processed within the request.');
	}

	private function captureLog(): ArrayObject
	{
		$log    = new ArrayObject();
		$logger = new class ($log) extends AbstractLogger {
			public function __construct(private ArrayObject $log) {}

			public function log($level, string|\Stringable $message, array $context = []): void
			{
				$this->log[] = [(string) $level, (string) $message, $context];
			}
		};

		$this->originalLoggerFactory ??= $this->container->loggerFactory;
		unset($this->container['loggerFactory']);
		$this->container['loggerFactory'] = fn() => new class ($logger) {
			public function __construct(private readonly object $logger) {}

			public function get(string $name): object
			{
				return $this->logger;
			}
		};

		return $log;
	}

	public function testTheTokenIsNotWrittenToTheLog(): void
	{
		$user = $this->makeResetUser();
		$log  = $this->captureLog();

		$this->request($user);

		$token = $this->mails('pwreset')[0]['email_variables']['TOKEN'];
		$dump  = var_export($log->getArrayCopy(), true);
		$this->assertStringContainsString('Sending email pwreset', $dump);
		$this->assertStringNotContainsString($token, $dump);
	}

	public function testAFailingRequestIsAnsweredLikeAnUnknownAccount(): void
	{
		$user      = $this->makeResetUser();
		$pwreset   = fn(string $name, string $email) => $this->outcome(
			$this->dispatch(Users::class, 'pwreset', ['view' => 'users', 'username' => $name, 'email' => $email])
		);
		$unknown   = $pwreset('nobody_' . bin2hex(random_bytes(4)), 'nobody@example.test');
		$this->failQueue = true;
		$existing  = $pwreset($user->getUsername(), $user->getEmail());

		$this->assertSame('info', $existing[2]);
		$this->assertSame($unknown, $existing);
	}

	private function makePendingRegistration(): array
	{
		$secret = random_bytes(64);
		$user   = $this->makeResetUser(
			[
				'registration.type'             => 'self',
				'registration.created'          => time(),
				'registration.activation_tries' => 0,
				'registration.secret'           => base64_encode($secret),
				'block'                         => true,
			]
		);
		$token  = hash_hmac('sha1', implode(':', [$user->getUsername(), $user->getEmail(), $user->getPassword()]), $secret);

		return [$user, $token];
	}

	private function activate(User $user, string $token, string $password): void
	{
		$this->dispatch(
			Users::class, 'activate',
			['view' => 'users', 'id' => $user->getId(), 'username' => $user->getUsername(), 'password' => $password,
				'token' => $token]
		);
	}

	public function testActivationAttemptsWithoutTheTokenDoNotCount(): void
	{
		[$user] = $this->makePendingRegistration();

		for ($i = 0; $i < 5; $i++)
		{
			$this->activate($user, str_repeat('0', 40), 'guess');
		}

		$this->assertNotNull($this->reload($user), 'The pending account must still exist.');
		$this->assertSame(0, (int) $this->param($user, 'registration.activation_tries'));
	}

	public function testWrongPasswordWithTheActivationTokenCounts(): void
	{
		[$user, $token] = $this->makePendingRegistration();

		$this->activate($user, $token, 'guess');

		$this->assertSame(1, (int) $this->param($user, 'registration.activation_tries'));
	}

	/** An account which has been unblocked by hand but still carries the values of its registration. */
	private function makeUnblockedRegistration(string $type = 'self'): array
	{
		[$user, $token] = $this->makePendingRegistration();
		$user->getParameters()->set('registration.type', $type);
		$user->getParameters()->set('registration.created', time() - 100 * 86400);
		$user->getParameters()->set('block', false);
		$this->container->userManager->saveUser($user);

		return [$user, $token];
	}

	private function userExists(User $user): bool
	{
		$db = $this->container->db;

		return (bool) $db->setQuery(
			$db->getQuery(true)->select('COUNT(*)')->from($db->qn('#__users'))
				->where($db->qn('id') . ' = ' . (int) $user->getId())
		)->loadResult();
	}

	public function testTheCleanupKeepsUnblockedAccounts(): void
	{
		[$user] = $this->makeUnblockedRegistration();

		(new UsersModel($this->container))->cleanupStaleRegistrations();

		$this->assertTrue($this->userExists($user));
		$this->assertNull($this->param($user, 'registration.created'));
		$this->assertNull($this->param($user, 'registration.type'));
		$this->assertNull($this->param($user, 'registration.secret'));
		$this->assertCount(0, $this->mails('registration_expired'));
	}

	public function testTheCleanupStillRemovesExpiredPendingAccounts(): void
	{
		[$user] = $this->makePendingRegistration();
		$user->getParameters()->set('registration.created', time() - 100 * 86400);
		$this->container->userManager->saveUser($user);

		(new UsersModel($this->container))->cleanupStaleRegistrations();

		$this->assertFalse($this->userExists($user));
		$this->assertCount(1, $this->mails('registration_expired'));
	}

	public function testAnAnonymousActivationRequestKeepsAnUnblockedAccount(): void
	{
		[$user] = $this->makeUnblockedRegistration();

		$this->activate($user, str_repeat('0', 40), 'guess');

		$this->assertTrue($this->userExists($user));
	}

	public function testAdministratorBlockCancelsOutstandingActivationAndExpiry(): void
	{
		[$stale] = $this->makePendingRegistration();
		$model   = new UsersModel($this->container);
		$this->assertTrue($model->setBlocked((int) $stale->getId(), true));
		$this->assertFalse($model->activateRegistration($stale));
		$this->assertFalse($model->sendExpiredAndDelete($stale));
		$this->assertTrue((bool) $this->param($stale, 'block'));
		$this->assertCount(0, $this->mails('registration_expired'));
	}

	public function testResetRechecksTheCurrentAddress(): void
	{
		[$stale, $token] = $this->makePendingReset();
		$current = $this->reload($stale);
		$current->setEmail('changed@example.test');
		$this->container->userManager->saveUser($current);
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('The password reset token is invalid.');
		(new UsersModel($this->container))->passwordReset($stale, $token, self::NEW_PASSWORD);
	}

	public function testExpiryTrustsTheStoredAccountOnly(): void
	{
		[$stale] = $this->makePendingRegistration();
		$current = $this->reload($stale);
		$current->getParameters()->set('block', false);
		$this->container->userManager->saveUser($current);

		(new UsersModel($this->container))->sendExpiredAndDelete($stale);

		$this->assertTrue($this->userExists($stale));
		$this->assertCount(0, $this->mails('registration_expired'));
	}

	public static function registrationTypeProvider(): array
	{
		return ['self' => ['self', 0], 'admin' => ['admin', 1]];
	}

	#[DataProvider('registrationTypeProvider')]
	public function testApprovalByHandClearsTheRegistrationValues(string $type, int $expectedMails): void
	{
		[$user] = $this->makeUnblockedRegistration($type);

		(new UsersModel($this->container))->handleAdminApproval($this->reload($user), true, false);

		$this->assertNull($this->param($user, 'registration.created'));
		$this->assertNull($this->param($user, 'registration.type'));
		$this->assertNull($this->param($user, 'registration.secret'));
		$this->assertCount($expectedMails, $this->mails('registration_approved'));
	}
}
