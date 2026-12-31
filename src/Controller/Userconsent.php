<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Trait\ACLTrait;
use Akeeba\Panopticon\Controller\Trait\MfaPassedTrait;
use Akeeba\Panopticon\Model\Users;
use Awf\Container\Container;
use Awf\Mvc\Controller;
use RuntimeException;

class Userconsent extends Controller
{
	use ACLTrait;
	use MfaPassedTrait;

	public function __construct(?Container $container = null)
	{
		// There is no Userconsent model; without this, displaying the page fails.
		$this->modelName = 'Users';

		parent::__construct($container);
	}

	public function execute($task)
	{
		$this->aclCheck($task);

		return parent::execute($task);
	}

	public function agree(): void
	{
		$this->csrfProtection();
		$this->assertMfaPassed();

		$user = $this->container->userManager->getUser();

		if (!$user->getId())
		{
			$this->setRedirect($this->container->router->route('index.php?view=login'));

			return;
		}

		/** @var Users $model */
		$model = $this->container->mvcFactory->makeTempModel('Users');
		$model->setConsent($user->getId());

		$this->setRedirect(
			$this->container->router->route('index.php?view=main'),
			$this->getLanguage()->text('PANOPTICON_USERCONSENT_MSG_AGREED')
		);
	}

	public function decline(): void
	{
		$this->csrfProtection();

		// Logging out empties the session; destroying it as well would lose the message.
		$this->container->userManager->logoutUser();

		$this->setRedirect(
			$this->container->router->route('index.php?view=login'),
			$this->getLanguage()->text('PANOPTICON_USERCONSENT_MSG_DECLINED')
		);
	}

	public function export(): void
	{
		$this->assertMfaPassed();

		$user = $this->container->userManager->getUser();

		if (!$user->getId())
		{
			$this->setRedirect($this->container->router->route('index.php?view=login'));

			return;
		}

		/** @var Users $model */
		$model = $this->container->mvcFactory->makeTempModel('Users');
		$xml   = $model->exportUserDataXml($user->getId());

		$filename = sprintf('panopticon-userdata-%s-%s.xml', $user->getUsername(), date('Ymd-His'));

		@ob_end_clean();
		header('Content-Type: application/xml; charset=utf-8');
		header('Content-Disposition: attachment; filename="' . $filename . '"');
		header('Content-Length: ' . strlen($xml));
		header('Cache-Control: no-cache, no-store, must-revalidate');

		echo $xml;

		$this->container->application->close();
	}

	public function deleteaccount(): void
	{
		$this->csrfProtection();
		$this->assertMfaPassed();

		$user = $this->container->userManager->getUser();

		if (!$user->getId())
		{
			$this->setRedirect($this->container->router->route('index.php?view=login'));

			return;
		}

		// Verify the typed username matches
		$typedUsername = $this->input->post->getString('confirm_username', '');

		if ($typedUsername !== $user->getUsername())
		{
			$this->setRedirect(
				$this->container->router->route('index.php?view=userconsent'),
				$this->getLanguage()->text('PANOPTICON_USERCONSENT_ERR_USERNAME_MISMATCH'),
				'error'
			);

			return;
		}

		/** @var Users $model */
		$model  = $this->container->mvcFactory->makeTempModel('Users');
		$userId = $user->getId();

		$error = null;

		try
		{
			// The model checks again under its lock, so two Super Users can not both leave as "not the last one".
			if ($model->canSelfDelete($userId))
			{
				$model->setState('self_delete', true);
				$model->find($userId);
				$model->delete($userId);
			}
			else
			{
				$error = $this->getLanguage()->text('PANOPTICON_USERCONSENT_ERR_CANNOT_SELF_DELETE');
			}
		}
		catch (RuntimeException $e)
		{
			if (!in_array($e->getCode(), [403, 503], true))
			{
				throw $e;
			}

			$error = $e->getMessage();
		}

		if ($error !== null)
		{
			$this->setRedirect(
				$this->container->router->route('index.php?view=userconsent'), $error, 'error'
			);

			return;
		}

		// Ends the session of the deleted account, keeping the message below
		$this->container->userManager->logoutUser();

		$this->setRedirect(
			$this->container->router->route('index.php?view=login'),
			$this->getLanguage()->text('PANOPTICON_USERCONSENT_MSG_ACCOUNT_DELETED')
		);
	}
}
