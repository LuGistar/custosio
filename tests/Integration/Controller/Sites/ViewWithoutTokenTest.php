<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Library\Editor\TinyMCE;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use Awf\Application\ApplicationServiceProvider;
use Awf\Uri\Uri;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/** Opening a site's pages is not a request to change anything, so nothing is stored by doing it. */
class ViewWithoutTokenTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;
	use StubHttpTrait;

	private array $savedServer = [];

	private array $savedGet = [];

	private mixed $savedMvcConfig = [];

	protected function setUp(): void
	{
		parent::setUp();

		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}

		$this->savedMvcConfig          = $this->container['mvc_config'] ?? [];
		$this->container['mvc_config'] = [];
		$this->savedServer             = $_SERVER;
		$this->savedGet                = $_GET;

		// The dispatcher does this for every real request; the edit form needs it
		TinyMCE::setContainer($this->container);

		$this->loginAs((int) $this->makeAccessUser('super')->getId());
	}

	protected function tearDown(): void
	{
		$this->restoreHttp();
		$this->container['mvc_config'] = $this->savedMvcConfig;
		$_SERVER = $this->savedServer;
		$_GET    = $this->savedGet;
		Uri::reset();

		parent::tearDown();
	}

	public static function cases(): array
	{
		return [
			'overview, the site answers'        => ['read', true],
			'overview, the site does not answer' => ['read', false],
			'edit form'                          => ['edit', true],
		];
	}

	#[DataProvider('cases')]
	public function testViewingASiteStoresNothing(string $task, bool $reachable): void
	{
		$this->stubHttp(function (RequestInterface $request) use ($reachable): Response {
			if (!$reachable)
			{
				throw new ConnectException('Stubbed: no connection', $request);
			}

			return new Response(200, [], '{"data":{"attributes":{"installed":false,"version":"9.9.9"}}}');
		});

		$site   = $this->makeAccessSite(null, [], ['config' => ['apiKey' => 'token'], 'cmsType' => 'joomla']);
		$id     = (int) $site->getId();
		$before = $this->storedConfig($id);

		$first  = $this->renderSite($task, $id);
		$second = $this->renderSite($task, $id);

		$this->assertSame($before, $this->storedConfig($id));
		$this->assertStringContainsString($site->name, html_entity_decode($first, ENT_QUOTES));
		$this->assertStringContainsString($site->name, html_entity_decode($second, ENT_QUOTES));
	}

	/** A failure text stored before there was any masking is masked on the page. */
	public function testAnOldStoredErrorIsMaskedOnTheSitePage(): void
	{
		$this->stubHttp(fn(RequestInterface $request): Response => new Response(200, [], '{}'));

		$site = $this->makeAccessSite(null, [], ['config' => ['apiKey' => 'MRKTOKEN-c2l0ZXRva2Vu']]);
		$db   = $this->container->db;

		$config = json_decode($this->storedConfig((int) $site->getId()), true);
		$config['core']['lastErrorMessage']       = 'old-failure-text MRKTOKEN-c2l0ZXRva2Vu';
		$config['extensions']['lastErrorMessage'] = 'old-failure-text MRKTOKEN-c2l0ZXRva2Vu';

		$db->setQuery(
			$db->getQuery(true)->update($db->quoteName('#__sites'))
				->set($db->quoteName('config') . ' = ' . $db->quote(json_encode($config)))
				->where($db->quoteName('id') . ' = ' . (int) $site->getId())
		)->execute();

		$html = $this->renderSite('read', (int) $site->getId());

		$this->assertStringContainsString('old-failure-text', $html);
		$this->assertStringNotContainsString('MRKTOKEN', $html);
	}

	/** What was detected may hold a secret: asking again must not keep it for longer. */
	public function testAForcedDetectionKeepsTheShortLifetime(): void
	{
		$this->stubHttp(
			fn(RequestInterface $request): Response => new Response(
				200, [], '{"data":{"attributes":{"installed":false,"version":"9.9.9"}}}'
			)
		);
		$site = $this->makeAccessSite(null, [], ['config' => ['apiKey' => 'token'], 'cmsType' => 'joomla']);
		$pool = $this->container->cacheFactory->pool('akeebabackup');
		$key  = sprintf('connection-%d-%s', $site->getId(), md5($site->url . '|token'));

		foreach ([true, false] as $useCache)
		{
			// Every request starts from what is stored
			$model = $this->container->mvcFactory->makeTempModel('Site');
			$model->findOrFail((int) $site->getId());

			try
			{
				$model->ensureAkeebaBackupConnectionOptions(false, $useCache);
			}
			catch (\RuntimeException)
			{
				// Akeeba Backup is not installed; what matters is what was remembered
			}

			$item   = $pool->getItem($key);
			$expiry = $item->getMetadata()[\Symfony\Contracts\Cache\ItemInterface::METADATA_EXPIRY] ?? null;

			$this->assertTrue($item->isHit());
			$this->assertNotNull($expiry);
			$this->assertLessThanOrEqual(time() + 901, $expiry);
		}
	}

	private function storedConfig(int $id): string
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName('config'))
			->from($db->quoteName('#__sites'))
			->where($db->quoteName('id') . ' = ' . $id);

		return (string) $db->setQuery($query)->loadResult();
	}

	private function renderSite(string $task, int $id): string
	{
		$query = ['view' => 'sites', 'task' => $task, 'id' => $id];

		$_GET                   = $query;
		$_SERVER['HTTP_HOST']   = 'panopticon.test';
		$_SERVER['PHP_SELF']    = '/index.php';
		$_SERVER['REQUEST_URI'] = '/index.php?' . http_build_query($query);
		Uri::reset();

		ob_start();

		try
		{
			$this->dispatch(Sites::class, $task, $query);
		}
		finally
		{
			$html = (string) ob_get_clean();
		}

		return $html;
	}
}
