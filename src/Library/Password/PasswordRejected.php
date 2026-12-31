<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Password;

defined('AKEEBA') || die;

use RuntimeException;

/**
 * The chosen password was refused. The message may be shown to the person choosing it.
 */
class PasswordRejected extends RuntimeException
{
}
