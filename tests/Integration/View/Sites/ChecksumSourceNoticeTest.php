<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;

/**
 * Without a checksum source the site page says so, offers no manual check and shows no earlier result as current.
 */
class ChecksumSourceNoticeTest extends AbstractControllerIntegrationTestCase
{
	protected function tearDown(): void
	{
		$_GET = [];
		$this->container->appConfig->set('checksums_base_url', '');

		parent::tearDown();
	}

	public function testAnEarlierCleanResultIsNotShownAsCurrent(): void
	{
		$language = $this->container->language;
		$notice   = $language->text('PANOPTICON_CORECHECKSUMS_LBL_NOT_CONFIGURED');

		$this->assertNotSame('PANOPTICON_CORECHECKSUMS_LBL_NOT_CONFIGURED', $notice);

		$this->container->appConfig->set('checksums_base_url', '');
		$html = $this->render();

		$this->assertStringContainsString($notice, $html);
		$this->assertStringNotContainsString('task=coreChecksumsEnqueue', $html);
		$this->assertStringNotContainsString('alert alert-success">
                <span class="fa fa-check-circle" aria-hidden="true"></span>', $this->card($html));

		$this->container->appConfig->set('checksums_base_url', 'https://sums.example.test');
		$html = $this->render();

		$this->assertStringNotContainsString($notice, $html);
		$this->assertStringContainsString('task=coreChecksumsEnqueue', $html);
		$this->assertStringContainsString('alert alert-success', $this->card($html));
	}

	public function testTheResultPageNeverSaysAllCleanWithoutASource(): void
	{
		$text  = fn(string $key) => $this->container->language->text($key);
		$notice = $text('PANOPTICON_CORECHECKSUMS_LBL_NOT_CONFIGURED');

		$this->container->appConfig->set('checksums_base_url', '');

		$html = $this->resultPage(['lastCheck' => 100, 'lastStatus' => true]);

		$this->assertStringContainsString($notice, $html);
		$this->assertStringNotContainsString($text('PANOPTICON_CORECHECKSUMS_LBL_ALL_CLEAN'), $html);
		$this->assertStringNotContainsString('task=coreChecksumsEnqueue', $html);

		$html = $this->resultPage(['lastCheck' => 100, 'lastStatus' => false, 'modifiedFiles' => ['pnp-changed.php']]);

		$this->assertStringContainsString($notice, $html);
		$this->assertStringContainsString('pnp-changed.php', $html);

		$this->container->appConfig->set('checksums_base_url', 'https://sums.example.test');
		$html = $this->resultPage(['lastCheck' => 100, 'lastStatus' => true]);

		$this->assertStringNotContainsString($notice, $html);
		$this->assertStringContainsString($text('PANOPTICON_CORECHECKSUMS_LBL_ALL_CLEAN'), $html);
	}

	public function testTheSiteListAndScheduleTemplatesSayNotConfigured(): void
	{
		$this->container->appConfig->set('checksums_base_url', '');
		$site = $this->loggedInSite(['lastCheck' => 100, 'lastStatus' => true]);

		$view = new \Akeeba\Panopticon\View\Main\Html($this->container);
		$html = $view->loadAnyTemplate('Main/site_integrity', ['item' => $site, 'config' => $site->getConfig()]);

		$this->assertStringContainsString(
			$this->container->language->text('PANOPTICON_MAIN_SITES_LBL_INTEGRITY_NOT_CONFIGURED'), $html
		);
		$this->assertStringNotContainsString('fa-check-circle', $html);

		$this->assertStringContainsString(
			$this->container->language->text('PANOPTICON_CORECHECKSUMS_LBL_NOT_CONFIGURED'),
			$this->page(\Akeeba\Panopticon\Controller\Checksumtasks::class, ['view' => 'checksumtasks', 'site_id' => $site->getId()])
		);
	}

	private function resultPage(array $checksums): string
	{
		$site = $this->loggedInSite($checksums);

		return $this->page(
			\Akeeba\Panopticon\Controller\Corechecksums::class, ['view' => 'corechecksums', 'site_id' => $site->getId()]
		);
	}

	private function page(string $controller, array $input): string
	{
		$_GET = $input;
		ob_start();

		try
		{
			$this->dispatch($controller, 'browse', $input);
		}
		finally
		{
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	private function loggedInSite(array $checksums): \Akeeba\Panopticon\Model\Site
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		return $this->createSite([
			'created_by' => (int) $user->getId(),
			'config'     => json_encode(['cmsType' => 'joomla', 'core' => ['coreChecksums' => $checksums]]),
		]);
	}

	private function card(string $html): string
	{
		$start = strpos($html, 'id="cardCoreChecksumsBody"');
		$this->assertNotFalse($start);

		return substr($html, $start, 1500);
	}

	private function render(): string
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		$site = $this->createSite([
			'created_by' => (int) $user->getId(),
			'config'     => json_encode([
				'cmsType' => 'joomla',
				'core'    => ['coreChecksums' => ['lastCheck' => 100, 'lastStatus' => true]],
			]),
		]);

		$input = ['id' => (int) $site->getId(), 'format' => 'json', 'ajax' => 1, 'token' => $this->csrfToken()];
		$_GET  = $input;

		$controller = $this->dispatch(Sites::class, 'coreChecksumsEnqueue', $input);
		$method     = new \ReflectionMethod($controller, 'getAjaxResponseData');

		return $method->invoke($controller)['sections']['corechecksums']['html'];
	}
}
