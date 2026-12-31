<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Api\V1\Selfupdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Mcp\Tool\GetSelfUpdateInfo;
use Akeeba\Panopticon\Controller\Api\V1\Selfupdate\Download;
use Akeeba\Panopticon\Controller\Api\V1\Selfupdate\Info;
use Akeeba\Panopticon\Controller\Api\V1\Selfupdate\Install;
use Akeeba\Panopticon\Model\Selfupdate as SelfupdateModel;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\SelfupdateHarnessTrait;
use GuzzleHttp\Psr7\Response;

/**
 * API: unverifiable, unconfigured and Docker installations are refused.
 */
class FailClosedTest extends AbstractApiIntegrationTestCase
{
	use SelfupdateHarnessTrait;

	private mixed $originalMvcFactory = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpSelfupdate();

		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());
	}

	protected function tearDown(): void
	{
		if ($this->originalMvcFactory !== null)
		{
			unset($this->container['mvcFactory']);
			$this->container['mvcFactory'] = $this->originalMvcFactory;
			$this->originalMvcFactory      = null;
		}

		$this->tearDownSelfupdate();

		parent::tearDown();
	}

	private function useModel(SelfupdateModel $model): void
	{
		$this->originalMvcFactory = $this->container->raw('mvcFactory');
		$factory                  = new class($model) {
			public function __construct(private SelfupdateModel $model)
			{
			}

			public function makeTempModel(?string $name = null): SelfupdateModel
			{
				return $this->model;
			}
		};

		unset($this->container['mvcFactory']);
		$this->container['mvcFactory'] = fn() => $factory;
	}

	/**
	 * Even if the handler's own check were passed, the model verifies the file again before extracting it.
	 */
	public function testFileChangedAfterTheDownloadIsNotInstalled(): void
	{
		$package = $this->zipBytes();
		$this->configureFeed();
		$this->queueFeed(hash('sha256', $package));
		$this->mock->append(new Response(200, [], $package));

		$model = $this->partialSelfupdateModel(['packageMatchesLatest']);
		$model->method('packageMatchesLatest')->willReturn(true);
		$model->download();
		$this->requeueFeed();
		file_put_contents($this->staged, $this->zipBytes('tampered'));
		$this->useModel($model);

		$response = $this->invokeHandler(Install::class);

		$this->assertSame(500, $response['status']);
		$this->assertSame('selfupdate.install_failed', $response['body']['code']);
		$this->assertNothingExtracted();
	}

	/**
	 * The API is a third way to install an update: a genuine one goes through, a manipulated one does not.
	 */
	public function testAGenuineUpdateIsInstalledThroughTheApi(): void
	{
		$package = $this->zipBytes();
		$this->configureFeed();
		$this->queueFeed(hash('sha256', $package));
		$this->mock->append(new Response(200, [], $package));
		$this->requeueFeed();

		$this->assertSame(200, $this->invokeHandler(Download::class)['status']);
		$this->assertSame(200, $this->invokeHandler(Install::class)['status']);
		$this->assertSame('genuine', file_get_contents(APATH_ROOT . '/' . $this->marker));
	}

	public function testManipulatedUpdateInformationIsRefusedThroughTheApi(): void
	{
		$this->configureFeed();
		$json = $this->feedJson([$this->release()]);
		$this->queueSigned(str_replace('Notes', 'Motes', $json), $this->sign($json));

		$response = $this->invokeHandler(Download::class);

		$this->assertSame(409, $response['status']);
		$this->assertSame('selfupdate.unverifiable_package', $response['body']['code']);
		$this->assertStringContainsString('invalid_signature', $response['body']['message']);
		$this->assertFileDoesNotExist($this->staged);
	}

	public function testInfoNamesTheError(): void
	{
		$this->configureFeed();
		$this->queueSigned($this->feedJson([]), 'not a signature');

		$data = $this->invokeHandler(Info::class)['body']['data'];

		$this->assertSame('invalid_signature', $data['error']);
		$this->assertFalse($data['has_update']);
		$this->assertFalse($data['loaded_update']);
	}

	public function testTheMcpToolNamesTheError(): void
	{
		$this->configureFeed();
		$this->queueSigned($this->feedJson([]), 'not a signature');

		$result = (new GetSelfUpdateInfo($this->container))();

		$this->assertSame('invalid_signature', $result['error']);
		$this->assertFalse($result['has_update']);
	}

	public static function writeHandlers(): array
	{
		return ['download' => [Download::class], 'install' => [Install::class]];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('writeHandlers')]
	public function testRefusedUnderDocker(string $handler): void
	{
		$model = $this->createMock(SelfupdateModel::class);
		$model->method('isRunningInDocker')->willReturn(true);
		$model->method('resolveUpdatePackagePath')->willReturn('/tmp/update.zip');
		$model->method('packageMatchesLatest')->willReturn(true);
		$model->expects($this->never())->method('download');
		$model->expects($this->never())->method('performInstall');
		$this->useModel($model);

		$response = $this->invokeHandler($handler);

		$this->assertSame(409, $response['status']);
		$this->assertSame('selfupdate.docker', $response['body']['code']);
	}

	public function testDownloadWithoutAFeed(): void
	{
		$this->configureNoFeed();

		$response = $this->invokeHandler(Download::class);

		$this->assertSame(409, $response['status']);
		$this->assertSame('selfupdate.not_configured', $response['body']['code']);
		$this->assertCount(0, $this->history);
	}

	public function testDownloadOfAnUnverifiableRelease(): void
	{
		$this->configureFeed();
		$this->queueFeed(null);

		$response = $this->invokeHandler(Download::class);

		$this->assertSame(409, $response['status']);
		$this->assertSame('selfupdate.unverifiable_package', $response['body']['code']);
	}

	public function testFailedDownloadIsNotReportedAsNoUpdate(): void
	{
		$this->configureFeed();
		$this->queueFeed(str_repeat('a', 64));
		$this->mock->append(new Response(302, ['Location' => 'http://updates.example.invalid/p.zip']));

		$response = $this->invokeHandler(Download::class);

		$this->assertSame(502, $response['status']);
		$this->assertSame('selfupdate.download_failed', $response['body']['code']);
		$this->assertStringNotContainsString('example.invalid', $response['body']['message']);
	}

	public function testInfoWithoutAFeed(): void
	{
		$this->configureNoFeed();

		$response = $this->invokeHandler(Info::class);

		$this->assertSame(200, $response['status']);
		$this->assertFalse($response['body']['data']['configured']);
		$this->assertFalse($response['body']['data']['has_update']);
		$this->assertNull($response['body']['data']['latest_version']);
		$this->assertCount(0, $this->history);
	}
}
