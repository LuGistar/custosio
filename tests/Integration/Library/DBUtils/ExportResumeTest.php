<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\DBUtils;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\DBUtils\Export;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A database backup which is taken in several requests or CRON runs.
 */
class ExportResumeTest extends AbstractIntegrationTestCase
{
	use DatabaseExportTrait;

	protected function setUp(): void
	{
		parent::setUp();

		$this->createDirectory();
		$this->createBackupData();
	}

	protected function tearDown(): void
	{
		$this->removeDirectory();

		parent::tearDown();
	}

	public static function compression(): array
	{
		return ['plain' => [false, ''], 'compressed' => [true, '.gz']];
	}

	#[DataProvider('compression')]
	public function testResumingAfterEveryStepGivesTheSameFile(bool $compress, string $suffix): void
	{
		$whole = new Export($this->directory . '/whole.sql', $this->container->db);
		$whole->setCompress($compress);
		$this->runToEnd($whole);

		$export = new Export($this->directory . '/resumed.sql', $this->container->db);
		$export->setCompress($compress);

		for ($i = 0; $i < 500; $i++)
		{
			$export = $this->resume($export);

			if (!$export->execute())
			{
				break;
			}
		}

		// A finished export which is resumed once more stays finished and creates nothing
		$this->assertFalse($this->resume($export)->execute());

		$this->assertSame(
			$this->readBackup($this->directory . '/whole.sql' . $suffix),
			$this->readBackup($this->directory . '/resumed.sql' . $suffix)
		);
		$this->assertSame(
			['resumed.sql' . $suffix, 'whole.sql' . $suffix],
			array_values(array_diff(scandir($this->directory), ['.', '..']))
		);
	}

	/** A process which dies has written more than the last stored state knows about. */
	public function testStepsAfterTheStoredStateAreNotRepeated(): void
	{
		$whole = new Export($this->directory . '/whole.sql', $this->container->db);
		$whole->setCompress(false);
		$this->runToEnd($whole);

		$export = new Export($this->directory . '/resumed.sql', $this->container->db);
		$export->setCompress(false);

		for ($i = 0; $i < 6; $i++)
		{
			$export->execute();
		}

		$state = json_encode($export);

		for ($i = 0; $i < 4; $i++)
		{
			$export->execute();
		}

		$this->runToEnd(Export::fromJson($state, $this->container->db));

		$this->assertSame(
			$this->readBackup($this->directory . '/whole.sql'),
			$this->readBackup($this->directory . '/resumed.sql')
		);
	}

	public function testAnUnfinishedBackupDoesNotLookFinished(): void
	{
		$export = new Export($this->directory . '/backup.sql', $this->container->db);

		for ($i = 0; $i < 5; $i++)
		{
			$export->execute();
		}

		$this->assertFileDoesNotExist($this->directory . '/backup.sql');
	}

	public function testAResumeFailsWhenTheUnfinishedFileIsGone(): void
	{
		$export = new Export($this->directory . '/backup.sql', $this->container->db);

		for ($i = 0; $i < 5; $i++)
		{
			$export->execute();
		}

		$state = json_encode($export);
		array_map(unlink(...), glob($this->directory . '/*'));

		try
		{
			Export::fromJson($state, $this->container->db)->execute();
			$this->fail('A backup without its beginning must not be continued.');
		}
		catch (\RuntimeException)
		{
			$this->assertSame([], glob($this->directory . '/*'));
		}
	}

	public function testRowsDeletedAndAddedBetweenTwoStepsLoseNoOtherRow(): void
	{
		$db     = $this->container->db;
		$export = new Export($this->directory . '/backup.sql', $db);
		$export->setCompress(false);

		for ($i = 0; $i < 100; $i++)
		{
			$export->execute();
			$state = json_decode(json_encode($export));

			if ($state->currentTable === '#__sites' && $state->currentOffset > 0)
			{
				break;
			}
		}

		$export = $this->resume($export);
		$first  = (int) $db->setQuery('SELECT MIN(`id`) FROM `#__sites`')->loadResult();
		$db->setQuery('DELETE FROM `#__sites` WHERE `id` = ' . $first)->execute();
		$db->setQuery(
			'INSERT INTO `#__sites` (`name`, `url`, `created_by`) SELECT `name`, \'https://added.example/\', `created_by` '
			. 'FROM `#__sites` LIMIT 1'
		)->execute();
		$this->runToEnd($export);

		$sql = file_get_contents($this->directory . '/backup.sql');

		foreach ($db->setQuery('SELECT `url` FROM `#__sites`')->loadColumn() as $url)
		{
			$this->assertSame(1, substr_count($sql, $db->quote($url)), $url);
		}
	}

	public function testATableWithAWholeNumberOfBatchesLeavesNoEmptyInsert(): void
	{
		$db = $this->container->db;
		// Other tests may have left sites behind; sites are backed up in batches of ten
		$count = fn() => (int) $db->setQuery('SELECT COUNT(*) FROM `#__sites`')->loadResult();
		$db->setQuery('DELETE FROM `#__sites` ORDER BY `id` LIMIT ' . $count() % 10)->execute();
		$this->assertGreaterThanOrEqual(20, $count());
		$this->assertSame(0, $count() % 10);

		$export = new Export($this->directory . '/backup.sql', $db);
		$export->setCompress(false);
		$this->runToEnd($export);

		$sql = file_get_contents($this->directory . '/backup.sql');

		$this->assertDoesNotMatchRegularExpression('/VALUES \n(?!\t\()/', $sql);
		$this->assertStringContainsString($db->quote('https://23.example/'), $sql);
	}

	public function testTheStoredStateHoldsNoRows(): void
	{
		$this->markUserRows();
		$export = new Export($this->directory . '/backup.sql', $this->container->db);
		$export->setCompress(false);

		while ($export->execute())
		{
			$this->assertHoldsNoRows(json_encode($export));
		}

		$this->assertStringContainsString('PNPTHASH', file_get_contents($this->directory . '/backup.sql'));
	}

	public static function partFiles(): array
	{
		return [
			'old backup'            => ['backup-2020-01-01-000000.sql.part', 2, false],
			'old compression'       => ['backup-2020-01-01-000000.sql.gz.part', 2, false],
			'running backup'        => ['backup-2020-01-01-000000.sql.part', 0, true],
			'file of somebody else' => ['export.sql.part', 2, true],
			'download of somebody'  => ['backup-2020-01-01-000000.zip.part', 2, true],
		];
	}

	#[DataProvider('partFiles')]
	public function testAbandonedPartFilesArePruned(string $name, int $days, bool $kept): void
	{
		@mkdir(APATH_CACHE . '/db_backups', 0755, true);
		$file     = APATH_CACHE . '/db_backups/' . $name;
		$existing = glob(APATH_CACHE . '/db_backups/*') ?: [];
		file_put_contents($file, 'x');
		touch($file, time() - $days * 86400 - 60);

		try
		{
			$export = new Export($this->directory . '/backup.sql', $this->container->db);
			$export->setCompress(false);
			$this->runToEnd($export);

			clearstatcache();
			$this->assertSame($kept, is_file($file));
		}
		finally
		{
			@unlink($file);
		}
	}

	public static function outputs(): array
	{
		return ['plain' => [false, ''], 'compressed' => [true, '.gz']];
	}

	#[DataProvider('outputs')]
	public function testTheBackupCanOnlyBeReadByItsOwner(bool $compress, string $suffix): void
	{
		$export = new Export($this->directory . '/backup.sql', $this->container->db);
		$export->setCompress($compress);

		for ($i = 0; $i < 3; $i++)
		{
			$export->execute();
		}

		clearstatcache();
		$this->assertSame(0600, fileperms($this->directory . '/backup.sql.part') & 0777);
		$this->runToEnd($export);

		clearstatcache();
		$this->assertSame(0600, fileperms($this->directory . '/backup.sql' . $suffix) & 0777);
	}

	/** A row larger than one INSERT statement, e.g. the stored state of a backup task itself. */
	public function testAVeryLargeRowDoesNotLeaveAnEmptyInsert(): void
	{
		$db = $this->container->db;
		$db->setQuery(
			'INSERT INTO `#__groups` (`title`, `privileges`) VALUES ('
			. $db->quote('large') . ', ' . $db->quote('"' . str_repeat('a', 600000) . '"') . ')'
		)->execute();

		$export = new Export($this->directory . '/backup.sql', $db);
		$export->setCompress(false);
		$this->runToEnd($export);

		$sql = $this->readBackup($this->directory . '/backup.sql');

		$this->assertStringNotContainsString("VALUES \n;", $sql);
		$this->assertStringContainsString(str_repeat('a', 600000), $sql);
	}
}
