<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\User;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use Awf\Registry\Registry;
use Awf\User\UserInterface;
use RuntimeException;
use Throwable;

/**
 * Decides, on every web request, whether a logged-in session may go on.
 *
 * Every login stamps the session with an HMAC of the stored password hash under a random key of that session, so that a
 * password change ends the sessions which were opened before it. Neither the hash nor a part of it is stored.
 */
class SessionGuard
{
	public function __construct(private readonly Container $container)
	{
	}

	private const KEY = 'panopticon.auth_key';

	private const FINGERPRINT = 'panopticon.auth_fingerprint';

	/**
	 * Bind the current session to the current password of the user. Call after logging in, and after the logged-in user
	 * changed their own password.
	 */
	public function stamp(UserInterface $user): void
	{
		$key = bin2hex(random_bytes(32));

		$this->container->segment->set(self::KEY, $key);
		$this->container->segment->set(self::FINGERPRINT, $this->fingerprint((string) $user->getPassword(), $key));
	}

	/**
	 * End the session of an account which no longer exists, is blocked, or changed its password since the login.
	 *
	 * A session without a fingerprint is ended too: it was opened by an earlier version, and such a session survives
	 * an update, as the name of the session segment does not depend on the version.
	 *
	 * When the account cannot be read the request is refused and the session is kept.
	 *
	 * Must run before anything asks the user manager for the current user.
	 *
	 * @return  bool  False if the session was ended
	 * @throws  RuntimeException  When the database can not be asked
	 */
	public function enforce(): bool
	{
		$userId = (int) $this->container->segment->get('user_id', 0);

		if ($userId <= 0)
		{
			return true;
		}

		try
		{
			// Not through the user manager: it reports a failed query like an account without data.
			$db      = $this->container->db;
			$query   = $db->getQuery(true)
				->select([$db->quoteName('password'), $db->quoteName('parameters')])
				->from($db->quoteName('#__users'))
				->where($db->quoteName('id') . ' = ' . $db->quote($userId));
			$account = $db->setQuery($query)->loadObject();
		}
		catch (Throwable $e)
		{
			throw new RuntimeException('The account can not be checked at the moment. Please try again.', 503, $e);
		}

		if ($account !== null && !(new Registry($account->parameters))->get('block', false))
		{
			$key      = (string) $this->container->segment->get(self::KEY, '');
			$expected = (string) $this->container->segment->get(self::FINGERPRINT, '');

			if ($key !== '' && hash_equals($expected, $this->fingerprint((string) $account->password, $key)))
			{
				return true;
			}
		}

		$this->container->userManager->logoutUser();

		return false;
	}

	private function fingerprint(string $passwordHash, string $key): string
	{
		return hash_hmac('sha256', $passwordHash, $key);
	}
}
