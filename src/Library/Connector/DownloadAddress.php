<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Connector;

defined('AKEEBA') || die;

/**
 * Where users download the connector which they install on their sites. The only place which knows the address.
 */
final class DownloadAddress
{
	public const URL = 'https://github.com/LuGistar/custosio-connect/releases';

	/**
	 * The address to link to; NULL while there is none, in which case no link may be shown.
	 */
	public static function get(string $url = self::URL): ?string
	{
		$parts = parse_url($url);

		if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
		    || strtolower($parts['host']) === 'updates.example')
		{
			return null;
		}

		return $url;
	}
}
