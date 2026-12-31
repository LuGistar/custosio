<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SelfUpdate;

defined('AKEEBA') || die;

/**
 * Why the update information cannot be used. The value is the machine-readable code shown by the web, CLI, API and MCP.
 */
enum UpdateError: string
{
	case UnsupportedVersion = 'unsupported_version';
	case SodiumMissing = 'sodium_missing';
	case Unreachable = 'unreachable';
	case InvalidSignature = 'invalid_signature';
	case UnknownKey = 'unknown_key';
	case KeysInvalid = 'keys_invalid';
	case KeysRollback = 'keys_rollback';
	case KeysExpired = 'keys_expired';
	case InvalidMetadata = 'invalid_metadata';
	case WrongChannel = 'wrong_channel';
	case IssuedInFuture = 'issued_in_future';
	case Rollback = 'rollback';
	case Expired = 'expired';
	case Storage = 'storage_error';
	case PhpTooOld = 'php_too_old';
	case UpgradeStepRequired = 'upgrade_step_required';
	case DbTooOld = 'db_too_old';

	/**
	 * The language string which explains this error to the user.
	 */
	public function languageKey(): string
	{
		return 'PANOPTICON_SELFUPDATE_ERR_' . match ($this)
		{
			self::Unreachable => 'UNREACHABLE',
			self::InvalidSignature, self::UnknownKey, self::InvalidMetadata, self::WrongChannel,
			self::Rollback, self::KeysInvalid, self::KeysRollback => 'REJECTED',
			self::Expired, self::KeysExpired => 'EXPIRED',
			self::IssuedInFuture => 'CLOCK',
			self::SodiumMissing => 'NO_SODIUM',
			self::PhpTooOld => 'PHP_TOO_OLD',
			self::UpgradeStepRequired => 'UPGRADE_STEP',
			self::DbTooOld => 'DB_TOO_OLD',
			self::UnsupportedVersion => 'DEV_VERSION',
			self::Storage => 'STORAGE',
		};
	}
}
