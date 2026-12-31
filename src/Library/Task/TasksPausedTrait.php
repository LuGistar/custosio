<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\DBUtils\TableLock;
use Akeeba\Panopticon\Factory;

trait TasksPausedTrait
{
	private function setTasksPausedFlag(bool $paused = false): void
	{
		$db = Factory::getContainer()->db;

		$query = $db->getQuery(true)
			->replace($db->quoteName('#__akeeba_common'))
			->columns(
				[
					$db->quoteName('key'),
					$db->quoteName('value'),
				]
			)
			->values(
				$db->quote('tasks.paused') . ',' . $db->quote($paused ? 1 : 0)
			);

		TableLock::write($db, '#__akeeba_common', function () use ($db, $query, $paused): void {
			$db->setQuery($query)->execute();

			// Resuming is either deliberate or follows a completed update: no update is pending any more.
			if (!$paused)
			{
				$db->setQuery(
					$db->getQuery(true)
						->delete($db->quoteName('#__akeeba_common'))
						->where($db->quoteName('key') . ' = ' . $db->quote('tasks.paused.update'))
				)->execute();
			}
		});
	}

	/**
	 * Pauses the tasks for a self-update. Unlike a temporary pause (database backup) it lasts until an update
	 * completes or somebody resumes the tasks deliberately.
	 */
	private function pauseTasksForUpdate(): void
	{
		$db    = Factory::getContainer()->db;
		$query = $db->getQuery(true)
			->replace($db->quoteName('#__akeeba_common'))
			->columns([$db->quoteName('key'), $db->quoteName('value')])
			->values([
				$db->quote('tasks.paused') . ',' . $db->quote(1),
				$db->quote('tasks.paused.update') . ',' . $db->quote(1),
			]);

		TableLock::write($db, '#__akeeba_common', fn() => $db->setQuery($query)->execute());
	}

	/**
	 * Ends a temporary pause. A pause for an update which has not completed stays.
	 */
	private function liftTemporaryTasksPause(): void
	{
		if ($this->getTasksPausedFlag() && !$this->isUpdatePending())
		{
			$this->setTasksPausedFlag(false);
		}
	}

	private function isUpdatePending(): bool
	{
		$db    = Factory::getContainer()->db;
		$query = $db->getQuery(true)
			->select($db->quoteName('value'))
			->from($db->quoteName('#__akeeba_common'))
			->where($db->quoteName('key') . ' = ' . $db->quote('tasks.paused.update'));

		return TableLock::write(
			$db, '#__akeeba_common', fn() => ($db->setQuery($query)->loadResult() ?: 0) == 1
		);
	}

	private function getTasksPausedFlag(): bool
	{
		$db    = Factory::getContainer()->db;
		$query = $db->getQuery(true)
			->select($db->quoteName('value'))
			->from($db->quoteName('#__akeeba_common'))
			->where($db->quoteName('key') . ' = ' . $db->quote('tasks.paused'));

		return TableLock::write(
			$db, '#__akeeba_common', fn() => ($db->setQuery($query)->loadResult() ?: 0) == 1
		);
	}

	private function areTasksRunning(): bool
	{
		$db = Factory::getContainer()->db;
		$query = $db->getQuery(true)
			->select('COUNT(*)')
			->from($db->quoteName('#__tasks'))
			->where(
				[
					$db->quoteName('enabled') . ' = 1',
					$db->quoteName('last_exit_code') . ' = ' . Status::RUNNING->value,
				]
			);

		return TableLock::write($db, '#__tasks', fn() => ($db->setQuery($query)->loadResult() ?: 0) != 0);
	}
}