<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Escaping;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Helper\DefaultTemplate;
use Akeeba\Panopticon\Library\Editor\ACE;
use Akeeba\Panopticon\Library\Editor\TinyMCE;
use Akeeba\Panopticon\Plugin\Uptime\Plugin as UptimePlugin;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\View\Sites\Html as SitesView;
use Akeeba\Panopticon\View\Sysconfig\Html as SysconfigView;
use Akeeba\Panopticon\View\Users\Html as UsersView;
use Awf\Application\ApplicationServiceProvider;
use Awf\Event\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Values from requests, the database and managed sites must be shown as text, never become markup.
 */
class HostileValueRenderTest extends AbstractControllerIntegrationTestCase
{
	private const HOSTILE = '"><img src=x onerror=alert(1)>';

	private const ESCAPED = '&quot;&gt;&lt;img src=x onerror=alert(1)&gt;';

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

	public static function tokenPageProvider(): array
	{
		return [['Users/confirmreset'], ['Users/activate']];
	}

	#[DataProvider('tokenPageProvider')]
	public function testTokenFromTheRequest(string $template): void
	{
		$view        = new UsersView($this->container);
		$view->user  = $this->createUser();
		$view->token = self::HOSTILE;

		$this->assertEscaped((string) $view->loadAnyTemplate($template));
	}

	public static function siteFormProvider(): array
	{
		return [
			'update tab'         => ['Sites/form_update', ['core_update' => ['email' => ['cc' => self::HOSTILE]]]],
			'SSL warning'        => ['Sites/form_other_features', ['ssl' => ['warning' => self::HOSTILE]]],
			'domain warning'     => ['Sites/form_other_features', ['domain' => ['warning' => self::HOSTILE]]],
			'maximum backup age' => ['Sites/form_other_features', ['backup' => ['max_age' => self::HOSTILE]]],
		];
	}

	#[DataProvider('siteFormProvider')]
	public function testStoredSiteConfiguration(string $template, array $config): void
	{
		$view = $this->siteView(['config' => $config]);

		$this->assertEscaped((string) $view->loadAnyTemplate($template));
	}

	public function testUptimeSettings(): void
	{
		$site = $this->createSite(
			['config' => json_encode(['uptime' => ['path' => self::HOSTILE, 'string' => self::HOSTILE]])]
		);

		$dispatcher = new Dispatcher($this->container);
		$plugin     = new UptimePlugin($dispatcher, $this->container);
		$html       = $plugin->onSiteDisplayAddEdit($site);

		$this->assertSame(2, substr_count($html, self::ESCAPED));
		$this->assertStringNotContainsString('<img src=x', $html);
	}

	public static function extensionPageProvider(): array
	{
		return [['Sites/form_extupdate'], ['Sysconfig/default_extupdates']];
	}

	#[DataProvider('extensionPageProvider')]
	public function testExtensionKeysAndNamesFromManagedSites(string $template): void
	{
		$view = str_starts_with($template, 'Sites/')
			? $this->siteView(['cmsType' => 'joomla'])
			: new SysconfigView($this->container);

		$item = (object) [
			'cmsType'            => 'joomla',
			'type'               => 'component',
			'name'               => 'Name ' . self::HOSTILE,
			'author'             => self::HOSTILE,
			'authorUrl'          => 'javascript:alert(1)',
			'authorEmail'        => self::HOSTILE,
			'preference'         => '',
			'securityPreference' => '',
		];
		$key  = 'com_x' . self::HOSTILE;

		(function () use ($key, $item) {
			$this->extUpdatePreferences           = [$key => $item];
			$this->globalExtUpdatePreferences     = [$key => null];
			$this->defaultExtUpdatePreference     = 'none';
			$this->defaultExtSecurityPreference   = 'none';
		})->call($view);

		$html = (string) $view->loadAnyTemplate($template);

		$this->assertStringContainsString('name="extupdates[com_x' . self::ESCAPED . ']"', $html);
		$this->assertStringContainsString('for="extupdates_com_x' . self::ESCAPED . '"', $html);
		$this->assertStringNotContainsString('<img src=x', $html);
		$this->assertStringNotContainsString('href="javascript:', $html);
	}

	public function testFlashMessagesKeepFormattingButCannotRunScripts(): void
	{
		$app = $this->container->application;
		$app->enqueueMessage('Failed: <img src=x onerror=alert(1)><script>alert(2)</script>', 'error');
		$app->enqueueMessage(
			'Deleted <code>a.log</code>, <a href="https://example.test/x">details</a><a href="javascript:alert(3)">x</a>',
			'success'
		);

		$html = DefaultTemplate::getRenderedMessages();

		$this->assertStringContainsString('<code>a.log</code>', $html);
		$this->assertStringContainsString('href="https://example.test/x"', $html);
		$this->assertStringNotContainsString('onerror', $html);
		$this->assertStringNotContainsString('<script', $html);
		$this->assertStringNotContainsString('javascript:', $html);
	}

	public function testEditorContentCannotLeaveItsTextarea(): void
	{
		TinyMCE::setContainer($this->container);

		$html = TinyMCE::editor('notes', '<p>Hi</p></textarea><script>alert(1)</script>', ['id' => 'notes']);

		$this->assertStringNotContainsString('<script', $html);
		$this->assertSame(1, substr_count($html, '</textarea>'));
		$this->assertStringContainsString('&lt;p&gt;Hi&lt;/p&gt;', $html);
	}

	public function testCodeEditorContentCannotLeaveItsTextarea(): void
	{
		ACE::setContainer($this->container);

		$html = ACE::editor('css', 'a {}</textarea><script>alert(1)</script>');

		$this->assertStringNotContainsString('<script', $html);
		$this->assertSame(1, substr_count($html, '</textarea>'));
	}

	public function testUserNamesInTheMenuAreEncodedOnce(): void
	{
		$user = $this->createUser(
			['username' => 'u<img src=x>' . bin2hex(random_bytes(3)), 'name' => "O'Brien & <img src=y>"]
		);
		$this->loginAs((int) $user->getId());

		foreach ([false, true] as $avatars)
		{
			$this->container->appConfig->set('avatars', $avatars);

			$title = Application::getUserMenuTitle();

			$this->assertStringContainsString('u&lt;img src=x&gt;', $title);
			$this->assertStringNotContainsString('<img src=x', $title);
		}

		$name = Application::getUserNameTitle();

		$this->assertStringNotContainsString('<img', $name);
		$this->assertStringContainsString('&amp; &lt;img src=y&gt;', $name);
		$this->assertStringNotContainsString('&amp;amp;', $name);
	}

	public function testFatalErrorPageEncodesTheError(): void
	{
		$exception  = new \RuntimeException('<img src=x onerror=alert(1)>');
		$statusText = '<img src=y>';
		$statusCode = 500;

		ob_start();
		include APATH_ROOT . '/templates/system/fatal.php';
		$html = ob_get_clean();

		$this->assertStringNotContainsString('<img src=x', $html);
		$this->assertStringNotContainsString('<img src=y', $html);
	}

	public function testErrorReportedForAScannerRequest(): void
	{
		$view = $this->siteView(['cmsType' => 'joomla']);

		(function () {
			$this->scans = new \RuntimeException('<img src=x onerror=alert(1)>');
		})->call($view);

		$html = (string) $view->loadAnyTemplate('Sites/item_admintools_scanner');

		$this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
		$this->assertStringNotContainsString('<img src=x', $html);
	}

	public function testBackupIdReportedByASite(): void
	{
		$view = $this->siteView(['cmsType' => 'joomla']);

		(function (string $id) {
			$this->canEdit       = false;
			$this->siteConfig    = $this->item->getConfig();
			$this->backupRecords = [
				(object) [
					'id'          => $id,
					'description' => 'Nightly',
					'comment'     => '',
					'backupstart' => '2026-01-01 00:00:00',
					'backupend'   => '2026-01-01 00:01:00',
					'meta'        => 'ok',
					'origin'      => 'cli',
					'profile_id'  => 1,
					'frozen'      => 0,
					'size'        => 1,
					'total_size'  => 1,
					'multipart'   => 1,
				],
			];
		})->call($view, self::HOSTILE);

		$this->assertEscaped((string) $view->loadAnyTemplate('Sites/item_backup'));
	}

	public function testSetupValuesShownAsText(): void
	{
		$view = $this->siteView([]);

		$this->assertEscaped(
			(string) $view->loadAnyTemplate('Totpmfa/setup', ['svg' => '', 'uri' => 'otpauth://x', 'secret' => self::HOSTILE])
		);

		(function (string $key) {
			$this->cronKey      = $key;
			$this->cronLastTime = null;
			$this->isCronLate   = true;
		})->call($view, self::HOSTILE);

		$this->assertEscaped((string) $view->loadAnyTemplate('Setup/cron'));
	}

	private function siteView(array $config): SitesView
	{
		$site = $this->createSite(['config' => json_encode($config)]);
		$view = new SitesView($this->container);

		(function () use ($site) {
			$this->item = $site;
		})->call($view);

		return $view;
	}

	private function assertEscaped(string $html): void
	{
		$this->assertStringContainsString(self::ESCAPED, $html);
		$this->assertStringNotContainsString('<img src=x', $html);
	}
}
