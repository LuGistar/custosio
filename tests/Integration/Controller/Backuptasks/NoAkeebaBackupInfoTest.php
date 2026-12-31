<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Backuptasks;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Controller\Backuptasks;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use Awf\Application\ApplicationServiceProvider;
use Awf\Uri\Uri;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * The backup schedules page for a site without (retrievable) Akeeba Backup information must render an error alert,
 * not throw (HTTP 500).
 */
class NoAkeebaBackupInfoTest extends AbstractControllerIntegrationTestCase
{
	use StubHttpTrait;

	private array $savedServer = [];

	private array $savedMvcConfig = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->savedMvcConfig          = $this->container['mvc_config'] ?? [];
		$this->container['mvc_config'] = [];

		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}

		$this->savedServer = $_SERVER;

		$this->loginAs((int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId());
	}

	protected function tearDown(): void
	{
		$this->restoreHttp();
		$_SERVER                       = $this->savedServer;
		$this->container['mvc_config'] = $this->savedMvcConfig;

		Uri::reset();

		parent::tearDown();
	}

	public function testSiteWithoutAkeebaBackupInfoRendersAnErrorAlertInsteadOfThrowing(): void
	{
		// The connector reported Akeeba Backup information without an API entry, i.e. Akeeba Backup is not detected.
		$site = $this->createSite(['config' => json_encode(['akeebabackup' => ['info' => ['api' => null]]])]);

		$html = $this->render(['view' => 'backuptasks', 'task' => 'browse', 'site_id' => (int) $site->getId()]);

		$this->assertStringContainsString('alert-danger', $html);
		$this->assertStringContainsString(
			$this->container->language->text('PANOPTICON_SITES_LBL_AKEEBABACKUP_NOTLINKED_HEAD'),
			$html
		);
		$this->assertStringContainsString(
			$this->container->language->text('PANOPTICON_SITES_LBL_REFRESH_AND_RETRY'),
			$html
		);
	}

	/** Viewing the page is not a request to change anything: what it finds out about the site is not stored. */
	public function testViewingThePageWithoutATokenLeavesTheSiteUntouched(): void
	{
		$asked = 0;
		$this->stubHttp(function (RequestInterface $request) use (&$asked): Response {
			$asked++;

			return new Response(200, [], '{"data":{"attributes":{"installed":false,"version":"9.9.9"}}}');
		});

		$site  = $this->createSite(['config' => json_encode(['cmsType' => 'joomla', 'config' => ['apiKey' => 'token']])]);
		$id    = (int) $site->getId();
		$query = ['view' => 'backuptasks', 'task' => 'browse', 'site_id' => $id];
		$before = $this->storedConfig($id);

		$first  = $this->render($query);
		$second = $this->render($query);

		$this->assertSame($before, $this->storedConfig($id));
		$this->assertStringContainsString('alert-danger', $first);
		$this->assertStringContainsString('alert-danger', $second);
		$this->assertSame(1, $asked, 'What was found out is remembered, the site is not asked on every page view');
	}

	/** Asking for fresh information asks the site again, even without saving. */
	public function testAskingForFreshInformationBypassesWhatWasRemembered(): void
	{
		$asked = 0;
		$this->stubHttp(function (RequestInterface $request) use (&$asked): Response {
			$asked++;

			return new Response(200, [], '{"data":{"attributes":{"installed":false,"version":"9.9.9"}}}');
		});

		$site = $this->createSite(['config' => json_encode(['cmsType' => 'joomla', 'config' => ['apiKey' => 'token']])]);

		foreach ([true, true, false] as $useCache)
		{
			try
			{
				// Each request loads the site anew
				$this->container->mvcFactory->makeTempModel('Site')->findOrFail((int) $site->getId())
					->akeebaBackupGetProfiles($useCache, false);
			}
			catch (\Exception)
			{
				// Akeeba Backup is not installed
			}
		}

		$this->assertSame(2, $asked);
	}

	/** Actions still store what they find out. */
	public function testAnActionStillStoresTheConnectionInformation(): void
	{
		$this->stubHttp(
			fn(RequestInterface $request) => new Response(200, [], '{"data":{"attributes":{"installed":false,"version":"9.9.9"}}}')
		);

		$site = $this->createSite(['config' => json_encode(['cmsType' => 'joomla', 'config' => ['apiKey' => 'token']])]);

		try
		{
			$site->akeebaBackupGetProfiles(false);
		}
		catch (\Exception)
		{
			// Akeeba Backup is not installed, which is what gets stored
		}

		$stored = json_decode($this->storedConfig((int) $site->getId()), true);

		$this->assertSame('9.9.9', $stored['akeebabackup']['info']['version'] ?? null);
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

	private function render(array $query): string
	{
		$_SERVER['HTTP_HOST']   = 'panopticon.test';
		$_SERVER['PHP_SELF']    = '/index.php';
		$_SERVER['REQUEST_URI'] = '/index.php?' . http_build_query($query);
		unset($_SERVER['HTTPS']);

		Uri::reset();

		ob_start();

		try
		{
			$this->dispatch(Backuptasks::class, $query['task'], $query, false);
		}
		finally
		{
			$html = ob_get_clean();
		}

		return $html;
	}
}
