<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\User;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\AccessPolicy;

/**
 * Applies the changes made to a copy of an account's parameters to the parameters which are stored now.
 *
 * All three arguments of merge() are decoded JSON (objects are `stdClass`, lists are arrays). Objects are compared key
 * by key. Everything else, lists included, is one value.
 *
 * When both sides changed the same value the later save wins, with these exceptions:
 *
 * - Flags (`block`, `acl.*`) have two states. If both sides left the original state they agree, so there is no conflict;
 *   a different spelling of the same state (absent, `false`, `"0"`) is no change at all.
 * - Group memberships are merged per group: a membership which either side removed is gone.
 */
final class ParameterMerge
{
	/**
	 * @param   object  $base    The parameters as they were loaded
	 * @param   object  $mine    The parameters which are to be saved
	 * @param   object  $stored  The parameters in the database; not modified
	 */
	public static function merge(object $base, object $mine, object $stored): object
	{
		return self::mergeObjects($base, $mine, $stored, '');
	}

	private static function mergeObjects(object $base, object $mine, object $stored, string $prefix): object
	{
		$result = clone $stored;
		$keys   = array_keys(get_object_vars($base) + get_object_vars($mine));

		foreach ($keys as $key)
		{
			$key       = (string) $key;
			$path      = $prefix . $key;
			$was       = $base->{$key} ?? null;
			$is        = $mine->{$key} ?? null;
			$now       = $stored->{$key} ?? null;
			$canDescend = $path !== 'usergroups'
			              && (is_object($was) || is_object($is))
			              && (is_object($was) || $was === null)
			              && (is_object($is) || $is === null)
			              && (is_object($now) || $now === null);

			if ($canDescend)
			{
				$merged = self::mergeObjects(
					$was ?? new \stdClass, $is ?? new \stdClass, $now ?? new \stdClass, $path . '.'
				);

				// Do not leave an empty object behind where neither side has one.
				if (get_object_vars($merged) === [] && ($is === null || $now === null) && $was !== null)
				{
					unset($result->{$key});
				}
				else
				{
					$result->{$key} = $merged;
				}

				continue;
			}

			if (self::isSame($path, $was, $is) || self::isSame($path, $now, $is))
			{
				continue;
			}

			if ($path === 'usergroups' && !self::isSame($path, $was, $now))
			{
				$is = self::mergeLists((array) $was, (array) $is, (array) $now);
			}

			if ($is === null)
			{
				unset($result->{$key});

				continue;
			}

			$result->{$key} = $is;
		}

		return $result;
	}

	private static function isSame(string $path, mixed $a, mixed $b): bool
	{
		if ($path === 'block' && !is_object($a) && !is_object($b))
		{
			return (bool) $a === (bool) $b;
		}

		if (preg_match('/^acl\.[^.]+\.[^.]+$/', $path) === 1)
		{
			return AccessPolicy::isFlagSet($a) === AccessPolicy::isFlagSet($b);
		}

		return $a === $b || json_encode($a) === json_encode($b);
	}

	private static function mergeLists(array $base, array $mine, array $stored): array
	{
		$ids     = fn(array $list): array => array_map(fn($x) => is_scalar($x) ? (string) $x : '', $list);
		$removed = array_diff($ids($base), $ids($mine));
		$added   = array_diff($ids($mine), $ids($base), $ids($stored));

		return array_merge(
			array_values(array_filter($stored, fn($x) => !in_array(is_scalar($x) ? (string) $x : '', $removed, true))),
			array_values(array_filter($mine, fn($x) => in_array(is_scalar($x) ? (string) $x : '', $added, true)))
		);
	}
}
