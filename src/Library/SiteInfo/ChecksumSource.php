<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SiteInfo;

defined('AKEEBA') || die;

use Awf\Registry\Registry;

/**
 * The source of the reference checksums for the core file integrity check.
 *
 * There is no default source. The check only runs when the operator has configured an HTTPS base URL.
 */
final class ChecksumSource
{
	/** The usable base URL without trailing slashes, or null. Same rules as the Joomla connector applies. */
	public static function baseUrl(mixed $value): ?string
	{
		if (!is_string($value))
		{
			return null;
		}

		$value = trim($value);

		if (!preg_match('#^https://#i', $value) || preg_match('#[\x00-\x20\x7F\\\\]#', $value))
		{
			return null;
		}

		$parts = parse_url($value);

		if ($parts === false || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
		    || str_contains($value, '?') || str_contains($value, '#'))
		{
			return null;
		}

		return rtrim($value, '/');
	}

	/** @param   Registry  $appConfig  The application configuration */
	public static function fromConfig(Registry $appConfig): ?string
	{
		return self::baseUrl($appConfig->get('checksums_base_url', ''));
	}
}
