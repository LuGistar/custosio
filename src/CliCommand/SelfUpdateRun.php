<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\CliCommand;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\Attribute\ConfigAssertion;
use Akeeba\Panopticon\CliCommand\Trait\ConsoleLoggerTrait;
use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Library\Task\TasksPausedTrait;
use Akeeba\Panopticon\Model\Selfupdate;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'selfupdate:run',
	description: 'Updates Custosio',
	hidden: false,
)]
#[ConfigAssertion(true)]
class SelfUpdateRun extends AbstractCommand
{
	use ConsoleLoggerTrait;
	use TasksPausedTrait;

	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$container = Factory::getContainer();

		/** @var Selfupdate $model */
		$model = $container->mvcFactory->makeTempModel('selfupdate');

		$force = $input->getOption('force');

		$updateInformation = $model->getUpdateInformation($force);

		if ($updateInformation->disabled)
		{
			$this->ioStyle->error(
				'Update checks are switched off: the configuration value update_channel is "off".'
			);

			return Command::FAILURE;
		}

		if ($updateInformation->notConfigured)
		{
			$this->ioStyle->error(
				'Self-update is not configured: there is no HTTPS update information URL with a public key.'
			);

			return Command::FAILURE;
		}

		if ($updateInformation->error !== null)
		{
			$this->ioStyle->error(
				sprintf('Cannot use the update information (error code: %s)', $updateInformation->error->value)
			);

			return Command::FAILURE;
		}

		if (!$updateInformation->hasUpdate)
		{
			$this->ioStyle->note(
				sprintf(
					'You already have the latest version, %s',
					defined('AKEEBA_PANOPTICON_VERSION') ? AKEEBA_PANOPTICON_VERSION : 'dev'
				)
			);

			return Command::SUCCESS;
		}

		$newVersion = $updateInformation->latest->version;

		if (defined('APATH_IN_DOCKER') && APATH_IN_DOCKER)
		{
			$this->ioStyle->error([
				'You are running Custosio inside Docker.',
				'You must NOT use Custosio\'s self-update for this configuration.',
				'Replace the container with one of the new version\'s image instead.'
			]);

			return Command::FAILURE;
		}

		$this->ioStyle->info(sprintf('Downloading version %s', $newVersion));

		try
		{
			$tempFile = $model->download();
		}
		catch (\Throwable $e)
		{
			$this->ioStyle->error('The update could not be downloaded: ' . $e->getMessage());

			return Command::FAILURE;
		}

		$this->ioStyle->text(sprintf('Downloaded into %s', $tempFile));

		$this->pauseTasksForUpdate();

		try
		{
			do
			{
				$this->ioStyle->info('Waiting for running tasks to finish running...');

				sleep(5);
			} while ($this->areTasksRunning());

			$this->ioStyle->info('Extracting the update');

			// extract() verifies the package first
			if (!$model->extract($tempFile))
			{
				throw new \RuntimeException('The update package could not be extracted.');
			}

			$model->invalidatePHPFiles($tempFile);
			$model->clearCompiledTemplates();

			$this->ioStyle->info('Finalising the update');

			$model->postUpdate();
		}
		catch (\Throwable $e)
		{
			// Same rule as the web interface: the update did not complete, so the tasks stay paused.
			$this->ioStyle->error(
				[
					'The update failed: ' . $e->getMessage(),
					'Scheduled tasks remain paused until an update completes successfully.',
					'To resume them anyway, run: php cli/panopticon.php task:unpause',
				]
			);

			return Command::FAILURE;
		}

		// On success the tasks stay paused: selfupdate:cleanup runs the new code's post-update and resumes them.
		$this->ioStyle->success(sprintf('Custosio upgraded to version %s', $newVersion));
		$this->ioStyle->note(
			'Scheduled tasks remain paused. To finish the update and resume them, run: '
			. 'php cli/panopticon.php selfupdate:cleanup'
		);

		return Command::SUCCESS;
	}

	protected function configure(): void
	{
		$this
			->addOption('force', 'f', InputOption::VALUE_NEGATABLE, 'Force reload the updates', false);
	}
}