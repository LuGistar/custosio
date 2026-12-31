<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\SiteAdd;
use Akeeba\Panopticon\CliCommand\SiteExtensionsRefresh;
use Akeeba\Panopticon\CliCommand\SiteInfoRefresh;
use Akeeba\Panopticon\Controller\Api\V1\Site\FixJoomlaCoreUpdate;
use Akeeba\Panopticon\Controller\Api\V1\Site\ExtensionsRefresh;
use Akeeba\Panopticon\Controller\Api\V1\Site\Refresh;
use Akeeba\Panopticon\Exception\SiteRefreshDisabled;
use Akeeba\Panopticon\Exception\SiteRefreshFailed;
use Akeeba\Panopticon\Library\Mcp\Tool\RefreshSite;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\RefreshInstalledExtensions;
use Akeeba\Panopticon\Task\RefreshSiteInfo;
use Akeeba\Panopticon\Task\Trait\SaveSiteTrait;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * A refresh which could not retrieve anything must say so: API, MCP, CLI and site:add, with the real task callbacks.
 *
 * The callbacks lock the sites table, which commits the test transaction. The test deletes what it created.
 */
class SiteRefreshOutcomeTest extends AbstractApiIntegrationTestCase
{
	use StubHttpTrait;

	private const TOKEN = 'c2hhMjU2OjQyOmFiY2RlZjAxMjM0NTY3ODk=';

	private const SECRET_URL_PART = 'refresh-outcome';

	private array $originalCallbacks = [];

	private int $userId = 0;

	protected function setUp(): void
	{
		parent::setUp();

		foreach (['refreshsiteinfo' => RefreshSiteInfo::class, 'refreshinstalledextensions' => RefreshInstalledExtensions::class] as $type => $class)
		{
			$this->originalCallbacks[$type] = $this->container->taskRegistry->get($type);
			$this->container->taskRegistry->add($type, new $class($this->container));
		}

		$user         = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->userId = (int) $user->getId();

		$this->loginAs($this->userId);
	}

	protected function tearDown(): void
	{
		$this->restoreHttp();

		foreach ($this->originalCallbacks as $type => $callback)
		{
			$this->container->taskRegistry->add($type, $callback);
		}

		$db = $this->container->db;

		foreach (['#__sites' => 'url LIKE ' . $db->quote('%' . self::SECRET_URL_PART . '%'), '#__users' => 'id = ' . $this->userId] as $table => $where)
		{
			$db->setQuery('DELETE FROM ' . $db->quoteName($table) . ' WHERE ' . $where)->execute();
		}

		parent::tearDown();
	}

	private function makeSite(int $enabled = 1, string $cmsType = 'joomla'): Site
	{
		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save([
			'name'    => 'Refresh outcome',
			'url'     => 'https://' . self::SECRET_URL_PART . '-' . bin2hex(random_bytes(4)) . '.example.test/api',
			'enabled' => $enabled,
			'config'  => json_encode(['cmsType' => $cmsType, 'config' => ['apiKey' => self::TOKEN]]),
		]);

		return $site;
	}

	private function answer(string $kind): void
	{
		$this->stubHttp(
			function (RequestInterface $request) use ($kind): Response {
				$path = $request->getUri()->getPath();

				if (!str_contains($path, '/v1/panopticon/'))
				{
					return new Response(404);
				}

				return match ($kind)
				{
					'error'   => new Response(500, [], 'boom'),
					'garbage' => new Response(200, [], '<b>not JSON</b>'),
					'ok'      => new Response(200, [], str_contains($path, 'core/update')
						? '{"data":{"attributes":{"current":"5.4.12","currentStability":"stable","phpVersion":"8.3.0"}}}'
						: '{"data":[{"attributes":{"extension_id":1,"name":"x","type":"component","element":"com_x","folder":"","client_id":1,"enabled":1,"version":{"current":"1.0","new":"1.0"}}}]}'),
				};
			}
		);
	}

	public static function outcomes(): array
	{
		return ['HTTP 500' => ['error', false], 'invalid data' => ['garbage', false], 'good answer' => ['ok', true]];
	}

	#[DataProvider('outcomes')]
	public function testModelReportsTheOutcome(string $kind, bool $succeeds): void
	{
		$this->answer($kind);

		foreach (['doRefreshSiteInformation', 'doRefreshExtensionsInformation'] as $method)
		{
			$thrown = false;

			try
			{
				$this->makeSite()->$method();
			}
			catch (SiteRefreshFailed)
			{
				$thrown = true;
			}

			$this->assertSame(!$succeeds, $thrown, $method);
		}
	}

	#[DataProvider('outcomes')]
	public function testWordPressReportsTheOutcome(string $kind, bool $succeeds): void
	{
		$this->stubHttp(
			function (RequestInterface $request) use ($kind): Response {
				$path = $request->getUri()->getPath();

				if (!str_contains($path, '/v1/panopticon/'))
				{
					return new Response(404);
				}

				return match ($kind)
				{
					'error'   => new Response(500, [], 'boom'),
					'garbage' => new Response(200, [], '<b>not JSON</b>'),
					'ok'      => new Response(200, [], str_contains($path, 'core/update')
						? '{"current":"6.8.1","currentStability":"stable","phpVersion":"8.3.0"}'
						: '{"plugins":[],"themes":[]}'),
				};
			}
		);

		foreach (['doRefreshSiteInformation', 'doRefreshExtensionsInformation'] as $method)
		{
			$thrown = false;

			try
			{
				$this->makeSite(1, 'wordpress')->$method();
			}
			catch (SiteRefreshFailed)
			{
				$thrown = true;
			}

			$this->assertSame(!$succeeds, $thrown, $method);
		}
	}

	/** A result which could not be stored is not a successful refresh. */
	public function testAFailedSaveIsReported(): void
	{
		$saver = new class {
			use SaveSiteTrait;

			public function store(Site $site): bool
			{
				return $this->saveSite($site, fn(Site $s) => throw new \RuntimeException('cannot store'));
			}
		};

		$this->assertFalse($saver->store($this->makeSite()));
	}

	public function testAResultWhichCannotBeStoredIsReportedAsSuchAndLogged(): void
	{
		$logger = new class extends AbstractLogger {
			public array $lines = [];

			public function log($level, \Stringable|string $message, array $context = []): void
			{
				$this->lines[] = $level . ' ' . $message;
			}
		};
		$this->container->taskRegistry->get('refreshsiteinfo')->setLogger($logger);
		$this->answer('ok');
		$site = $this->makeSite();
		$db   = $this->container->db;
		$db->setQuery(
			'CREATE TRIGGER refuse_site_update BEFORE UPDATE ON ' . $db->quoteName('#__sites')
			. " FOR EACH ROW IF NEW.config LIKE '%5.4.12%' THEN"
			. " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SYNTHETIC-DATABASE-DETAIL'; END IF"
		)->execute();

		try
		{
			$site->doRefreshSiteInformation();
			$this->fail('Expected the refresh to fail');
		}
		catch (SiteRefreshFailed $e)
		{
			$this->assertSame(SiteRefreshFailed::NOT_SAVED, $e->getCode());
			$this->assertStringNotContainsString('SYNTHETIC', $e->getMessage());
		}
		finally
		{
			$db->setQuery('DROP TRIGGER refuse_site_update')->execute();
		}

		$saveErrors = preg_grep('/^error Could not save site #' . $site->getId() . ' /', $logger->lines);

		$this->assertNotEmpty($saveErrors);
		$this->assertStringNotContainsString('SYNTHETIC', implode("\n", $saveErrors));
		$this->assertStringNotContainsString(self::TOKEN, implode("\n", $logger->lines));
	}

	#[DataProvider('commands')]
	public function testCliFailsWhenAForcedSiteWasNotEvenTried(string $class): void
	{
		$this->answer('ok');
		$id = (int) $this->makeSite(0)->getId();

		[$exit, $display] = $this->runCommand(new $class(), ['--force' => true, '--id' => [$id]]);

		$this->assertSame(Command::FAILURE, $exit, $display);
	}

	#[DataProvider('handlers')]
	public function testApiHidesUnexpectedErrors(string $handler): void
	{
		$broken = new class implements \Akeeba\Panopticon\Library\Task\CallbackInterface {
			public function __invoke(object $task, \Awf\Registry\Registry $storage): int
			{
				throw new \LogicException('internal detail');
			}

			public function getTaskType(): string
			{
				return 'broken';
			}

			public function getDescription(): string
			{
				return 'broken';
			}
		};
		$this->container->taskRegistry->add('refreshsiteinfo', $broken);
		$this->container->taskRegistry->add('refreshinstalledextensions', $broken);

		$response = $this->invokeHandler($handler, ['id' => (int) $this->makeSite()->getId()]);

		$this->assertSame(500, $response['status']);
		$this->assertStringNotContainsString('internal detail', $response['raw']);
	}

	public function testFixCoreUpdateAnswers502WithoutDetails(): void
	{
		$this->answer('error');

		$response = $this->invokeHandler(FixJoomlaCoreUpdate::class, ['id' => (int) $this->makeSite()->getId()]);

		$this->assertSame(502, $response['status']);
		$this->assertSame('site.request_failed', $response['body']['code']);
		$this->assertStringNotContainsString(self::SECRET_URL_PART, $response['raw']);
	}

	public function testDisabledSiteIsNotReportedAsRefreshed(): void
	{
		$this->answer('ok');
		$this->expectException(SiteRefreshDisabled::class);

		$this->makeSite(0)->doRefreshSiteInformation();
	}

	public static function handlers(): array
	{
		return [[Refresh::class], [ExtensionsRefresh::class]];
	}

	#[DataProvider('handlers')]
	public function testApiAnswers502WithoutDetails(string $handler): void
	{
		$this->answer('error');

		$response = $this->invokeHandler($handler, ['id' => (int) $this->makeSite()->getId()]);

		$this->assertSame(502, $response['status']);
		$this->assertSame('site.refresh_failed', $response['body']['code']);
		$this->assertStringNotContainsString(self::SECRET_URL_PART, $response['raw']);
		$this->assertStringNotContainsString(self::TOKEN, $response['raw']);
	}

	#[DataProvider('handlers')]
	public function testApiAnswers409ForADisabledSite(string $handler): void
	{
		$this->answer('ok');

		$response = $this->invokeHandler($handler, ['id' => (int) $this->makeSite(0)->getId()]);

		$this->assertSame(409, $response['status']);
		$this->assertSame('site.disabled', $response['body']['code']);
	}

	public function testMcpToolFailsWithoutDetails(): void
	{
		$this->answer('error');
		$site = $this->makeSite();

		try
		{
			(new RefreshSite($this->container))((int) $site->getId());
			$this->fail('The tool must report the failure');
		}
		catch (\RuntimeException $e)
		{
			$this->assertStringContainsString('Failed to refresh', $e->getMessage());
			$this->assertStringNotContainsString(self::SECRET_URL_PART, $e->getMessage());
		}
	}

	public static function commands(): array
	{
		return [[SiteInfoRefresh::class], [SiteExtensionsRefresh::class]];
	}

	#[DataProvider('commands')]
	public function testCliExitCode(string $class): void
	{
		foreach (['error' => Command::FAILURE, 'ok' => Command::SUCCESS] as $kind => $expected)
		{
			$this->answer($kind);
			$id = (int) $this->makeSite()->getId();

			[$exit, $display] = $this->runCommand(new $class(), ['--force' => true, '--id' => [$id]]);

			$this->assertSame($expected, $exit, $kind . ': ' . $display);
		}
	}

	public function testSiteAddWarnsWhenTheRefreshFails(): void
	{
		$this->stubHttp($this->siteAddAnswers(false));

		[$exit, $display] = $this->runCommand(new SiteAdd(), $this->siteAddInput());

		$this->assertSame(Command::SUCCESS, $exit, $display);
		$this->assertStringContainsString('Site saved', $display);
		$this->assertStringContainsString('WARNING', $display);
	}

	public static function siteAddOptions(): array
	{
		return [
			'invalid update-when'       => [['--update-when' => 'nonsense', '--update-action' => 'none'], 'none', 'immediately', ''],
			'no value for update-when'  => [['--update-when' => null, '--update-action' => 'email'], 'email', 'immediately', ''],
			'cc with valid update-when' => [
				['--update-when' => 'time', '--cc-email' => ['a@example.test', 'b@example.test']], '', 'time',
				'a@example.test,b@example.test',
			],
			'cc with empty entry'       => [['--cc-email' => ['', 'a@example.test']], '', 'immediately', 'a@example.test'],
			'only admin user'           => [['--admin_user' => 'admin'], '', 'immediately', ''],
			'only admin password'       => [['--admin_pass' => 'secret'], '', 'immediately', ''],
		];
	}

	#[DataProvider('siteAddOptions')]
	public function testSiteAddStoresTheOptions(array $options, string $action, string $when, string $cc): void
	{
		$this->stubHttp($this->siteAddAnswers(true));
		$input = $this->siteAddInput() + [];

		[$exit, $display] = $this->runCommand(new SiteAdd(), $options + $input);

		$this->assertSame(Command::SUCCESS, $exit, $display);

		$db     = $this->container->db;
		$config = json_decode(
			(string) $db->setQuery(
				'SELECT config FROM ' . $db->quoteName('#__sites') . ' WHERE url LIKE ' . $db->quote('%' . self::SECRET_URL_PART . '%')
			)->loadResult(), true
		);

		$this->assertSame($action, $config['config']['core_update']['install']);
		$this->assertSame($when, $config['config']['core_update']['when']);
		$this->assertSame($cc, $config['config']['core_update']['email']['cc']);
	}

	private function siteAddInput(): array
	{
		return [
			'url'     => 'https://' . self::SECRET_URL_PART . '-add.example.test/api',
			'--name'  => 'Added',
			'--token' => self::TOKEN,
		];
	}

	/** The connection test passes; the connector's own endpoints then work or fail. */
	private function siteAddAnswers(bool $refreshWorks): \Closure
	{
		return function (RequestInterface $request) use ($refreshWorks): Response {
			$path = $request->getUri()->getPath();

			if (str_ends_with($path, '/v1/panopticon/updatesites'))
			{
				return new Response(200, [], '{"data":[]}');
			}

			if (str_ends_with($path, '/v1/extensions'))
			{
				return $request->hasHeader('X-Joomla-Token')
					? new Response(200, [], '{"data":[{"attributes":{"name":"Panopticon","type":"component","status":1,"enabled":1}}]}')
					: new Response(401, [], '{"errors":[{"title":"Forbidden"}]}');
			}

			if (!$refreshWorks || !str_contains($path, '/v1/panopticon/'))
			{
				return new Response(500, [], 'boom');
			}

			return new Response(200, [], str_contains($path, 'core/update')
				? '{"data":{"attributes":{"current":"5.4.12","currentStability":"stable","phpVersion":"8.3.0"}}}'
				: '{"data":[{"attributes":{"extension_id":1,"name":"x","type":"component","element":"com_x","folder":"","client_id":1,"enabled":1,"version":{"current":"1.0","new":"1.0"}}}]}');
		};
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
