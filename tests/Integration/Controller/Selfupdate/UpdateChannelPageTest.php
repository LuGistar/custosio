<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Selfupdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\Integration\SelfupdateHarnessTrait;
use Akeeba\Panopticon\Tests\Integration\UpdateChannelHarnessTrait;

/**
 * The update channel on the self-update page and in its tasks.
 */
class UpdateChannelPageTest extends AbstractSelfupdateTestCase
{
	use SelfupdateHarnessTrait;
	use UpdateChannelHarnessTrait;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpSelfupdate();
		$this->setUpChannel();
		$this->configureFeed();
	}

	protected function tearDown(): void
	{
		$this->tearDownChannel();
		$this->tearDownSelfupdate();

		parent::tearDown();
	}

	private function render(): string
	{
		// The templates are found relative to the real base path.
		unset($this->container['basePath']);
		$this->container['basePath'] = APATH_ROOT;

		$level = ob_get_level();
		ob_start();

		try
		{
			$this->runSelfupdate('default');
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

	private function channelLine(string $channel): string
	{
		$language = $this->container->language;

		return $language->sprintf(
			'PANOPTICON_SELFUPDATE_LBL_CHANNEL', $language->text('PANOPTICON_SELFUPDATE_CHANNEL_' . $channel)
		);
	}

	public function testOffIsExplainedOnThePage(): void
	{
		$this->setChannel('off');

		$html     = $this->render();
		$language = $this->container->language;

		$this->assertStringContainsString($language->text('PANOPTICON_SELFUPDATE_LBL_DISABLED_HEAD'), $html);
		$this->assertStringContainsString($language->text('PANOPTICON_SELFUPDATE_LBL_DISABLED_BODY'), $html);
		$this->assertStringContainsString($this->channelLine('OFF'), $html);
		$this->assertStringNotContainsString('fa-check-circle', $html);
		$this->assertCount(0, $this->history);
	}

	public function testAPrereleaseOnTheStableChannelSaysThatItStays(): void
	{
		$this->container['selfupdateInstalledVersion'] = '3.0.1-beta.1';
		$this->setChannel('stable');
		$this->queueSigned($this->feedJson([$this->release('3.0.0'), $this->release('3.0.1-beta.2')]));

		$html = $this->render();

		$this->assertStringContainsString('id="selfupdate-stays-on-prerelease"', $html);
		$this->assertStringContainsString($this->channelLine('STABLE'), $html);
	}

	public function testAStableInstallationGetsNoSuchNote(): void
	{
		$this->queueSigned($this->feedJson([$this->release('3.0.0')]));

		$html = $this->render();

		$this->assertStringNotContainsString('id="selfupdate-stays-on-prerelease"', $html);
		$this->assertStringContainsString($this->channelLine('STABLE'), $html);
	}

	public function testReloadRequestsNothingWhenOff(): void
	{
		$this->setChannel('off');

		// Controller::redirect() would end the process.
		$original = $this->container->application;
		$stub     = new class {
			public function redirect(string $url): never
			{
				throw new \RuntimeException('REDIRECT:' . $url);
			}
		};
		unset($this->container['application']);
		$this->container['application'] = $stub;

		try
		{
			$this->runSelfupdate('default', ['force' => 1]);
			$this->fail('Expected a redirect');
		}
		catch (\RuntimeException $e)
		{
			$this->assertStringStartsWith('REDIRECT:', $e->getMessage());
		}
		finally
		{
			unset($this->container['application']);
			$this->container['application'] = fn() => $original;
		}

		$this->assertCount(0, $this->history);
	}

	public function testTheDownloadStepIsRefusedWhenOff(): void
	{
		$this->setChannel('off');

		$redirect = $this->pendingRedirect($this->runSelfupdate('update'));

		$this->assertSame('error', $redirect['type']);
		$this->assertStringContainsString('Update checks are switched off', (string) $redirect['message']);
		$this->assertCount(0, $this->history);
	}

	public function testAHandedOverPackageIsNotInstalledWhenOff(): void
	{
		file_put_contents($this->staged, $this->zipBytes());
		$this->setChannel('off');
		$this->container->segment->setFlash('selfupdate.localfile', $this->staged);

		$redirect = $this->pendingRedirect($this->runSelfupdate('install'));

		$this->assertSame('error', $redirect['type']);
		$this->assertNothingExtracted();
		$this->assertCount(0, $this->history);
	}

	public function testAStagedPackageIsNotInstalledWhenOff(): void
	{
		file_put_contents($this->staged, $this->zipBytes());
		$this->setChannel('off');

		$redirect = $this->pendingRedirect($this->runSelfupdate('install'));

		$this->assertStringContainsString('task=update', (string) $redirect['url']);
		$this->assertNothingExtracted();
		$this->assertCount(0, $this->history);
	}
}
