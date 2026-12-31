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
 * Remembers the last used TOTP time step per account and secret, so that a code is only good once (RFC 6238 §5.2).
 *
 * The step is a value in #__akeeba_common. It only ever moves forwards, in a single conditional statement, so that of
 * several parallel requests only one can use a given step.
 */
class UsedTotpSteps
{
	public function __construct(private readonly Container $container)
	{
	}

	/**
	 * Mark a time step as used.
	 *
	 * @return  bool  False if this step, or a later one, has been used already
	 */
	public function claim(int $userId, string $secret, int $step): bool
	{
		$db = $this->container->db;
		// The primary key only covers 64 characters, hence the shortened hash.
		$key   = $db->quote('mfa.totp.' . $userId . '.' . substr(hash('sha256', $secret), 0, 32));
		$value = $db->quoteName('value');

		$db->setQuery(
			'INSERT IGNORE INTO ' . $db->quoteName('#__akeeba_common') . ' (' . $db->quoteName('key') . ', ' . $value
			. ') VALUES (' . $key . ", '0')"
		)->execute();

		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__akeeba_common') . ' SET ' . $value . ' = ' . $db->quote((string) $step)
			. ' WHERE ' . $db->quoteName('key') . ' = ' . $key . ' AND CAST(' . $value . ' AS UNSIGNED) < ' . $step
		)->execute();

		return (int) $db->getAffectedRows() === 1;
	}
}
