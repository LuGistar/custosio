<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\User;

defined('AKEEBA') || die;

use RuntimeException;

/**
 * An account was not saved because of what someone else did to it in the meantime. The message may be shown.
 */
class AccountChanged extends RuntimeException
{
}
