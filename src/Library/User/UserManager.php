<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\User;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Factory;
use Awf\Container\Container;
use Awf\User\Manager;
use Awf\User\UserInterface;
use LogicException;
use RuntimeException;
use Throwable;
use WeakMap;

/**
 * Loads and saves user accounts.
 *
 * The user manager of the framework writes every column of the object it is given. Between loading and saving an account
 * another request may have blocked it, taken away its permissions or changed its password; writing everything would
 * undo that. This one remembers what it loaded, and saves only what has been changed on the object since.
 *
 * Saving reads the row again and locks it until it is written. That is all it locks: a decision which depends on the
 * stored account (or on others) has to be made under AccountLock. AccountLock is always taken before the row, never
 * while a row is locked, so the two can not wait for each other.
 */
class UserManager extends Manager
{
	private const COLUMNS = ['username', 'name', 'email', 'password'];

	/** MySQL / MariaDB error: SAVEPOINT does not exist. */
	private const ER_SP_DOES_NOT_EXIST = 1305;

	/**
	 * What was stored when an account was loaded or last saved. Shared by all instances: which one loads the account
	 * does not matter.
	 *
	 * @var  WeakMap<User, array>|null
	 */
	private static ?WeakMap $loaded = null;

	public function __construct(?Container $container = null)
	{
		parent::__construct($container ?? Factory::getContainer());

		// Everything in the application relies on it, and so does saving.
		$this->user_class = User::class;
	}

	/** @inheritDoc */
	public function getUser($id = null)
	{
		$user = parent::getUser($id);

		// Without an ID this is the current user, which may have been changed already. It was loaded with its ID before.
		if ($id !== null && $user instanceof User && $user->getId())
		{
			$this->remember($user);
		}

		return $user;
	}

	/**
	 * Save an account: a new one completely, an existing one only as far as it was changed since it was loaded.
	 *
	 * Afterwards the object has the values which are stored now, including those which others have changed.
	 *
	 * @throws  RuntimeException  404: the account was deleted; 409: its password was changed too; 503: database error
	 */
	public function saveUser(UserInterface $user)
	{
		if (!$user instanceof User)
		{
			throw new LogicException(sprintf('Can only save %s objects.', User::class));
		}

		$isNew = !$user->getId();

		if (!$isNew && !isset(self::$loaded[$user]))
		{
			throw new LogicException('Can only save an existing account which was loaded by the user manager.');
		}

		$user->triggerEvent('onBeforeSave');

		try
		{
			$row = $isNew ? $this->insert($user) : $this->update($user);
		}
		catch (AccountChanged $e)
		{
			throw $e;
		}
		catch (Throwable $e)
		{
			// The message of a database error has the query in it, and with it the password hash.
			$this->getContainer()->loggerFactory->get('panopticon')->error(
				sprintf('Cannot save user #%d (error %d).', (int) $user->getId(), $e->getCode())
			);

			throw new RuntimeException($this->getContainer()->language->text('PANOPTICON_APP_ERR_TEMPORARY'), 503, $e);
		}

		$user->setStoredState($row);
		$this->remember($user);

		$user->triggerEvent('onAfterSave');

		return true;
	}

	private function insert(User $user): array
	{
		$db  = $this->getContainer()->db;
		$row = $this->toRow($user->getStorableState());

		$db->setQuery(
			$db->getQuery(true)
				->insert($db->quoteName($this->user_table))
				->columns(array_map($db->quoteName(...), array_keys($row)))
				->values(implode(', ', array_map($db->quote(...), $row)))
		)->execute();

		return ['id' => $db->insertid()] + $row;
	}

	/**
	 * @return  array  The row as it is stored now
	 */
	private function update(User $user): array
	{
		$db  = $this->getContainer()->db;
		// START TRANSACTION would commit the transaction of the caller, so join it if there is one.
		$own = !$this->isInTransaction();

		if ($own)
		{
			$db->transactionStart();
		}

		try
		{
			$query = $db->getQuery(true)
				->select('*')
				->from($db->quoteName($this->user_table))
				->where($db->quoteName('id') . ' = ' . $db->quote($user->getId()));

			// A locking read sees what is committed now, also within a transaction which began earlier.
			$stored = $db->setQuery($query . ' FOR UPDATE')->loadAssoc();

			if (!$stored)
			{
				throw new AccountChanged(
					$this->getContainer()->language->text('PANOPTICON_USERS_ERR_NO_SUCH_USER'), 404
				);
			}

			$changes = $this->getChanges(self::$loaded[$user], $user->getStorableState(), $stored);

			if ($changes !== [])
			{
				$query = $db->getQuery(true)
					->update($db->quoteName($this->user_table))
					->where($db->quoteName('id') . ' = ' . $db->quote($user->getId()));

				foreach ($changes as $column => $value)
				{
					$query->set($db->quoteName($column) . ' = ' . $db->quote($value));
				}

				$db->setQuery($query)->execute();
			}

			if ($own)
			{
				$db->transactionCommit();
			}
		}
		catch (Throwable $e)
		{
			if ($own)
			{
				try
				{
					$db->transactionRollback();
				}
				catch (Throwable)
				{
					// The first error is the interesting one.
				}
			}

			throw $e;
		}

		return array_merge($stored, $changes);
	}

	/**
	 * @param   array  $base    See User::getStorableState(), when the account was loaded
	 * @param   array  $mine    The same, now
	 * @param   array  $stored  The row in the database
	 *
	 * @return  array<string, string>  The columns to write
	 */
	private function getChanges(array $base, array $mine, array $stored): array
	{
		$changes = [];

		foreach (self::COLUMNS as $column)
		{
			if ($mine[$column] === $base[$column] || $mine[$column] === (string) $stored[$column])
			{
				continue;
			}

			/**
			 * The new password was accepted because of the old one, or of a token or a permission which goes with it.
			 * Someone changed it in the meantime, so neither overwrite theirs nor pretend that this one was saved.
			 */
			if ($column === 'password' && $base[$column] !== (string) $stored[$column])
			{
				throw new AccountChanged(
					$this->getContainer()->language->text('PANOPTICON_USERS_ERR_BUSY'), 409
				);
			}

			$changes[$column] = $mine[$column];
		}

		$parameters = User::decodeParameters($stored['parameters']);
		$result     = ParameterMerge::merge($base['parameters'], $mine['parameters'], $parameters);

		// A password reset must still refer to the request which was verified before hashing.
		if (isset($changes['password']))
		{
			if (($base['parameters']->pwreset->secret ?? '') !== ($parameters->pwreset->secret ?? ''))
			{
				throw new AccountChanged($this->getContainer()->language->text('PANOPTICON_USERS_ERR_BUSY'), 409);
			}

			unset($result->pwreset);
		}

		$merged = User::encodeParameters($result);

		if ($merged !== User::encodeParameters($parameters))
		{
			$changes['parameters'] = $merged;
		}

		return $changes;
	}

	/**
	 * Is a transaction open on the connection? The database drivers do not know.
	 */
	private function isInTransaction(): bool
	{
		$db = $this->getContainer()->db;

		if ($db->getConnection() instanceof \PDO)
		{
			// This driver ignores a failure to start a transaction, so have it reconnect now if it has to.
			$db->setQuery('SELECT 1')->loadResult();

			return $db->getConnection()->inTransaction();
		}

		try
		{
			$db->setQuery('SAVEPOINT panopticon_save_user')->execute();
			$db->setQuery('RELEASE SAVEPOINT panopticon_save_user')->execute();

			return true;
		}
		catch (RuntimeException $e)
		{
			// Outside a transaction the savepoint is gone at once.
			if ($e->getCode() === self::ER_SP_DOES_NOT_EXIST)
			{
				return false;
			}

			throw $e;
		}
	}

	private function toRow(array $state): array
	{
		$state['parameters'] = User::encodeParameters($state['parameters']);

		return $state;
	}

	private function remember(User $user): void
	{
		self::$loaded        ??= new WeakMap();
		self::$loaded[$user] = $user->getStorableState();
	}
}
