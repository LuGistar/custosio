<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Security\ReturnUrl;
use Akeeba\Panopticon\Controller\Trait\ACLTrait;
use Akeeba\Panopticon\Library\MultiFactorAuth\AttemptLimiter;
use Akeeba\Panopticon\Model\Backupcodes;
use Awf\Container\Container;
use Awf\Mvc\Controller;
use Awf\Uri\Uri;
use RuntimeException;

class Captive extends Controller
{
	use ACLTrait;

	public function __construct(?Container $container = null)
	{
		parent::__construct($container);

		$this->registerDefaultTask('captive');
	}

	public function execute($task)
	{
		$this->aclCheck($task);

		return parent::execute($task);
	}

	public function select()
	{
		$this->input->set('layout', 'select');

		return $this->captive();
	}

	public function captive(): bool
	{
		$user = $this->container->userManager->getUser();

		$this->container->application->getDocument()->getMenu()->disableMenu('main');

		// Only allow logged-in Users
		if ($user->getId() <= 0)
		{
			throw new RuntimeException($this->getLanguage()->text('AWF_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 403);
		}

		// Get the view object
		$viewLayout = $this->input->getString('layout', 'default');
		$view       = $this->getView();
		$view->setLayout($viewLayout);

		// If we're already logged in go to the site's home page
		if ($this->container->segment->get('panopticon.mfa_checked', 0) == 1)
		{
			$this->setRedirect($this->container->router->route('index.php'));

			return true;
		}

		// Pass the model to the view
		/** @var \Akeeba\Panopticon\Model\Captive $model */
		$model = $this->getModel();
		$view->setDefaultModel($model);

		/** @var Backupcodes $codesModel */
		$codesModel = $this->getModel('Backupcodes');
		$view->setModel('Backupcodes', $codesModel);

		// Pass the MFA record ID to the model
		$record_id = $this->input->getInt('record_id', null);
		$model->setState('record_id', $record_id);

		$view->setTask('captive');
		$view->setDoTask('captive');
		$view->display();

		return true;
	}

	/**
	 * Validate the MFA code entered by the user
	 *
	 * @return  bool
	 */
	public function validate(): bool
	{
		// CSRF Check
		$this->csrfProtection();

		$this->container->application->getDocument()->getMenu()->disableMenu('main');

		// The form was sent twice, e.g. with a double click: the first request has already used up the code.
		if ($this->container->segment->get('panopticon.mfa_checked', 0) == 1)
		{
			$this->setRedirect($this->container->router->route('index.php'));

			return true;
		}

		// Get the MFA parameters from the request
		$record_id  = $this->input->getInt('record_id', null);
		$code       = $this->input->getRaw('code', null);
		// A missing code, or a list, is simply a wrong one.
		$code       = is_string($code) ? $code : '';

		/** @var \Akeeba\Panopticon\Model\Captive $model */
		$model = $this->getModel();

		// Validate the MFA record
		$model->setState('record_id', $record_id);
		$record = $model->getRecord();

		if (empty($record))
		{
			throw new RuntimeException($this->getLanguage()->text('PANOPTICON_MFA_ERR_INVALID_METHOD'), 500);
		}

		// Validate the code
		$user = $this->container->userManager->getUser();

		// Count the attempt before looking at the code, which may also use up a backup code.
		$limiter = new AttemptLimiter($this->container);

		if (!$limiter->register((int) $user->getId()))
		{
			$this->container->loggerFactory->get('login')->warning(
				'Logged out (too many MFA attempts for this account)', ['username' => $user->getUsername()]
			);
			$this->container->userManager->logoutUser();
			$this->setRedirect(
				$this->container->router->route('index.php?view=login'),
				$this->getLanguage()->text('PANOPTICON_MFA_ERR_TOO_MANY_ATTEMPTS'),
				'error'
			);

			return true;
		}

		$results = $this->container->eventDispatcher->trigger('onMfaValidate', [$record, $user, $code]);
		$isValidCode = false;

		if ($record->method == 'backupcodes')
		{
			/** @var Backupcodes $codesModel */
			$codesModel = $this->getModel('Backupcodes');
			$results    = [$codesModel->isBackupCode($code, $user)];
		}

		$isValidCode = in_array(true, $results ?: []);

		if (!$isValidCode)
		{
			// Never log what was entered.
			$this->container->loggerFactory->get('login')->error(
				'Failed second factor', ['username' => $user->getUsername(), 'method' => $record->method]
			);

			// The code is wrong. Display an error and go back.
			$captiveURL = $this->container->router->route(
				sprintf(
					'index.php?view=captive&record_id=%d',
					$record_id
				)
			);
			$message    = $this->getLanguage()->text('PANOPTICON_MFA_ERR_INVALID_CODE');
			$this->setRedirect($captiveURL, $message, 'error');

			// Optionally count this as a login failure
			if ($this->getContainer()->appConfig->get('mfa_counts_as_login_failure', 0))
			{
				$loginFailureModel = $this->getContainer()->mvcFactory->makeModel('Loginfailures');
				$loginFailureModel->logFailure(true);
			}

			// Apply Maximum MFA tries
			$maxMFATries  = (int) $this->getContainer()->appConfig->get('mfa_max_tries', 3);
			$maxMFATries  = min(max($maxMFATries, 1), 10000);
			$currentTries = (int) $this->getContainer()->segment->get('panopticon.mfa.tries', 0);

			$this->getContainer()->segment->set('panopticon.mfa.tries', ++$currentTries);

			if ($currentTries >= $maxMFATries)
			{
				$logger   = $this->container->loggerFactory->get('login');
				$manager  = $this->container->userManager;
				$username = $manager->getUser()->getUsername();
				$router   = $this->container->router;

				$logger->info('Logged out (maximum MFA tries)', ['username' => $username]);
				$manager->logoutUser();

				$this->setRedirect(
					$router->route('index.php?view=login'),
					$this->getContainer()->language->text('PANOPTICON_APP_ERR_MFA_LOGOUT')
				);
			}

			return true;
		}
		
		// Update the Last Used, UA and IP columns
		$jNow = $this->container->dateFactory();

		$record->last_used = $jNow->toSql();

		// Only this column. The options may have changed since the record was loaded (used backup codes, the
		// signature counter of a passkey); writing the record back would undo that.
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->update($db->quoteName('#__mfa'))
			->set($db->quoteName('last_used') . ' = ' . $db->quote($record->last_used))
			->where($db->quoteName('id') . ' = ' . (int) $record->getId());
		$db->setQuery($query)->execute();

		$limiter->reset((int) $user->getId());

		// Flag the user as fully logged in
		$sessionSegment = $this->container->segment;
		$sessionSegment->set('panopticon.mfa_checked', 1);

		// Get the return URL stored by the plugin in the session
		$return_url = $sessionSegment->get('com_loginguard.return_url', '');
		$sessionSegment->remove('com_loginguard.return_url');

		// If the return URL is not set or not inside this site redirect to the site's front page
		if (empty($return_url) || !ReturnUrl::isSafe((string) $return_url))
		{
			$return_url = Uri::base();
		}

		$this->setRedirect($return_url);

		return true;
	}
}