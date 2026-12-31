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
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Editor\TinyMCE;
use Akeeba\Panopticon\Tests\Integration\ConnectorTokenFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Application\ApplicationServiceProvider;
use Awf\Input\Input;
use Awf\Uri\Uri;
use PHPUnit\Framework\Attributes\DataProvider;

/** Only a Super User sees a site's connector token; everyone who may edit the site can replace it. */
class ConnectorTokenTest extends AbstractControllerIntegrationTestCase
{
	use ConnectorTokenFixtures;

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

		TinyMCE::setContainer($this->container);
		$this->stubConnector();
	}

	protected function tearDown(): void
	{
		$this->restoreHttp();
		$this->container['mvc_config'] = $this->savedMvcConfig;
		$_SERVER                       = $this->savedServer;
		$_GET                          = $this->savedGet;
		Uri::reset();

		parent::tearDown();
		$this->purgeCommittedAccessFixtures();
	}

	public function testTheSuperUserFindsTheTokenInTheForm(): void
	{
		$html = $this->renderEdit($this->makeTokenSite('super'));

		$this->assertStringContainsString(self::TOKEN, html_entity_decode($html, ENT_QUOTES));
	}

	#[DataProvider('nonSuperUsers')]
	public function testOthersGetAnEmptyOptionalTokenField(string $kind): void
	{
		$html = html_entity_decode($this->renderEdit($this->makeTokenSite($kind)), ENT_QUOTES);

		$this->assertStringNotContainsString(self::TOKEN, $html);
		$this->assertStringNotContainsString(rtrim(self::TOKEN, '='), $html);
		$this->assertMatchesRegularExpression('#<input[^>]*name="apiToken"[^>]*value=""[^>]*>#s', $html);
		$this->assertDoesNotMatchRegularExpression('#<input[^>]*name="apiToken"[^>]*\srequired[^>]*>#s', $html);
		// Download keys and the administrator directory password stay visible to those who manage the site
		$this->assertStringContainsString('ADMIN-DIR-PASSWORD', $html);
	}

	public function testAViewerCannotOpenTheForm(): void
	{
		$id = $this->makeTokenSite('viewer');

		$this->expectException(AccessDenied::class);
		$this->renderEdit($id);
	}

	public static function editors(): array
	{
		return ['super' => ['super'], 'manager' => ['manager'], 'selfserve owner' => ['selfserve-owner']];
	}

	#[DataProvider('editors')]
	public function testSavingWithoutATokenKeepsTheStoredOne(string $kind): void
	{
		$id = $this->makeTokenSite($kind);

		$this->assertTrue($this->save($id, ['apiToken' => '']));
		$this->assertSame(self::TOKEN, $this->storedToken($id));
	}

	#[DataProvider('editors')]
	public function testANewTokenReplacesTheStoredOne(string $kind): void
	{
		$id = $this->makeTokenSite($kind);

		$this->assertTrue($this->save($id, ['apiToken' => self::NEW_TOKEN]));
		$this->assertSame(self::NEW_TOKEN, $this->storedToken($id));
	}

	public static function newAddresses(): array
	{
		$cases = [];

		foreach (['manager', 'selfserve-owner'] as $kind)
		{
			$cases["$kind, other host"]    = [$kind, 'https://elsewhere.example.test/api', 'joomla'];
			$cases["$kind, other path"]    = [$kind, 'https://%HOST%/other/api', 'joomla'];
			$cases["$kind, no encryption"] = [$kind, 'http://%HOST%/api', 'joomla'];
			$cases["$kind, other type"]    = [$kind, 'https://%HOST%/api/other', 'wordpress'];
		}

		return $cases;
	}

	#[DataProvider('newAddresses')]
	public function testTheStoredTokenIsNotSentToANewAddress(string $kind, string $url, string $cmsType): void
	{
		$id     = $this->makeTokenSite($kind);
		$before = $this->storedSite($id);
		$url    = str_replace('%HOST%', $this->siteHost, $url);

		$this->assertFalse($this->save($id, ['apiToken' => '', 'url' => $url, 'config' => ['cmsType' => $cmsType]]));
		$this->assertSame([], $this->requestedHosts);
		$this->assertEquals($before, $this->storedSite($id));

		// The form which is shown after the refusal
		$this->assertStringNotContainsString(self::TOKEN, html_entity_decode($this->renderEdit($id), ENT_QUOTES));
	}

	#[DataProvider('nonSuperUsers')]
	public function testAnotherSpellingOfTheSameAddressNeedsNoToken(string $kind): void
	{
		$id = $this->makeTokenSite($kind);

		$this->assertTrue($this->save($id, ['apiToken' => '', 'url' => 'https://' . $this->siteHost . '/']));
		$this->assertSame('https://' . $this->siteHost . '/api', $this->storedSite($id)->url);
	}

	#[DataProvider('editors')]
	public function testTheAddressCanBeChangedWithANewToken(string $kind): void
	{
		$id = $this->makeTokenSite($kind);

		$this->assertTrue(
			$this->save($id, ['apiToken' => self::NEW_TOKEN, 'url' => 'https://moved.' . $this->siteHost . '/api'])
		);
		$this->assertSame('https://moved.' . $this->siteHost . '/api', $this->storedSite($id)->url);
		$this->assertSame(self::NEW_TOKEN, $this->storedToken($id));
	}

	public function testTheSuperUserMayChangeTheAddressAndKeepTheToken(): void
	{
		$id = $this->makeTokenSite('super');

		$this->assertTrue($this->save($id, ['apiToken' => '', 'url' => 'https://moved.' . $this->siteHost . '/api']));
		$this->assertSame(self::TOKEN, $this->storedToken($id));
	}

	public static function dlkeyRequests(): array
	{
		$cases = [];

		foreach (['dlkey', 'savedlkey'] as $task)
		{
			foreach (['super', 'manager', 'viewer'] as $kind)
			{
				$cases["$task, $kind"] = [$task, $kind];
			}
		}

		return $cases;
	}

	#[DataProvider('dlkeyRequests')]
	public function testTheDownloadKeyPageRefusesARequestWithoutAntiCsrfToken(string $task, string $kind): void
	{
		$id = $this->makeTokenSite($kind);

		try
		{
			$this->dispatch(
				Sites::class, $task, ['view' => 'sites', 'id' => $id, 'extension' => 42, 'dlkey' => 'x'], false
			);
			$this->fail('The request must be refused');
		}
		catch (\Exception $e)
		{
			$this->assertInstanceOf(AccessDenied::class, $e, $e->getMessage());
			$this->assertSame(403, $e->getCode());
		}

		$this->assertStringContainsString('DOWNLOAD-KEY', $this->storedSite($id)->config);
	}

	private function save(int $id, array $input): bool
	{
		$site  = $this->container->mvcFactory->makeTempModel('Site')->findOrFail($id);
		$input = new Input(
			array_replace(
				[
					'view' => 'sites', 'task' => 'save', 'id' => $id, 'url' => $site->url, 'name' => $site->name,
					'enabled' => 'on', 'config' => ['cmsType' => 'joomla'],
				], $input
			)
		);

		$original = $this->container->input;
		unset($this->container['input']);
		$this->container['input'] = fn() => $input;

		try
		{
			$controller = new Sites($this->container);

			return (new \ReflectionMethod($controller, 'applySave'))->invoke($controller);
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $original;
		}
	}

	private function renderEdit(int $id): string
	{
		$query = ['view' => 'sites', 'task' => 'edit', 'id' => $id];

		$_GET                   = $query;
		$_SERVER['HTTP_HOST']   = 'panopticon.test';
		$_SERVER['PHP_SELF']    = '/index.php';
		$_SERVER['REQUEST_URI'] = '/index.php?' . http_build_query($query);
		Uri::reset();

		$level = ob_get_level();
		ob_start();

		try
		{
			$this->dispatch(Sites::class, 'edit', $query);

			return (string) ob_get_contents();
		}
		finally
		{
			while (ob_get_level() > $level)
			{
				ob_end_clean();
			}
		}
	}
}
