<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Selfupdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\DatabaseBackup;
use Akeeba\Panopticon\Controller\Main;
use Akeeba\Panopticon\Controller\Setup;
use Akeeba\Panopticon\Library\Database\SchemaIncompleteException;
use Akeeba\Panopticon\Library\SelfUpdate\UpdateError;
use Akeeba\Panopticon\Library\SelfUpdate\UpdateInformation;
use Akeeba\Panopticon\Library\Task\TasksPausedTrait;
use Akeeba\Panopticon\Model\Selfupdate as SelfupdateModel;
use Akeeba\Panopticon\Model\Setup as SetupModel;
use Akeeba\Panopticon\Tests\Integration\SchemaGapTrait;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The pause of an update which did not complete survives the dashboard and database backups. A temporary pause still
 * ends with them.
 */
class UpdatePauseTest extends AbstractSelfupdateTestCase
{
	use SchemaGapTrait;

	protected function tearDown(): void
	{
		$this->removeSchemaGap();

		parent::tearDown();
	}

	private function openDashboard(): void
	{
		$this->assertTrue((new Main($this->container))->onBeforeDefault());
	}

	private function backUpDatabase(): void
	{
		$file        = tempnam(sys_get_temp_dir(), 'pnpbackup');
		$application = new Application('Akeeba Panopticon CLI', 'test');
		$application->setAutoExit(false);
		$application->add(new DatabaseBackup());

		try
		{
			$this->assertSame(
				0, (new CommandTester($application->find('database:backup')))->execute(['output' => $file])
			);
		}
		finally
		{
			@unlink($file);
			@unlink($file . '.gz');
		}
	}

	private function failInstallation(): void
	{
		$model = $this->createMock(SelfupdateModel::class);
		$model->method('performInstall')->willThrowException(new \RuntimeException('Extract boom'));

		$this->container->segment->setFlash('selfupdate.localfile', '/tmp/update.zip');
		$this->runSelfupdate('install', [], $model);
	}

	public function testAFailedInstallationStaysPausedAfterDashboardAndBackup(): void
	{
		$this->failInstallation();
		$this->assertTrue($this->isPaused(), 'A failed installation must leave the tasks paused');

		$this->openDashboard();
		$this->assertTrue($this->isPaused(), 'The dashboard must not resume the tasks');

		$this->backUpDatabase();
		$this->assertTrue($this->isPaused(), 'A database backup must not resume the tasks');
	}

	public function testTheDashboardSaysThatAnUpdateHoldsTheTasks(): void
	{
		$this->failInstallation();
		$this->openDashboard();

		$this->assertContains(
			$this->container->language->text('PANOPTICON_MAIN_WARN_TASKS_PAUSED_BY_UPDATE'),
			$this->container->application->getMessageQueueFor('warning')
		);
	}

	public function testASuccessfulPostinstallEndsThePauseEvenIfTheFeedCannotBeRead(): void
	{
		$this->failInstallation();

		$model = $this->getMockBuilder(SelfupdateModel::class)
			->disableOriginalConstructor()
			->onlyMethods(['getUpdateInformation'])
			->getMock();
		$real  = new SelfupdateModel($this->container);

		foreach ((new \ReflectionObject($real))->getProperties() as $property)
		{
			if (!$property->isStatic() && $property->isInitialized($real))
			{
				$property->setValue($model, $property->getValue($real));
			}
		}

		// The model never throws here: a feed which cannot be read is a state of the returned information.
		$unreachable        = new UpdateInformation();
		$unreachable->error = UpdateError::Unreachable;
		$model->expects($this->once())->method('getUpdateInformation')->with(true)->willReturn($unreachable);

		$controller = $this->runSelfupdate('postinstall', [], $model);

		$this->assertSame('success', $this->pendingRedirect($controller)['type']);
		$this->assertFalse($this->isPaused());
	}

	public function testASuperUserCanReleaseThePause(): void
	{
		$method                    = $_SERVER['REQUEST_METHOD'] ?? null;
		$_SERVER['REQUEST_METHOD'] = 'POST';

		try
		{
			$this->failInstallation();
			$this->runSelfupdate('resumetasks');
		}
		finally
		{
			$_SERVER['REQUEST_METHOD'] = $method;
		}

		$this->assertFalse($this->isPaused());

		// Nothing of the released pause is left: a backup resumes the tasks again.
		$this->backUpDatabase();
		$this->assertFalse($this->isPaused());
	}

	public function testATemporaryPauseStillEndsWithABackupAndTheDashboard(): void
	{
		$this->backUpDatabase();
		$this->assertFalse($this->isPaused());

		$this->pause();
		$this->openDashboard();
		$this->assertFalse($this->isPaused());
	}

	public function testTheDashboardWarnsAboutAnIncompleteDatabaseInsteadOfFailing(): void
	{
		$this->createSchemaGap();
		$this->openDashboard();

		$this->assertContains(
			$this->container->language->sprintf('PANOPTICON_ERR_SCHEMA_INCOMPLETE', '#__akeeba_common.pnpt_absent'),
			$this->container->application->getMessageQueueFor('warning')
		);
	}

	public function testTheDashboardStaysUsableWhenTheSchemaCannotBeRead(): void
	{
		$this->createSchemaGap();
		unlink($this->container->basePath . '/src/schema/mysql.xml');
		$this->openDashboard();

		$this->assertContains(
			$this->container->language->text('PANOPTICON_ERR_SCHEMA_UPDATE_FAILED'),
			$this->container->application->getMessageQueueFor('warning')
		);
	}

	public function testTheSetupWizardReportsAnIncompleteDatabase(): void
	{
		$model = $this->createMock(SetupModel::class);
		$model->method('installDatabase')->willThrowException(new SchemaIncompleteException(['#__sites.pnpt_absent']));

		$controller = new Setup($this->container);
		$controller->setModel('setup', $model);
		$controller->installDatabase();

		$redirect = $this->pendingRedirect($controller);

		$this->assertSame('error', $redirect['type']);
		$this->assertStringContainsString('task=database', (string) $redirect['url']);
		$this->assertSame(
			$this->container->language->sprintf('PANOPTICON_ERR_SCHEMA_INCOMPLETE', '#__sites.pnpt_absent'),
			$redirect['message']
		);
	}

	private function pause(): void
	{
		(new class {
			use TasksPausedTrait;

			public function run(): void
			{
				$this->setTasksPausedFlag(true);
			}
		})->run();
	}
}
