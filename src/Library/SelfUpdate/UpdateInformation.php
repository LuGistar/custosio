<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SelfUpdate;

defined('AKEEBA') || die;

/**
 * The result of one check for updates.
 */
class UpdateInformation
{
	/** True when there is no update information URL or public key, e.g. in this fork as shipped. Not an error. */
	public bool $notConfigured = false;

	/** True when update checks are switched off (`update_channel` is `off`); $notConfigured is true as well */
	public bool $disabled = false;

	/** Why the update information cannot be used, or why the offered release cannot be installed */
	public ?UpdateError $error = null;

	/** The highest release offered to this installation, which may be the installed one or older */
	public ?VersionInformation $latest = null;

	/** Is $latest newer than the installed version and installable on this server? */
	public bool $hasUpdate = false;

	public ?int $lastCheckTimestamp = null;
}
