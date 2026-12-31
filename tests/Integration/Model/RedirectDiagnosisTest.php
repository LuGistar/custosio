<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\SiteConnection\RedirectedToAnotherAddress;
use Akeeba\Panopticon\Exception\SiteRefreshFailed;
use Akeeba\Panopticon\Library\Security\ForbiddenIpRanges;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\RefreshInstalledExtensions;
use Akeeba\Panopticon\Task\RefreshSiteInfo;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A site whose address redirects to another one is told so, instead of being told that its token is wrong.
 */
class RedirectDiagnosisTest extends AbstractApiIntegrationTestCase
{
	private mixed $originalRanges = null;

	private array $originalCallbacks = [];

	/** @var array<resource> */
	private array $processes = [];

	/** @var array<string> */
	private array $files = [];

	private string $received = '';

	private string $url = '';

	private int $targetPort = 0;

	private int $userId = 0;

	protected function setUp(): void
	{
		parent::setUp();

		$this->userId = (int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId();
		$this->loginAs($this->userId);

		$this->originalRanges = $this->container->appConfig->get('forbidden_ip_ranges', []);
		$this->container->appConfig->set('forbidden_ip_ranges', []);
		ForbiddenIpRanges::clearResolverCache();

		foreach (['refreshsiteinfo' => RefreshSiteInfo::class, 'refreshinstalledextensions' => RefreshInstalledExtensions::class] as $type => $class)
		{
			$this->originalCallbacks[$type] = $this->container->taskRegistry->get($type);
			$this->container->taskRegistry->add($type, new $class($this->container));
		}

		$this->received   = tempnam(sys_get_temp_dir(), 'received');
		$this->files[]    = $this->received;
		$this->targetPort = $this->startServer(
			"<?php file_put_contents('{$this->received}', json_encode(getallheaders()) . PHP_EOL, FILE_APPEND);"
			. " http_response_code(401); header('Content-Type: application/vnd.api+json');"
			. " echo '{\"errors\":[{\"title\":\"Forbidden\"}]}';"
		);
		$origin    = $this->startServer(
			"<?php header('Location: http://127.0.0.1:{$this->targetPort}' . \$_SERVER['REQUEST_URI'], true, 301);"
		);
		$this->url = "http://127.0.0.1:$origin/redirect-diagnosis";
	}

	protected function tearDown(): void
	{
		foreach ($this->processes as $process)
		{
			proc_terminate($process);
			proc_close($process);
		}

		foreach ($this->files as $file)
		{
			@unlink($file);
		}

		foreach ($this->originalCallbacks as $type => $callback)
		{
			$this->container->taskRegistry->add($type, $callback);
		}

		$db = $this->container->db;
		$db->setQuery(
			'DELETE FROM ' . $db->quoteName('#__sites') . ' WHERE url LIKE ' . $db->quote('%redirect-diagnosis%')
		)->execute();

		$db->setQuery('DELETE FROM ' . $db->quoteName('#__users') . ' WHERE id = ' . $this->userId)->execute();

		$this->container->appConfig->set('forbidden_ip_ranges', $this->originalRanges);

		parent::tearDown();
	}

	public static function cmsTypes(): array
	{
		return ['Joomla' => ['joomla'], 'WordPress' => ['wordpress']];
	}

	#[DataProvider('cmsTypes')]
	public function testConnectionTestReportsTheRedirect(string $cmsType): void
	{
		try
		{
			$this->makeSite($cmsType)->testConnection(false);
			$this->fail('Expected the connection test to fail');
		}
		catch (RedirectedToAnotherAddress $e)
		{
			$this->assertStringContainsString("http://127.0.0.1:{$this->targetPort}", $e->getMessage());
			$this->assertStringNotContainsString('redirect-diagnosis', $e->getMessage());
		}

		// Not even the probe without credentials goes on to the other address.
		$this->assertSame('', file_get_contents($this->received));
	}

	#[DataProvider('cmsTypes')]
	public function testRefreshReportsTheRedirect(string $cmsType): void
	{
		foreach (
			[
				'doRefreshSiteInformation'       => 'core',
				'doRefreshExtensionsInformation' => 'extensions',
			] as $method => $section
		)
		{
			$site = $this->makeSite($cmsType);

			try
			{
				$site->$method();
				$this->fail($method . ' was expected to fail');
			}
			catch (SiteRefreshFailed $e)
			{
				$this->assertSame(SiteRefreshFailed::EXPLAINED, $e->getCode(), $method);
				$this->assertStringContainsString("http://127.0.0.1:{$this->targetPort}", $e->getMessage());
			}

			$stored = $this->container->mvcFactory->makeTempModel('Site')->findOrFail($site->getId());
			$this->assertStringContainsString(
				"http://127.0.0.1:{$this->targetPort}",
				(string) $stored->getConfig()->get($section . '.lastErrorMessage')
			);
		}

		$this->assertSame('', file_get_contents($this->received));
	}

	private function makeSite(string $cmsType): Site
	{
		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save([
			'name'    => 'Redirect diagnosis',
			'url'     => $this->url . ($cmsType === 'joomla' ? '/api' : '/wp-json'),
			'enabled' => 1,
			'config'  => json_encode(['cmsType' => $cmsType, 'config' => ['apiKey' => 'SYNTHETIC-TOKEN']]),
		]);

		return $site;
	}

	private function startServer(string $script): int
	{
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$port   = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
		fclose($socket);

		$router = tempnam(sys_get_temp_dir(), 'router');
		file_put_contents($router, $script);
		$this->files[] = $router;

		$this->processes[] = proc_open(
			[PHP_BINARY, '-S', "127.0.0.1:$port", $router],
			[1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
			$pipes
		);

		for ($i = 0; $i < 100; $i++)
		{
			if ($connection = @stream_socket_client("tcp://127.0.0.1:$port", timeout: 1))
			{
				fclose($connection);

				return $port;
			}

			usleep(50000);
		}

		$this->fail('The test server did not start');
	}
}
