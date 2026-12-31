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
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\View\Main\Html as MainHtml;
use Awf\Application\ApplicationServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Superusers are told when the account emails can not work for lack of a configured site URL.
 */
class SiteUrlWarningTest extends AbstractControllerIntegrationTestCase
{
	private array $original = [];

	protected function setUp(): void
	{
		parent::setUp();

		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}

		foreach (['live_site', 'pwreset', 'user_registration'] as $key)
		{
			$this->original[$key] = $this->container->appConfig->get($key);
		}
	}

	protected function tearDown(): void
	{
		foreach ($this->original as $key => $value)
		{
			$this->container->appConfig->set($key, $value ?? ($key === 'user_registration' ? 'disabled' : $value));
		}

		parent::tearDown();
	}

	public static function cases(): array
	{
		return [
			'resets on'          => ['', true, 'disabled', true, true],
			'registration on'    => ['', false, 'self', true, true],
			'both off'           => ['', false, 'disabled', true, false],
			'URL configured'     => ['https://panel.example.test', true, 'admin', true, false],
			'not for other users' => ['', true, 'self', false, false],
		];
	}

	#[DataProvider('cases')]
	public function testWarning(string $liveSite, bool $pwreset, string $registration, bool $super, bool $shown): void
	{
		$this->container->appConfig->set('live_site', $liveSite);
		$this->container->appConfig->set('pwreset', $pwreset);
		$this->container->appConfig->set('user_registration', $registration);
		$user = $this->createUser(['parameters' => $super ? ['acl.panopticon.super' => 1] : []]);
		$this->loginAs((int) $user->getId());

		$view = new MainHtml($this->container);
		$view->prepareSiteUrlWarning();
		$html = (string) $view->loadAnyTemplate('Main/site_url_warning');

		if ($shown)
		{
			$this->assertStringContainsString(
				$this->container->language->text('PANOPTICON_MAIN_LBL_NO_SITE_URL'), $html
			);
		}
		else
		{
			$this->assertSame('', trim($html));
		}
	}

	public function testTheMainPageShowsTheWarning(): void
	{
		$this->container->appConfig->set('live_site', '');
		$this->container->appConfig->set('pwreset', true);
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());
		$level = ob_get_level();
		ob_start();

		try
		{
			$this->dispatch(\Akeeba\Panopticon\Controller\Main::class, 'default', ['view' => 'main']);
			$html = (string) ob_get_contents();
		}
		finally
		{
			while (ob_get_level() > $level)
			{
				ob_end_clean();
			}
		}

		$this->assertStringContainsString(
			$this->container->language->text('PANOPTICON_MAIN_LBL_NO_SITE_URL'), $html
		);
	}
}
