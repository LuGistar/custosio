<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\DBUtils;

defined('AKEEBA') || die;

use Awf\Database\Driver;
use Throwable;

/**
 * Runs code under a table lock which is released whatever happens. The exception which caused a failure is always the
 * one reaching the caller, not one of the clean-up which follows it.
 *
 * @since __DEPLOY_VERSION__
 */
final class TableLock
{
	/**
	 * Locks one table for writing, runs the code and unlocks.
	 */
	public static function write(Driver $db, string $table, callable $body): mixed
	{
		try
		{
			$db->lockTable($table);
			$result = $body();
			$db->unlockTables();
		}
		catch (Throwable $e)
		{
			self::attempt($db->unlockTables(...));

			throw $e;
		}

		return $result;
	}

	/**
	 * Same, as a transaction: autocommit is off while the tables are locked, and on again afterwards.
	 *
	 * For the reasoning see https://dev.mysql.com/doc/refman/5.7/en/lock-tables.html
	 *
	 * @param   Driver    $db    The database driver
	 * @param   callable  $lock  Locks the tables
	 * @param   callable  $body  The code to run; committed when it returns, rolled back when it throws
	 */
	public static function transaction(Driver $db, callable $lock, callable $body): mixed
	{
		$db->setQuery('SET autocommit = 0')->execute();

		try
		{
			$lock();
			$result = $body();
			$db->setQuery('COMMIT')->execute();
			$db->unlockTables();
			$db->setQuery('SET autocommit = 1')->execute();
		}
		catch (Throwable $e)
		{
			// Roll back first: unlocking and enabling autocommit would commit the changes made so far.
			self::attempt(fn() => $db->setQuery('ROLLBACK')->execute());
			self::attempt($db->unlockTables(...));
			self::attempt(fn() => $db->setQuery('SET autocommit = 1')->execute());

			throw $e;
		}

		return $result;
	}

	private static function attempt(callable $cleanUp): void
	{
		try
		{
			$cleanUp();
		}
		catch (Throwable)
		{
			// The original failure is more useful to the caller.
		}
	}
}
