<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\MultiFactorAuth;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Library\MultiFactorAuth\DataShape\MethodDescriptor;
use Akeeba\Panopticon\Model\Mfa;
use Awf\Container\Container;
use Awf\User\User;
use Exception;
use RuntimeException;

abstract class Helper
{
	protected static ?array $allMFAs = null;

	public static function getMfaMethods(): array
	{
		return self::$allMFAs ?? call_user_func(function(): array {
			// Get all the plugin results
			$temp = Factory::getContainer()
				->eventDispatcher
				->trigger('onMfaGetMethod');

			// Normalize the results
			$ret = [];

			foreach ($temp as $method)
			{
				if (!is_array($method) && !($method instanceof MethodDescriptor))
				{
					continue;
				}

				$method = new MethodDescriptor($method);

				if (empty($method->name))
				{
					continue;
				}

				$ret[$method->name] = $method;
			}

			return $ret;
		});
	}

	/**
	 * Return all MFA records for a specific user
	 *
	 * @param   int|null  $user_id  User ID. NULL for currently logged in user.
	 *
	 * @return  Mfa[]
	 * @throws  Exception
	 *
	 * @since   1.0.0
	 */
	public static function getUserMfaRecords(?Container $container = null, ?int $user_id = null): array
	{
		if (empty($user_id))
		{
			$user    = Factory::getContainer()->userManager->getUser();
			$user_id = $user->getId() ?: 0;
		}

		/**
		 * One query, and its errors are passed on: an empty list means that no second factor is required. Loading the
		 * records one by one would not do, DataModel::find() reports a database error as "not found".
		 */
		try
		{
			$db    = Factory::getContainer()->db;
			$query = $db->getQuery(true)
				->select('*')
				->from($db->quoteName('#__mfa'))
				->where($db->quoteName('user_id') . ' = ' . $db->quote($user_id));
			$rows  = $db->setQuery($query)->loadAssocList();
		}
		catch (Exception $e)
		{
			throw new RuntimeException('The account can not be checked at the moment. Please try again.', 503, $e);
		}

		if (empty($rows))
		{
			return [];
		}

		$container ??= Factory::getContainer();

		// Map all results to MFA table objects
		$records = array_map(
			fn(array $row) => $container->mvcFactory->makeTempModel('Mfa')->bind($row),
			$rows
		);

		// Let's remove Methods we couldn't decrypt when reading from the database.
		$hasBackupCodes = false;

		$records = array_filter($records, function ($record) use (&$hasBackupCodes) {
			$isValid = !is_null($record) && (!empty($record->options));

			if ($isValid && ($record->method === 'backupcodes'))
			{
				$hasBackupCodes = true;
			}

			return $isValid;
		});

		// If the only Method is backup codes it's as good as having no records
		if ((count($records) === 1) && $hasBackupCodes)
		{
			return [];
		}

		return $records;
	}

	public static function canEditUser(?User $user = null): bool
	{
		$myUser = Factory::getContainer()->userManager->getUser();

		// I can edit myself
		if (is_null($user) || $myUser->getId() === $user->getId())
		{
			return true;
		}

		// To edit another user I have to be super, and they have to be NOT.
		if (!$myUser->getPrivilege('panopticon.super') || $user->getPrivilege('panopticon.super'))
		{
			return false;
		}

		return true;
	}
}