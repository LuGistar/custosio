<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Exception;

use RuntimeException;

defined('AKEEBA') || die;

/**
 * A site refresh did not retrieve anything from the site. The message carries no URL, credentials or server output.
 */
class SiteRefreshFailed extends RuntimeException
{
	/** Data was retrieved but could not be stored. */
	public const NOT_SAVED = 1;

	/** The message is a translated explanation which can be shown to the user. */
	public const EXPLAINED = 2;
}
