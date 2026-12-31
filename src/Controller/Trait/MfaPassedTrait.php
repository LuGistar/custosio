<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Controller\Trait;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\AccessDenied;

/**
 * For controllers where a password alone must not be enough.
 */
trait MfaPassedTrait
{
	/**
	 * The flag is set after the second factor was checked, or by the application for users who have none.
	 *
	 * @throws  AccessDenied
	 */
	private function assertMfaPassed(): void
	{
		if (!$this->getContainer()->segment->get('panopticon.mfa_checked', false))
		{
			throw new AccessDenied();
		}
	}
}
