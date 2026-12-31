<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Selfupdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\SelfUpdate\UpdateError;
use Akeeba\Panopticon\Library\SelfUpdate\UpdateInformation;
use Akeeba\Panopticon\Model\Selfupdate;
use Akeeba\Panopticon\Tests\Integration\SelfupdateHarnessTrait;

/**
 * The self-update page: no feed is not "up to date", and data from the feed is escaped.
 */
class PageRenderTest extends AbstractSelfupdateTestCase
{
	use SelfupdateHarnessTrait;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpSelfupdate();
	}

	protected function tearDown(): void
	{
		$this->tearDownSelfupdate();

		parent::tearDown();
	}

	private function render(?Selfupdate $model = null): string
	{
		// Nothing is extracted here, and the templates are found relative to the real base path.
		unset($this->container['basePath']);
		$this->container['basePath'] = APATH_ROOT;

		$level = ob_get_level();
		ob_start();

		try
		{
			$this->runSelfupdate('default', [], $model ?? $this->selfupdateModel());
		}
		finally
		{
			$html = '';

			while (ob_get_level() > $level)
			{
				$html = ob_get_clean() . $html;
			}
		}

		return $html;
	}

	public function testWithoutAFeedThePageSaysNotConfigured(): void
	{
		$this->configureNoFeed();

		$html = $this->render();

		$this->assertStringContainsString('id="selfupdate-not-configured"', $html);
		$this->assertStringNotContainsString('fa-check-circle', $html);
		$this->assertStringContainsString('task=postinstall', $html);
		$this->assertCount(0, $this->history);
	}

	public static function sodiumStates(): array
	{
		return ['not configured' => [false], 'configured' => [true]];
	}

	/**
	 * Without sodium the page says so, once: also while self-update is not configured.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('sodiumStates')]
	public function testAMissingSodiumExtensionIsMentionedOnce(bool $configured): void
	{
		if ($configured)
		{
			$this->configureFeed();
		}

		$model = $this->partialSelfupdateModel(['hasSodium']);
		$model->method('hasSodium')->willReturn(false);

		$hint = htmlspecialchars(
			$this->container->language->text('PANOPTICON_SELFUPDATE_ERR_NO_SODIUM'), ENT_QUOTES, 'UTF-8'
		);

		$this->assertSame(1, substr_count($this->render($model), $hint));
		$this->assertCount(0, $this->history);
	}

	public function testDataFromTheFeedIsEscaped(): void
	{
		$this->configureFeed();
		$this->queueSigned(
			$this->feedJson(
				[
					$this->release('99.0.0', [
						'download' => 'https://updates.example.invalid/p.zip?"><i id=x2>',
						'notes'    => 'Notes <i id=x3>',
					]),
				]
			)
		);

		$html = $this->render();

		$this->assertStringContainsString('99.0.0', $html);
		$this->assertStringNotContainsString('<i id=x', $html);
	}

	public static function errors(): array
	{
		return array_combine(
			array_column(UpdateError::cases(), 'value'), array_map(fn(UpdateError $e) => [$e], UpdateError::cases())
		);
	}

	/**
	 * Every state is shown with its own translated explanation and its code, on the page and on the dashboard.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('errors')]
	public function testEveryErrorIsShown(UpdateError $error): void
	{
		$this->configureFeed();
		$info        = new UpdateInformation();
		$info->error = $error;
		$model       = $this->partialSelfupdateModel(['getUpdateInformation']);
		$model->method('getUpdateInformation')->willReturn($info);

		$text = $this->container->language->text($error->languageKey());
		$this->assertNotSame($error->languageKey(), $text, 'The string must be translated');

		$html = $this->render($model);
		$this->assertStringContainsString('id="selfupdate-error"', $html);
		$this->assertStringContainsString(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), $html);
		$this->assertStringContainsString($error->value, $html);
		$this->assertStringNotContainsString('task=update', $html);

		$this->assertStringContainsString(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), $this->renderBanner($model));
	}

	public static function downloadUrls(): array
	{
		return [
			'https'      => ['https://updates.example.invalid/p.zip', true],
			'javascript' => ['javascript:alert("<i id=x1>")', false],
			'http'       => ['http://updates.example.invalid/p.zip', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('downloadUrls')]
	public function testOnlyAnHttpsDownloadUrlIsLinked(string $url, bool $linked): void
	{
		$this->configureFeed();
		$this->queueFeed(str_repeat('a', 64), '99.0.0', $url);

		$html    = $this->render();
		$escaped = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');

		// Anything but HTTPS rejects the whole file, so it is neither shown nor linked.
		$this->assertSame($linked, str_contains($html, 'href="' . $escaped . '"'));
		$this->assertSame(!$linked, str_contains($html, 'id="selfupdate-error"'));
		$this->assertStringNotContainsString('<i id=x', $html);
		$this->assertStringNotContainsString('href="javascript:', $html);
	}

	public function testARecallIsShownAsUpToDate(): void
	{
		$this->configureFeed();
		$this->queueSigned($this->feedJson([]));

		$html = $this->render();

		$this->assertStringContainsString('fa-check-circle', $html);
		$this->assertStringNotContainsString('id="selfupdate-error"', $html);
	}

	private function renderBanner(?Selfupdate $model = null): string
	{
		$view = new \Akeeba\Panopticon\View\Main\Html($this->container);
		$info = ($model ?? $this->selfupdateModel())->getUpdateInformation();

		$view->selfUpdateInformation   = $info;
		$view->hasSelfUpdate           = $info->hasUpdate;
		$view->latestPanopticonVersion = $info->latest;

		return $view->loadAnyTemplate('Main/selfupdate');
	}

	public function testDashboardBannerIsSilentWithoutAFeed(): void
	{
		$this->configureNoFeed();

		unset($this->container['basePath']);
		$this->container['basePath'] = APATH_ROOT;

		$this->assertSame('', trim($this->renderBanner()));
	}

	public function testDashboardBannerAnnouncesAnUpdate(): void
	{
		unset($this->container['basePath']);
		$this->container['basePath'] = APATH_ROOT;

		$this->configureFeed();
		$this->queueFeed(str_repeat('a', 64), '99.0.0');

		$this->assertStringContainsString('99.0.0', $this->renderBanner());
	}

	public function testDashboardBannerDoesNotShowARejectedVersion(): void
	{
		unset($this->container['basePath']);
		$this->container['basePath'] = APATH_ROOT;

		$this->configureFeed();
		$this->queueFeed(str_repeat('a', 64), '99.0.0"><i id=x1>');

		$html = $this->renderBanner();

		$this->assertStringContainsString('alert-warning', $html);
		$this->assertStringNotContainsString('<i id=x', $html);
	}
}
