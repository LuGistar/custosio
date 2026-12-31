<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\CliCommand;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\SiteBackup;
use Akeeba\Panopticon\CliCommand\SiteExtensionsRefresh;
use Akeeba\Panopticon\CliCommand\SiteInfoRefresh;
use Akeeba\Panopticon\CliCommand\SiteScanner;
use Akeeba\Panopticon\CliCommand\SiteUpdateExtensions;
use Akeeba\Panopticon\CliCommand\SiteUpdateJoomla;
use Akeeba\Panopticon\CliCommand\SiteUpdatePlugins;
use Akeeba\Panopticon\CliCommand\SiteUpdateWordPress;
use Akeeba\Panopticon\Library\Logger\MemoryLogger;
use Akeeba\Panopticon\Library\Queue\QueueItem;
use Akeeba\Panopticon\Library\Queue\QueueTypeEnum;
use Akeeba\Panopticon\Library\Task\CallbackInterface;
use Akeeba\Panopticon\Library\Task\Status;
use Akeeba\Panopticon\Task\ExtensionsUpdate;
use Akeeba\Panopticon\Task\PluginsUpdate;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use Awf\Registry\Registry;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The commands which run a site task report failure through their exit code.
 */
class SiteTaskExitCodeTest extends AbstractIntegrationTestCase
{
	use StubHttpTrait;

	private const MARKER = 'site-task-exit';

	private array $originalCallbacks = [];

	private int $userId = 0;

	protected function setUp(): void
	{
		parent::setUp();

		$this->userId = (int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId();
	}

	protected function tearDown(): void
	{
		$this->restoreHttp();

		foreach ($this->originalCallbacks as $type => $callback)
		{
			$this->container->taskRegistry->add($type, $callback);
		}

		$db = $this->container->db;

		$db->setQuery('DELETE FROM ' . $db->quoteName('#__sites') . ' WHERE url LIKE ' . $db->quote('%' . self::MARKER . '%'))->execute();
		$db->setQuery('DELETE FROM ' . $db->quoteName('#__users') . ' WHERE id = ' . $this->userId)->execute();

		parent::tearDown();
	}

	public static function commands(): array
	{
		return [
			'info'       => [SiteInfoRefresh::class, 'refreshsiteinfo', '--id'],
			'installed'  => [SiteExtensionsRefresh::class, 'refreshinstalledextensions', '--id'],
			'backup'     => [SiteBackup::class, 'akeebabackup', 'site'],
			'scanner'    => [SiteScanner::class, 'filescanner', 'site'],
			'joomla'     => [SiteUpdateJoomla::class, 'joomlaupdate', 'id'],
			'wordpress'  => [SiteUpdateWordPress::class, 'wordpressupdate', 'id'],
			'extensions' => [SiteUpdateExtensions::class, 'extensionsupdate', 'id'],
			'plugins'    => [SiteUpdatePlugins::class, 'pluginsupdate', 'id'],
		];
	}

	#[DataProvider('commands')]
	public function testAFailingTaskFailsTheCommand(string $class, string $type, string $argument): void
	{
		$line = __LINE__ + 1;
		$this->replaceTask($type, fn() => throw new RuntimeException('private-test-marker', 42));

		$logger   = new MemoryLogger();
		$original = $this->container->logger;
		unset($this->container['logger']);
		$this->container['logger'] = $logger;

		try
		{
			[$exit, $display] = $this->runCommand(new $class(), [$argument => $argument === '--id' ? [1] : 1]);
		}
		finally
		{
			unset($this->container['logger']);
			$this->container['logger'] = $original;
		}

		$this->assertSame(Command::FAILURE, $exit, $display);
		$this->assertStringContainsString('The task failed', $display);
		$this->assertStringNotContainsString('private-test-marker', $display);

		$items = $logger->getItems();
		$log   = implode("\n", array_column($items, 'message'));

		$this->assertStringContainsString(RuntimeException::class . ', code 42', $log);
		$this->assertStringContainsString(basename(__FILE__) . ':' . $line, $log);
		$this->assertSame([], array_merge(...array_column($items, 'context')));
		$this->assertStringNotContainsString('private-test-marker', $log);
	}

	public function testAnUnwritableLogDoesNotHideTheFailure(): void
	{
		$this->replaceTask('refreshsiteinfo', fn() => throw new RuntimeException('private-test-marker'));

		$original = $this->container->logger;
		unset($this->container['logger']);
		$this->container['logger'] = new class extends AbstractLogger {
			public function log($level, string|\Stringable $message, array $context = []): void
			{
				throw new RuntimeException('private-log-marker');
			}
		};

		try
		{
			[$exit, $display] = $this->runCommand(new SiteInfoRefresh(), ['--id' => [1]]);
		}
		finally
		{
			unset($this->container['logger']);
			$this->container['logger'] = $original;
		}

		$this->assertSame(Command::FAILURE, $exit, $display);
		$this->assertStringContainsString('The task failed', $display);
		$this->assertStringNotContainsString('private-', $display);
	}

	#[DataProvider('commands')]
	public function testFailureAfterResumeFailsTheCommand(string $class, string $type, string $argument): void
	{
		$codes = [Status::WILL_RESUME->value, Status::TIMEOUT->value];
		$this->replaceTask($type, static function () use (&$codes): int {
			return array_shift($codes);
		});

		[$exit, $display] = $this->runCommand(new $class(), [$argument => $argument === '--id' ? [1] : 1]);

		$this->assertSame([], $codes);
		$this->assertSame(Command::FAILURE, $exit, $display);
	}

	#[DataProvider('commands')]
	public function testAFinishedTaskSucceeds(string $class, string $type, string $argument): void
	{
		$this->replaceTask($type, fn() => Status::OK->value);

		[$exit, $display] = $this->runCommand(new $class(), [$argument => $argument === '--id' ? [1] : 1]);

		$this->assertSame(Command::SUCCESS, $exit, $display);
	}

	public static function updates(): array
	{
		return [
			'extensions' => [SiteUpdateExtensions::class, 'extensionsupdate', ExtensionsUpdate::class, 'joomla'],
			'plugins'    => [SiteUpdatePlugins::class, 'pluginsupdate', PluginsUpdate::class, 'wordpress'],
		];
	}

	/** These tasks carry on after a failed item instead of throwing. */
	#[DataProvider('updates')]
	public function testAnUpdateWhichTheSiteRejectsFailsTheCommand(
		string $command, string $type, string $task, string $cmsType
	): void
	{
		$this->originalCallbacks[$type] = $this->container->taskRegistry->get($type);
		$this->container->taskRegistry->add($type, new $task($this->container));
		$this->stubHttp(fn() => new Response(500, [], 'boom'));

		$item = [
			'extension_id' => 7, 'name' => 'Broken item', 'type' => 'plugin', 'element' => 'broken', 'folder' => 'system',
			'client_id'    => 0, 'enabled' => 1, 'version' => ['current' => '1.0', 'new' => '1.1'],
		];
		$id   = $cmsType === 'joomla' ? 7 : 'plg_system_broken';
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save([
			'created_by' => $this->userId,
			'name'    => 'Exit code',
			'url'     => 'https://' . self::MARKER . '.example.test/' . ($cmsType === 'joomla' ? 'api' : 'wp-json'),
			'enabled' => 1,
			'config'  => json_encode(
				['cmsType' => $cmsType, 'config' => ['apiKey' => 'dG9rZW4='], 'extensions' => ['list' => [$id => $item]]]
			),
		]);

		$queueType = $cmsType === 'joomla' ? QueueTypeEnum::EXTENSIONS : QueueTypeEnum::PLUGINS;
		$queue     = $this->container->queueFactory->makeQueue(sprintf($queueType->value, $site->getId()));
		$queue->push(new QueueItem($id, sprintf($queueType->value, $site->getId()), $site->getId()));

		// Rendering update notifications loads every available language. Isolate that state from later tests.
		$language = $this->container->language;
		unset($this->container['language']);
		$this->container['language'] = clone $language;

		try
		{
			[$exit, $display] = $this->runCommand(new $command(), ['id' => (int) $site->getId()]);
		}
		finally
		{
			unset($this->container['language']);
			$this->container['language'] = $language;
		}

		$this->assertSame(Command::FAILURE, $exit, $display);
		$this->assertStringContainsString('Broken item', $display);
	}

	private function replaceTask(string $type, \Closure $body): void
	{
		$this->originalCallbacks[$type] = $this->container->taskRegistry->get($type);

		$this->container->taskRegistry->add(
			$type,
			new class($body) implements CallbackInterface {
				public function __construct(private readonly \Closure $body) {}

				public function __invoke(object $task, Registry $storage): int
				{
					return ($this->body)();
				}

				public function getTaskType(): string
				{
					return 'stub';
				}

				public function getDescription(): string
				{
					return 'stub';
				}
			}
		);
	}

	private function runCommand(Command $command, array $input): array
	{
		$application = new Application();
		$application->add($command);
		$tester = new CommandTester($command);
		$exit   = $tester->execute($input);

		return [$exit, $tester->getDisplay()];
	}
}
