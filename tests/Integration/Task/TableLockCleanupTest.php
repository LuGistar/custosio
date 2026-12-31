<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\TaskRun;
use Akeeba\Panopticon\Library\Task\TasksPausedTrait;
use Akeeba\Panopticon\Model\Loginfailures;
use Akeeba\Panopticon\Task\ExtensionUpdatesDirector;
use Akeeba\Panopticon\Task\JoomlaUpdateDirector;
use Akeeba\Panopticon\Task\PluginUpdatesDirector;
use Akeeba\Panopticon\Task\RefreshInstalledExtensions;
use Akeeba\Panopticon\Task\RefreshSiteInfo;
use Akeeba\Panopticon\Task\UptimeMonitor;
use Akeeba\Panopticon\Task\WordPressUpdateDirector;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\FaultyDriverTrait;
use Awf\Registry\Registry;
use Awf\Utils\Ip;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Whatever fails between locking and unlocking, the table lock is released, autocommit is on again and the original
 * exception reaches the caller. Otherwise the same process loses its later writes and keeps other processes waiting.
 */
class TableLockCleanupTest extends AbstractIntegrationTestCase
{
	use FaultyDriverTrait;

	protected function setUp(): void
	{
		parent::setUp();

		// The visitor IP is cached statically: without one the login failure methods return early.
		Ip::setIp('192.0.2.77');
	}

	protected function tearDown(): void
	{
		Ip::setIp(null);
		$this->restoreDriver();

		foreach (['#__login_failures', '#__login_lockouts'] as $table)
		{
			$db = $this->container->db;
			$db->setQuery(
				'DELETE FROM ' . $db->quoteName($table) . ' WHERE ip = INET6_ATON(' . $db->quote('192.0.2.77') . ')'
			)->execute();
		}

		parent::tearDown();
	}

	/** Each point of failure, as a pattern of the statement which fails. */
	private static function failurePoints(string $body): array
	{
		return [
			'lock'   => '/^LOCK TABLES/',
			'body'   => $body,
			'commit' => '/^COMMIT$/',
			'unlock' => '/^UNLOCK TABLES/',
		];
	}

	public static function siteSelections(): array
	{
		$cases = [];

		foreach ([
			         [RefreshSiteInfo::class, 'getSiteIDsForFetchInfo', [0, 10, false, [999999999]]],
			         [RefreshInstalledExtensions::class, 'getSiteIDsForExtensionsRefresh', [0, 10, false, [999999999]]],
			         [UptimeMonitor::class, 'getSiteIDsForFetchInfo', [0, 10, [999999999]]],
		         ] as [$class, $method, $arguments])
		{
			foreach (self::failurePoints('/^\s*SELECT\s/') as $point => $pattern)
			{
				$cases[basename(str_replace('\\', '/', $class)) . ', ' . $point] = [$class, $method, $arguments, $pattern];
			}
		}

		return $cases;
	}

	#[DataProvider('siteSelections')]
	public function testSelectingSitesCleansUpAfterAFailure(
		string $class, string $method, array $arguments, string $pattern
	): void
	{
		$this->assertFailureLeavesConnectionClean(
			$pattern,
			fn() => (new ReflectionMethod($class, $method))->invokeArgs(new $class($this->container), $arguments)
		);
	}

	public static function directors(): array
	{
		$cases = [];

		foreach ([
			         ExtensionUpdatesDirector::class, JoomlaUpdateDirector::class, PluginUpdatesDirector::class,
			         WordPressUpdateDirector::class,
		         ] as $class)
		{
			foreach (self::failurePoints('/^\s*SELECT\s/') as $point => $pattern)
			{
				$cases[basename(str_replace('\\', '/', $class)) . ', ' . $point] = [$class, $pattern];
			}
		}

		return $cases;
	}

	#[DataProvider('directors')]
	public function testDirectorsCleanUpAfterAFailure(string $class, string $pattern): void
	{
		$this->assertFailureLeavesConnectionClean(
			$pattern,
			fn() => (new $class($this->container))(
				(object) ['params' => new Registry()], new Registry(['filter.ids' => [999999999]])
			)
		);
	}

	public static function loginFailureMethods(): array
	{
		$cases = [];

		foreach (['logFailure', 'cleanupOldFailures', 'isIPBlocked', 'blockIp', 'mustBeBlocked'] as $method)
		{
			foreach (self::failurePoints('') as $point => $pattern)
			{
				// These methods handle a failing query themselves.
				if ($point !== 'body')
				{
					$cases[$method . ', ' . $point] = [$method, $pattern];
				}
			}
		}

		return $cases;
	}

	/** The limit on login failures must not take the site down: the error is logged, not passed on. */
	#[DataProvider('loginFailureMethods')]
	public function testLoginFailuresCleanUpAfterAFailure(string $method, string $pattern): void
	{
		// Only an address with a lockout makes isIPBlocked() lock the table.
		$db = $this->container->db;
		$db->setQuery(
			'REPLACE INTO ' . $db->quoteName('#__login_lockouts') . ' (ip, until) VALUES (INET6_ATON('
			. $db->quote('192.0.2.77') . '), DATE_ADD(CURRENT_TIMESTAMP(), INTERVAL 60 SECOND))'
		)->execute();

		$driver         = $this->useFaultyDriver();
		$driver->failOn = $pattern;

		/** @var Loginfailures $model */
		$model = $this->container->mvcFactory->makeTempModel('Loginfailures');

		$method === 'logFailure' ? $model->logFailure(false) : $model->$method();

		$this->assertNull($driver->failOn, 'The statement which should fail was not executed');
		$this->assertConnectionClean($driver);
	}

	public static function pauseFlagOperations(): array
	{
		return [
			'set flag'      => ['set', '/^\s*REPLACE\s/'],
			'get flag'      => ['get', '/^\s*SELECT\s/'],
			'running tasks' => ['running', '/^\s*SELECT\s/'],
		];
	}

	#[DataProvider('pauseFlagOperations')]
	public function testThePauseFlagUnlocksAfterAFailure(string $operation, string $pattern): void
	{
		$subject = new class {
			use TasksPausedTrait;

			public function run(string $operation): void
			{
				match ($operation)
				{
					'set'     => $this->setTasksPausedFlag(true),
					'get'     => $this->getTasksPausedFlag(),
					'running' => $this->areTasksRunning(),
				};
			}
		};

		$this->assertFailureLeavesConnectionClean($pattern, fn() => $subject->run($operation));
	}

	public function testTheLastCronTimeUnlocksAfterAFailure(): void
	{
		$this->assertFailureLeavesConnectionClean(
			'/^\s*SELECT\s/',
			fn() => $this->container->mvcFactory->makeTempModel('Main')->getLastCronExecutionTime()
		);
	}

	public function testTaskRunUnlocksAfterAFailure(): void
	{
		$application = new Application('Akeeba Panopticon CLI', 'test');
		$application->setAutoExit(false);
		$application->add(new TaskRun());

		$this->assertFailureLeavesConnectionClean(
			'/^\s*REPLACE\s/',
			fn() => (new CommandTester($application->find('task:run')))->execute([], ['interactive' => false])
		);
	}
}
