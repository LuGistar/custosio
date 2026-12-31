<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration;

defined('AKEEBA') || die;

use Awf\Database\Driver\Mysqli;
use RuntimeException;

/**
 * Replaces the container's database driver with one which fails, once, the first statement matching a pattern.
 *
 * The second driver is another connection: the fixtures must be committed before it is used. Call restoreDriver() in
 * tearDown().
 */
trait FaultyDriverTrait
{
	private ?\Awf\Database\Driver $originalDb = null;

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
			/** Regular expression; the first matching statement fails */
			public ?string $failOn = null;

			/** @var array<string, string> Statements to run instead of exactly matching ones */
			public array $replace = [];

			public function execute()
			{
				$this->sql = $this->replace[(string) $this->sql] ?? $this->sql;

				if ($this->failOn !== null && preg_match($this->failOn, (string) $this->sql))
				{
					$pattern      = $this->failOn;
					$this->failOn = null;

					throw new RuntimeException('Simulated failure of ' . $pattern);
				}

				return parent::execute();
			}
		};

		$this->container->db->setQuery('COMMIT')->execute();

		$this->originalDb = $this->container->db;
		unset($this->container['db']);
		$this->container['db'] = $driver;

		return $driver;
	}

	private function restoreDriver(): void
	{
		if ($this->originalDb === null)
		{
			return;
		}

		// Closing the connection releases its table locks and discards an open transaction.
		$this->container->db->disconnect();
		unset($this->container['db']);
		$this->container['db'] = $this->originalDb;
		$this->originalDb      = null;
	}

	/**
	 * Runs $code, which has to fail on the statement matching $pattern, and checks what it left behind.
	 */
	private function assertFailureLeavesConnectionClean(string $pattern, callable $code): void
	{
		$driver         = $this->useFaultyDriver();
		$driver->failOn = $pattern;

		try
		{
			$code();
			$this->fail('The failure must reach the caller.');
		}
		catch (RuntimeException $e)
		{
			$this->assertSame('Simulated failure of ' . $pattern, $e->getMessage());
		}

		$this->assertConnectionClean($driver);
	}

	private function assertConnectionClean(Mysqli $driver): void
	{
		$driver->failOn = null;

		$this->assertSame(1, (int) $driver->setQuery('SELECT @@SESSION.autocommit')->loadResult(), 'autocommit is off');

		// While any table is locked, reading a table which is not part of the lock is an error. Nothing locks #__users.
		try
		{
			$driver->setQuery('SELECT COUNT(*) FROM ' . $driver->quoteName('#__users'))->loadResult();
		}
		catch (\Throwable $e)
		{
			$this->fail('A table lock is still held: ' . $e->getMessage());
		}
	}
}
