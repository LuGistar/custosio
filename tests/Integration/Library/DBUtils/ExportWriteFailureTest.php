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
 * A write which fails or is cut short ends the backup with an error. /dev/full behaves like a full disk.
 */
class ExportWriteFailureTest extends AbstractIntegrationTestCase
{
	use DatabaseExportTrait;

	protected function setUp(): void
	{
		parent::setUp();

		if (!file_exists('/dev/full'))
		{
			$this->markTestSkipped('Needs /dev/full.');
		}

		$this->createDirectory();
		$this->createBackupData();
	}

	protected function tearDown(): void
	{
		if ($this->directory !== '')
		{
			$this->removeDirectory();
		}

		parent::tearDown();
	}

	public function testAFullDiskFailsTheBackup(): void
	{
		symlink('/dev/full', $this->directory . '/backup.sql');
		symlink('/dev/full', $this->directory . '/backup.sql.part');

		$export = new Export($this->directory . '/backup.sql', $this->container->db);
		$export->setCompress(false);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('Cannot write');

		$this->runToEnd($export);
	}

	public function testAFullDiskDuringCompressionFailsTheBackup(): void
	{
		symlink('/dev/full', $this->directory . '/backup.sql.gz');
		symlink('/dev/full', $this->directory . '/backup.sql.gz.part');

		$export = new Export($this->directory . '/backup.sql', $this->container->db);
		$export->setCompress(true);

		try
		{
			$this->runToEnd($export);
			$this->fail('The failure must reach the caller.');
		}
		catch (\RuntimeException $e)
		{
			$this->assertStringContainsString('Cannot write', $e->getMessage());
		}

		// The uncompressed backup is complete and is kept
		$this->assertStringContainsString('UNLOCK TABLES;', file_get_contents($this->directory . '/backup.sql'));
		$this->assertFileDoesNotExist($this->directory . '/backup.sql.gz.part');
	}

	/** Every step which writes: preamble, table heading, rows, empty table and epilogue. */
	public static function steps(): array
	{
		return array_combine(range(1, 16), array_map(fn(int $step) => [$step], range(1, 16)));
	}

	#[DataProvider('steps')]
	public function testAFailedWriteInAnyStepFailsTheBackup(int $failingStep): void
	{
		$export = new Export($this->directory . '/backup.sql', $this->container->db);
		$export->setCompress(false);

		for ($i = 0; $i < $failingStep; $i++)
		{
			$export->execute();
		}

		$property = new \ReflectionProperty(Export::class, 'fp');
		$property->setValue($export, fopen('/dev/full', 'r'));

		try
		{
			$this->runToEnd($export);
			$this->fail('The failure must reach the caller.');
		}
		catch (\RuntimeException $e)
		{
			$this->assertStringContainsString('Cannot write', $e->getMessage());
		}

		$this->assertSame([], glob($this->directory . '/*'));
	}

	public function testAShortWriteFailsTheBackup(): void
	{
		$export = new Export($this->directory . '/backup.sql', $this->container->db);
		$export->setCompress(false);
		$export->execute();

		stream_wrapper_register('pnptshort', ShortWriteStream::class);

		try
		{
			$property = new \ReflectionProperty(Export::class, 'fp');
			$property->setValue($export, fopen('pnptshort://file', 'w'));

			$this->expectException(\RuntimeException::class);
			$this->expectExceptionMessage('Cannot write');

			$export->execute();
		}
		finally
		{
			stream_wrapper_unregister('pnptshort');
		}
	}
}
