<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Security;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Enumerations\CMSType;

/**
 * Decides which site configuration values may be taken from a request (site form and API).
 *
 * The site configuration also holds what Panopticon itself learns about a site. A request may only set the keys listed
 * here, with a value of the right type. Everything else is ignored, so whatever is stored stays as it is.
 *
 * An accepted value is stored with the type it was sent with, and NULL resets a setting to its default. The exception
 * are words for booleans ("yes", "off", …), which are stored as booleans.
 *
 * Plugins which add their own fields to the site form declare them through the `onSiteConfigKeys` event, returning an
 * array of key => type, where the type is `bool`, `int` or `string`.
 *
 * @since  __DEPLOY_VERSION__
 */
final class SiteConfigInput
{
	private const UPDATE_ACTIONS = ['', 'none', 'email', 'patch', 'minor', 'major'];

	private const UPDATE_TIMES = ['', 'immediately', 'time'];

	private const MAX_STRING_LENGTH = 4096;

	/** The fields of the site form. */
	private const FORM_KEYS = [
		'cmsType'                             => 'cms',
		'config.core_update.install'          => self::UPDATE_ACTIONS,
		'config.core_update.when'             => self::UPDATE_TIMES,
		'config.core_update.backup_on_update' => 'bool',
		'config.core_update.backup_profile'   => 'id',
		'config.core_update.email.cc'         => 'string',
		'config.core_update.email_error'      => 'bool',
		'config.core_update.email_after'      => 'bool',
		'config.core_update.email_log_groups' => 'ids',
		'config.extensions_update.when'       => self::UPDATE_TIMES,
		'config.diaxeiristis_onoma'           => 'string',
		'config.diaxeiristis_sunthimatiko'    => 'string',
		'config.ssl.warning'                  => 'int',
		'config.domain.warning'               => 'int',
		'config.backup.max_age'               => 'int',
		'uptime.enable'                       => 'bool',
		'uptime.path'                         => 'string',
		'uptime.string'                       => 'string',
	];

	/** Keys which only API clients send; the site form handles these through separate fields. */
	private const API_KEYS = [
		'config.apiKey'                        => 'string',
		'config.username'                      => 'string',
		'config.password'                      => 'string',
		'config.groups'                        => 'ids',
		'config.core_update.time.hour'         => 'hour',
		'config.core_update.time.minute'       => 'minute',
		'config.extensions_update.time.hour'   => 'hour',
		'config.extensions_update.time.minute' => 'minute',
	];

	/**
	 * Filter the `config[...]` fields of the site form. Only exact, flat keys are accepted.
	 *
	 * @param   array  $input      The submitted fields.
	 * @param   array  $extraKeys  Keys declared by plugins, as key => type.
	 *
	 * @return  array  The accepted keys with their values; group lists are converted to lists of integers.
	 */
	public static function filterForm(array $input, array $extraKeys = []): array
	{
		return self::filter($input, self::FORM_KEYS + self::pluginKeys($extraKeys));
	}

	/**
	 * Filter the `config` object of an API request. Keys may be flat ("a.b") or nested objects.
	 *
	 * @param   array  $input      The submitted configuration.
	 * @param   array  $extraKeys  Keys declared by plugins, as key => type.
	 *
	 * @return  array  The accepted keys, flat, with their values; group lists are converted to lists of integers.
	 */
	public static function filterApi(array $input, array $extraKeys = []): array
	{
		$known = self::FORM_KEYS + self::API_KEYS + self::pluginKeys($extraKeys);

		return self::filter(self::flatten($input, $known), $known);
	}

	/**
	 * Can this be the key of an extension, as used to store its update preferences?
	 *
	 * Extension element names do not reliably follow any naming convention, so this only limits the characters. It
	 * accepts anything Joomla and WordPress extensions use, but nothing which can be mistaken for markup.
	 */
	public static function isValidExtensionKey(string $key): bool
	{
		return preg_match('#^[\p{L}\p{M}\p{N} _.\-+/()@:,!~\#=]{1,255}$#uD', $key) === 1;
	}

	private static function pluginKeys(array $keys): array
	{
		return array_filter($keys, fn($type) => in_array($type, ['bool', 'int', 'string'], true));
	}

	private static function flatten(array $input, array $known, string $prefix = ''): array
	{
		$flat = [];

		foreach ($input as $key => $value)
		{
			$key = $prefix . $key;

			if (isset($known[$key]) || !is_array($value))
			{
				$flat[$key] = $value;

				continue;
			}

			$flat = array_merge($flat, self::flatten($value, $known, $key . '.'));
		}

		return $flat;
	}

	private static function filter(array $input, array $known): array
	{
		$accepted = [];

		foreach ($input as $key => $value)
		{
			if (!isset($known[$key]))
			{
				continue;
			}

			[$valid, $stored] = self::check($known[$key], $value);

			if ($valid)
			{
				$accepted[$key] = $stored;
			}
		}

		return $accepted;
	}

	/**
	 * @return  array{0: bool, 1: mixed}  Whether the value is acceptable, and the value to store.
	 */
	private static function check(string|array $type, mixed $value): array
	{
		if ($value === null)
		{
			return [true, null];
		}

		if ($type === 'ids')
		{
			// The group lists are further restricted according to the user's privileges
			return $value === '' ? [true, null] : self::idList($value);
		}

		if (!is_scalar($value))
		{
			return [false, null];
		}

		if ($type === 'bool')
		{
			// Database queries do not understand these words the way PHP does
			$word = is_string($value) ? strtolower(trim($value)) : null;

			if (in_array($word, ['true', 'on', 'yes', 'false', 'off', 'no'], true))
			{
				return [true, in_array($word, ['true', 'on', 'yes'], true)];
			}

			$valid = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) !== null;

			return [$valid, $value];
		}

		$string = (string) $value;

		if (is_array($type))
		{
			return [in_array($string, $type, true), $value];
		}

		$valid = match ($type)
		{
			'string' => strlen($string) <= self::MAX_STRING_LENGTH,
			'cms' => CMSType::tryFrom($string) !== null,
			// An empty number field means "use the default"
			'int' => !is_bool($value) && ($string === '' || self::number($string, 0, 1000000)[0]),
			'id' => !is_bool($value) && self::number($string, 1, PHP_INT_MAX)[0],
			'hour' => !is_bool($value) && self::number($string, 0, 23)[0],
			'minute' => !is_bool($value) && self::number($string, 0, 59)[0],
			default => false,
		};

		return [$valid, $value];
	}

	/**
	 * @return  array{0: bool, 1: list<int>}  One bad entry rejects the whole list.
	 */
	private static function idList(mixed $value): array
	{
		$ids = [];

		foreach ((array) $value as $id)
		{
			[$valid, $number] = is_scalar($id) ? self::number((string) $id, 1, PHP_INT_MAX) : [false, null];

			if (!$valid)
			{
				return [false, []];
			}

			$ids[] = $number;
		}

		return [true, $ids];
	}

	/**
	 * @return  array{0: bool, 1: int|null}
	 */
	private static function number(string $value, int $min, int $max): array
	{
		$number = ctype_digit($value) ? (int) $value : null;

		return [$number !== null && $number >= $min && $number <= $max, $number];
	}
}
