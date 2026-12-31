<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Trait\ACLTrait;
use Akeeba\Panopticon\Controller\Trait\SafeReturnUrlTrait;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Exception\RegistrationRejected;
use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Library\Captcha\CaptchaFactory;
use Akeeba\Panopticon\Library\Passkey\Authentication;
use Akeeba\Panopticon\Library\Password\PasswordRejected;
use Akeeba\Panopticon\Library\Security\ReturnUrl;
use Akeeba\Panopticon\Library\User\AccountLock;
use Akeeba\Panopticon\Library\User\SessionGuard;
use Akeeba\Panopticon\View\Users\Html;
use Awf\Mvc\DataController;
use Awf\User\User;
use Awf\Utils\ArrayHelper;
use RuntimeException;

class Users extends DataController
{
	use ACLTrait;
	use SafeReturnUrlTrait;

	/**
	 * The only privilege flags the user form can set, without the `panopticon.` prefix. Anything else in the input
	 * (the pre-2.6.0 `admin`, `view`, `run`, `addown`, `editown`, or junk) is ignored.
	 *
	 * @since __DEPLOY_VERSION__
	 */
	private const EDITABLE_FLAGS = ['super', 'selfserve'];

	public function execute($task)
	{
		$this->guardReturnUrlInput();

		$this->aclCheck($task);

		return parent::execute($task);
	}

	private function checkGuestForm(string $task): bool
	{
		try
		{
			$this->csrfProtection();

			return true;
		}
		catch (\Exception)
		{
			$this->setRedirect(
				$this->container->router->route('index.php?view=users&task=' . $task),
				$this->getLanguage()->text('PANOPTICON_APP_ERR_FORM_EXPIRED'),
				'error'
			);

			return false;
		}
	}

	/**
	 * Password reset request
	 *
	 * @return  void
	 * @throws  \Exception
	 * @since   1.3.0
	 */
	public function pwreset(): void
	{
		$username = $this->input->getUsername('username', '');
		$email    = $this->input->get('email', '', 'raw');

		if (empty($username) || empty($email))
		{
			$this->getView()->setLayout('pwreset');
			$this->display();

			return;
		}

		if (!$this->checkGuestForm('pwreset'))
		{
			return;
		}

		/** @var \Akeeba\Panopticon\Model\Users $model */
		$model = $this->getModel();
		$logger = Factory::getContainer()->loggerFactory->get('login');

		try
		{
			$model->createPasswordResetRequest($username, $email);

			$logger->info(
				sprintf(
					'Created a password reset request for username \'%s\', email \'%s\'',
					$username,
					$email
				)
			);

			$message = Factory::getContainer()->language->text('PANOPTICON_USERS_LBL_PWRESET_SENT');
			$type    = 'info';
		}
		catch (\Throwable $e)
		{
			$logger->warning(
				sprintf(
					'Could not create a password reset request for username \'%s\', email \'%s\'. Reason: %s',
					$username,
					$email,
					$e->getMessage()
				)
			);

			// Only the global "disabled" answer may differ; anything else would tell accounts apart.
			if (!Factory::getContainer()->appConfig->get('pwreset', true))
			{
				$message = $e->getMessage();
				$type    = 'error';
			}
			else
			{
				$message = Factory::getContainer()->language->text('PANOPTICON_USERS_LBL_PWRESET_SENT');
				$type    = 'info';
			}
		}

		$this->setRedirect(
			Factory::getContainer()->router->route('index.php'),
			$message,
			$type
		);
	}

	/**
	 * Password reset confirmation
	 *
	 * @return  void
	 * @throws  \Exception
	 * @since   1.3.0
	 */
	public function confirmreset(): void
	{
		$container = Factory::getContainer();
		$router    = $container->router;
		$lang      = $container->language;

		$id       = $this->input->getInt('id', 0);
		$token    = $this->input->getString('token', '');
		$password = $this->input->get('password', '', 'raw');

		// We need a user ID
		if ($id <= 0)
		{
			$this->setRedirect($router->route('index.php'));

			return;
		}

		// If no token or password was provided, ask the user for them. No account lookup: same page for every ID.
		if (empty($token) || empty($password))
		{
			/** @var Html $view */
			$view         = $this->getView();
			$view->userId = $id;
			$view->token  = $token;

			$view->setLayout('confirmreset');
			$this->display();

			return;
		}

		// Opening the mailed link needs no anti-CSRF token; setting the password does.
		if (!$this->checkGuestForm('confirmreset&id=' . $id))
		{
			return;
		}

		$logger = Factory::getContainer()->loggerFactory->get('login');
		$user   = $container->userManager->getUser($id);

		try
		{
			if (!$user)
			{
				throw new RuntimeException('No such user.');
			}

			$logger->debug(
				sprintf(
					'Evaluating password reset for username \'%s\'.',
					$user->getUsername()
				)
			);
			$this->getModel()->passwordReset($user, $token, $password);

			$logger->info(
				sprintf(
					'Successful password reset for username \'%s\'.',
					$user->getUsername()
				)
			);

			$message = $lang->text('PANOPTICON_USERS_LBL_PWRESET_RESET');
			$type    = 'success';

			// Tokens are used by automations, so they are kept; the owner should know.
			if ($this->getModel()->hasEnabledApiTokens((int) $user->getId()))
			{
				$message .= ' ' . $lang->text('PANOPTICON_USERS_LBL_TOKENS_STILL_VALID');
			}
		}
		catch (PasswordRejected $e)
		{
			// Only thrown after the token was accepted. The reset stays pending: back to the form.
			$this->setRedirect(
				$router->route(
					sprintf('index.php?view=users&task=confirmreset&id=%d&token=%s', $id, urlencode($token))
				),
				$e->getMessage(), 'error'
			);

			return;
		}
		catch (\Throwable $e)
		{
			$logger->error(
				sprintf(
					'Failed password reset for user #%d. Reason: %s',
					$id,
					$e->getMessage()
				)
			);

			// Redirect with error
			$message = $lang->text('PANOPTICON_USERS_LBL_PWRESET_NOT_RESET');
			$type    = 'error';
		}

		$this->setRedirect($router->route('index.php'), $message, $type);
	}

	/**
	 * User self-registration
	 *
	 * @return  void
	 * @throws  \Exception
	 */
	public function register(): void
	{
		$container = Factory::getContainer();
		$router    = $container->router;
		$lang      = $container->language;
		$appConfig = $container->appConfig;

		$registrationType = $appConfig->get('user_registration', 'disabled');

		// If registration is disabled, redirect with an error
		if (!in_array($registrationType, ['admin', 'self'], true))
		{
			$this->setRedirect(
				$router->route('index.php'),
				$lang->text('PANOPTICON_USERS_ERR_REGISTRATION_DISABLED'),
				'error'
			);

			return;
		}

		// Check for form data (POST request)
		$username  = $this->input->getUsername('username', '');
		$email     = $this->input->get('email', '', 'raw');
		$name      = $this->input->getString('name', '');
		$password  = $this->input->get('password', '', 'raw');
		$password2 = $this->input->get('password2', '', 'raw');

		// If no form data, show the registration form
		if (empty($username) || empty($email))
		{
			$this->getView()->setLayout('register');
			$this->display();

			return;
		}

		if (!$this->checkGuestForm('register'))
		{
			return;
		}

		$logger = Factory::getContainer()->loggerFactory->get('login');

		try
		{
			// Validate CAPTCHA
			$captchaProvider = $appConfig->get('captcha_provider', 'altcha');
			$captcha         = CaptchaFactory::make($captchaProvider, $container);

			if ($captcha !== null && !$captcha->validateResponse())
			{
				throw new RegistrationRejected($lang->text('PANOPTICON_USERS_ERR_CAPTCHA_FAILED'));
			}

			// Validate passwords match
			if ($password !== $password2)
			{
				throw new RegistrationRejected($lang->text('PANOPTICON_USERS_ERR_PASSWORD_MISMATCH'));
			}

			/** @var \Akeeba\Panopticon\Model\Users $model */
			$model = $this->getModel();
			$user  = $model->createRegistration($username, $email, $password, $name);

			$logger->info(
				sprintf(
					'New user registration: username \'%s\', email \'%s\', type \'%s\'',
					$username,
					$email,
					$registrationType
				)
			);

			$message = ($registrationType === 'admin')
				? $lang->text('PANOPTICON_USERS_LBL_REGISTER_SUCCESS_ADMIN')
				: $lang->text('PANOPTICON_USERS_LBL_REGISTER_SUCCESS_SELF');

			$this->setRedirect(
				$router->route('index.php'),
				$message,
				'success'
			);
		}
		catch (\Throwable $e)
		{
			// Domain filtering and the leaked-password check still use plain RuntimeException.
			$validation = $e instanceof RegistrationRejected || $e instanceof PasswordRejected
				|| in_array($e->getMessage(), [
					$lang->text('PANOPTICON_USERS_ERR_EMAIL_DOMAIN_NOT_ALLOWED'),
					$lang->text('PANOPTICON_SYSERROR_LEAKED_PASSWORD'),
				], true);

			$logger->warning($validation ? 'Registration rejected.' : 'Registration unavailable.');

			$this->setRedirect(
				$router->route('index.php?view=users&task=register'),
				$validation ? $e->getMessage() : $lang->text('PANOPTICON_USERS_ERR_REGISTRATION_UNAVAILABLE'),
				'error'
			);
		}
	}

	/**
	 * User account activation (self-approval mode)
	 *
	 * @return  void
	 * @throws  \Exception
	 */
	public function activate(): void
	{
		$container = Factory::getContainer();
		$router    = $container->router;
		$lang      = $container->language;
		$appConfig = $container->appConfig;

		$registrationType = $appConfig->get('user_registration', 'disabled');

		// If registration is not self-approval, redirect
		if ($registrationType !== 'self')
		{
			$this->setRedirect($router->route('index.php'));

			return;
		}

		$id       = $this->input->getInt('id', 0);
		$token    = $this->input->getString('token', '');
		$username = $this->input->getUsername('username', '');
		$password = $this->input->get('password', '', 'raw');

		// We need a user ID
		if ($id == 0)
		{
			$this->setRedirect($router->route('index.php'));

			return;
		}

		// Load the user
		$user = $container->userManager->getUser($id);

		if (!$user || !$user->getId())
		{
			$this->setRedirect($router->route('index.php'));

			return;
		}

		// Verify the user has a pending self-registration
		if ($user->getParameters()->get('registration.type') !== 'self' ||
			empty($user->getParameters()->get('registration.secret', '')) ||
			!$user->getParameters()->get('block', false))
		{
			$this->setRedirect($router->route('index.php'));

			return;
		}

		// If no username/password/token provided, show the activation form
		if (empty($username) || empty($password))
		{
			/** @var Html $view */
			$view        = $this->getView();
			$view->user  = $user;
			$view->token = $token;

			$view->setLayout('activate');
			$this->display();

			return;
		}

		$logger = Factory::getContainer()->loggerFactory->get('login');

		/** @var \Akeeba\Panopticon\Model\Users $model */
		$model = $this->getModel();

		// Check activation time expiry
		$maxDays     = (int) $appConfig->get('user_registration_activation_days', 7);
		$createdTime = (int) $user->getParameters()->get('registration.created', 0);
		$maxTime     = $createdTime + ($maxDays * 86400);

		if (time() > $maxTime)
		{
			$logger->info(sprintf('Activation expired for user \'%s\' (time limit)', $user->getUsername()));

			$model->sendExpiredAndDelete($user);

			$this->setRedirect(
				$router->route('index.php'),
				$lang->text('PANOPTICON_USERS_LBL_ACTIVATE_EXPIRED'),
				'error'
			);

			return;
		}

		// Check activation tries
		$maxTries     = (int) $appConfig->get('user_registration_activation_tries', 3);
		$currentTries = (int) $user->getParameters()->get('registration.activation_tries', 0);

		if ($currentTries >= $maxTries)
		{
			$logger->info(sprintf('Activation expired for user \'%s\' (too many tries)', $user->getUsername()));

			$model->sendExpiredAndDelete($user);

			$this->setRedirect(
				$router->route('index.php'),
				$lang->text('PANOPTICON_USERS_LBL_ACTIVATE_EXPIRED'),
				'error'
			);

			return;
		}

		// Try to validate the token
		if (!$model->validateActivationToken($user, $username, $password, $token))
		{
			// Count only attempts made with the mailed token, so a stranger cannot use up (and delete) the account.
			if ($model->isActivationToken($user, (string) $token))
			{
				$user->getParameters()->set('registration.activation_tries', $currentTries + 1);
				$container->userManager->saveUser($user);
			}

			$logger->warning(sprintf('Failed activation attempt for user \'%s\'', $user->getUsername()));

			$this->setRedirect(
				$router->route(sprintf('index.php?view=users&task=activate&id=%d', $id)),
				$lang->text('PANOPTICON_USERS_LBL_ACTIVATE_FAILED'),
				'error'
			);

			return;
		}

		if (!$model->activateRegistration($user))
		{
			$this->setRedirect($router->route('index.php'), $lang->text('PANOPTICON_USERS_LBL_ACTIVATE_FAILED'), 'error');

			return;
		}

		$logger->info(sprintf('User \'%s\' successfully activated their account', $user->getUsername()));

		$this->setRedirect(
			$router->route('index.php'),
			$lang->text('PANOPTICON_USERS_LBL_ACTIVATE_SUCCESS'),
			'success'
		);
	}

	/**
	 * Block the selected accounts. Super Users only, see ACLTrait.
	 */
	public function block(): void
	{
		$this->setBlockedState(true);
	}

	/**
	 * Unblock the selected accounts; this also approves pending registrations. Super Users only, see ACLTrait.
	 */
	public function unblock(): void
	{
		$this->setBlockedState(false);
	}

	private function setBlockedState(bool $blocked): void
	{
		$this->csrfProtection();

		/** @var \Akeeba\Panopticon\Model\Users $model */
		$model  = $this->getModel();
		$lang   = $this->getContainer()->language;
		$logger = $this->getContainer()->loggerFactory->get('login');
		$ids    = $this->input->get('cid', [], 'array');
		$ids    = array_filter(ArrayHelper::toInteger(is_array($ids) ? $ids : [$ids]));
		$count  = 0;
		$errors = [];

		foreach ($ids ?: [$this->input->getInt('id', 0)] as $id)
		{
			try
			{
				if ($model->setBlocked((int) $id, $blocked))
				{
					$count++;
					$logger->info(
						sprintf(
							'User #%d was %s by user #%d', $id, $blocked ? 'blocked' : 'unblocked',
							(int) $this->container->userManager->getUser()->getId()
						)
					);
				}
			}
			catch (RuntimeException $e)
			{
				$errors[] = $e->getMessage();
			}
		}

		$this->setRedirect(
			$this->getContainer()->router->route('index.php?view=users'),
			$errors
				? implode(' ', array_unique($errors))
				: $lang->sprintf(
					$blocked ? 'PANOPTICON_USERS_LBL_N_BLOCKED' : 'PANOPTICON_USERS_LBL_N_UNBLOCKED', $count
				),
			$errors ? 'error' : 'success'
		);
	}

	protected function onBeforeEdit()
	{
		$this->getView()->collapseForMFA     = $this->input->get('collapseForMFA', 0);
		$this->getView()->collapseForPasskey = $this->input->get('collapseForPasskey', 0);

		return $this->isThisMyOwnUserOrAmISuper();
	}

	protected function onBeforeRead()
	{
		$model = $this->getModel();

		if (!$model->getId())
		{
			$ids = $this->getIDsFromRequest($model, true);

			// No ID in the request? Force it to the current user, to make things simpler.
			if (empty($ids))
			{
				$this->input->set('id', $this->container->userManager->getUser()?->getId());
				$ids = [$this->input->get('id', null)];
				$model->find($ids[0]);
			}

			if ($model->getId() != reset($ids))
			{
				return false;
			}
		}

		return $this->isThisMyOwnUserOrAmISuper();
	}

	protected function onBeforeSave()
	{
		$this->overrideRedirectForNonSuper();
		$this->overrideRedirectForForcedMFA();

		return $this->isThisMyOwnUserOrAmISuper();
	}

	protected function onBeforeApply()
	{
		$this->overrideRedirectForNonSuper();
		$this->overrideRedirectForForcedMFA();

		return $this->isThisMyOwnUserOrAmISuper();
	}

	protected function onAfterApply()
	{
		$collapseForMFA     = $this->input->get('collapseForMFA', 0);
		$collapseForPasskey = $this->input->get('collapseForPasskey', 0);

		if (!$collapseForMFA && !$collapseForPasskey)
		{
			return true;
		}

		// Only redirect when there is a safe return URL; otherwise keep the default redirection.
		$returnUrl = ReturnUrl::fromBase64($this->input->getBase64('returnUrl', ''), '');

		if ($returnUrl !== '')
		{
			$this->setRedirect($returnUrl);
		}

		return true;
	}

	protected function onBeforeCancel()
	{
		$this->overrideRedirectForNonSuper();
		$this->overrideRedirectForForcedMFA();

		return $this->isThisMyOwnUserOrAmISuper();
	}

	protected function applySave()
	{
		$this->assertSavingTheCheckedAccount();
		$id = $this->input->getInt('id', 0);

		// Get the applicable data
		$data = [
			'id'          => $id,
			'username'    => trim((string) $this->input->post->getUsername('username', '')),
			'name'        => trim((string) $this->input->post->getString('name', '')),
			'email'       => trim((string) $this->input->post->get('email', '', 'raw')),
			'groups'      => array_filter(ArrayHelper::toInteger($this->input->post->get('groups', [], 'raw'))),
			'permissions' => $this->getPostedPermissions(),
		];

		// Network I/O and password hashing must not block other account changes.
		$password  = $this->input->post->get('password', '', 'raw');
		$password2 = $this->input->post->get('password2', '', 'raw');
		$hash      = null;

		try
		{
			if (!$id && (empty($password) || empty($password2)))
			{
				throw new RuntimeException($this->getLanguage()->text('PANOPTICON_USERS_ERR_NEEDS_PASSWORD'));
			}

			if (!is_string($password) || $password !== $password2)
			{
				throw new RuntimeException($this->getLanguage()->text('PANOPTICON_USERS_ERR_PASSWORD_MISMATCH'));
			}

			if ($password !== '')
			{
				$this->getModel()->assertStrongPassword($password);
				$hash = $this->container->userManager->getUser()->preparePassword($password);
			}
		}
		catch (RuntimeException $e)
		{
			return $this->saveError($e->getMessage(), $data);
		}

		// Read, check and write without another account change in between.
		try
		{
			return (new AccountLock($this->container))->run(fn() => $this->applySaveLocked($data, $hash));
		}
		catch (RuntimeException $e)
		{
			if ($e->getCode() !== 503)
			{
				throw $e;
			}

			// Back to the form: the list of users is for Super Users only.
			$this->setRedirect(
				$this->container->router->route(
					'index.php?view=' . $this->view . ($id ? '&task=edit&id=' . $id : '&task=add')
				),
				$e->getMessage(),
				'error'
			);

			return false;
		}
	}

	private function applySaveLocked(array $data, ?string $hash): bool
	{
		// The privilege check in onBeforeSave/onBeforeApply looks at the account in `cid`, if any, else at `id`.
		$this->assertSavingTheCheckedAccount();

		$id = $this->input->getInt('id', 0);

		$this->layout ??= 'form';

		// Get the user objects. Myself doing the saving, and the user being saved; both as stored now.
		$myself        = $this->getModel()->getActingUser() ?? $this->container->userManager->getUser();
		$this->assertSavingTheCheckedAccount($myself);
		if (!(new SessionGuard($this->container))->enforce())
		{
			throw new AccessDenied();
		}

		$savedUser = $this->container->userManager->getUser($id);

		if ($id && (!$savedUser || (int) $savedUser->getId() !== $id))
		{
			throw new AccessDenied();
		}

		$isNewUser     = empty($id) || ($savedUser->getId() != $id);
		$editingMyself = $savedUser->getId() == $myself->getId();

		// Track blocked state for registration approval flow
		$wasBlocked = !$isNewUser && $savedUser->getParameters()->get('block', false);

		$params = [
			'language'                  => $this->input->post->getCmd('language', ''),
			'main_layout'               => $this->input->post->getCmd('main_layout', 'default'),
			'display.sticky_chrome'     => $this->input->post->getCmd('sticky_chrome', ''),
			'passkey_login_no_password' => $this->input->post->getBool('passkey_login_no_password', false),
		];

		// Only '', '0' and '1' are meaningful for the sticky chrome preference; anything else means "use the default".
		if (!in_array($params['display.sticky_chrome'], ['0', '1'], true))
		{
			$params['display.sticky_chrome'] = '';
		}

		// Only allow setting passkey_login_no_password if passkeys are enabled, and the user is allowed to decide.
		$canDecide = $this->getContainer()->mvcFactory->makeTempModel('Passkeys')->isEnabled()
		             && $this->getContainer()->appConfig->get('passkey_login_no_password', 'user') === 'user';

		if (!$canDecide)
		{
			unset($params['passkey_login_no_password']);
		}

		// Apply groups if the editing user is a Super User
		if (!$myself->getPrivilege('panopticon.super'))
		{
			$data['username']    = $savedUser->getUsername();
			$data['groups']      = $savedUser->getParameters()->get('usergroups', []);
			$data['permissions'] = [];
		}

		try
		{
			if (method_exists($this, 'onBeforeApplySave'))
			{
				$this->onBeforeApplySave($data);
			}

			// If I am a superuser I can change the username.
			if ($myself->getPrivilege('panopticon.super'))
			{
				// Do I even have a username?
				$username = $data['username'];

				if (empty($username))
				{
					throw new RuntimeException(
						$this->getLanguage()->text('PANOPTICON_SETUP_ERR_USER_EMPTYUSERNAME'), 403
					);
				}

				// Is there another user by the same username?
				if ($savedUser->getUsername() !== $username
				    && $this->container->userManager->getUserByUsername(
						$username
					) !== null)
				{
					throw new RuntimeException(
						$this->getLanguage()->sprintf('PANOPTICON_USERS_ERR_USERNAME_EXISTS', htmlentities($username)),
						403
					);
				}

				$savedUser->setUsername($username);
			}

			if ($isNewUser && $hash === null)
			{
				throw new RuntimeException($this->getLanguage()->text('PANOPTICON_USERS_ERR_NEEDS_PASSWORD'), 403);
			}

			if ($hash !== null)
			{
				$savedUser->setPreparedPassword($hash);
			}

			// Set the Full Name
			$name = $data['name'];

			if (empty($name))
			{
				throw new RuntimeException($this->getLanguage()->text('PANOPTICON_USERS_ERR_EMPTY_NAME'), 403);
			}

			$savedUser->setName($name);

			// Set the Email address
			$email         = $data['email'];
			$validishEmail = filter_var($email, FILTER_VALIDATE_EMAIL) !== false;

			if (!$validishEmail)
			{
				$this->container->application->enqueueMessage(
					$this->getLanguage()->sprintf('PANOPTICON_USERS_ERR_INVALID_EMAIL', htmlentities($email)), 'warning'
				);
			}

			$savedUser->setEmail($email);

			// If I am a superuser I can change the groups
			if ($myself->getPrivilege('panopticon.super'))
			{
				$savedUser->getParameters()->set('usergroups', $data['groups']);
			}

			// If I am a superuser I can change privileges
			if ($myself->getPrivilege('panopticon.super'))
			{
				$permissions = $data['permissions'];

				if ($editingMyself && $myself->getPrivilege('panopticon.super')
				    && !in_array(
						'panopticon.super', $permissions
					))
				{
					throw new RuntimeException(
						$this->getLanguage()->text('PANOPTICON_USERS_ERR_CANT_REMOVE_SELF_SUPER'), 403
					);
				}

				// Someone has to be left who can administer the installation.
				if (!$isNewUser && !in_array('panopticon.super', $permissions)
				    && $this->getModel()->isLastSuperUserAccount($id))
				{
					throw new RuntimeException(
						$this->getLanguage()->text('PANOPTICON_USERS_ERR_CANT_DEMOTE_LAST_SUPER'), 403
					);
				}

				// Exactly the two flags the form offers are reset, then applied from the whitelisted input
				foreach (self::EDITABLE_FLAGS as $k)
				{
					$savedUser->setPrivilege('panopticon.' . $k, false);
				}

				foreach ($permissions as $k)
				{
					$savedUser->setPrivilege($k, true);
				}
			}

			// Apply the parameters
			foreach ($params as $k => $v)
			{
				$savedUser->getParameters()->set($k, $v);
			}

			// Remove the password reset information
			$savedUser->getParameters()->set('pwreset.timestamp', 0);
			$savedUser->getParameters()->set('pwreset.secret', '');

			$this->container->userManager->saveUser($savedUser);

			// saveUser() does not set the ID of a new record; without it "Apply" would not return to the new account.
			if ($isNewUser)
			{
				$savedUser = $this->container->userManager->getUserByUsername($savedUser->getUsername());
				$this->input->set('id', $savedUser->getId());
			}

			if (!$isNewUser && $hash !== null)
			{
				// The other sessions of the account end with the old password; the one making the change goes on.
				if ($editingMyself)
				{
					(new SessionGuard($this->container))->stamp($savedUser);
				}

				if ($this->getModel()->hasEnabledApiTokens((int) $savedUser->getId()))
				{
					$this->container->application->enqueueMessage(
						$this->getLanguage()->text('PANOPTICON_USERS_LBL_TOKENS_STILL_VALID'), 'warning'
					);
				}
			}

			// Check if this was an admin approval of a registration
			if ($wasBlocked)
			{
				$isNowBlocked = $savedUser->getParameters()->get('block', false);
				$this->getModel()->handleAdminApproval($savedUser, true, $isNowBlocked);
			}

			if (method_exists($this, 'onAfterApplySave'))
			{
				$this->onAfterApplySave($data);
			}
		}
		catch (RuntimeException $e)
		{
			return $this->saveError($e->getMessage(), $data);
		}

		return true;
	}

	private function saveError(string $error, array $data): bool
	{
		// Passwords are never part of the form data kept across the redirect.
		$sessionKey = $this->container->application_name . '_' . $this->viewName;
		$this->container->segment->setFlash($sessionKey, $data);

		$id = $this->input->getInt('id', 0);

		// Redirect on error
		$customURL = ReturnUrl::fromBase64($this->input->getBase64('returnurl', ''), '');
		$router    = $this->container->router;

		if (!empty($customURL))
		{
			$url = $customURL;
		}
		elseif ($id != 0)
		{
			$url = $router->route('index.php?view=' . $this->view . '&task=edit&id=' . $id);
		}
		else
		{
			$url = $router->route('index.php?view=' . $this->view . '&task=add');
		}

		$this->setRedirect($url, $error, 'error');

		return false;
	}

	/**
	 * The privileges ticked in the form, restricted to the ones the form offers.
	 *
	 * @return  string[]  E.g. `['panopticon.super']`
	 * @since   __DEPLOY_VERSION__
	 */
	private function getPostedPermissions(): array
	{
		$posted = $this->input->post->get('permissions', [], 'raw');

		if (!is_array($posted))
		{
			return [];
		}

		$allowed = array_map(fn($k) => 'panopticon.' . $k, self::EDITABLE_FLAGS);

		return array_values(array_intersect(array_map('strval', array_keys($posted)), $allowed));
	}

	/**
	 * Make sure the account we are about to write is the account whose access was checked.
	 *
	 * AWF checks the record named in `cid` (which wins over `id`), whereas applySave() writes the record named in `id`.
	 * A non-Super User may only save their own account: every `cid` and the `id` must be their own ID, which also
	 * stops them creating accounts (`id` = 0). A Super User may save any account, but the two must not disagree.
	 *
	 * @return  void
	 * @throws  AccessDenied  When the request names more than one account
	 */
	private function assertSavingTheCheckedAccount(?User $mySelf = null): void
	{
		$mySelf ??= $this->container->userManager->getUser();
		$cid    = $this->input->get('cid', [], 'array');
		$cid    = array_map('intval', is_array($cid) ? $cid : [$cid]);
		$id     = $this->input->getInt('id', 0);

		if ($mySelf->getPrivilege('panopticon.super'))
		{
			foreach ($cid as $checkedId)
			{
				if ($id !== 0 && $checkedId !== $id)
				{
					throw new AccessDenied();
				}
			}

			return;
		}

		$myId = (int) $mySelf->getId();

		if ($myId <= 0 || $id !== $myId)
		{
			throw new AccessDenied();
		}

		foreach ($cid as $checkedId)
		{
			if ($checkedId !== $myId)
			{
				throw new AccessDenied();
			}
		}
	}

	private function isThisMyOwnUserOrAmISuper(): bool
	{
		// If I am a superuser I can change any user account
		$mySelf = $this->container->userManager->getUser();

		if ($mySelf->getPrivilege('panopticon.super'))
		{
			return true;
		}

		$model = $this->getModel();

		// If there is no record loaded, try loading a record based on the id passed in the input object
		if (!$model->getId())
		{
			$ids = $this->getIDsFromRequest($model, true);

			// No ID in the request? Force it to the current user, to make things simpler.
			if (empty($ids))
			{
				$this->input->set('id', $mySelf->getId());
				$ids = [$mySelf->getId()];
				$model->find($mySelf->getId());
			}

			if ($model->getId() != reset($ids))
			{
				return false;
			}
		}

		// If I am not a superuser I can only read my own record
		return $model->getId() == $mySelf->getId();
	}

	private function overrideRedirectForNonSuper()
	{
		// If I am a superuser I can change any user account
		$mySelf = $this->container->userManager->getUser();

		if ($mySelf->getPrivilege('panopticon.super'))
		{
			return;
		}

		$returnUrl = $this->getContainer()->router->route('index.php?view=user&task=read');
		$this->input->set('returnurl', base64_encode($returnUrl));
	}

	private function overrideRedirectForForcedMFA()
	{
		$collapseForMFA     = $this->input->get('collapseForMFA', 0);
		$collapseForPasskey = $this->input->get('collapseForPasskey', 0);

		if (!$collapseForMFA && !$collapseForPasskey)
		{
			return;
		}

		// $collapseForMFA is TRUE
		if ($collapseForMFA)
		{
			if (!$this->getContainer()->application->userNeedsMFARecords())
			{
				$returnUrl = $this->getContainer()->router->route("index.php");
				$this->input->set('returnurl', base64_encode($returnUrl));

				return;
			}

			$user      = $this->getContainer()->userManager->getUser();
			$returnUrl = $this->getContainer()->router->route(
				sprintf(
					"index.php?view=users&task=edit&id=%s&collapseForMFA=1",
					$user->getId()
				)
			);

			$this->input->set('returnurl', base64_encode($returnUrl));

			return;
		}

		// $collapseForPasskey is TRUE
		$user         = $this->getContainer()->userManager->getUser();
		$needsPasskey = count((new Authentication())->getCredentialsRepository()->getAll($user->getId())) == 0;

		if (!$needsPasskey)
		{
			$returnUrl = $this->getContainer()->router->route("index.php");
			$this->input->set('returnurl', base64_encode($returnUrl));

			return;
		}

		$user      = $this->getContainer()->userManager->getUser();
		$returnUrl = $this->getContainer()->router->route(
			sprintf(
				"index.php?view=users&task=edit&id=%s&collapseForPasskey=1",
				$user->getId()
			)
		);

		$this->input->set('returnurl', base64_encode($returnUrl));
	}
}