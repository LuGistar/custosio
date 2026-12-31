<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\DBUtils\Export;
use Akeeba\Panopticon\Library\Error\ErrorReport;
use Akeeba\Panopticon\Tests\Integration\Library\DBUtils\DatabaseExportTrait;
use Awf\Timer\Timer;

/** The controller which takes exactly one step per request. It has to be called Dbtools for the view and the ACL. */
class Dbtools extends \Akeeba\Panopticon\Controller\Dbtools
{
	protected function getTimer(): Timer
	{
		return new Timer(0, 0);
	}

	public function display($cachable = false, $urlparams = false)
	{
		// The "please wait" page is not under test
	}
}

/**
 * The database backup started in the browser, which continues over several requests.
 */
class DbtoolsBackupTest extends AbstractControllerIntegrationTestCase
{
	use DatabaseExportTrait;
	use RedirectCaptureTrait;

	private const KEY = 'dbtools.backup.export';

	private array $existing = [];

	private mixed $compress;

	protected function setUp(): void
	{
		parent::setUp();

		$this->createDirectory();
		$this->createBackupData();
		$this->loginAs((int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId());

		$this->existing = glob(APATH_CACHE . '/db_backups/*') ?: [];
		$this->compress = $this->container->appConfig->get('dbbackup_compress', true);
		$this->container->appConfig->set('dbbackup_compress', false);
	}

	protected function tearDown(): void
	{
		array_map(unlink(...), array_diff(glob(APATH_CACHE . '/db_backups/*') ?: [], $this->existing));
		$this->container->appConfig->set('dbbackup_compress', $this->compress);
		$this->container->segment->set(self::KEY, null);
		$this->removeDirectory();

		parent::tearDown();
	}

	private function state(): ?object
	{
		$json = $this->container->segment->get(self::KEY);

		return $json === null ? null : json_decode($json);
	}

	public function testTheBackupContinuesOverSeveralRequests(): void
	{
		$this->dispatch(Dbtools::class, 'startBackup');
		$file     = $this->state()->outputFilename;
		$requests = 0;

		while ($this->state() !== null && $requests < 500)
		{
			$controller = $this->dispatch(Dbtools::class, 'backup');
			$requests++;
		}

		$this->assertGreaterThan(5, $requests);
		$this->assertLessThan(500, $requests, 'The finished backup must be removed from the session.');
		$this->assertSame('success', (new \ReflectionProperty(\Awf\Mvc\Controller::class, 'messageType'))->getValue($controller));

		$whole = new Export($this->directory . '/whole.sql', $this->container->db);
		$whole->setCompress(false);
		$this->runToEnd($whole);

		$this->assertSame($this->readBackup($this->directory . '/whole.sql'), $this->readBackup($file));
	}

	/** An abandoned backup stays in the session, which the error report shows. */
	public function testTheSessionAndTheErrorReportHoldNoRows(): void
	{
		$this->markUserRows();
		$this->dispatch(Dbtools::class, 'startBackup');

		for ($requests = 0; $this->state() !== null && $requests < 100; $requests++)
		{
			$this->assertHoldsNoRows($this->container->segment->get(self::KEY));

			$report = json_decode(ErrorReport::toJson(ErrorReport::build([], [], '', ErrorReport::collectEnvironment())), true);
			$this->assertArrayHasKey(self::KEY, $report['environment']['session']);
			$this->assertHoldsNoRows($report);

			$this->dispatch(Dbtools::class, 'backup');
		}

		$this->assertGreaterThan(5, $requests);
	}

	public function testAFailureEndsTheBackup(): void
	{
		$this->dispatch(Dbtools::class, 'startBackup');

		for ($i = 0; $i < 5; $i++)
		{
			$this->dispatch(Dbtools::class, 'backup');
		}

		$state               = $this->state();
		$state->currentTable = '#__no_such_table';
		$this->container->segment->set(self::KEY, json_encode($state));

		$controller = $this->dispatch(Dbtools::class, 'backup');

		$this->assertNotNull($this->pendingRedirect($controller));
		$this->assertSame('error', (new \ReflectionProperty(\Awf\Mvc\Controller::class, 'messageType'))->getValue($controller));
		$this->assertNull($this->state());
		$this->assertSame($this->existing, glob(APATH_CACHE . '/db_backups/*') ?: []);
	}

	public function testABackupRequestNeedsTheTokenAndTheSuperPrivilege(): void
	{
		$this->dispatch(Dbtools::class, 'startBackup');

		try
		{
			$this->dispatch(Dbtools::class, 'backup', [], false);
			$this->fail('A request without a token must be refused.');
		}
		catch (\Exception $e)
		{
			$this->assertStringContainsStringIgnoringCase('token', $e->getMessage());
		}

		$this->loginAs((int) $this->createUser()->getId());
		$this->expectException(AccessDenied::class);
		$this->dispatch(Dbtools::class, 'backup');
	}
}
