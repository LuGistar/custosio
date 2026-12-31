<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Application;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\MultiFactorAuth\Helper;
use Akeeba\Panopticon\Controller\Captive;
use Akeeba\Panopticon\Library\MultiFactorAuth\Plugin\TOTP;
use Akeeba\Panopticon\Library\User\SessionGuard;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\User\User;
use OTPHP\TOTP as OtpTotp;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What a web request has to pass before it reaches a controller.
 */
class InitialiseTest extends AbstractControllerIntegrationTestCase
{
	use InitialiseHarnessTrait;
	use \Akeeba\Panopticon\Tests\Integration\PasskeySupportTrait;

	private const TOTP_SECRET = 'JBSWY3DPEHPK3PXP';

	private array $originalOptions = [];

	private ?TOTP $totpPlugin = null;

	protected function setUp(): void
	{
		parent::setUp();

		// Other tests leave stand-ins behind; the captive controller needs the real application.
		if (!($this->container->application instanceof \Akeeba\Panopticon\Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new \Awf\Application\ApplicationServiceProvider();
		}

		foreach (['user_registration', 'finished_setup', 'live_site', 'passkey_login', 'passkey_login_force_superuser'] as $key)
		{
			$this->originalOptions[$key] = $this->container->appConfig->get($key);
		}

		$this->container->appConfig->set('live_site', 'https://panel.example.test');
		$this->container->appConfig->set('user_registration', 'disabled');
		$this->container->appConfig->set('finished_setup', true);
		$this->totpPlugin = new TOTP($this->container->eventDispatcher, $this->container, $this->container->language);
	}

	protected function tearDown(): void
	{
		$this->restorePasskeySupport();
		$this->container->eventDispatcher->detach($this->totpPlugin);

		foreach ($this->originalOptions as $key => $value)
		{
			$this->container->appConfig->set($key, $value ?? ($key === 'user_registration' ? 'disabled' : $value));
		}

		$this->container->segment->clear();

		parent::tearDown();
	}

	/** A logged-in session, as the login leaves it. */
	private function session(User $user, bool $stamp = true): void
	{
		$this->container->segment->clear();
		$this->loginAs((int) $user->getId());
		$this->container->segment->set('user_id', $user->getId());

		if ($stamp)
		{
			(new SessionGuard($this->container))->stamp($user);
		}
	}

	private function userWithMfa(array $parameters = []): User
	{
		$user  = $this->createUser(['parameters' => $parameters]);
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->insert($db->qn('#__mfa'))
			->columns([$db->qn('user_id'), $db->qn('title'), $db->qn('method'), $db->qn('options'), $db->qn('created_on')])
			->values(
				implode(
					',', array_map(
						$db->q(...),
						[$user->getId(), 'Test', 'totp', json_encode(['totp_secret' => self::TOTP_SECRET]), '2020-01-01 00:00:00']
					)
				)
			);
		$db->setQuery($query)->execute();

		return $user;
	}

	public function testASessionWhichMayNotGoOnIsEndedByTheApplication(): void
	{
		$user = $this->createUser();
		$this->session($user, false);

		$this->initialiseRequest(['view' => 'main']);

		$this->assertSame(0, (int) $this->container->segment->get('user_id', 0));
	}

	public static function preMfaRequests(): array
	{
		return [
			'consent page'           => [['view' => 'userconsent'], true],
			'data export'            => [['view' => 'userconsent', 'task' => 'export'], true],
			'MFA management'         => [['view' => 'mfamethods', 'task' => 'display'], true],
			'passkey page'           => [['view' => 'passkeys'], true],
			'policy editor'          => [['view' => 'policies', 'task' => 'edit'], true],
			'saving a policy'        => [['view' => 'policies', 'task' => 'save'], true],
			'main page'              => [['view' => 'main'], true],
			'second factor'          => [['view' => 'captive'], false],
			'second factor check'    => [['view' => 'captive', 'task' => 'validate'], false],
			'log out'                => [['view' => 'login', 'task' => 'logout'], false],
			'passkey login'          => [['view' => 'passkeys', 'task' => 'login'], false],
			'passkey challenge'      => [['view' => 'passkeys', 'task' => 'challenge'], false],
			'terms'                  => [['view' => 'policies', 'task' => 'tos'], false],
			'privacy policy'         => [['view' => 'policies', 'task' => 'privacy'], false],
		];
	}

	#[DataProvider('preMfaRequests')]
	public function testBeforeTheSecondFactorOnlyWhatIsNeededToPassItIsReachable(array $input, bool $redirected): void
	{
		$this->session($this->userWithMfa());

		$target = $this->initialiseRequest($input);

		if ($redirected)
		{
			$this->assertStringContainsString('captive', (string) $target);
		}
		else
		{
			$this->assertNull($target);
		}
	}

	public function testAfterTheSecondFactorTheUserReturnsToTheRequestedPage(): void
	{
		$user = $this->userWithMfa();
		$this->session($user);

		$this->initialiseRequest(['view' => 'selfupdate', 'task' => 'postinstall']);
		// A background request must not replace the page to return to.
		$this->initialiseRequest(['view' => 'main', 'format' => 'json']);

		$this->loginAs((int) $user->getId());
		$db = $this->container->db;
		$id = $db->setQuery('SELECT id FROM #__mfa WHERE user_id = ' . (int) $user->getId())->loadResult();
		$server               = $_SERVER;
		$_SERVER['HTTP_HOST'] = 'panel.example.test';
		$_SERVER['HTTPS']     = 'on';
		$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
		$_SERVER['REQUEST_URI'] = '/index.php?view=captive&task=validate';
		\Awf\Uri\Uri::reset();

		try
		{
			$controller = $this->dispatch(
				Captive::class, 'validate',
				['record_id' => $id, 'code' => OtpTotp::createFromSecret(self::TOTP_SECRET)->now()]
			);
		}
		finally
		{
			$_SERVER = $server;
			\Awf\Uri\Uri::reset();
		}

		$target = (string) (new \ReflectionProperty(\Awf\Mvc\Controller::class, 'redirect'))->getValue($controller);
		$this->assertStringContainsString('view=selfupdate', $target);
		$this->assertStringContainsString('task=postinstall', $target);
		$this->assertNull($this->container->segment->get('com_loginguard.return_url'));
	}

	public function testAUserWithMfaIsAskedForConsentAfterTheSecondFactor(): void
	{
		$this->container->appConfig->set('user_registration', 'admin');
		$this->session($this->userWithMfa());
		$this->container->segment->set('panopticon.mfa_checked', 1);

		$this->assertStringContainsString('userconsent', (string) $this->initialiseRequest(['view' => 'main']));
		$this->assertNull($this->initialiseRequest(['view' => 'userconsent']));
		$this->assertNull($this->initialiseRequest(['view' => 'userconsent', 'task' => 'agree'], 'POST'));
	}

	public function testConsentDoesNotKeepAnUpdateFromFinishing(): void
	{
		$this->container->appConfig->set('user_registration', 'admin');
		$this->session($this->userWithMfa(['acl.panopticon.super' => 1]));
		$this->container->segment->set('panopticon.mfa_checked', 1);

		$this->assertNull($this->initialiseRequest(['view' => 'selfupdate', 'task' => 'postinstall']));
		$this->assertStringContainsString(
			'userconsent', (string) $this->initialiseRequest(['view' => 'selfupdate'])
		);
	}

	public function testForcedPasskeySetupAppliesToUsersWithMfaWithoutLooping(): void
	{
		$this->assumePasskeySupport();
		$this->container->appConfig->set('passkey_login', 1);
		$this->container->appConfig->set('passkey_login_force_superuser', 1);
		$this->container->appConfig->set('user_registration', 'admin');
		$user = $this->userWithMfa(['acl.panopticon.super' => 1, 'consent.tos' => 1]);
		$this->session($user);
		$this->container->segment->set('panopticon.mfa_checked', 1);

		$target = (string) $this->initialiseRequest(['view' => 'main']);
		$this->assertStringContainsString('collapseForPasskey=1', $target);
		$this->assertNull(
			$this->initialiseRequest(['view' => 'users', 'task' => 'edit', 'id' => $user->getId()])
		);
	}

	/** The database with one method failing, everything else as usual. */
	private function withFailingDatabaseMethod(string $method, callable $callback): mixed
	{
		$database = $this->container->db;
		$broken   = new class($database, $method) {
			public function __construct(private object $database, private string $method) {}

			public function __call(string $name, array $arguments): mixed
			{
				if ($name === $this->method)
				{
					throw new \RuntimeException('The database has gone away');
				}

				$result = $this->database->$name(...$arguments);

				return $result === $this->database ? $this : $result;
			}
		};

		unset($this->container['db']);
		$this->container['db'] = fn() => $broken;

		try
		{
			return $callback();
		}
		finally
		{
			unset($this->container['db']);
			$this->container['db'] = fn() => $database;
		}
	}

	/** A database error on every statement which needs the table. */
	private function withoutTable(string $table, callable $callback): mixed
	{
		$db = $this->container->db;
		$db->setQuery('RENAME TABLE #__' . $table . ' TO #__' . $table . '_away')->execute();

		try
		{
			return $callback();
		}
		finally
		{
			$db->setQuery('RENAME TABLE #__' . $table . '_away TO #__' . $table)->execute();
		}
	}

	public function testAFailingDatabaseDoesNotSkipTheSecondFactor(): void
	{
		$this->session($this->userWithMfa());

		try
		{
			$this->withoutTable('mfa', fn() => $this->initialiseRequest(['view' => 'main']));
			$this->fail('The request must be refused');
		}
		catch (\RuntimeException $e)
		{
			$this->assertSame(503, $e->getCode());
		}

		$this->assertFalse((bool) $this->container->segment->get('panopticon.mfa_checked', false));
		$this->assertStringContainsString('captive', (string) $this->initialiseRequest(['view' => 'main']));
	}

	public function testAFailingDatabaseIsNoPassedSecondFactor(): void
	{
		$this->session($this->userWithMfa());
		$method = new \ReflectionMethod(\Akeeba\Panopticon\Application\BootstrapUtilities::class, 'isCurrentUserMfaSatisfied');

		$this->assertFalse($this->withoutTable('mfa', fn() => $method->invoke(null)));
	}

	public function testAFailingSingleRecordReadDoesNotDropSecondFactors(): void
	{
		$user = $this->userWithMfa();

		$records = $this->withFailingDatabaseMethod(
			'loadAssoc', fn() => Helper::getUserMfaRecords($this->container, (int) $user->getId())
		);

		$this->assertCount(1, $records);
	}

	public function testUnreadableOptionsStillAskForTheSecondFactor(): void
	{
		$user = $this->userWithMfa();
		$this->container->db->setQuery(
			'UPDATE #__mfa SET options = ' . $this->container->db->q('%%not-json%%') . ' WHERE user_id = ' . (int) $user->getId()
		)->execute();
		$this->session($user);

		$this->assertStringContainsString('captive', (string) $this->initialiseRequest(['view' => 'main']));
	}

	public static function requestsNotToReturnTo(): array
	{
		return [
			'form post'          => ['POST', null],
			'background request' => ['GET', 'XMLHttpRequest'],
		];
	}

	#[DataProvider('requestsNotToReturnTo')]
	public function testOnlyAPageViewIsRememberedForAfterTheSecondFactor(string $method, ?string $requestedWith): void
	{
		$this->session($this->userWithMfa());
		$this->initialiseRequest(['view' => 'sites']);
		$before = $this->container->segment->get('com_loginguard.return_url');
		$this->assertNotNull($before);

		if ($requestedWith !== null)
		{
			$_SERVER['HTTP_X_REQUESTED_WITH'] = $requestedWith;
		}

		try
		{
			$this->initialiseRequest(['view' => 'main'], $method);
		}
		finally
		{
			unset($_SERVER['HTTP_X_REQUESTED_WITH']);
		}

		$this->assertSame($before, $this->container->segment->get('com_loginguard.return_url'));
	}

	public function testTheSecondFactorDoesNotReturnToAForeignSite(): void
	{
		$user = $this->userWithMfa();
		$this->session($user);
		$this->container->segment->set('com_loginguard.return_url', 'https://elsewhere.invalid/phish');
		$id = $this->container->db->setQuery('SELECT id FROM #__mfa WHERE user_id = ' . (int) $user->getId())->loadResult();

		$server                 = $_SERVER;
		$_SERVER['HTTP_HOST']   = 'panel.example.test';
		$_SERVER['HTTPS']       = 'on';
		$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
		$_SERVER['REQUEST_URI'] = '/index.php?view=captive&task=validate';
		\Awf\Uri\Uri::reset();

		try
		{
			$controller = $this->dispatch(
				Captive::class, 'validate',
				['record_id' => $id, 'code' => OtpTotp::createFromSecret(self::TOTP_SECRET)->now()]
			);
		}
		finally
		{
			$_SERVER = $server;
			\Awf\Uri\Uri::reset();
		}

		$target = (string) (new \ReflectionProperty(\Awf\Mvc\Controller::class, 'redirect'))->getValue($controller);
		$this->assertNotSame('', $target);
		$this->assertStringNotContainsString('elsewhere.invalid', $target);
	}

	private function addPasskey(User $user): void
	{
		$db     = $this->container->db;
		$handle = (new \Akeeba\Panopticon\Library\Passkey\CredentialRepository())->getHandleFromUserId((int) $user->getId());
		$db->setQuery(
			'INSERT INTO #__passkeys (' . $db->qn('id') . ', ' . $db->qn('user_id') . ', ' . $db->qn('label') . ', '
			. $db->qn('credential') . ') VALUES (' . $db->q('test-' . $user->getId()) . ', ' . $db->q($handle) . ', '
			. $db->q('Test') . ', ' . $db->q('{}') . ')'
		)->execute();
	}

	private function canUsePassword(User $user): bool
	{
		return $this->container->mvcFactory->makeTempModel('Login')->canUserLoginWithPassword($user->getUsername());
	}

	public function testForcedPasskeysDoNotApplyWhilePasskeysAreOff(): void
	{
		$this->container->appConfig->set('passkey_login', 0);
		$this->container->appConfig->set('passkey_login_force_superuser', 1);
		$this->session($this->createUser(['parameters' => ['acl.panopticon.super' => 1]]));

		$this->assertStringNotContainsString('collapseForPasskey', (string) $this->initialiseRequest(['view' => 'main']));
	}

	public function testPasskeyOnlyAccountsCanUseThePasswordWhilePasskeysAreOff(): void
	{
		$this->assumePasskeySupport();
		$this->container->appConfig->set('passkey_login', 1);
		$user = $this->createUser(['parameters' => ['passkey_login_no_password' => true]]);
		$this->addPasskey($user);
		$this->assertFalse($this->canUsePassword($user));

		$this->container->appConfig->set('passkey_login', 0);

		$this->assertTrue($this->canUsePassword($user));
	}

	public function testAFailingDatabaseDoesNotOpenThePasswordLoginOfPasskeyOnlyAccounts(): void
	{
		$this->assumePasskeySupport();
		$this->container->appConfig->set('passkey_login', 1);
		$user = $this->createUser(['parameters' => ['passkey_login_no_password' => true]]);
		$this->addPasskey($user);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionCode(503);
		$this->expectExceptionMessage($this->container->language->text('PANOPTICON_APP_ERR_TEMPORARY'));

		$this->withoutTable('passkeys', fn() => $this->canUsePassword($user));
	}

	public function testTheSecondFactorCanBeSetUpWhileItAndPasskeysAreForced(): void
	{
		$this->assumePasskeySupport();
		$original = $this->container->appConfig->get('mfa_superuser');
		$this->container->appConfig->set('passkey_login', 1);
		$this->container->appConfig->set('passkey_login_force_superuser', 1);
		$this->container->appConfig->set('mfa_superuser', 1);

		try
		{
			$this->session($this->createUser(['parameters' => ['acl.panopticon.super' => 1]]));
			$this->assertStringNotContainsString(
				'collapseForPasskey', (string) $this->initialiseRequest(['view' => 'mfamethod'])
			);

			// Without forced MFA there is nothing to set up there.
			$this->container->appConfig->set('mfa_superuser', 0);
			$this->session($this->createUser(['parameters' => ['acl.panopticon.super' => 1]]));
			$this->assertStringContainsString(
				'collapseForPasskey', (string) $this->initialiseRequest(['view' => 'mfamethod'])
			);
		}
		finally
		{
			$this->container->appConfig->set('mfa_superuser', $original ?? 0);
		}
	}
}
