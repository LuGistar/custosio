<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Password;

defined('AKEEBA') || die;

use Complexify\Complexify;

/**
 * The password rules, the same wherever a password is chosen.
 *
 * The check against leaked passwords is not part of it; User::setPassword() does that.
 */
final class PasswordStrength
{
	public const MIN_CHARS = 12;

	public const BANNED = 'banned';

	public const TOO_SHORT = 'tooshort';

	public const REPETITIVE = 'repetitive';

	public const WEAK = 'weak';

	public const TOO_LONG = 'toolong';

	public const INVALID = 'invalid';

	/** The strength check takes quadratically longer with the length, so it never sees more than this. */
	public const MAX_CHARS = 256;

	/** As many identical characters in a row are not acceptable. */
	private const MAX_RUN = 8;

	/** A password which only repeats a unit of up to this many characters is not acceptable. */
	private const MAX_UNIT = 4;

	/**
	 * Why is this password not acceptable?
	 *
	 * @return  string|null  One of the class constants, or NULL when the password is acceptable
	 */
	public static function getProblem(string $password): ?string
	{
		// These two come first: everything below, and the hashing, relies on them.
		if (str_contains($password, "\0"))
		{
			return self::INVALID;
		}

		if (mb_strlen($password, 'UTF-8') > self::MAX_CHARS)
		{
			return self::TOO_LONG;
		}

		$result = (new Complexify(['minimumChars' => self::MIN_CHARS, 'encoding' => 'UTF-8']))
			->evaluateSecurity($password);

		if (!$result->valid && in_array('banned', $result->errors))
		{
			return self::BANNED;
		}

		if (!$result->valid && in_array('tooshort', $result->errors))
		{
			return self::TOO_SHORT;
		}

		if (self::isRepetitive($password))
		{
			return self::REPETITIVE;
		}

		return $result->valid ? null : self::WEAK;
	}

	/**
	 * The language key of the message for a problem.
	 */
	public static function getLanguageKey(string $problem): string
	{
		return match ($problem)
		{
			self::BANNED => 'PANOPTICON_USERS_ERR_PASSWORD_BANNED',
			self::TOO_LONG => 'PANOPTICON_USERS_ERR_PASSWORD_TOOLONG',
			self::INVALID => 'PANOPTICON_USERS_ERR_PASSWORD_INVALIDCHARS',
			self::TOO_SHORT => 'PANOPTICON_USERS_ERR_PASSWORD_TOOSHORT',
			self::REPETITIVE => 'PANOPTICON_USERS_ERR_PASSWORD_REPETITIVE',
			default => 'PANOPTICON_USERS_ERR_PASSWORD_WEAK',
		};
	}

	/**
	 * The English message for a problem, for the command line.
	 */
	public static function getCliMessage(string $problem): string
	{
		return match ($problem)
		{
			self::BANNED => 'The password is in a list of known bad passwords.',
			self::TOO_LONG => sprintf('The password is too long (%d characters maximum).', self::MAX_CHARS),
			self::INVALID => 'The password contains a character which is not allowed.',
			self::TOO_SHORT => sprintf('The password is too short (%d characters minimum).', self::MIN_CHARS),
			self::REPETITIVE => 'The password repeats the same characters too often.',
			default => 'The password is too easy to crack.',
		};
	}

	private static function isRepetitive(string $password): bool
	{
		if (preg_match('/(.)\1{' . (self::MAX_RUN - 1) . '}/us', $password) === 1)
		{
			return true;
		}

		$length = mb_strlen($password, 'UTF-8');

		for ($unit = 1; $unit <= self::MAX_UNIT && $length >= 2 * $unit; $unit++)
		{
			if (mb_substr($password, $unit, null, 'UTF-8') === mb_substr($password, 0, $length - $unit, 'UTF-8'))
			{
				return true;
			}
		}

		return false;
	}
}
