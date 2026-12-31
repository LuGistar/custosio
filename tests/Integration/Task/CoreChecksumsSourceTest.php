<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Http\HttpFactory;
use Akeeba\Panopticon\Library\Task\Status;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\CoreChecksums;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Container\Container;
use Awf\Registry\Registry;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Without a usable checksum source the core file integrity check is not executed at all: no request to the site, no
 * report, no email and no change to the results already stored.
 */
class CoreChecksumsSourceTest extends AbstractControllerIntegrationTestCase
{
	private const EXISTING = ['core' => ['coreChecksums' => ['lastCheck' => 100, 'lastStatus' => true, 'modifiedCount' => 0]]];

	private \ArrayObject $history;

	private mixed $originalHttpFactory;

	protected function setUp(): void
	{
		parent::setUp();

		$this->history = new \ArrayObject();
		$history       = $this->history;

		$this->originalHttpFactory = $this->container->raw('httpFactory');
		unset($this->container['httpFactory']);
		$this->container['httpFactory'] = fn($c) => new class($c, $history) extends HttpFactory {
			public function __construct(Container $container, private \ArrayObject $history)
			{
				parent::__construct($container);
			}

			public function makeClient(
				?HandlerStack $stack = null, array $clientOptions = [], bool $cache = true, ?int $cacheTTL = null,
				bool $singleton = true
			): Client {
				$history = $this->history;
				$stack   = HandlerStack::create(new MockHandler([new Response(200, [], 'true')]));
				$stack->push(Middleware::history($history));

				return new Client(['handler' => $stack]);
			}
		};
	}

	protected function tearDown(): void
	{
		$this->container->appConfig->set('checksums_base_url', '');
		unset($this->container['httpFactory']);
		$this->container['httpFactory'] = $this->originalHttpFactory;

		parent::tearDown();
	}

	public static function unusableSources(): array
	{
		return [
			'not set'             => [''],
			'http from config.php' => ['http://sums.example.test'],
		];
	}

	#[DataProvider('unusableSources')]
	public function testTheCheckIsNotExecutedWithoutAUsableSource(string $source): void
	{
		$this->setSource($source);

		foreach (['joomla', 'wordpress'] as $cms)
		{
			$site   = $this->makeSite($cms);
			$before = $this->rows($site);

			$result = $this->runCheck($site, $storage = new Registry());

			$this->assertSame(Status::OK->value, $result);
			$this->assertCount(0, $this->history, 'The site must not be contacted');
			$this->assertSame($before, $this->rows($site), 'No report, no email, no change to the site');
			$this->assertNull($storage->get('state'));
		}
	}

	public function testAConfiguredSourceIsSentToTheSite(): void
	{
		$this->setSource('https://sums.example.test/list');

		$this->runCheck($this->makeSite('joomla'), new Registry());

		$this->assertCount(1, $this->history);
		$this->assertStringContainsString(
			'checksumsBaseUrl=' . urlencode('https://sums.example.test/list'),
			(string) $this->history[0]['request']->getUri()
		);
	}

	public function testAManualCheckIsRefusedWithoutASource(): void
	{
		$site = $this->makeSite('joomla');

		try
		{
			$site->coreChecksumsScanEnqueue();
			$this->fail('Expected the check to be refused');
		}
		catch (\RuntimeException $e)
		{
			$this->assertNotEmpty($e->getMessage());
		}

		$this->assertSame(0, $this->rowCount('#__tasks', 'site_id', $site->getId()));
	}

	private function setSource(string $value): void
	{
		// Written directly, like a value already stored in config.php, which is not validated on load
		$this->container->appConfig->loadArray(
			array_merge($this->container->appConfig->toArray(), ['checksums_base_url' => $value])
		);
	}

	private function makeSite(string $cms): Site
	{
		return $this->createSite(['config' => json_encode(array_merge(self::EXISTING, ['cmsType' => $cms]))]);
	}

	private function runCheck(Site $site, Registry $storage): int
	{
		$task = (object) ['site_id' => $site->getId(), 'params' => new Registry()];

		return (new CoreChecksums($this->container))($task, $storage);
	}

	private function rows(Site $site): array
	{
		$db = $this->container->db;
		$db->setQuery('SELECT config FROM ' . $db->quoteName('#__sites') . ' WHERE id = ' . (int) $site->getId());
		$config = $db->loadResult();
		$db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName('#__queue'));

		return [$config, (int) $db->loadResult(), $this->rowCount('#__reports', 'site_id', $site->getId())];
	}

	private function rowCount(string $table, string $column, int $id): int
	{
		$db = $this->container->db;
		$db->setQuery(
			'SELECT COUNT(*) FROM ' . $db->quoteName($table) . ' WHERE ' . $db->quoteName($column) . ' = ' . $id
		);

		return (int) $db->loadResult();
	}
}
