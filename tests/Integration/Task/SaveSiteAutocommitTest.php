<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\Trait\SaveSiteTrait;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Awf\Database\Driver\Mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * saveSite() must leave the connection in autocommit mode, or whatever the same process writes afterwards (audit log,
 * task state) is silently discarded when the connection closes.
 *
 * Saving a site locks its table, which commits the test's transaction. tearDown() removes the fixtures.
 */
class SaveSiteAutocommitTest extends AbstractIntegrationTestCase
{
	private const MARKER = 'save-site-autocommit';

	private int $userId = 0;

	private ?\Awf\Database\Driver $originalDb = null;

	private ?\mysqli $observer = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->container->db->setQuery('SET autocommit = 1')->execute();
		$this->userId = (int) $this->createUser()->getId();
	}

	protected function tearDown(): void
	{
		// Closing the second connection releases any table lock it holds.
		$this->observer?->close();
		$this->observer = null;

		if ($this->originalDb !== null)
		{
			$this->container->db->disconnect();
			unset($this->container['db']);
			$this->container['db'] = $this->originalDb;
			$this->originalDb      = null;
		}

		$db = $this->container->db;
		$db->setQuery('ROLLBACK')->execute();
		$db->setQuery('SET autocommit = 1')->execute();
		$db->unlockTables();
		$db->setQuery('SET SESSION lock_wait_timeout = DEFAULT')->execute();
		$db->setQuery('DELETE FROM ' . $db->quoteName('#__sites') . ' WHERE url LIKE ' . $db->quote('%' . self::MARKER . '%'))->execute();
		$db->setQuery('DELETE FROM ' . $db->quoteName('#__users') . ' WHERE id = ' . $this->userId)->execute();
		$db->setQuery('DELETE FROM ' . $db->quoteName('#__akeeba_common') . ' WHERE ' . $db->quoteName('key') . ' = ' . $db->quote(self::MARKER))->execute();

		parent::tearDown();
	}

	public function testALaterWriteIsVisibleToAnotherConnectionAfterASave(): void
	{
		$site = $this->createSite();

		$saved = $this->save($site, static fn(Site $fresh) => $fresh->name = 'Renamed');

		$this->assertTrue($saved);
		$this->assertLaterWriteIsVisible();
		$this->assertSame('Renamed', $this->observe('SELECT name FROM #__sites WHERE id = ' . (int) $site->getId()));
	}

	public function testALaterWriteIsVisibleToAnotherConnectionAfterAFailedSave(): void
	{
		$site   = $this->createSite();
		$errors = [];

		$saved = $this->save(
			$site,
			static fn() => throw new RuntimeException('updater failed'),
			static function (\Throwable $e) use (&$errors): void {
				$errors[] = $e->getMessage();
			}
		);

		$this->assertFalse($saved);
		$this->assertSame(['updater failed'], $errors);
		$this->assertLaterWriteIsVisible();
	}

	public function testAFailingTableLockDoesNotLeaveAutocommitOff(): void
	{
		$site = $this->createSite();
		$db   = $this->container->db;
		$db->setQuery('COMMIT')->execute();
		$this->observe('LOCK TABLES ' . $db->replacePrefix('#__sites') . ' WRITE');
		$db->setQuery('SET SESSION lock_wait_timeout = 1')->execute();

		try
		{
			$this->save($site, fn() => $this->fail('The updater must not run without the lock.'));
			$this->fail('A failed table lock must still be reported to the caller.');
		}
		catch (RuntimeException $e)
		{
			$this->assertStringContainsString('Lock wait timeout', $e->getMessage());
		}

		$this->assertSame(1, $this->autocommit());
	}

	public static function failingStatements(): array
	{
		return [
			'commit' => ['COMMIT'],
			'unlock' => ['UNLOCK TABLES'],
		];
	}

	#[DataProvider('failingStatements')]
	public function testAFailingCleanupStatementDoesNotLeaveAutocommitOff(string $statement): void
	{
		$faulty = $this->useFaultyDriver();
		$site   = $this->createSite();

		$faulty->failingStatement = $statement;

		try
		{
			$this->save($site, static fn(Site $fresh) => $fresh->name = 'Renamed');
			$this->fail('The failure must still be reported to the caller.');
		}
		catch (RuntimeException $e)
		{
			$this->assertSame('Simulated failure of ' . $statement, $e->getMessage());
		}
		finally
		{
			$faulty->failingStatement = null;
		}

		$this->assertSame(1, $this->autocommit());
	}

	private function createSite(): Site
	{
		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save(
			[
				'created_by' => $this->userId,
				'name'       => 'Autocommit',
				'url'        => 'https://' . self::MARKER . '.example.test/api',
				'enabled'    => 1,
				'config'     => '{}',
			]
		);

		return $site;
	}

	private function save(Site $site, callable $updater, ?callable $errorHandler = null): bool
	{
		$saver = new class {
			use SaveSiteTrait;

			public function run(Site $site, callable $updater, ?callable $errorHandler): bool
			{
				return $this->saveSite($site, $updater, $errorHandler);
			}
		};

		$this->assertSame(1, $this->autocommit(), 'Precondition: autocommit is on before saving.');

		return $saver->run($site, $updater, $errorHandler);
	}

	private function assertLaterWriteIsVisible(): void
	{
		$db = $this->container->db;
		$db->setQuery(
			'INSERT INTO ' . $db->quoteName('#__akeeba_common') . ' (' . $db->quoteName('key') . ', '
			. $db->quoteName('value') . ') VALUES (' . $db->quote(self::MARKER) . ', ' . $db->quote('written') . ')'
		)->execute();

		$this->assertSame(
			'written',
			$this->observe('SELECT `value` FROM #__akeeba_common WHERE `key` = \'' . self::MARKER . '\''),
			'A write made after saveSite() is not committed.'
		);
	}

	private function autocommit(): int
	{
		return (int) $this->container->db->setQuery('SELECT @@SESSION.autocommit')->loadResult();
	}

	/** Runs a query on a second, independent connection and returns the first column of the first row. */
	private function observe(string $sql): ?string
	{
		if ($this->observer === null)
		{
			$config         = $this->container->appConfig;
			$this->observer = new \mysqli(
				$config->get('dbhost'), $config->get('dbuser'), $config->get('dbpass'), $config->get('dbname')
			);
			$this->observer->query('SET SESSION lock_wait_timeout = 5');
		}

		$result = $this->observer->query($this->container->db->replacePrefix($sql));

		return $result instanceof \mysqli_result ? ($result->fetch_row()[0] ?? null) : null;
	}

	/** Replaces the container's database driver with one which can be told to fail a specific statement. */
	private function useFaultyDriver(): Mysqli
	{
		$config = $this->container->appConfig;
		$driver = new class(
			[
				'host'     => $config->get('dbhost'),
				'user'     => $config->get('dbuser'),
				'password' => $config->get('dbpass'),
				'database' => $config->get('dbname'),
				'prefix'   => $config->get('prefix'),
			]
		) extends Mysqli {
			public ?string $failingStatement = null;

			public function execute()
			{
				if ($this->failingStatement !== null && (string) $this->sql === $this->failingStatement)
				{
					throw new RuntimeException('Simulated failure of ' . $this->failingStatement);
				}

				return parent::execute();
			}
		};

		// The second driver is another connection: it must see the fixtures created so far.
		$this->container->db->setQuery('COMMIT')->execute();

		$this->originalDb = $this->container->db;
		unset($this->container['db']);
		$this->container['db'] = $driver;

		return $driver;
	}
}
