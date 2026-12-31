<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\User;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use RuntimeException;

/**
 * Serialises changes to accounts which depend on what other accounts look like at the same moment.
 */
class AccountLock
{
	/** Seconds to wait for the lock. */
	public static int $timeout = 10;

	public function __construct(private readonly Container $container)
	{
	}

	/**
	 * The name of the database lock. Locks are global to the database server, hence the database and table prefix.
	 */
	public function getName(): string
	{
		$appConfig = $this->container->appConfig;

		return 'panopticon.accounts.' . md5($appConfig->get('dbname', '') . '|' . $appConfig->get('prefix', ''));
	}

	/**
	 * Run the callback while no other request holds the lock.
	 *
	 * @throws  RuntimeException  When the lock can not be had; the callback has not run then
	 */
	public function run(callable $callback): mixed
	{
		$db   = $this->container->db;
		$name = $db->quote($this->getName());

		if ((int) $db->setQuery('SELECT GET_LOCK(' . $name . ', ' . static::$timeout . ')')->loadResult() !== 1)
		{
			throw new RuntimeException($this->container->language->text('PANOPTICON_USERS_ERR_BUSY'), 503);
		}

		try
		{
			return $callback();
		}
		finally
		{
			$db->setQuery('SELECT RELEASE_LOCK(' . $name . ')')->loadResult();
		}
	}
}
