<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\MultiFactorAuth;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;

/**
 * Limits second factor attempts per account, across all of its sessions.
 *
 * The counter is a `windowStart:count` value in #__akeeba_common. An attempt is counted, in a single statement,
 * before the code is checked, so parallel requests can not get past the limit. A successful check removes it.
 */
class AttemptLimiter
{
	public const MAX_ATTEMPTS = 10;

	/** Length of the counting window, in seconds. It starts with the first counted attempt. */
	public const WINDOW = 900;

	public function __construct(private readonly Container $container)
	{
	}

	/**
	 * Count an attempt.
	 *
	 * @return  bool  True if the code may be checked
	 */
	public function register(int $userId): bool
	{
		$db    = $this->container->db;
		$key   = $db->quote($this->getKey($userId));
		$now   = time();
		$first = $db->quote($now . ':1');
		$value = $db->quoteName('value');
		$start = 'SUBSTRING_INDEX(' . $value . ", ':', 1)";

		$db->setQuery(
			'INSERT INTO ' . $db->quoteName('#__akeeba_common') . ' (' . $db->quoteName('key') . ', ' . $value . ')'
			. ' VALUES (' . $key . ', ' . $first . ')'
			. ' ON DUPLICATE KEY UPDATE ' . $value . ' = IF('
			. 'CAST(' . $start . ' AS UNSIGNED) <= ' . ($now - self::WINDOW) . ', ' . $first . ', '
			. 'CONCAT(' . $start . ", ':', CAST(SUBSTRING_INDEX(" . $value . ", ':', -1) AS UNSIGNED) + 1))"
		)->execute();

		$query = $db->getQuery(true)
			->select($value)
			->from($db->quoteName('#__akeeba_common'))
			->where($db->quoteName('key') . ' = ' . $key);
		$parts = explode(':', (string) $db->setQuery($query)->loadResult());

		return (int) ($parts[1] ?? 0) <= self::MAX_ATTEMPTS;
	}

	/**
	 * Forget the counted attempts, after a successful check.
	 */
	public function reset(int $userId): void
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->delete($db->quoteName('#__akeeba_common'))
			->where($db->quoteName('key') . ' = ' . $db->quote($this->getKey($userId)));

		$db->setQuery($query)->execute();
	}

	private function getKey(int $userId): string
	{
		return 'mfa.attempts.' . $userId;
	}
}
