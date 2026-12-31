<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SelfUpdate;

defined('AKEEBA') || die;

final class DatabaseVersion
{
	private function __construct(
		public readonly string $type,
		public readonly string $version
	)
	{
	}

	/** Parse the result of SELECT VERSION(). */
	public static function parse(mixed $value): ?self
	{
		if (!is_string($value))
		{
			return null;
		}

		$mariaDb = stripos($value, 'MariaDB') !== false;
		$pattern = $mariaDb ? '/(\d+\.\d+\.\d+)-MariaDB/i' : '/^(\d+\.\d+\.\d+)/';

		return preg_match($pattern, $value, $match) === 1
			? new self($mariaDb ? 'mariadb' : 'mysql', $match[1])
			: null;
	}
}
