<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Task\Status;
use Akeeba\Panopticon\Model\Task;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Psr\Log\AbstractLogger;

/**
 * A scheduled backup which fails is not resumed again and again.
 *
 * The task runner locks tables, which commits, so everything created here is deleted in tearDown().
 */
class DatabaseBackupFailedRunTest extends AbstractIntegrationTestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		$db = $this->container->db;
		$db->setQuery($db->getQuery(true)->delete($db->quoteName('#__tasks')))->execute();
	}

	protected function tearDown(): void
	{
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->delete($db->quoteName('#__tasks'))
				->where($db->quoteName('type') . ' = ' . $db->quote('databasebackup'))
		)->execute();

		parent::tearDown();
	}

	/** The stored state holds rows of the backed up tables, among them password hashes and API keys. */
	public function testTheStoredStateIsNeitherLoggedNorShownAndIsDropped(): void
	{
		$task = new Task($this->container);
		$task->setState('disable_next_execution_recalculation', true);
		$task->bind(
			[
				'site_id'         => null,
				'type'            => 'databasebackup',
				'params'          => '{}',
				// The unfinished file this state continues does not exist
				'storage'         => json_encode(
					[
						'frozenState' => json_encode(
							[
								'outputFilename' => sys_get_temp_dir() . '/pnpt-gone.sql',
								'fsmState'       => 'backup',
								'fileSize'       => 100,
								'buffer'         => 'PNPTMARKER',
							]
						),
					]
				),
				'cron_expression' => '@daily',
				'enabled'         => 1,
				'last_exit_code'  => Status::WILL_RESUME->value,
				'next_execution'  => $this->container->dateFactory('now - 1 minute', 'UTC')->toSql(),
				'times_executed'  => 0,
				'times_failed'    => 0,
				'priority'        => 1,
			]
		);
		$task->save();

		$logger = new class extends AbstractLogger {
			public string $written = '';

			public function log($level, string|\Stringable $message, array $context = []): void
			{
				$this->written .= $message . ' ' . json_encode($context) . "\n";
			}
		};

		$task->load($task->getId());
		$this->assertStringNotContainsString('PNPTMARKER', json_encode($task->toApiArray()));

		$this->assertTrue((new Task($this->container))->runNextTask($logger));
		$this->assertStringContainsString('Database backup', $logger->written);
		$this->assertStringNotContainsString('PNPTMARKER', $logger->written);

		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select('*')
			->from($db->quoteName('#__tasks'))
			->where($db->quoteName('id') . ' = ' . (int) $task->getId());
		$row   = $db->setQuery($query)->loadObject();

		$this->assertSame(Status::EXCEPTION->value, (int) $row->last_exit_code);
		$this->assertStringNotContainsString('frozenState', (string) $row->storage);
		$this->assertSame(1, (int) $row->times_failed);
		// It waits for its schedule instead of being picked up again
		$this->assertGreaterThan($this->container->dateFactory('now', 'UTC')->toSql(), $row->next_execution);
	}
}
