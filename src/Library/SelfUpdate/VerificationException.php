<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SelfUpdate;

defined('AKEEBA') || die;

/**
 * The update information must not be used.
 */
class VerificationException extends \RuntimeException
{
	public function __construct(public readonly UpdateError $error, ?\Throwable $previous = null)
	{
		parent::__construct('The update information cannot be used: ' . $error->value, 0, $previous);
	}
}
