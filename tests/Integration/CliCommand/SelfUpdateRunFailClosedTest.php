<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\CliCommand;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\SelfUpdateRun;
use Akeeba\Panopticon\Library\Task\TasksPausedTrait;
use Akeeba\Panopticon\Model\Selfupdate;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\SelfupdateHarnessTrait;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * selfupdate:run refuses changed packages, says when there is no feed, and compares fork versions correctly.
 *
 * NOTE: TasksPausedTrait uses LOCK TABLES, which implicitly commits the transaction; the flag is reset afterwards.
 */
class SelfUpdateRunFailClosedTest extends AbstractIntegrationTestCase
{
	use SelfupdateHarnessTrait;

	private mixed $originalMvcFactory = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpSelfupdate();
	}

	protected function tearDown(): void
	{
		if ($this->originalMvcFactory !== null)
		{
			unset($this->container['mvcFactory']);
			$this->container['mvcFactory'] = $this->originalMvcFactory;
			$this->originalMvcFactory      = null;
		}

		(new class {
			use TasksPausedTrait;

			public function reset(): void
			{
				$this->setTasksPausedFlag(false);
			}
		})->reset();

		$this->tearDownSelfupdate();

		parent::tearDown();
	}

	private function runCommand(Selfupdate $model): array
	{
		$this->originalMvcFactory = $this->container->raw('mvcFactory');
		$factory                  = new class($model) {
			public function __construct(private Selfupdate $model)
			{
			}

			public function makeTempModel(?string $name = null): Selfupdate
			{
				return $this->model;
			}
		};

		unset($this->container['mvcFactory']);
		$this->container['mvcFactory'] = fn() => $factory;

		$application = new Application('Akeeba Panopticon CLI', 'test');
		$application->setAutoExit(false);
		$application->add(new SelfUpdateRun());

		$tester   = new CommandTester($application->find('selfupdate:run'));
		$exitCode = $tester->execute([], ['interactive' => false]);

		return [$exitCode, preg_replace('/\s+/', ' ', $tester->getDisplay())];
	}

	public function testFileChangedAfterTheDownloadIsNotInstalled(): void
	{
		$this->configureFeed();
		$this->queueFeed(hash('sha256', $this->zipBytes()));
		$this->requeueFeed();
		file_put_contents($this->staged, $this->zipBytes('tampered'));

		$model = $this->partialSelfupdateModel(['download', 'postUpdate']);
		$model->method('download')->willReturn($this->staged);
		$model->expects($this->never())->method('postUpdate');

		[$exitCode, $display] = $this->runCommand($model);

		$this->assertSame(Command::FAILURE, $exitCode);
		$this->assertStringContainsString('checksum', $display);
		$this->assertNothingExtracted();
	}

	public function testWithoutAFeedItSaysSo(): void
	{
		$this->configureNoFeed();

		[$exitCode, $display] = $this->runCommand($this->selfupdateModel());

		$this->assertSame(Command::FAILURE, $exitCode);
		$this->assertStringContainsString('not configured', $display);
		$this->assertCount(0, $this->history);
	}

	public function testTheNextBetaIsAnUpdate(): void
	{
		$this->container['selfupdateInstalledVersion'] = '3.0.0-beta.1';
		$this->configureFeed();
		$this->queueFeed(str_repeat('a', 64), '3.0.0-beta.2');

		$model = $this->partialSelfupdateModel(['download']);
		// Stop at the download step: only the version comparison is of interest here.
		$model->expects($this->once())->method('download')->willThrowException(new \RuntimeException('Stop here'));

		[$exitCode, $display] = $this->runCommand($model);

		$this->assertSame(Command::FAILURE, $exitCode);
		$this->assertStringContainsString('Stop here', $display);
	}

	public function testARecallIsNotAFailure(): void
	{
		$this->configureFeed();
		$this->queueSigned($this->feedJson([]));

		[$exitCode, $display] = $this->runCommand($this->selfupdateModel());

		$this->assertSame(Command::SUCCESS, $exitCode);
		$this->assertStringContainsString('latest version', $display);
	}

	public function testUnusableUpdateInformationIsNamed(): void
	{
		$this->configureFeed();
		$this->queueSigned($this->feedJson([]), 'not a signature');

		[$exitCode, $display] = $this->runCommand($this->selfupdateModel());

		$this->assertSame(Command::FAILURE, $exitCode);
		$this->assertStringContainsString('invalid_signature', $display);
	}
}
