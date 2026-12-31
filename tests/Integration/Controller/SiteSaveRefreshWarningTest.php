<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Task\RefreshInstalledExtensions;
use Akeeba\Panopticon\Task\RefreshSiteInfo;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Saving a site in the web interface stays a successful save when the refresh after it fails.
 *
 * The refresh callbacks lock the sites table, which commits the test transaction. The test deletes what it created.
 */
class SiteSaveRefreshWarningTest extends AbstractControllerIntegrationTestCase
{
	use RedirectCaptureTrait;
	use StubHttpTrait;

	private const MARKER = 'save-refresh-warning';

	private array $originalCallbacks = [];

	private array $requestedPaths = [];

	private int $userId = 0;

	protected function setUp(): void
	{
		parent::setUp();

		foreach (['refreshsiteinfo' => RefreshSiteInfo::class, 'refreshinstalledextensions' => RefreshInstalledExtensions::class] as $type => $class)
		{
			$this->originalCallbacks[$type] = $this->container->taskRegistry->get($type);
			$this->container->taskRegistry->add($type, new $class($this->container));
		}

		$this->userId = (int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId();
		$this->loginAs($this->userId);
	}

	protected function tearDown(): void
	{
		$this->restoreHttp();

		// The application is shared between tests; do not leave the warnings queued.
		(new \ReflectionProperty($this->container->application, 'messageQueue'))->setValue($this->container->application, []);

		foreach ($this->originalCallbacks as $type => $callback)
		{
			$this->container->taskRegistry->add($type, $callback);
		}

		$db = $this->container->db;

		$db->setQuery('DELETE FROM ' . $db->quoteName('#__sites') . ' WHERE url LIKE ' . $db->quote('%' . self::MARKER . '%'))->execute();
		$db->setQuery('DELETE FROM ' . $db->quoteName('#__users') . ' WHERE id = ' . $this->userId)->execute();

		parent::tearDown();
	}

	public function testSavedSiteWithAFailedRefreshWarnsAndStillTriesTheExtensions(): void
	{
		$this->stubHttp(
			function (RequestInterface $request): Response {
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

				$this->requestedPaths[] = $path;

				return new Response(500, [], 'boom');
			}
		);

		$warnings    = [];
		$application = $this->container->application;
		$restore     = $this->installRedirectStub();
		$redirect    = null;
		$url         = 'https://' . self::MARKER . '.example.test/api';

		try
		{
			$this->dispatch(
				Sites::class, 'save', [
					'view' => 'sites', 'apiToken' => 'dG9rZW4=', 'name' => 'Saved', 'url' => $url, 'enabled' => 'on',
					'config' => ['cmsType' => 'joomla'],
				]
			);
		}
		catch (\RuntimeException $e)
		{
			$redirect = $e->getMessage();
		}
		finally
		{
			$restore();
		}

		$db = $this->container->db;
		$this->assertSame(
			1, (int) $db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName('#__sites') . ' WHERE url LIKE ' . $db->quote('%' . self::MARKER . '%'))->loadResult(),
			'The site is saved: ' . $redirect . ' ' . json_encode($application->getMessageQueue())
		);
		$this->assertStringContainsString(
			$this->container->language->sprintf(
				'PANOPTICON_SITE_ERR_REFRESHED_FAILED', $this->container->language->text('PANOPTICON_SITE_ERR_REFRESH_NO_DATA')
			),
			json_encode($application->getMessageQueue(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
		);
		$this->assertNotEmpty(
			array_filter($this->requestedPaths, fn(string $p) => str_ends_with($p, '/panopticon/extensions')),
			'A failed site refresh must not skip the extensions refresh'
		);
	}

	public function testSavingADisabledSiteDoesNotRefreshIt(): void
	{
		$this->stubHttp(
			function (RequestInterface $request): Response {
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

				$this->requestedPaths[] = $path;

				return new Response(500, [], 'boom');
			}
		);

		$restore = $this->installRedirectStub();

		try
		{
			$this->dispatch(
				Sites::class, 'save', [
					'view' => 'sites', 'apiToken' => 'dG9rZW4=', 'name' => 'Saved',
					'url' => 'https://' . self::MARKER . '.example.test/api', 'enabled' => '0',
					'config' => ['cmsType' => 'joomla'],
				]
			);
		}
		catch (\RuntimeException)
		{
			// The redirect at the end of the task
		}
		finally
		{
			$restore();
		}

		$db = $this->container->db;
		$this->assertSame(
			0, (int) $db->setQuery('SELECT enabled FROM ' . $db->quoteName('#__sites') . ' WHERE url LIKE ' . $db->quote('%' . self::MARKER . '%'))->loadResult()
		);
		$this->assertEmpty(
			array_filter($this->requestedPaths, fn(string $p) => str_contains($p, '/panopticon/core') || str_ends_with($p, '/panopticon/extensions'))
		);
		$this->assertStringNotContainsString(
			$this->container->language->text('PANOPTICON_SITE_ERR_REFRESH_DISABLED'),
			json_encode($this->container->application->getMessageQueue(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
		);
	}
}
