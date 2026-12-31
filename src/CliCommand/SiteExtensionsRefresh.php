<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\CliCommand;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\Trait\ConsoleLoggerTrait;
use Akeeba\Panopticon\CliCommand\Trait\RunTaskTrait;
use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Library\Task\AbstractCallback;
use Akeeba\Panopticon\Library\Task\CallbackInterface;
use Akeeba\Panopticon\Library\Task\RefreshOutcomeInterface;
use Akeeba\Panopticon\Library\Task\TasksPausedTrait;
use Akeeba\Panopticon\Task\LogRotate as LogRotateTask;
use Awf\Registry\Registry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: "site:extensions:refresh",
	description: "Update the cached installed extensions information"
)]
class SiteExtensionsRefresh extends AbstractCommand
{
	use ConsoleLoggerTrait;
	use RunTaskTrait;
	use TasksPausedTrait;

	protected function execute(InputInterface $input, OutputInterface $output)
	{
		if ($this->getTasksPausedFlag())
		{
			return Command::SUCCESS;
		}

		/** @var LogRotateTask|CallbackInterface $callback */
		$container = Factory::getContainer();
		$callback  = $container->taskRegistry->get('refreshinstalledextensions');

		if ($callback instanceof AbstractCallback)
		{
			$callback->setLogger($this->getConsoleLogger($output));
		}

		$dummy    = new \stdClass();
		$registry = new Registry();

		$registry->set('limitStart', 0);
		$registry->set('limit', $input->getOption('batchSize'));
		$registry->set('force', $input->getOption('force'));
		$registry->set('filter.ids', $input->getOption('id'));

		if ($callback instanceof RefreshOutcomeInterface)
		{
			$callback->resetRefreshOutcome();
		}

		if ($this->runTaskToCompletion($callback, $dummy, $registry) !== Command::SUCCESS)
		{
			return Command::FAILURE;
		}

		$failed = $callback instanceof RefreshOutcomeInterface ? $callback->getFailedSiteIDs() : [];

		if (!empty($failed))
		{
			$this->ioStyle->error(sprintf('Could not refresh the information of site(s): %s', implode(', ', $failed)));

			return Command::FAILURE;
		}

		// A site named explicitly and forced must not be skipped silently (unknown or disabled).
		if ($input->getOption('force') && $callback instanceof RefreshOutcomeInterface)
		{
			$skipped = array_diff(
				array_filter(array_map('intval', (array) $input->getOption('id'))), $callback->getAttemptedSiteIDs()
			);

			if (!empty($skipped))
			{
				$this->ioStyle->error(
					sprintf('Not refreshed, unknown or disabled site(s): %s', implode(', ', $skipped))
				);

				return Command::FAILURE;
			}
		}

		return Command::SUCCESS;
	}

	protected function configure(): void
	{
		$this
			->addOption('force', 'f', InputOption::VALUE_NEGATABLE, 'Force update, regardless of last update time', false)
			->addOption('batchSize', null, InputOption::VALUE_OPTIONAL, 'Number of sites to retrieve concurrently', 10)
			->addOption('id', null, InputOption::VALUE_IS_ARRAY | InputOption::VALUE_OPTIONAL, 'Site IDs to update. Omit for all.', []);
	}

}