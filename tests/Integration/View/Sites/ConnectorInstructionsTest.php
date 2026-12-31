<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Library\Connector\DownloadAddress;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\View\Sites\Html as SitesView;
use Awf\Application\ApplicationServiceProvider;

/**
 * The site form links to the download address of the connector, and nowhere else.
 */
class ConnectorInstructionsTest extends AbstractControllerIntegrationTestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}

		$this->loginAs((int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId());
	}

	public function testTheDownloadAddressIsTheOnlyLink(): void
	{
		$site = $this->createSite(['config' => json_encode(['cmsType' => 'joomla'])]);
		$view = new SitesView($this->container);

		(function () use ($site) {
			$this->item = $site;
		})->call($view);

		$html = (string) $view->loadAnyTemplate('Sites/form_connection');

		$this->assertStringNotContainsString(
			$this->container->language->text('PANOPTICON_SITES_LBL_INSTRUCTIONS_DOWNLOAD_PENDING'), $html
		);
		$this->assertSame(1, substr_count($html, '<a href'));
		$this->assertStringContainsString('<a href="' . DownloadAddress::URL . '"', $html);
	}
}
