<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Database\SchemaIncompleteException;
use Akeeba\Panopticon\Model\Selfupdate;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\SchemaGapTrait;
use Akeeba\Panopticon\Tests\Integration\SelfupdateHarnessTrait;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use ZipArchive;

/**
 * An installation which would fail must fail before anything is deleted, and an incomplete database update must not
 * pass as a success.
 */
class SelfupdatePreflightTest extends AbstractIntegrationTestCase
{
	use SelfupdateHarnessTrait;
	use SchemaGapTrait;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpSelfupdate();
	}

	protected function tearDown(): void
	{
		$this->removeSchemaGap();
		@unlink($this->sandbox . '/target/blocker');
		@unlink($this->sandbox . '/target/version.php');
		$this->tearDownSelfupdate();

		parent::tearDown();
	}

	/** Downloads the given bytes as the package of the available update and returns the model which did. */
	private function stage(string $package, string $version = '99.0.0'): Selfupdate
	{
		$this->configureFeed();
		// The signed feed announces the size of the package.
		$this->packageSize = strlen($package);
		$this->queueFeed(hash('sha256', $package), $version);
		$this->mock->append(new Response(200, [], $package));

		$model = $this->selfupdateModel();
		$model->download();

		// Extracting loads and verifies the update information again.
		$this->requeueFeed();

		return $model;
	}

	/** Asserts that extracting is refused for the given reason and nothing has changed. */
	private function assertRefusedUntouched(Selfupdate $model, string $languageKey): void
	{
		try
		{
			$model->extract($this->staged, $this->sandbox . '/target');
			$this->fail('The extraction must be refused.');
		}
		catch (RuntimeException $e)
		{
			// The part of the text before the first placeholder
			$expected = explode('%', $this->container->language->text($languageKey))[0];

			$this->assertStringStartsWith($expected, $e->getMessage());
		}

		$this->assertFileExists($this->sandbox . '/vendor/sentinel', 'Dependencies must not be removed');
		$this->assertFileDoesNotExist($this->sandbox . '/target/' . $this->marker);
	}

	public static function unreadableArchives(): array
	{
		return [
			'not a ZIP file'           => ['not-zip'],
			'truncated'                => ['truncated'],
			'broken central directory' => ['directory'],
		];
	}

	#[DataProvider('unreadableArchives')]
	public function testAnUnreadableArchiveChangesNothing(string $damage): void
	{
		$zip     = $this->zipBytes();
		$package = match ($damage)
		{
			'not-zip' => 'This is not a ZIP archive.',
			'truncated' => substr($zip, 0, intdiv(strlen($zip), 2)),
			'directory' => str_replace("PK\x01\x02", "PK\x00\x00", $zip),
		};

		$this->assertRefusedUntouched($this->stage($package), 'PANOPTICON_SELFUPDATE_ERR_PREFLIGHT_ARCHIVE');
	}

	public function testAFileWhereAFolderIsNeededChangesNothing(): void
	{
		$path = $this->sandbox . '/package.zip';
		$zip  = new ZipArchive();
		$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
		$zip->addFromString($this->marker, 'genuine');
		$zip->addFromString('blocker/file.txt', 'genuine');
		$zip->close();
		file_put_contents($this->sandbox . '/target/blocker', 'in the way');

		$this->assertRefusedUntouched(
			$this->stage(file_get_contents($path)), 'PANOPTICON_SELFUPDATE_ERR_PREFLIGHT_NOT_WRITABLE'
		);
	}

	/** A model which reports the given file system state; the tests run as root, so permissions cannot be used. */
	private function restrictedModel(bool $writable, float|false $free): Selfupdate
	{
		$model = $this->partialSelfupdateModel(['isPathWritable', 'getFreeSpace']);
		$model->method('isPathWritable')->willReturn($writable);
		$model->method('getFreeSpace')->willReturn($free);

		return $model;
	}

	public function testMissingWritePermissionChangesNothing(): void
	{
		$this->stage($this->zipBytes());

		$this->assertRefusedUntouched(
			$this->restrictedModel(false, false), 'PANOPTICON_SELFUPDATE_ERR_PREFLIGHT_NOT_WRITABLE'
		);
	}

	public function testMissingDiskSpaceChangesNothing(): void
	{
		$this->stage($this->zipBytes());

		$this->assertRefusedUntouched(
			$this->restrictedModel(true, 1024.0), 'PANOPTICON_SELFUPDATE_ERR_PREFLIGHT_NO_SPACE'
		);
	}

	/** After an interrupted update a dependency folder can be missing: its parent has to be checked like any other. */
	public function testAMissingDependencyFolderIsStillChecked(): void
	{
		$path = $this->sandbox . '/package.zip';
		$zip  = new ZipArchive();
		$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
		$zip->addFromString('vendor/autoload.php', 'genuine');
		$zip->close();
		$model = $this->stage(file_get_contents($path));

		unlink($this->sandbox . '/vendor/sentinel');
		rmdir($this->sandbox . '/vendor');
		file_put_contents($this->sandbox . '/vendor', 'in the way');

		try
		{
			$model->extract($this->staged, $this->sandbox);
			$this->fail('The extraction must be refused.');
		}
		catch (RuntimeException $e)
		{
			$this->assertStringStartsWith(
				explode('%', $this->container->language->text('PANOPTICON_SELFUPDATE_ERR_PREFLIGHT_NOT_WRITABLE'))[0],
				$e->getMessage()
			);
		}
		finally
		{
			unlink($this->sandbox . '/vendor');
		}
	}

	public function testUnknownFreeSpaceDoesNotBlockTheUpdate(): void
	{
		$this->stage($this->zipBytes());

		$this->assertTrue($this->restrictedModel(true, false)->extract($this->staged, $this->sandbox . '/target'));
		$this->assertSame('genuine', file_get_contents($this->sandbox . '/target/' . $this->marker));
	}

	public function testRepeatedExtractsAdvancePhpTimestampsEvenWithTheSameArchiveTimestamp(): void
	{
		// Keep the clock below the existing and archive timestamp for both updates.
		$archiveTime = (time() + 120) & ~1;
		$target      = $this->sandbox . '/target';
		$package     = $this->sandbox . '/package.zip';
		$previous    = $archiveTime;

		$this->assertNotFalse(file_put_contents($target . '/version.php', 'old'));
		$this->assertTrue(touch($target . '/version.php', $archiveTime));
		$this->assertSame($archiveTime, filemtime($target . '/version.php'));

		foreach (['99.0.0', '99.0.1'] as $version)
		{
			$zip = new ZipArchive();
			$this->assertTrue($zip->open($package, ZipArchive::CREATE | ZipArchive::OVERWRITE));

			foreach (['version.php', $this->marker] as $name)
			{
				$this->assertTrue($zip->addFromString($name, $version));
				$this->assertTrue($zip->setMtimeName($name, $archiveTime));
			}

			$this->assertTrue($zip->close());
			$model = $this->stage(file_get_contents($package), $version);
			$this->assertTrue($model->extract($this->staged, $target));
			clearstatcache();

			$this->assertSame($version, file_get_contents($target . '/version.php'));
			$this->assertGreaterThan($previous, filemtime($target . '/version.php'));
			$this->assertSame($archiveTime, filemtime($target . '/' . $this->marker));
			$previous = filemtime($target . '/version.php');
		}
	}

	public function testAnIncompleteDatabaseUpdateIsAnError(): void
	{
		$this->createSchemaGap();

		try
		{
			$this->container->mvcFactory->makeTempModel('Setup')->installDatabase();
			$this->fail('A missing column must be reported.');
		}
		catch (SchemaIncompleteException $e)
		{
			$this->assertSame(['#__akeeba_common.pnpt_absent'], $e->getPending());
			$this->assertStringContainsString('#__akeeba_common.pnpt_absent', $e->getMessage());
		}
	}
}
