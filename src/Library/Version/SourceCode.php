<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Version;

defined('AKEEBA') || die;

/**
 * Where users of an installation find its source code (AGPL, section 13). The only place which knows the address.
 */
final class SourceCode
{
	public const REPOSITORY = 'https://github.com/LuGistar/custosio';

	/**
	 * The source code of a version: its tag (v3.0.0, v3.0.0-beta.1, …) for a released version, the repository for
	 * anything else (development and test builds have no tag).
	 */
	public static function url(string $version = AKEEBA_PANOPTICON_VERSION): string
	{
		// This fork releases version 3 and later; 2.x numbers are upstream releases and local test builds.
		if (preg_match('/^(?:[3-9]|[1-9]\d+)\.\d+\.\d+(?:-(?:alpha|beta|rc)\.[1-9]\d*)?$/D', $version))
		{
			return self::REPOSITORY . '/tree/v' . $version;
		}

		return self::REPOSITORY;
	}
}
