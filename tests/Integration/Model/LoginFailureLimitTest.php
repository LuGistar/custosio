<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application\BootstrapUtilities;
use Akeeba\Panopticon\Controller\Login;
use Akeeba\Panopticon\Controller\Mcp;
use Akeeba\Panopticon\Library\Api\TokenAuthentication;
use Akeeba\Panopticon\Model\Loginfailures;
use Akeeba\Panopticon\Tests\Integration\Api\ApiResponseException;
use Akeeba\Panopticon\Tests\Integration\Api\StubApiApplication;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\FaultyDriverTrait;
use Awf\Utils\Ip;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Repeated failed logins lock the address out for a while, as configured in the login failure settings.
 *
 * The model locks tables, which commits the test's transaction: tearDown() removes what the tests wrote.
 */
class LoginFailureLimitTest extends AbstractControllerIntegrationTestCase
{
	use FaultyDriverTrait;

	private const IP = '192.0.2.88';

	private const SETTINGS = [
		'login_failure_enable' => true,
		'login_max_failures'   => 5,
		'login_failure_window' => 60,
		'login_lockout'        => 900,
		'login_lockout_extend' => false,
		'behind_load_balancer' => false,
	];

	private array $server = [];

	private array $settings = [];

	private array $users = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->server = $_SERVER;

		foreach (self::SETTINGS as $key => $value)
		{
			$this->settings[$key] = $this->container->appConfig->get($key, $value);
			$this->container->appConfig->set($key, $value);
		}

		Ip::setIp(self::IP);
		$this->forget();
	}

	protected function tearDown(): void
	{
		$_SERVER = $this->server;
		Ip::setIp(null);
		Ip::setAllowIpOverrides(true);
		$this->restoreDriver();
		Loginfailures::$isAvailable  = null;
		Loginfailures::$loggedErrors = [];
		$this->forget();
		$this->restoreLogger();
		unset(
			$_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_PANOPTICON_TOKEN'], $_GET['_panopticon_token'],
			$_SERVER['REQUEST_METHOD']
		);

		foreach ($this->settings as $key => $value)
		{
			$this->container->appConfig->set($key, $value);
		}

		$db = $this->container->db;

		foreach ($this->users as $id)
		{
			$db->setQuery('DELETE FROM ' . $db->quoteName('#__users') . ' WHERE id = ' . (int) $id)->execute();
		}

		parent::tearDown();
	}

	private function forget(): void
	{
		$db = $this->container->db;
		$db->setQuery('DELETE FROM ' . $db->quoteName('#__login_failures'))->execute();
		$db->setQuery('DELETE FROM ' . $db->quoteName('#__login_lockouts'))->execute();
	}

	private function model(): Loginfailures
	{
		return $this->container->mvcFactory->makeTempModel('Loginfailures');
	}

	/** @return string[] The addresses in one of the two tables */
	private function addresses(string $table): array
	{
		$db = $this->container->db;

		return $db->setQuery('SELECT INET6_NTOA(ip) FROM ' . $db->quoteName($table))->loadColumn() ?: [];
	}

	private function addLockout(string $ip, int $seconds): void
	{
		$db = $this->container->db;
		$db->setQuery(
			'INSERT INTO ' . $db->quoteName('#__login_lockouts') . ' (ip, until) VALUES (INET6_ATON(' . $db->quote($ip)
			. '), DATE_ADD(CURRENT_TIMESTAMP(), INTERVAL ' . $seconds . ' SECOND))'
		)->execute();
	}

	public static function addressFamilies(): array
	{
		return ['IPv4' => [self::IP], 'IPv6' => ['2001:db8::1234']];
	}

	#[DataProvider('addressFamilies')]
	public function testTheFifthFailureLocksTheAddressOut(string $ip): void
	{
		Ip::setIp($ip);
		$model = $this->model();

		for ($i = 0; $i < 4; $i++)
		{
			$model->logFailure(false);
		}

		$this->assertFalse($model->mustBeBlocked(), 'Four failures are below the limit');
		$this->assertFalse($model->isIPBlocked());

		$model->logFailure(false);
		$this->assertTrue($model->mustBeBlocked());

		$model->blockIp();
		$this->assertTrue($model->isIPBlocked());
		$this->assertSame([$ip], $this->addresses('#__login_lockouts'));

		$db      = $this->container->db;
		$seconds = (int) $db->setQuery(
			'SELECT TIMESTAMPDIFF(SECOND, CURRENT_TIMESTAMP(), until) FROM ' . $db->quoteName('#__login_lockouts')
		)->loadResult();
		$this->assertEqualsWithDelta(900, $seconds, 5);

		// Somebody else is unaffected.
		Ip::setIp('192.0.2.89');
		$this->assertFalse($model->isIPBlocked());
	}

	public function testFailuresOutsideTheWindowDoNotCount(): void
	{
		$db = $this->container->db;

		for ($i = 0; $i < 10; $i++)
		{
			$db->setQuery(
				'INSERT INTO ' . $db->quoteName('#__login_failures') . ' (ip, mark) VALUES (INET6_ATON('
				. $db->quote(self::IP) . '), DATE_SUB(CURRENT_TIMESTAMP(), INTERVAL 61 SECOND))'
			)->execute();
		}

		$this->assertFalse($this->model()->mustBeBlocked());

		// A successful login removes them.
		$this->model()->cleanupOldFailures();
		$this->assertSame([], $this->addresses('#__login_failures'));
	}

	public function testALockoutEndsByItself(): void
	{
		$this->addLockout(self::IP, -1);

		$this->assertFalse($this->model()->isIPBlocked());
		$this->assertSame([], $this->addresses('#__login_lockouts'));
	}

	public function testTheLockoutDoesNotDependOnTheTimeZonesOfTheServers(): void
	{
		$db       = $this->container->db;
		$timezone = date_default_timezone_get();

		try
		{
			date_default_timezone_set('Pacific/Auckland');
			// A database server in another time zone, then what every request does at its start.
			$db->setQuery("SET @@session.time_zone = '-07:00'")->execute();
			BootstrapUtilities::mySQLUseGMT();

			$model = $this->model();
			$model->blockIp();
			$this->assertTrue($model->isIPBlocked());

			$until = $db->setQuery('SELECT until FROM ' . $db->quoteName('#__login_lockouts'))->loadResult();
			$this->assertEqualsWithDelta(time() + 900, strtotime($until . ' UTC'), 5);

			$db->setQuery(
				'UPDATE ' . $db->quoteName('#__login_lockouts')
				. ' SET until = DATE_SUB(CURRENT_TIMESTAMP(), INTERVAL 1 SECOND)'
			)->execute();
			$this->assertFalse($model->isIPBlocked());
		}
		finally
		{
			date_default_timezone_set($timezone);
		}
	}

	public function testTheLimitCanBeSwitchedOff(): void
	{
		$this->addLockout(self::IP, 900);
		// config:set passes strings
		$this->container->appConfig->set('login_failure_enable', 'false');
		$model = $this->model();

		for ($i = 0; $i < 6; $i++)
		{
			$model->logFailure();
		}

		$this->assertFalse($model->isIPBlocked());
		$this->assertSame([], $this->addresses('#__login_failures'));
	}

	public static function forwardedHeaders(): array
	{
		return [
			'the proxy appends to what the client sent' => ['198.51.100.7, 203.0.113.9', '203.0.113.9'],
			'with a port'                               => ['203.0.113.9:51234', '203.0.113.9'],
			'IPv6 with a port'                          => ['[2001:db8::9]:443', '2001:db8::9'],
			'not an address'                            => ['unknown', '192.0.2.1'],
		];
	}

	#[DataProvider('forwardedHeaders')]
	public function testBehindALoadBalancerTheClientCannotChooseTheAddress(string $forwarded, string $expected): void
	{
		$this->container->appConfig->set('behind_load_balancer', true);
		$_SERVER['REMOTE_ADDR']           = '192.0.2.1';
		$_SERVER['HTTP_X_FORWARDED_FOR']  = $forwarded;
		$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.8';
		$_SERVER['HTTP_CLIENT_IP']        = '198.51.100.9';

		$this->model()->logFailure(false);

		$this->assertSame([$expected], $this->addresses('#__login_failures'));
	}

	public function testWithoutALoadBalancerForwardedHeadersAreIgnored(): void
	{
		Ip::setIp(null);
		Ip::setAllowIpOverrides(false);
		$_SERVER['REMOTE_ADDR']          = '192.0.2.1';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';

		$this->model()->logFailure(false);

		$this->assertSame(['192.0.2.1'], $this->addresses('#__login_failures'));
	}

	public function testAnUnreachableTableBlocksNobody(): void
	{
		$this->addLockout(self::IP, 900);
		$driver                     = $this->useFaultyDriver();
		$driver->failOn             = '/^SHOW TABLES/';
		Loginfailures::$isAvailable = null;

		$this->assertFalse($this->model()->isIPBlocked());
	}

	public static function failingStatements(): array
	{
		return [
			'counting a failure' => ['/INSERT\\s+INTO\\s+\\W*\\w*login_failures/', 'logFailure'],
			'looking for the table' => ['/^SHOW TABLES/', 'isIPBlocked'],
			'looking for a lockout' => ['/SELECT COUNT.*login_lockouts/s', 'isIPBlocked'],
			'checking a lockout' => ['/SELECT .until.*login_lockouts/s', 'isIPBlocked'],
		];
	}

	#[DataProvider('failingStatements')]
	public function testDatabaseErrorsAreLoggedOnceWithoutDetails(string $pattern, string $method): void
	{
		$this->addLockout(self::IP, 900);
		$logged = $this->captureLog();

		for ($i = 0; $i < 2; $i++)
		{
			$driver                     = $this->useFaultyDriver();
			$driver->failOn             = $pattern;
			Loginfailures::$isAvailable = null;

			$method === 'logFailure' ? $this->model()->logFailure(false) : $this->model()->isIPBlocked();

			$this->assertNull($driver->failOn, 'The statement which should fail was not executed');
			$this->restoreDriver();
		}

		$this->assertCount(1, $logged);
		$this->assertStringContainsString('login failure limit', $logged[0]);
		$this->assertStringNotContainsString('Simulated', $logged[0]);
		$this->assertStringNotContainsString(self::IP, $logged[0]);
	}

	private mixed $originalLoggerFactory = null;

	private function captureLog(): \ArrayObject
	{
		$logged = new \ArrayObject();

		$this->originalLoggerFactory = $this->container->loggerFactory;
		unset($this->container['loggerFactory']);
		$this->container['loggerFactory'] = new class ($logged) {
			public function __construct(private \ArrayObject $logged) {}

			public function get(string $name): object
			{
				return new class ($this->logged) extends \Psr\Log\AbstractLogger {
					public function __construct(private \ArrayObject $logged) {}

					public function log($level, \Stringable|string $message, array $context = []): void
					{
						$this->logged[] = (string) $message;
					}
				};
			}
		};

		return $logged;
	}

	private function restoreLogger(): void
	{
		if ($this->originalLoggerFactory !== null)
		{
			unset($this->container['loggerFactory']);
			$this->container['loggerFactory'] = $this->originalLoggerFactory;
			$this->originalLoggerFactory      = null;
		}
	}

	public function testAnInvalidLockoutDurationFallsBackToTheDefault(): void
	{
		$this->container->appConfig->set('login_lockout', 'soon');

		$this->assertSame(900, $this->container->appConfig->get('login_lockout'));
	}

	/** Invalid API and MCP tokens are recorded in the audit log, they do not count towards the login limit. */
	public function testInvalidTokensDoNotLockTheAddressOut(): void
	{
		$db    = $this->container->db;
		$audit = static fn(): int => (int) $db->setQuery(
			'SELECT COUNT(*) FROM ' . $db->quoteName('#__audit_log') . ' WHERE action = '
			. $db->quote('apitoken.auth_failure')
		)->loadResult();
		$before        = $audit();
		$password      = 'Correct-Horse-Battery-7';
		$user          = $this->createUser(['password' => $password]);
		$this->users[] = $user->getId();
		// A token which names an existing user, with a wrong signature
		$token  = base64_encode('SHA-256:' . $user->getId() . ':not-a-valid-signature');
		$auth   = new TokenAuthentication($this->container);

		for ($i = 0; $i < 5; $i++)
		{
			$_GET['_panopticon_token'] = $token;
			$this->assertNull($auth->authenticateRequest());
			unset($_GET['_panopticon_token']);

			$_SERVER['HTTP_X_PANOPTICON_TOKEN'] = $token;
			$this->assertNull($auth->authenticateRequest());
			unset($_SERVER['HTTP_X_PANOPTICON_TOKEN']);

			$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
			$this->assertSame(401, $this->dispatchMcp());
			unset($_SERVER['HTTP_AUTHORIZATION']);
		}

		$this->assertSame($before + 15, $audit());
		$this->assertSame([], $this->addresses('#__login_failures'));
		$this->assertSame([], $this->addresses('#__login_lockouts'));
		$this->assertFalse($this->model()->isIPBlocked());

		$this->assertStringContainsString('view=main', $this->loginAttempt($user->getUsername(), $password)['url']);
		$this->container->userManager->logoutUser();
	}

	private function dispatchMcp(): int
	{
		$this->container->appConfig->set('mcp_enabled', true);
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$original = $this->container->application;
		unset($this->container['application']);
		$this->container['application'] = new StubApiApplication($this->container);
		$level = ob_get_level();
		ob_start();
		ob_start();

		try
		{
			(new Mcp($this->container))->execute('dispatch');
		}
		catch (ApiResponseException)
		{
			// The stub application ends the request this way.
		}
		finally
		{
			while (ob_get_level() > $level)
			{
				ob_end_clean();
			}

			unset($this->container['application']);
			$this->container['application'] = $original;
			$this->container->appConfig->set('mcp_enabled', false);
		}

		return http_response_code();
	}

	private function loginAttempt(string $username, string $password): array
	{
		$controller = $this->dispatch(Login::class, 'login', ['username' => $username, 'password' => $password]);
		$property   = static fn(string $name) => (new \ReflectionProperty(\Awf\Mvc\Controller::class, $name))
			->getValue($controller);

		return ['url' => (string) $property('redirect'), 'type' => $property('messageType')];
	}

	public function testFailedLoginsAreCountedAndDoNotHinderALaterSuccessfulOne(): void
	{
		$password = 'Correct-Horse-Battery-7';
		$user     = $this->createUser(['password' => $password]);
		$this->users[] = $user->getId();

		for ($i = 0; $i < 4; $i++)
		{
			$this->assertSame('error', $this->loginAttempt($user->getUsername(), 'wrong')['type']);
		}

		$this->assertCount(4, $this->addresses('#__login_failures'));
		$this->assertSame([], $this->addresses('#__login_lockouts'));

		$this->assertStringContainsString('view=main', $this->loginAttempt($user->getUsername(), $password)['url']);
		$this->assertSame((int) $user->getId(), (int) $this->container->segment->get('user_id'));
		$this->container->userManager->logoutUser();
	}

	/**
	 * Locking out ends the request, so this runs in a separate PHP process: the same login task, then the check which
	 * every request makes at the start.
	 */
	private function inSeparateProcess(string $code): string
	{
		$code    = 'require ' . var_export(APATH_ROOT . '/tests/bootstrap.php', true) . ';'
			. '\Awf\Utils\Ip::setIp(' . var_export(self::IP, true) . ');'
			. '$c = \Akeeba\Panopticon\Factory::getContainer();'
			. $code
			. 'echo "REQUEST NOT REFUSED";';
		$process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APATH_ROOT);
		$output  = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
		proc_close($process);

		return $output;
	}

	public function testTheFifthFailedLoginRefusesTheAddress(): void
	{
		for ($i = 0; $i < 4; $i++)
		{
			$this->loginAttempt('no-such-user', 'wrong');
		}

		$login = '$input = new \Awf\Input\Input(["username" => "no-such-user", "password" => "wrong",'
			. ' "token" => $c->session->getCsrfToken()->getValue()]);'
			. 'unset($c["input"]); $c["input"] = fn() => $input;'
			. '(new \Akeeba\Panopticon\Controller\Login($c))->execute("login");';

		$fifth = $this->inSeparateProcess($login);
		$this->assertStringContainsString('id="headerText"', $fifth);
		$this->assertStringNotContainsString('REQUEST NOT REFUSED', $fifth);
		$this->assertSame([self::IP], $this->addresses('#__login_lockouts'));

		$next = $this->inSeparateProcess('\Akeeba\Panopticon\Application\BootstrapUtilities::evaluateIPBlocking();');
		$this->assertStringContainsString('id="headerText"', $next);
		$this->assertStringNotContainsString('REQUEST NOT REFUSED', $next);
	}
}
