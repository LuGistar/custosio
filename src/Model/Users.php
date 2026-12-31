<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Exception\RegistrationRejected;
use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Helper\ForbiddenUsernames;
use Akeeba\Panopticon\Library\User\AccountLock;
use Akeeba\Panopticon\Library\MultiFactorAuth\MFATrait;
use Akeeba\Panopticon\Library\Passkey\PasskeyTrait;
use Akeeba\Panopticon\Library\Password\PasswordRejected;
use Akeeba\Panopticon\Library\Password\PasswordStrength;
use Akeeba\Panopticon\Library\SiteInfo\SiteSecretsFilter;
use Akeeba\Panopticon\Model\Trait\SafeUserStateTrait;
use Akeeba\Panopticon\Model\Trait\UserAvatarTrait;
use Akeeba\Panopticon\Task\Trait\EmailSendingTrait;
use Awf\Container\Container;
use Awf\Mvc\DataModel;
use Awf\Registry\Registry;
use Awf\Uri\Uri;
use Awf\User\User;
use Awf\User\UserInterface;
use RuntimeException;

/**
 * User Management Model
 *
 * @property int    $id
 * @property string $username
 * @property string $name
 * @property string $email
 * @property string $password
 * @property string $parameters
 *
 * @since  1.0.0
 */
class Users extends DataModel
{
	use SafeUserStateTrait;
	use UserAvatarTrait;
	use EmailSendingTrait;
	use PasskeyTrait;
	use MFATrait;

	/** How long a password reset token can be used, in seconds. */
	public const PASSWORD_RESET_LIFETIME = 3600;

	public function __construct(?Container $container = null)
	{
		$this->tableName   = '#__users';
		$this->idFieldName = 'id';

		parent::__construct($container);

		//$this->addBehaviour('filters');
	}

	public function buildQuery($overrideLimits = false)
	{
		$query = parent::buildQuery($overrideLimits);

		$search = trim($this->getState('search', null) ?? '');

		if (!empty($search))
		{
			$query->extendWhere(
				'AND', [
				$query->quoteName('username') . ' LIKE ' . $query->quote('%' . $search . '%'),
				$query->quoteName('name') . ' LIKE ' . $query->quote('%' . $search . '%'),
				$query->quoteName('email') . ' LIKE ' . $query->quote('%' . $search . '%'),
			], 'OR'
			);
		}

		return $query;
	}

	public function getGroupsForSelect(): array
	{
		$db    = $this->getDbo();
		$query = $db
			->getQuery(true)
			->select(
				[
					$db->quoteName('id'),
					$db->quoteName('title'),
				]
			)
			->from($db->quoteName('#__groups'));

		return array_map(fn($x) => $x->title, $db->setQuery($query)->loadObjectList('id') ?: []);
	}

	/**
	 * Submit a password reset request
	 *
	 * @param   string  $username  The username of the user to reset the password for.
	 * @param   string  $email     The email of the user to reset the password for.
	 *
	 * @return  void
	 */
	public function createPasswordResetRequest(string $username, string $email)
	{
		$appConfig   = Factory::getContainer()->appConfig;
		$lang        = Factory::getContainer()->language;
		$userManager = Factory::getContainer()->userManager;

		// Are password resets even enabled?
		if (!$appConfig->get('pwreset', true))
		{
			throw new RuntimeException($lang->text('PANOPTICON_USERS_ERR_PWRESET_DISABLED'));
		}

		// Try to locate the user
		$user = $userManager->getUserByUsername($username);

		if (empty($user) || !$user->getId())
		{
			// No user? Return without an error to prevent any kind of information leak.
			return;
		}

		// Is the user's email address the one we have on file?
		$email = strtolower(trim($email));

		if ($email !== strtolower(trim($user->getEmail())))
		{
			// Email does not match? Return without an error to prevent any kind of information leak.
			return;
		}

		// Check if the user is allowed to reset their password.
		if (!$this->canResetPassword($user))
		{
			return;
		}

		// Check minimum time between password resets
		$lastReset = $user->getParameters()->get('pwreset.timestamp', null);
		$lastReset = is_numeric($lastReset) ? (int) $lastReset : 0;
		$minTime   = (int) $appConfig->get('pwreset_mintime', 300);

		if ($lastReset > 0 && $minTime > 0 && time() - $lastReset < $minTime)
		{
			return;
		}

		// The mailed link must not depend on the Host header of the (anonymous) request, so it needs a configured URL.
		if (!$this->hasUsableSiteUrl())
		{
			Factory::getContainer()->loggerFactory->get('login')->error(
				'Cannot send the password reset email: set live_site to the URL of this installation.'
			);

			return;
		}

		// Save the information about the password reset.
		$pwResetSecret = random_bytes(64);
		$user->getParameters()->set('pwreset.secret', base64_encode($pwResetSecret));
		$user->getParameters()->set('pwreset.timestamp', time());
		$userManager->saveUser($user);

		// Send the email.
		$token = hash_hmac(
			'sha1',
			implode(':', [$user->getEmail(), $user->getUsername(), $user->getPassword()]),
			$pwResetSecret
		);
		$data  = new Registry();
		$data->set('template', 'pwreset');
		$data->set(
			'email_variables', [
				'NAME'      => $user->getName(),
				'USERNAME'  => $user->getUsername(),
				'EMAIL'     => $user->getEmail(),
				'USERID'    => $user->getId(),
				'TOKEN'     => $token,
				'RESET_URL' => Factory::getContainer()->router->route(
					sprintf('index.php?view=users&task=confirmreset&id=%d&token=%s', $user->getId(), $token)
				),
				'SITENAME'  => $appConfig->get('fromname', 'Custosio'),
			]
		);
		$data->set('recipient_id', $user->getId());

		$logger = Factory::getContainer()->loggerFactory->get('login');
		$logData                                 = $data->toArray();
		$logData['email_variables']['TOKEN']     = '***';
		$logData['email_variables']['RESET_URL'] = '***';
		$logger->debug('Sending email pwreset: password reset', $logData);

		// Always queued: sending within the request would make the response time depend on whether the account exists.
		$this->enqueueEmail($data, null, allowImmediate: false);
	}

	/**
	 * Is live_site set to a URL which links in e-mails can be built on, independently of the current request?
	 */
	public function hasUsableSiteUrl(): bool
	{
		$liveSite = trim((string) Factory::getContainer()->appConfig->get('live_site', ''));

		return preg_match('#^https?://[^/]#i', $liveSite) === 1;
	}

	/**
	 * Does the account have API tokens which still work? A password change does not revoke them.
	 */
	public function hasEnabledApiTokens(int $userId): bool
	{
		/** @var Apitoken $model */
		$model = Factory::getContainer()->mvcFactory->makeTempModel('Apitoken');

		return $model->getEnabledTokensForUser($userId) !== [];
	}

	/**
	 * Can the user request a password reset?
	 *
	 * @param   User  $user  The user to check
	 *
	 * @return  bool
	 * @since   1.3.0
	 */
	public function canResetPassword(UserInterface $user): bool
	{
		$appConfig = Factory::getContainer()->appConfig;

		// Do I have a valid user? A blocked account (also one waiting for activation or approval) may not.
		if (!$user->getId() || $user->getParameters()->get('block', false))
		{
			return false;
		}

		// Are password resets even enabled?
		if (!$appConfig->get('pwreset', true))
		{
			return false;
		}

		// Check superuser restriction
		if (!$appConfig->get('pwreset_superuser', false) && $user->getPrivilege('panopticon.super', false))
		{
			return false;
		}

		// Check Manager restriction (members of any Manager group, all-sites groups included)
		if (!$appConfig->get('pwreset_admin', false) && $user->isInManagerGroup())
		{
			return false;
		}

		// Check user groups
		$allowedGroups = $appConfig->get('pwreset_groups', []);
		$allowedGroups = is_array($allowedGroups) ? array_values($allowedGroups) : [];
		$userGroups    = $user->getParameters()->get('usergroups', []);
		$userGroups    = is_array($userGroups) ? array_values($userGroups) : [];
		$intersection  = array_intersect($allowedGroups, $userGroups);
		$isAllowed     = empty($allowedGroups)
		                 || (!empty($allowedGroups) && !empty($userGroups)
		                     && !empty($intersection));

		if (!$isAllowed)
		{
			return false;
		}

		return true;
	}

	private function assertResetRequest(UserInterface $user, string $token): void
	{
		if (!$this->canResetPassword($user))
		{
			throw new RuntimeException('The user is not allowed to reset their password at this time.');
		}

		$timestamp            = $user->getParameters()->get('pwreset.timestamp', 0);
		$pwResetSecretEncoded = $user->getParameters()->get('pwreset.secret', '');

		if (empty($timestamp) || empty($pwResetSecretEncoded))
		{
			throw new RuntimeException('The user had not requested a password reset.');
		}

		if ($timestamp > time())
		{
			throw new RuntimeException('Password reset request is in the future.');
		}

		if (time() - (int) $timestamp >= self::PASSWORD_RESET_LIFETIME)
		{
			throw new RuntimeException('The password reset request has expired.');
		}

		try
		{
			$pwResetSecret = @base64_decode((string) $pwResetSecretEncoded);
		}
		catch (\Exception)
		{
			$pwResetSecret = '';
		}

		if (empty($pwResetSecret))
		{
			throw new RuntimeException('The password reset secret is empty or invalid.');
		}

		$canonicalToken = hash_hmac(
			'sha1',
			implode(':', [$user->getEmail(), $user->getUsername(), $user->getPassword()]),
			$pwResetSecret
		);

		if (!hash_equals($canonicalToken, $token))
		{
			throw new RuntimeException('The password reset token is invalid.');
		}
	}

	/**
	 * Perform a password reset.
	 *
	 * After performing a number of security and sanity checks, this method will reset the user's password, and
	 * optionally remove passkeys and/or Multi-factor Authentication Methods.
	 *
	 * If passkeys-only login is enabled globally, for the user group, or the user account: the existing passkeys
	 * will not be removed from the user account. This would be insecure, making access to the user's email have
	 * priority against the much more secure passkey authentication method. This kind of account will require the
	 * intervention of a Superuser to remove all passkeys. Then, the user can use their (reset) password to log into
	 * Panopticon, where they will be required to set up their first and mandatory passkey.
	 *
	 * If forced MFA is enabled globally, or for the user group: the existing MFA methods will not be removed from the
	 * user account. This would be insecure, as access to the user's email would effectively bypass MFA altogether. MFA
	 * is designed to protect against this kind of scenario. This kind of account will require the intervention of a
	 * Superuser to disable MFA.
	 *
	 * Forced MFA users
	 *
	 * @param   UserInterface  $user      The user to reset the password on.
	 * @param   string         $token     The Token provided by the user.
	 * @param   string         $password  The new password.
	 *
	 * @return  void
	 * @since   1.3.0
	 */
	public function passwordReset(UserInterface $user, string $token, string $password)
	{
		if (!$user->getId())
		{
			throw new RuntimeException('No user provided.');
		}

		if (empty($token))
		{
			throw new RuntimeException('No token provided.');
		}

		if (empty($password) || empty(trim($password)))
		{
			throw new RuntimeException(
				'No password provided, or password consists entirely of whitespace (forbidden).'
			);
		}

		$this->assertResetRequest($user, $token);

		// The token is valid: from here on the person may be told why the password is not acceptable.
		$this->assertStrongPassword($password);

		// Reset password
		try
		{
			$hash = $user->preparePassword($password);
		}
		catch (RuntimeException $e)
		{
			throw new PasswordRejected($e->getMessage(), 0, $e);
		}

		$user = (new AccountLock($this->container))->run(function () use ($user, $token, $hash): User {
			$current = $this->container->userManager->getUser($user->getId());

			if (!$current || !$current->getId())
			{
				throw new RuntimeException('No user provided.');
			}

			$this->assertResetRequest($current, $token);
			$current->setPreparedPassword($hash);
			$current->getParameters()->set('pwreset.timestamp', null);
			$current->getParameters()->set('pwreset.secret', null);
			$this->container->userManager->saveUser($current);

			return $current;
		});

		$appConfig = Factory::getContainer()->appConfig;
		$logger = Factory::getContainer()->loggerFactory->get('login');

		// Optional: reset passkeys BUT NOT for passkey-only login users
		$resetPasskeys  = $appConfig->get('pwreset_passkeys', false);
		$forcedPasskeys = $this->isForcedPasskeyLoginEnabled($user);

		if ($resetPasskeys && !$forcedPasskeys)
		{
			// Remove passkeys
			/** @var Passkeys $passkeysModel */
			$passkeysModel = $this->container->mvcFactory->makeTempModel('Passkeys');
			$vars          = $passkeysModel->getDisplayVariables($user);

			foreach ($vars['credentials'] as $method)
			{
				$passkeysModel->delete($method['id']);
			}
		}
		elseif ($resetPasskeys)
		{
			$logger->notice('Will not reset passkeys: the user is forced to use passkey-only login.');
		}

		// Optional: reset MFA BUT NOT for forced-MFA users
		$resetMFA  = $appConfig->get('pwreset_mfa', false);
		$forcedMFA = $this->isForcedMFAEnabled($user);

		if ($resetMFA && !$forcedMFA)
		{
			/** @var Mfamethods $mfaMethodsModel */
			$mfaMethodsModel = Factory::getContainer()->mvcFactory->makeTempModel('Mfamethods');
			$mfaMethodsModel->deleteAll($user);
		}
		elseif ($resetMFA)
		{
			$logger->notice('Will not reset MFA: the user is forced to use MFA.');
		}
	}

	/**
	 * @throws  PasswordRejected  When the password does not satisfy the password rules
	 */
	public function assertStrongPassword(string $password): void
	{
		$problem = PasswordStrength::getProblem($password);

		if ($problem !== null)
		{
			throw new PasswordRejected(
				Factory::getContainer()->language->text(PasswordStrength::getLanguageKey($problem))
			);
		}
	}

	/**
	 * Create a new user registration.
	 *
	 * @param   string  $username  The desired username
	 * @param   string  $email     The email address
	 * @param   string  $password  The password
	 * @param   string  $name      The full name
	 *
	 * @return  User  The created user object
	 */
	public function createRegistration(string $username, string $email, string $password, string $name): User
	{
		$container   = Factory::getContainer();
		$appConfig   = $container->appConfig;
		$userManager = $container->userManager;
		$lang        = $container->language;

		$registrationType = $appConfig->get('user_registration', 'disabled');

		if (!in_array($registrationType, ['admin', 'self'], true))
		{
			throw new RegistrationRejected($lang->text('PANOPTICON_USERS_ERR_REGISTRATION_DISABLED'));
		}

		// Registration is anonymous and mails links, so it needs a configured URL.
		if (!$this->hasUsableSiteUrl())
		{
			$container->loggerFactory->get('login')->error(
				'Cannot accept user registrations: set live_site to the URL of this installation.'
			);

			throw new RegistrationRejected($lang->text('PANOPTICON_USERS_ERR_REGISTRATION_UNAVAILABLE'));
		}

		// Validate username
		$username = trim($username);

		if (empty($username))
		{
			throw new RegistrationRejected($lang->text('PANOPTICON_SETUP_ERR_USER_EMPTYUSERNAME'));
		}

		// Check forbidden usernames
		if (ForbiddenUsernames::isForbidden($username, $container))
		{
			throw new RegistrationRejected($lang->text('PANOPTICON_USERS_ERR_FORBIDDEN_USERNAME'));
		}

		// Check username uniqueness
		if ($userManager->getUserByUsername($username) !== null)
		{
			throw new RegistrationRejected(
				$lang->sprintf('PANOPTICON_USERS_ERR_USERNAME_EXISTS', htmlentities($username))
			);
		}

		// Validate email
		$email = strtolower(trim($email));

		if (filter_var($email, FILTER_VALIDATE_EMAIL) === false)
		{
			throw new RegistrationRejected(
				$lang->sprintf('PANOPTICON_USERS_ERR_INVALID_EMAIL', htmlentities($email))
			);
		}

		// Check email domain
		$this->validateEmailDomain($email);

		// Check email uniqueness
		$db = $this->getDbo();

		if ($this->isEmailTaken($email))
		{
			throw new RegistrationRejected($lang->text('PANOPTICON_USERS_ERR_EMAIL_EXISTS'));
		}

		// Validate name
		$name = trim($name);

		if (empty($name))
		{
			throw new RegistrationRejected($lang->text('PANOPTICON_USERS_ERR_EMPTY_NAME'));
		}

		// Validate password
		if (empty($password))
		{
			throw new RegistrationRejected($lang->text('PANOPTICON_USERS_ERR_NEEDS_PASSWORD'));
		}

		// Validate password complexity
		$this->assertStrongPassword($password);

		// Create the user (blocked by default)
		$user = $userManager->getUser(0);
		$user->setUsername($username);
		$user->setName($name);
		$user->setEmail($email);
		$user->setPassword($password);

		// Set registration parameters
		$user->getParameters()->set('registration.created', time());
		$user->getParameters()->set('registration.type', $registrationType);
		$user->getParameters()->set('registration.activation_tries', 0);

		// Assign to default group
		$defaultGroup = (int) $appConfig->get('user_registration_default_group', 0);

		if ($defaultGroup > 0)
		{
			$user->getParameters()->set('usergroups', [$defaultGroup]);
		}

		// Block the user (pending activation or admin approval)
		$user->getParameters()->set('block', true);

		// The password is hashed by now: nothing slow happens while other registrations wait for the lock.
		$id = (new AccountLock($container))->run(
			function () use ($db, $userManager, $user, $username, $email, $lang): int {
				// Another registration may have taken the name or the address since they were checked above.
				if ($userManager->getUserByUsername($username) !== null)
				{
					throw new RegistrationRejected(
						$lang->sprintf('PANOPTICON_USERS_ERR_USERNAME_EXISTS', htmlentities($username))
					);
				}

				if ($this->isEmailTaken($email))
				{
					throw new RegistrationRejected($lang->text('PANOPTICON_USERS_ERR_EMAIL_EXISTS'));
				}

				$userManager->saveUser($user);

				// saveUser() does not set the ID of a new record on the object; the emails and their links need it.
				$query = $db->getQuery(true)
					->select('MAX(' . $db->quoteName('id') . ')')
					->from($db->quoteName('#__users'))
					->where($db->quoteName('username') . ' = ' . $db->quote($username))
					->where($db->quoteName('email') . ' = ' . $db->quote($email));

				return (int) $db->setQuery($query)->loadResult();
			}
		);

		$user = $userManager->getUser($id);

		// Send appropriate email
		if ($registrationType === 'admin')
		{
			$this->sendRegistrationPendingAdminEmail($user);
			$this->sendRegistrationNotifyAdminEmail($user);
		}
		elseif ($registrationType === 'self')
		{
			$this->sendRegistrationActivateEmail($user);
		}

		return $user;
	}

	/**
	 * Validate the activation token for a self-registration.
	 *
	 * @param   User    $user      The user to activate
	 * @param   string  $username  The submitted username
	 * @param   string  $password  The submitted password
	 * @param   string  $token     The submitted activation token
	 *
	 * @return  bool  True if the token is valid
	 */
	public function validateActivationToken(User $user, string $username, string $password, string $token): bool
	{
		$container = Factory::getContainer();
		$appConfig = $container->appConfig;

		// Check registration type
		$regType = $user->getParameters()->get('registration.type', null);

		if ($regType !== 'self')
		{
			return false;
		}

		// Check if there's a stored secret
		$secretEncoded = $user->getParameters()->get('registration.secret', '');

		if (empty($secretEncoded))
		{
			return false;
		}

		// Check activation tries
		$maxTries    = (int) $appConfig->get('user_registration_activation_tries', 3);
		$currentTries = (int) $user->getParameters()->get('registration.activation_tries', 0);

		if ($currentTries >= $maxTries)
		{
			return false;
		}

		// Check activation time
		$maxDays     = (int) $appConfig->get('user_registration_activation_days', 7);
		$createdTime = (int) $user->getParameters()->get('registration.created', 0);
		$maxTime     = $createdTime + ($maxDays * 86400);

		if (time() > $maxTime)
		{
			return false;
		}

		// Verify username matches
		if ($user->getUsername() !== $username)
		{
			return false;
		}

		// Verify password
		if (!password_verify($password, $user->getPassword()))
		{
			return false;
		}

		return $this->isActivationToken($user, $token);
	}

	/**
	 * Is this the activation token which was sent to the user?
	 */
	public function isActivationToken(User $user, string $token): bool
	{
		$secretEncoded = (string) $user->getParameters()->get('registration.secret', '');

		if ($secretEncoded === '')
		{
			return false;
		}

		$secret = base64_decode($secretEncoded);

		$expectedToken = hash_hmac(
			'sha1',
			implode(':', [$user->getUsername(), $user->getEmail(), $user->getPassword()]),
			$secret
		);

		return hash_equals($expectedToken, $token);
	}

	/**
	 * Activate a registered user account.
	 *
	 * @param   User  $user  The user to activate
	 *
	 * @return  bool  Whether the account was still awaiting this activation.
	 */
	public function activateRegistration(User $user): bool
	{
		$current = (new AccountLock($this->container))->run(function () use ($user): ?User {
			$current = $this->pendingRegistration($user);
			$config  = $this->container->appConfig;

			if (!$current || $current->getParameters()->get('registration.type') !== 'self'
				|| !$current->getParameters()->get('registration.secret')
				|| (int) $current->getParameters()->get('registration.activation_tries') >= (int) $config->get('user_registration_activation_tries', 3)
				|| time() > (int) $current->getParameters()->get('registration.created') + 86400 * (int) $config->get('user_registration_activation_days', 7))
			{
				return null;
			}

			$current->getParameters()->set('block', false);
			$this->clearRegistrationParameters($current);
			$this->container->userManager->saveUser($current);

			return $current;
		});

		if (!$current)
		{
			return false;
		}

		$this->sendRegistrationApprovedEmail($current);

		return true;
	}

	/**
	 * Clean up stale registrations that have exceeded their activation period.
	 *
	 * @return  int  The number of deleted stale registrations
	 */
	public function cleanupStaleRegistrations(): int
	{
		$container = Factory::getContainer();
		$appConfig = $container->appConfig;
		$maxDays   = (int) $appConfig->get('user_registration_activation_days', 7);
		$maxTime   = time() - ($maxDays * 86400);
		$deleted   = 0;

		$db    = $this->getDbo();
		$query = $db->getQuery(true)
			->select([
				$db->quoteName('id'),
				$db->quoteName('parameters'),
			])
			->from($db->quoteName('#__users'));

		// Find users with registration.created parameter
		$query->where(
			$query->jsonExtract($db->quoteName('parameters'), '$.registration.created') . ' IS NOT NULL'
		);
		$query->where(
			$query->jsonExtract($db->quoteName('parameters'), '$.registration.created') . ' > 0'
		);

		$users = $db->setQuery($query)->loadObjectList() ?: [];

		foreach ($users as $userRecord)
		{
			try
			{
				$params = new Registry($userRecord->parameters);
				$created = (int) $params->get('registration.created', 0);

				$user = $container->userManager->getUser($userRecord->id);

				// An account which is no longer blocked has been approved; its registration values are obsolete.
				if (!$user->getParameters()->get('block', false))
				{
					$this->clearRegistrationParameters($user);
					$container->userManager->saveUser($user);
				}
				elseif ($created > 0 && $created < $maxTime && $this->sendExpiredAndDelete($user))
				{
					$deleted++;
				}
			}
			catch (\Throwable)
			{
				// Silently continue
			}
		}

		return $deleted;
	}

	/**
	 * Check if a user was just unblocked by an admin (for registration approval flow).
	 *
	 * Should be called after saving a user who was previously blocked.
	 *
	 * @param   User   $user            The user being saved
	 * @param   bool   $wasBlocked      Whether the user was previously blocked
	 * @param   bool   $isNowBlocked    Whether the user is now blocked
	 *
	 * @return  void
	 */
	public function handleAdminApproval(User $user, bool $wasBlocked, bool $isNowBlocked): void
	{
		if (!$wasBlocked || $isNowBlocked)
		{
			return;
		}

		$regType = $user->getParameters()->get('registration.type', null);

		$this->clearRegistrationParameters($user);

		Factory::getContainer()->userManager->saveUser($user);

		// Only accounts which waited for an administrator are told about the approval.
		if ($regType !== 'admin')
		{
			return;
		}

		// Send approval email
		$this->sendRegistrationApprovedEmail($user);
	}

	/**
	 * Block an account, or unblock it (which also approves a pending registration).
	 *
	 * @param   int   $id       The account
	 * @param   bool  $blocked  The new state
	 *
	 * @return  bool  True if the state changed
	 * @throws  RuntimeException  When the account does not exist, or must not be blocked
	 */
	public function setBlocked(int $id, bool $blocked): bool
	{
		$container   = Factory::getContainer();
		$userManager = $container->userManager;
		$lang        = $container->language;

		// Under the lock: two Super Users blocking each other at the same time must not leave none.
		[$changed, $user, $wasBlocked] = (new AccountLock($container))->run(
			function () use ($id, $blocked, $userManager, $lang): array {
				$actor = $this->getActingUser();

				if ($actor !== null && !$actor->getPrivilege('panopticon.super'))
				{
					throw new AccessDenied();
				}

				$user = $id > 0 ? $userManager->getUser($id) : null;

				if ($user === null || (int) $user->getId() !== $id)
				{
					throw new RuntimeException($lang->text('PANOPTICON_USERS_ERR_NO_SUCH_USER'), 404);
				}

				$wasBlocked = (bool) $user->getParameters()->get('block', false);

				if ($wasBlocked === $blocked)
				{
					// An account awaiting approval stays as it is. An activation link must stop working, though.
					if (!$blocked || $user->getParameters()->get('registration.type') !== 'self')
					{
						return [false, $user, $wasBlocked];
					}
				}
				elseif ($blocked)
				{
					if ($id === (int) $userManager->getUser()->getId())
					{
						throw new RuntimeException($lang->text('PANOPTICON_USERS_ERR_CANT_BLOCK_YOURSELF'), 403);
					}

					if ($this->isLastSuperUserAccount($id))
					{
						throw new RuntimeException($lang->text('PANOPTICON_USERS_ERR_CANT_BLOCK_LAST_SUPER'), 403);
					}
				}

				if ($blocked)
				{
					// Left-over values would let the old activation link or the clean-up task act on the account.
					$this->clearRegistrationParameters($user);
				}

				$user->getParameters()->set('block', $blocked);
				$userManager->saveUser($user);

				return [true, $user, $wasBlocked];
			}
		);

		if ($changed)
		{
			$this->handleAdminApproval($user, $wasBlocked, $blocked);
		}

		return $changed;
	}

	/**
	 * Send an expiration email and delete the user, unless the stored account is no longer blocked.
	 *
	 * @param   User  $user  The user to expire
	 *
	 * @return  bool  True if the account was deleted
	 */
	public function sendExpiredAndDelete(User $user): bool
	{
		$current = (new AccountLock($this->container))->run(function () use ($user): ?User {
			$current = $this->pendingRegistration($user);

			if ($current)
			{
				$this->container->userManager->deleteUser($current->getId());
			}

			return $current;
		});

		if (!$current)
		{
			return false;
		}

		$this->sendRegistrationExpiredEmail($current);

		return true;
	}

	/** Recheck the identity and the pending registration under AccountLock. */
	private function pendingRegistration(User $expected): ?User
	{
		$current = $this->container->userManager->getUser($expected->getId());

		if (!$current || !$current->getId() || !$current->getParameters()->get('block')
			|| !$current->getParameters()->get('registration.created')
			|| $current->getUsername() !== $expected->getUsername()
			|| $current->getEmail() !== $expected->getEmail()
			|| $current->getPassword() !== $expected->getPassword())
		{
			return null;
		}

		foreach (['registration.created', 'registration.type', 'registration.secret'] as $key)
		{
			if ($current->getParameters()->get($key) !== $expected->getParameters()->get($key))
			{
				return null;
			}
		}

		return $current;
	}

	private function isEmailTaken(string $email): bool
	{
		$db    = $this->getDbo();
		$query = $db->getQuery(true)
			->select('COUNT(*)')
			->from($db->quoteName('#__users'))
			->where($db->quoteName('email') . ' = ' . $db->quote($email));

		return (int) $db->setQuery($query)->loadResult() > 0;
	}

	/**
	 * Remove the values which mark an account as a pending registration.
	 */
	private function clearRegistrationParameters(User $user): void
	{
		foreach (['created', 'type', 'activation_tries', 'secret'] as $key)
		{
			$user->getParameters()->set('registration.' . $key, null);
		}
	}

	/**
	 * Validate an email address domain against allowed/disallowed lists.
	 *
	 * @param   string  $email  The email to validate
	 *
	 * @return  void
	 * @throws  RuntimeException  If the domain is not allowed
	 */
	private function validateEmailDomain(string $email): void
	{
		$container = Factory::getContainer();
		$appConfig = $container->appConfig;
		$lang      = $container->language;

		$domain = strtolower(substr($email, strrpos($email, '@') + 1));

		// Check allowed domains (if configured)
		$allowedDomains = trim((string) $appConfig->get('user_registration_allowed_domains', ''));

		if (!empty($allowedDomains))
		{
			$allowed = array_map(
				fn($line) => strtolower(trim($line)),
				preg_split('/[\s,]+/', $allowedDomains, -1, PREG_SPLIT_NO_EMPTY)
			);

			if (!empty($allowed) && !in_array($domain, $allowed, true))
			{
				throw new RuntimeException($lang->text('PANOPTICON_USERS_ERR_EMAIL_DOMAIN_NOT_ALLOWED'));
			}
		}

		// Check disallowed domains
		$disallowedDomains = trim((string) $appConfig->get('user_registration_disallowed_domains', ''));

		if (!empty($disallowedDomains))
		{
			$disallowed = array_map(
				fn($line) => strtolower(trim($line)),
				preg_split('/[\s,]+/', $disallowedDomains, -1, PREG_SPLIT_NO_EMPTY)
			);

			if (in_array($domain, $disallowed, true))
			{
				throw new RuntimeException($lang->text('PANOPTICON_USERS_ERR_EMAIL_DOMAIN_NOT_ALLOWED'));
			}
		}
	}

	/**
	 * Send the "registration pending admin approval" email to the user.
	 *
	 * @param   User  $user  The registered user
	 *
	 * @return  void
	 */
	private function sendRegistrationPendingAdminEmail(User $user): void
	{
		$container = Factory::getContainer();
		$data      = new Registry();

		$data->set('template', 'registration_pending_admin');
		$data->set('email_variables', [
			'NAME'     => $user->getName(),
			'USERNAME' => $user->getUsername(),
			'EMAIL'    => $user->getEmail(),
			'SITENAME' => $container->appConfig->get('fromname', 'Custosio'),
			'SITEURL'  => Uri::base(false, $container),
		]);
		$data->set('recipient_id', $user->getId());

		$this->enqueueEmail($data, null);
	}

	/**
	 * Notify administrators that a new user is awaiting approval.
	 *
	 * @param   User  $user  The registered user
	 *
	 * @return  void
	 */
	private function sendRegistrationNotifyAdminEmail(User $user): void
	{
		$container = Factory::getContainer();
		$data      = new Registry();

		$adminUrl = $container->router->route('index.php?view=users');

		$data->set('template', 'registration_notify_admin');
		$data->set('email_variables', [
			'NAME'      => $user->getName(),
			'USERNAME'  => $user->getUsername(),
			'EMAIL'     => $user->getEmail(),
			'SITENAME'  => $container->appConfig->get('fromname', 'Custosio'),
			'SITEURL'   => Uri::base(false, $container),
			'ADMIN_URL' => $adminUrl,
		]);
		$data->set('audience', 'superusers');

		$this->enqueueEmail($data, null);
	}

	/**
	 * Send the "activate your account" email to the user (self-approval mode).
	 *
	 * @param   User  $user  The registered user
	 *
	 * @return  void
	 */
	private function sendRegistrationActivateEmail(User $user): void
	{
		$container = Factory::getContainer();
		$appConfig = $container->appConfig;

		// Generate activation secret and token
		$secret = random_bytes(64);
		$token  = hash_hmac(
			'sha1',
			implode(':', [$user->getUsername(), $user->getEmail(), $user->getPassword()]),
			$secret
		);

		// Store the secret on the user
		$user->getParameters()->set('registration.secret', base64_encode($secret));
		$container->userManager->saveUser($user);

		// Build the activation URL
		$activationUrl = $container->router->route(
			sprintf(
				'index.php?view=users&task=activate&id=%d&token=%s',
				$user->getId(),
				$token
			)
		);

		$data = new Registry();
		$data->set('template', 'registration_activate');
		$data->set('email_variables', [
			'NAME'           => $user->getName(),
			'USERNAME'       => $user->getUsername(),
			'EMAIL'          => $user->getEmail(),
			'ACTIVATION_URL' => $activationUrl,
			'TOKEN'          => $token,
			'SITENAME'       => $appConfig->get('fromname', 'Custosio'),
			'SITEURL'        => Uri::base(false, $container),
			'EXPIRY_DAYS'    => (string) (int) $appConfig->get('user_registration_activation_days', 7),
		]);
		$data->set('recipient_id', $user->getId());

		$this->enqueueEmail($data, null);
	}

	/**
	 * Send the "account approved/activated" email to the user.
	 *
	 * @param   User  $user  The user
	 *
	 * @return  void
	 */
	private function sendRegistrationApprovedEmail(User $user): void
	{
		$container = Factory::getContainer();
		$data      = new Registry();

		$loginUrl = $container->router->route('index.php?view=login');

		$data->set('template', 'registration_approved');
		$data->set('email_variables', [
			'NAME'      => $user->getName(),
			'USERNAME'  => $user->getUsername(),
			'EMAIL'     => $user->getEmail(),
			'SITENAME'  => $container->appConfig->get('fromname', 'Custosio'),
			'SITEURL'   => Uri::base(false, $container),
			'LOGIN_URL' => $loginUrl,
		]);
		$data->set('recipient_id', $user->getId());

		$this->enqueueEmail($data, null);
	}

	/**
	 * Send the "registration expired" email to the user.
	 *
	 * @param   User  $user  The user
	 *
	 * @return  void
	 */
	private function sendRegistrationExpiredEmail(User $user): void
	{
		$container = Factory::getContainer();
		$data      = new Registry();

		$data->set('template', 'registration_expired');
		$data->set('email_variables', [
			'NAME'     => $user->getName(),
			'USERNAME' => $user->getUsername(),
			'EMAIL'    => $user->getEmail(),
			'SITENAME' => $container->appConfig->get('fromname', 'Custosio'),
			// Anyone can trigger this email, so never take the address from the request.
			'SITEURL'  => $this->hasUsableSiteUrl() ? Uri::base(false, $container) : '',
		]);
		$data->set('recipient_id', $user->getId());
		// The account is deleted before a queued email is sent, so the address has to travel with the email.
		$data->set(
			'recipient', [
				'email'    => $user->getEmail(),
				'name'     => $user->getName(),
				'language' => (string) $user->getParameters()->get('language', ''),
			]
		);

		$this->enqueueEmail($data, null);
	}

	/**
	 * Check if a user has given consent to the Terms of Service.
	 *
	 * @param   int  $userId  The user ID
	 *
	 * @return  bool
	 * @since   1.3.0
	 */
	public function hasConsent(int $userId): bool
	{
		$user = $this->container->userManager->getUser($userId);

		if (!$user->getId())
		{
			return false;
		}

		return (bool) $user->getParameters()->get('consent.tos', false);
	}

	/**
	 * Record that a user has given consent to the Terms of Service.
	 *
	 * @param   int  $userId  The user ID
	 *
	 * @return  void
	 * @since   1.3.0
	 */
	public function setConsent(int $userId): void
	{
		$user = $this->container->userManager->getUser($userId);

		if (!$user->getId())
		{
			return;
		}

		$user->getParameters()->set('consent.tos', true);
		$user->getParameters()->set('consent.timestamp', time());

		$this->container->userManager->saveUser($user);
	}

	/**
	 * Can a user self-delete their account?
	 *
	 * Only allowed when the user is not the last superuser account.
	 *
	 * @param   int  $userId  The user ID
	 *
	 * @return  bool
	 * @since   1.3.0
	 */
	public function canSelfDelete(int $userId): bool
	{
		return !$this->isLastSuperUserAccount($userId);
	}

	/**
	 * Export a user's personal data as XML.
	 *
	 * @param   int  $userId  The user ID
	 *
	 * @return  string  The XML export
	 * @since   1.3.0
	 */
	public function exportUserDataXml(int $userId): string
	{
		$user = $this->container->userManager->getUser($userId);

		if (!$user->getId())
		{
			throw new RuntimeException('User not found.', 404);
		}

		$db = $this->getDbo();

		// Get owned sites
		$query = $db->getQuery(true)
			->select([
				$db->quoteName('id'),
				$db->quoteName('name'),
				$db->quoteName('url'),
				$db->quoteName('created_on'),
			])
			->from($db->quoteName('#__sites'))
			->where($db->quoteName('created_by') . ' = ' . $db->quote($userId));

		$sites = $db->setQuery($query)->loadObjectList() ?: [];

		// Get MFA method titles
		$query = $db->getQuery(true)
			->select([
				$db->quoteName('title'),
				$db->quoteName('method'),
			])
			->from($db->quoteName('#__mfa'))
			->where($db->quoteName('user_id') . ' = ' . $db->quote($userId));

		$mfaMethods = $db->setQuery($query)->loadObjectList() ?: [];

		// Get passkey labels
		$query = $db->getQuery(true)
			->select([
				$db->quoteName('label'),
			])
			->from($db->quoteName('#__passkeys'))
			->where($db->quoteName('user_id') . ' = ' . $db->quote($userId));

		$passkeys = $db->setQuery($query)->loadObjectList() ?: [];

		// Build XML
		$xml = new \SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><userdata/>');
		$xml->addAttribute('exported', date('c'));
		$xml->addAttribute('version', '1.0');

		// Profile
		$profile = $xml->addChild('profile');
		$profile->addChild('id', (string) $user->getId());
		$profile->addChild('username', htmlspecialchars($user->getUsername(), ENT_XML1));
		$profile->addChild('name', htmlspecialchars($user->getName(), ENT_XML1));
		$profile->addChild('email', htmlspecialchars($user->getEmail(), ENT_XML1));

		$consentNode = $profile->addChild('consent');
		$consentNode->addChild('tos', $user->getParameters()->get('consent.tos', false) ? 'true' : 'false');
		$consentTimestamp = $user->getParameters()->get('consent.timestamp', null);
		$consentNode->addChild(
			'timestamp',
			$consentTimestamp ? date('c', (int) $consentTimestamp) : ''
		);

		// Sites
		$sitesNode = $xml->addChild('sites');

		foreach ($sites as $site)
		{
			$siteNode = $sitesNode->addChild('site');
			$siteNode->addChild('id', (string) $site->id);
			$keepCredentials = $user->canManageSite((int) $site->id);
			$name            = $keepCredentials ? $site->name : SiteSecretsFilter::text($site->name, $site->url);
			$url             = $keepCredentials ? $site->url : SiteSecretsFilter::url($site->url);

			$siteNode->addChild('name', htmlspecialchars($name, ENT_XML1));
			$siteNode->addChild('url', htmlspecialchars($url, ENT_XML1));
			$siteNode->addChild('created_on', $site->created_on ?? '');
		}

		// MFA Methods
		$mfaNode = $xml->addChild('mfa_methods');

		foreach ($mfaMethods as $method)
		{
			$methodNode = $mfaNode->addChild('method');
			$methodNode->addChild('title', htmlspecialchars($method->title, ENT_XML1));
			$methodNode->addChild('type', htmlspecialchars($method->method, ENT_XML1));
		}

		// Passkeys
		$passkeysNode = $xml->addChild('passkeys');

		foreach ($passkeys as $passkey)
		{
			$passkeyNode = $passkeysNode->addChild('passkey');
			$passkeyNode->addChild('label', htmlspecialchars($passkey->label, ENT_XML1));
		}

		// Push subscriptions
		$query = $db->getQuery(true)
			->select([
				$db->quoteName('endpoint'),
				$db->quoteName('created_on'),
				$db->quoteName('user_agent'),
			])
			->from($db->quoteName('#__push_subscriptions'))
			->where($db->quoteName('user_id') . ' = ' . $db->quote($userId));

		$pushSubscriptions = $db->setQuery($query)->loadObjectList() ?: [];

		$pushNode = $xml->addChild('push_subscriptions');

		foreach ($pushSubscriptions as $sub)
		{
			$subNode = $pushNode->addChild('subscription');
			$subNode->addChild('endpoint', htmlspecialchars($sub->endpoint, ENT_XML1));
			$subNode->addChild('created_on', $sub->created_on ?? '');
			$subNode->addChild('user_agent', htmlspecialchars($sub->user_agent ?? '', ENT_XML1));
		}

		return $xml->asXML();
	}

	/**
	 * Deleting an account and the checks before it happen under the lock, see onBeforeDelete().
	 */
	public function delete($id = null)
	{
		return (new AccountLock($this->container))->run(fn() => parent::delete($id));
	}

	/**
	 * The account which is making a change, as it is stored now. Call this under the lock: the account of the request
	 * was read before it, and may have been blocked or lost its permissions since.
	 *
	 * @return  User|null  NULL if nobody is logged in (command line)
	 * @throws  RuntimeException  When the account does not exist any more, or is blocked
	 */
	public function getActingUser(): ?User
	{
		$userManager = $this->container->userManager;
		$id          = (int) $userManager->getUser()->getId();

		if ($id <= 0)
		{
			return null;
		}

		$actor = $userManager->getUser($id);

		if ($actor === null || (int) $actor->getId() !== $id || $actor->getParameters()->get('block', false)
			|| $actor->getPassword() !== $userManager->getUser()->getPassword())
		{
			throw new AccessDenied();
		}

		return $actor;
	}

	protected function onBeforeDelete($id): void
	{
		$mySelf = $this->container->userManager->getUser();

		// Allow self-deletion when the self_delete state flag is set
		$selfDelete = (bool) $this->getState('self_delete', false);

		// Only Super Users delete other accounts.
		$actor = $this->getActingUser();

		if ($actor !== null && !($selfDelete && $id == $mySelf->getId()) && !$actor->getPrivilege('panopticon.super'))
		{
			throw new AccessDenied();
		}

		if ($selfDelete && $id == $mySelf->getId())
		{
			// Still cannot delete the last Superuser
			if ($this->isLastSuperUserAccount($id))
			{
				throw new RuntimeException(
					$this->getLanguage()->text('PANOPTICON_USERS_ERR_CANT_DELETE_LAST_SUPER'), 403
				);
			}

			return;
		}

		// Cannot delete myself (normal admin deletion)
		if ($id == $mySelf->getId())
		{
			throw new RuntimeException($this->getLanguage()->text('PANOPTICON_USERS_ERR_CANT_DELETE_YOURSELF'), 403);
		}

		// Cannot delete the last Superuser
		if ($this->isLastSuperUserAccount($id))
		{
			// Normally this should've been caught by "cannot delete myself", but being overly cautious never hurt anyone.
			throw new RuntimeException('PANOPTICON_USERS_ERR_CANT_DELETE_LAST_SUPER', 403);
		}
	}

	/**
	 * Is this a Super User, and is there no other Super User who can still log in?
	 */
	public function isLastSuperUserAccount(int $id): bool
	{
		$thatUser = $this->container->userManager->getUser($id);

		if ($thatUser->getId() != $id || !$thatUser->getPrivilege('panopticon.super'))
		{
			return false;
		}

		$db    = $this->getDbo();
		$query = $db
			->getQuery(true)
			->select($db->quoteName('parameters'))
			->from($db->quoteName('#__users'))
			->where($db->quoteName('id') . ' != ' . $db->quote((int) $id))
			->where($this->container->accessPolicy->superuserCondition());

		foreach ($db->setQuery($query)->loadColumn() ?: [] as $parameters)
		{
			if (!(new Registry($parameters))->get('block', false))
			{
				return false;
			}
		}

		return true;
	}
}