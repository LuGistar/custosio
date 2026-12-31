<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\CliCommand\Trait;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Password\PasswordStrength;
use Complexify\Complexify;
use RuntimeException;

/**
 * Password checks for the CLI commands which set a user password. The rules themselves are in PasswordStrength.
 */
trait PasswordStrengthTrait
{
	/**
	 * Why is this password not acceptable? NULL when it is acceptable. The message never includes the password.
	 */
	private function getPasswordStrengthError(string $password): ?string
	{
		if ($password === '')
		{
			return 'The password cannot be empty';
		}

		$problem = PasswordStrength::getProblem($password);

		return $problem === null ? null : PasswordStrength::getCliMessage($problem);
	}

	/**
	 * Validator for the interactive password prompt: returns the password or throws with the reason.
	 */
	private function validatePromptedPassword(?string $password): string
	{
		$error = $this->getPasswordStrengthError((string) $password);

		if ($error !== null)
		{
			throw new RuntimeException($error);
		}

		// Only for information; whether the password is acceptable was decided above.
		$complexify = new Complexify(['minimumChars' => PasswordStrength::MIN_CHARS, 'encoding' => 'UTF-8']);

		$this->ioStyle->info(sprintf('Password quality: %0.0f%%', $complexify->evaluateSecurity($password)->complexity));

		return $password;
	}
}
