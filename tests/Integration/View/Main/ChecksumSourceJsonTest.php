<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Main;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\View\Main\Json as MainJson;
use Akeeba\Panopticon\View\Sites\Html as SitesHtml;
use Awf\Application\ApplicationServiceProvider;
use Awf\Registry\Registry;

/**
 * The dashboard data must say "not configured" for core file integrity while there is no checksum source.
 */
class ChecksumSourceJsonTest extends AbstractControllerIntegrationTestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		// The API tests leave a stub application in the shared container. Rendering the templates needs the real one.
		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}

		$this->loginAs((int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId());
	}

	protected function tearDown(): void
	{
		$this->container->appConfig->set('checksums_base_url', '');

		parent::tearDown();
	}

	public function testTheStateFollowsTheConfiguredSource(): void
	{
		$site = $this->createSite([
			'name'   => ' checksum source ' . bin2hex(random_bytes(3)),
			'config' => json_encode([
				'cmsType' => 'joomla', 'core' => ['coreChecksums' => ['lastCheck' => 100, 'lastStatus' => true]],
			]),
		]);

		$this->container->appConfig->set('checksums_base_url', '');
		$this->assertSame('not_configured', $this->integrityState((int) $site->getId()));

		$this->container->appConfig->set('checksums_base_url', 'https://sums.example.test');
		$this->assertSame('ok', $this->integrityState((int) $site->getId()));
	}

	private function integrityState(int $siteId): string
	{
		// The Json view tweaks the output document, which only exists for format=json requests.
		$document = new class {
			public function __call(string $name, array $arguments): static
			{
				return $this;
			}
		};

		$realApplication = $this->container->application;
		$stubClass       = new class(null) extends Application {
			public object $stubDocument;

			public function __construct(?\Awf\Container\Container $container = null)
			{
				// Do not run the real constructor: it would reconfigure the shared container (e.g. its language).
			}

			public function getDocument()
			{
				return $this->stubDocument;
			}
		};
		$application     = $stubClass;
		$application->setContainer($this->container);
		$application->stubDocument = $document;

		unset($this->container['application']);
		$this->container['application'] = $application;

		$view  = new MainJson($this->container);
		$model = $this->container->mvcFactory->makeTempModel('Site');
		$view->setDefaultModel($model);

		$method = new \ReflectionMethod($view, 'onBeforeSites');
		$method->setAccessible(true);

		ob_start();

		try
		{
			$method->invoke($view);
		}
		finally
		{
			$output = ob_get_clean();
			unset($this->container['application']);
			$this->container['application'] = $realApplication;
		}

		$rows = array_values(array_filter(json_decode($output, true), fn(array $r) => (int) $r['id'] === $siteId));

		$this->assertCount(1, $rows);

		return $rows[0]['integrity']['state'];
	}
}
