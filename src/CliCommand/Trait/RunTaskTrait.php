<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\CliCommand\Trait;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Library\Task\RunOutcomeInterface;
use Akeeba\Panopticon\Library\Task\Status;
use Awf\Registry\Registry;
use Symfony\Component\Console\Command\Command;
use Throwable;

trait RunTaskTrait
{
	/**
	 * Runs a task until it has nothing left to do and turns what happened into the exit code of the command.
	 */
	private function runTaskToCompletion(callable $callback, object $task, Registry $storage): int
	{
		if ($callback instanceof RunOutcomeInterface)
		{
			$callback->resetRunOutcome();
		}

		try
		{
			do
			{
				$return = $callback($task, $storage);
			}
			while ($return === Status::WILL_RESUME->value);
		}
		catch (Throwable $e)
		{
			// Not the message: it can quote credentials or database queries.
			try
			{
				Factory::getContainer()->logger->error(
					sprintf(
						'The task run by a command failed (%s, code %s) at %s:%d.',
						get_class($e), $e->getCode(), $e->getFile(), $e->getLine()
					)
				);
			}
			catch (Throwable)
			{
				// An unwritable log must not replace the command's own error message and exit code.
			}

			$this->ioStyle->error('The task failed.');

			return Command::FAILURE;
		}

		if ($return !== Status::OK->value)
		{
			$this->ioStyle->error('The task failed.');

			return Command::FAILURE;
		}

		$failures = $callback instanceof RunOutcomeInterface ? $callback->getRunFailures() : [];

		if ($failures !== [])
		{
			$this->ioStyle->error($failures);

			return Command::FAILURE;
		}

		return Command::SUCCESS;
	}
}
