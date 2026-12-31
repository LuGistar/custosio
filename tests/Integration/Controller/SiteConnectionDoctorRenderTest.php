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
use Akeeba\Panopticon\Exception\SiteConnection\APIInvalidCredentials;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use Akeeba\Panopticon\Application;
use Awf\Application\ApplicationServiceProvider;
use Awf\Uri\Uri;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/** The Connection Doctor page shows the same diagnosis as the command line. */
class SiteConnectionDoctorRenderTest extends AbstractControllerIntegrationTestCase
{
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

		$this->savedServer = $_SERVER;
		$this->savedGet    = $_GET;
		$this->loginAs((int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId());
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

	public static function diagnoses(): array
	{
		return [
			'wrong token' => [401, '{"errors":[{"title":"Forbidden"}]}', 'PANOPTICON_SITES_LBL_TROUBLESHOOT_APITOKEN_HEAD', 'PANOPTICON_SITES_LBL_TROUBLESHOOT_PWPROTECT_HEAD'],
			'wrong path'  => [404, '<h1>Not Found</h1>', 'PANOPTICON_SITES_LBL_TROUBLESHOOT_ENDPOINT_HEAD', 'PANOPTICON_SITES_LBL_TROUBLESHOOT_WEBSERVICES_HEAD'],
		];
	}

	#[DataProvider('diagnoses')]
	public function testDoctorShowsTheDiagnosis(int $status, string $body, string $expected, string $unexpected): void
	{
		$this->stubHttp(fn(RequestInterface $request) => new Response($status, [], $body));

		$site = $this->createSite(
			[
				'url'    => 'https://doctor.example.test/api',
				'config' => json_encode(['cmsType' => 'joomla', 'config' => ['apiKey' => 'dG9rZW4=']]),
			]
		);

		$html = $this->renderDoctor((int) $site->getId());

		$this->assertShows($html, $expected, $unexpected);
	}

	public function testNoEmptyStatusCodeIsShown(): void
	{
		$this->stubHttp(
			fn(RequestInterface $request) => $request->hasHeader('X-Joomla-Token')
				? new Response(200, [], '{"hello":"world"}')
				: new Response(401, [], '{"errors":[{"title":"Forbidden"}]}')
		);
		$site = $this->createSite(
			[
				'url'    => 'https://doctor.example.test/api',
				'config' => json_encode(['cmsType' => 'joomla', 'config' => ['apiKey' => 'dG9rZW4=']]),
			]
		);

		$html = html_entity_decode($this->renderDoctor((int) $site->getId()), ENT_QUOTES);

		$language = $this->container->language;
		$this->assertStringContainsString($language->text('PANOPTICON_SITES_LBL_TROUBLESHOOT_HTTPERROR_HEAD_NOCODE'), $html);
		$this->assertStringNotContainsString($language->sprintf('PANOPTICON_SITES_LBL_TROUBLESHOOT_HTTPERROR_HEAD', ''), $html);
	}

	/** The site form after a failed save only gets the class name of the error. */
	public function testErrorSurvivingARedirectShowsTheSameDiagnosis(): void
	{
		$this->stubHttp(fn(RequestInterface $request) => new Response(200, [], '{}'));
		$site = $this->createSite(
			[
				'url'    => 'https://doctor.example.test/api',
				'config' => json_encode(['cmsType' => 'joomla', 'config' => ['apiKey' => 'dG9rZW4=']]),
			]
		);
		$this->container->segment->setFlash('site_connection_error', APIInvalidCredentials::class);

		$this->assertShows(
			$this->renderDoctor((int) $site->getId()),
			'PANOPTICON_SITES_LBL_TROUBLESHOOT_APITOKEN_HEAD',
			'PANOPTICON_SITES_LBL_TROUBLESHOOT_FUBAR_HEAD'
		);
	}

	private function assertShows(string $html, string $expected, string $unexpected): void
	{
		$language = $this->container->language;
		$html     = html_entity_decode($html, ENT_QUOTES);

		$this->assertNotSame($expected, $language->text($expected), 'The language key must exist');
		$this->assertStringContainsString($language->text($expected), $html);
		$this->assertStringNotContainsString($language->text($unexpected), $html);
	}

	private function renderDoctor(int $id): string
	{
		$query = ['view' => 'sites', 'task' => 'connectionDoctor', 'id' => $id];

		$_GET                   = $query;
		$_SERVER['HTTP_HOST']   = 'panopticon.test';
		$_SERVER['PHP_SELF']    = '/index.php';
		$_SERVER['REQUEST_URI'] = '/index.php?' . http_build_query($query);
		Uri::reset();

		ob_start();

		try
		{
			$this->dispatch(Sites::class, 'connectionDoctor', $query);
		}
		finally
		{
			$html = (string) ob_get_clean();
		}

		return $html;
	}
}
