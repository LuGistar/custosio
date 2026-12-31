<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\DBUtils\Export;
use Akeeba\Panopticon\Library\Task\Attribute\AsTask;
use Akeeba\Panopticon\Library\Task\Status;
use Akeeba\Panopticon\Task\DatabaseBackup;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\Library\DBUtils\DatabaseExportTrait;
use Awf\Registry\Registry;
use Awf\Timer\Timer;

/**
 * The scheduled database backup continues over several CRON runs.
 */
class DatabaseBackupResumeTest extends AbstractIntegrationTestCase
{
	use DatabaseExportTrait;

	private array $existing = [];

	private mixed $compress;

	protected function setUp(): void
	{
		parent::setUp();

		$this->createDirectory();
		$this->createBackupData();

		$this->existing = glob(APATH_CACHE . '/db_backups/*') ?: [];
		$this->compress = $this->container->appConfig->get('dbbackup_compress', true);
		$this->container->appConfig->set('dbbackup_compress', false);
	}

	protected function tearDown(): void
	{
		array_map(unlink(...), array_diff(glob(APATH_CACHE . '/db_backups/*') ?: [], $this->existing));
		$this->container->appConfig->set('dbbackup_compress', $this->compress);
		$this->removeDirectory();

		parent::tearDown();
	}

	/** A task which takes exactly one step per run. */
	private function task(): DatabaseBackup
	{
		return new #[AsTask(name: 'databasebackup', description: 'Test')] class($this->container) extends DatabaseBackup {
			protected function getTimer(): Timer
			{
				return new Timer(0, 0);
			}
		};
	}

	private function run_(Registry &$storage): int
	{
		$status = $this->task()((object) [], $storage);
		// The task runner stores the state as text between two runs
		$storage = new Registry($storage->toString());

		return $status;
	}

	public function testTheBackupContinuesOverSeveralRuns(): void
	{
		$whole = new Export($this->directory . '/whole.sql', $this->container->db);
		$whole->setCompress(false);
		$this->runToEnd($whole);

		$storage = new Registry();
		$runs    = 0;
		$file    = null;

		do
		{
			$status = $this->run_($storage);
			$file   ??= json_decode((string) $storage->get('frozenState', '{}'))->outputFilename ?? null;
		} while ($status === Status::WILL_RESUME->value && ++$runs < 500);

		$this->assertSame(Status::OK->value, $status);
		$this->assertGreaterThan(5, $runs);
		$this->assertEmpty($storage->get('frozenState'));
		$this->assertSame($this->readBackup($this->directory . '/whole.sql'), $this->readBackup($file));
	}

	public function testTheTaskStorageHoldsNoRows(): void
	{
		$this->markUserRows();
		$storage = new Registry();
		$runs    = 0;

		while ($this->run_($storage) === Status::WILL_RESUME->value && ++$runs < 500)
		{
			$this->assertHoldsNoRows($storage->toString());
		}

		$this->assertGreaterThan(5, $runs);
	}

	public function testAFailedRunLeavesNoPartialFile(): void
	{
		$storage = new Registry();

		for ($i = 0; $i < 5; $i++)
		{
			$this->assertSame(Status::WILL_RESUME->value, $this->run_($storage));
		}

		$state = json_decode((string) $storage->get('frozenState'));
		$state->currentTable = '#__no_such_table';
		$storage->set('frozenState', json_encode($state));

		try
		{
			$this->run_($storage);
			$this->fail('The failure must reach the task runner, which then drops the stored state.');
		}
		catch (\Exception)
		{
			$this->assertSame($this->existing, glob(APATH_CACHE . '/db_backups/*') ?: []);
		}
	}
}
