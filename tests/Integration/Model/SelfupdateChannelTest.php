<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\SelfUpdate\UnverifiablePackageException;
use Akeeba\Panopticon\Task\SelfUpdateFinder;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\SelfupdateHarnessTrait;
use Akeeba\Panopticon\Tests\Integration\UpdateChannelHarnessTrait;
use Awf\Registry\Registry;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;

/**
 * The update channel: which releases are offered, and that `off` requests and installs nothing.
 */
final class SelfupdateChannelTest extends AbstractIntegrationTestCase
{
	use SelfupdateHarnessTrait;
	use UpdateChannelHarnessTrait;

	private const STABLE = '3.0.1';

	private const BETA = '3.0.2-beta.1';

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

	private function queueBothChannels(): void
	{
		$this->queueSigned($this->feedJson([$this->release(self::STABLE), $this->release(self::BETA)]));
	}

	private function cacheHit(): bool
	{
		$model = $this->selfupdateModel();
		$key   = (new \ReflectionMethod($model, 'cacheKey'))->invoke($model);

		return $this->container->cacheFactory->pool('system')->getItem($key)->isHit();
	}

	public static function channelTable(): array
	{
		$cases = [];

		foreach (['3.0.0', '3.0.0-alpha.1', '3.0.0-beta.1', '3.0.0-rc.1'] as $installed)
		{
			$prerelease = str_contains($installed, '-');

			foreach ([
				         ''       => [$prerelease ? self::BETA : self::STABLE, $prerelease ? 'beta' : 'stable'],
				         'off'    => [null, 'off'],
				         'stable' => [self::STABLE, 'stable'],
				         'beta'   => [self::BETA, 'beta'],
			         ] as $channel => [$offered, $effective])
			{
				$cases[$installed . ' / ' . ($channel ?: 'not set')] = [$installed, $channel, $offered, $effective];
			}
		}

		return $cases;
	}

	#[DataProvider('channelTable')]
	public function testTheOfferFollowsTheChannelTable(
		string $installed, string $channel, ?string $offered, string $effective
	): void
	{
		$this->container['selfupdateInstalledVersion'] = $installed;
		$this->setChannel($channel);
		$this->queueBothChannels();

		$model = $this->selfupdateModel();
		$info  = $model->getUpdateInformation();

		$this->assertNull($info->error);
		$this->assertSame($offered, $info->latest?->version);
		$this->assertSame($offered !== null, $info->hasUpdate);
		$this->assertSame($effective, $model->effectiveChannel());
		$this->assertSame($channel === 'off', $info->disabled);
		$this->assertCount($channel === 'off' ? 0 : 4, $this->history);
	}

	public function testAChannelChangeWorksWithoutANewDownload(): void
	{
		$this->queueBothChannels();

		foreach (['' => self::STABLE, 'beta' => self::BETA, 'stable' => self::STABLE] as $channel => $offered)
		{
			$this->setChannel($channel);
			$this->assertSame($offered, $this->selfupdateModel()->getLatestVersion()?->version);
		}

		$this->assertCount(4, $this->history);
	}

	public function testAfterTheUpdateFromBetaToStableNoBetaIsOffered(): void
	{
		$this->container['selfupdateInstalledVersion'] = '3.0.0-beta.1';
		$this->queueBothChannels();
		$this->assertSame(self::BETA, $this->selfupdateModel()->getLatestVersion()?->version);

		$this->container['selfupdateInstalledVersion'] = self::STABLE;
		$info = $this->selfupdateModel()->getUpdateInformation();

		$this->assertSame(self::STABLE, $info->latest?->version);
		$this->assertFalse($info->hasUpdate);
	}

	public function testOffRequestsNothingAndCachesNothing(): void
	{
		$this->setChannel('off');
		$model = $this->selfupdateModel();

		foreach ([false, true] as $force)
		{
			$info = $model->getUpdateInformation($force);
			$this->assertTrue($info->notConfigured);
			$this->assertTrue($info->disabled);
			$this->assertNull($info->error);
			$this->assertNull($model->getLatestVersion($force));
			$this->assertFalse($model->hasUpdate($force));
		}

		$this->assertFalse($model->isEnabled());

		try
		{
			$model->download();
			$this->fail('A download must be refused');
		}
		catch (\RuntimeException $e)
		{
			$this->assertSame('Update checks are switched off', $e->getMessage());
		}

		$this->assertCount(0, $this->history);
		$this->assertFalse($this->cacheHit());
		$this->assertFileDoesNotExist($this->staged);
	}

	public function testOffRefusesAPackageWhichWasAlreadyDownloaded(): void
	{
		$package = $this->zipBytes();
		file_put_contents($this->staged, $package);
		$this->setChannel('off');
		$model = $this->selfupdateModel();

		$this->assertFalse($model->packageMatchesLatest($this->staged));

		foreach (['extract', 'performInstall'] as $method)
		{
			try
			{
				$model->$method($this->staged);
				$this->fail($method . ' must refuse the package');
			}
			catch (UnverifiablePackageException)
			{
			}
		}

		$this->assertNothingExtracted();
		$this->assertStringEqualsFile($this->staged, $package);
		$this->assertCount(0, $this->history);
	}

	public function testTheScheduledTaskRequestsNothingWhenOff(): void
	{
		$logger = new class extends AbstractLogger {
			public array $messages = [];

			public function log($level, \Stringable|string $message, array $context = []): void
			{
				$this->messages[] = $level . ': ' . $message;
			}
		};
		$this->setChannel('off');

		$task = new SelfUpdateFinder($this->container);
		$task->setLogger($logger);
		$task((object) [], new Registry());

		$this->assertContains('debug: Update checks are switched off; not checking.', $logger->messages);
		$this->assertCount(0, $this->history);
		$this->assertFalse($this->cacheHit());
	}

	public function testAnUnusableStoredValueCountsAsNotSet(): void
	{
		$data = new \ReflectionProperty(\Awf\Registry\Registry::class, 'data');
		$data->getValue($this->container->appConfig)->update_channel = 'nightly';
		$this->queueBothChannels();

		$this->assertSame(self::STABLE, $this->selfupdateModel()->getLatestVersion()?->version);
		$this->assertSame('stable', $this->selfupdateModel()->effectiveChannel());
	}
}
