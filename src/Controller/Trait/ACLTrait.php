<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Controller\Trait;

use Akeeba\Panopticon\Exception\AccessDenied;
use Awf\Inflector\Inflector;
use Awf\Mvc\DataController;

defined('AKEEBA') || die;

trait ACLTrait
{
	/**
	 * Per-view and per-task privileges.
	 *
	 * The possible privileges are:
	 * - ø      : Forbidden (even to superusers)
	 * - #      : Public access (even when logged out)
	 * - ~      : Guest-only access (ONLY when logged out)
	 * - *      : Any logged-in access, even without any other explicit privileges
	 * - super    : Superusers. Always global.
	 * - addsites : May add sites (Superusers and Self-serve users). Always global.
	 * - view     : May view the site. Per site: only evaluated for the `sites` / `site` views, against every site ID of
	 *              the request. Anywhere else, or without a site ID, it is denied (fail closed).
	 * - manage   : May manage the site (edit, delete, update, back up, scan, schedule tasks, install extensions…). Per
	 *              site, as `view`.
	 * - publish  : May publish or unpublish the site. Per site, as `view`.
	 */
	protected array $aclChecks = [
		'about'         => [
			'*' => ['*'],
		],
		'api'           => [
			'*' => ['#'],
		],
		'apitokens'     => [
			'*' => ['*'],
		],
		'actionsummarytasks' => [
			'*' => ['*']
		],
		'captive'       => [
			'*' => ['*'],
		],
		'backuptasks'   => [
			// We use per-site privileges in this controller
			'*' => ['*'],
		],
		'checksumtasks' => [
			// We use per-site privileges in this controller
			'*' => ['*'],
		],
		'corechecksums' => [
			// We use per-site privileges in this controller
			'*' => ['*'],
		],
		'scannertasks'  => [
			// We use per-site privileges in this controller
			'*' => ['*'],
		],
		'coreupdates'   => [
			''          => ['*'],
			'default'          => ['*'],
			'browse'           => ['*'],
			'main'             => ['*'],
			'scheduledupdates' => ['*'],
			'cancelupdates'    => ['*'],
			'*'                => ['ø'],
		],
		'cron'          => [
			'*' => ['#'],
		],
		'dbtools'       => [
			'*' => ['super'],
		],
		'emails'        => [
			'*' => ['super'],
		],
		'extensioninstall' => [
			'default' => ['*'],
			'main'    => ['*'],
			'review'  => ['*'],
			'install' => ['*'],
			'*'       => ['ø'],
		],
		'extensions'    => [
			'default' => ['*'],
			'main'    => ['*'],
			'*'       => ['ø'],
		],
		'extupdates'    => [
			'default' => ['*'],
			'main'    => ['*'],
			'update'  => ['*'],
			'*'       => ['ø'],
		],
		'groups'        => [
			'*' => ['super'],
		],
		'log'           => [
			'*' => ['super'],
		],
		'login'         => [
			'*' => ['#'],
		],
		'mailtemplates' => [
			'*' => ['super'],
		],
		'main'          => [
			'dismisspermissionsnotice' => ['super'],
			'*'                        => ['*'],
		],
		'mfamethod'     => [
			'*' => ['*'],
		],
		'mfamethods'    => [
			'*' => ['*'],
		],
		'overrides'     => [
			// Per-site admin is enforced in Overrides::execute() (the per-site ACL block below only
			// applies to the sites/site views). These read tasks only need to pass this global gate so a
			// per-site admin who lacks a *global* privilege can reach that in-controller check. There is
			// deliberately no '*' fallback, so every write task (save/apply/remove/…) stays denied.
			'default' => ['*'],
			'browse'  => ['*'],
			'read'    => ['*'],
		],
		'passkeys' => [
			'*'         => ['*'],
			'challenge' => ['#'],
			'login'     => ['#'],
		],
		'phpinfo'       => [
			'*' => ['super'],
		],
		'pushsubscriptions' => [
			'*' => ['*'],
		],
		'passkey' => [
			'*'         => ['*'],
			'challenge' => ['#'],
			'login'     => ['#'],
		],
		'policies' => [
			'default' => ['#'],
			'tos'     => ['#'],
			'privacy' => ['#'],
			'edit'    => ['super'],
			'save'    => ['super'],
			'cancel'  => ['super'],
			'*'       => ['ø'],
		],
		'setup'         => [
			'cron' => ['super'],
			'*'    => ['#'],
		],
		'sites'         => [
			// Anyone can browse; their view will be limited to the sites they have a view privilege on.
			// IMPORTANT: `default` is necessary, it's used when we do not pass a task to the view.
			'default'                            => ['*'],
			'browse'                             => ['*'],
			'read'                               => ['*'],
			// To add a new site you need to be a Superuser or have the Self-serve flag
			'add'                                => ['addsites'],
			// To edit the Download Key you need to manage the site (this is finely checked in the controller)
			'dlkey'                              => ['*'],
			'savedlkey'                          => ['*'],
			// To edit, apply, or save you need to manage the site, or to add sites for a new one (these are finely
			// checked in the controller, against the real site)
			'edit'                               => ['*'],
			'apply'                              => ['*'],
			'save'                               => ['*'],
			// Only Superusers change a site's groups or owner, and Batch does exactly that (checked in the controller)
			'batch'                              => ['*'],
			// Cancelling changes nothing. With a site `id` every listed privilege would be required on that site.
			'cancel'                             => ['*'],
			// NOTE: task keys MUST be lower-case. hasAccess() lower-cases the incoming task before
			// looking it up here, so a camelCase key can never match and silently falls through to
			// the '*' => ['manage'] default, defeating the finer grants below.
			// The connection doctor needs the same permissions as the `save` task.
			'connectiondoctor'                   => ['*'],
			// The Joomla Update Doctor is read-only diagnostics; same coarse gate as the connection doctor
			// (the per-site privilege is enforced in the controller via canAddEditOrSave()).
			'updatedoctor'                       => ['*'],
			// Enabling global Debug logging changes site-wide configuration; restrict to Super Users.
			'setdebuglogging'                    => ['super'],
			// Reloading a site's information, and its extensions' information, only needs to view it (site is the
			// `id` param). It is not a privileged operation.
			'refreshsiteinformation'             => ['view'],
			'refreshextensionsinformation'       => ['view'],
			'refreshsections'                    => ['view'],
			// Actions which modify the site need to manage it (site is the `id` param).
			'fixjoomlacoreupdatesite'            => ['manage'],
			'schedulejoomlaupdate'               => ['manage'],
			'clearupdatescheduleerror'           => ['manage'],
			'clearextensionupdatesscheduleerror' => ['manage'],
			'unschedulejoomlaupdate'             => ['manage'],
			'schedulewordpressupdate'            => ['manage'],
			'unschedulewordpressupdate'          => ['manage'],
			'resetextensionupdate'               => ['manage'],
			'akeebabackupenqueue'                => ['manage'],
			'admintoolsenqueue'                  => ['manage'],
			'corechecksumsenqueue'               => ['manage'],
			// The extension/plugin update scheduling tasks identify the target site via `site_id`, not
			// `id` (which holds an extension id / plugin slug), so the per-site ACL check below (keyed on
			// `id`) would authorise the wrong object. Authority for these is enforced in-controller by
			// Sites::canScheduleUpdateForSite() against the real target site.
			'scheduleextensionupdate'            => ['*'],
			'schedulepluginupdate'               => ['*'],
			// Publishing and unpublishing are limited to Superusers and Managers of the site; Self-serve owners can't.
			'publish'                            => ['publish'],
			'unpublish'                          => ['publish'],
			// Anything else (delete, backup delete / relink, Admin Tools actions…) needs managing the site
			'*'                                  => ['manage'],
		],
		'reports'       => [
			// Anyone may open the reports browser: the model limits it to the reports of the sites the user can view.
			// Reports without a site are visible to Superusers only. Anything else stays Superuser-only.
			''        => ['*'],
			'default' => ['*'],
			'browse'  => ['*'],
			'main'    => ['*'],
			'*'       => ['super'],
		],
		'selfupdate'    => [
			'resumetasks' => ['super'],
			'*'           => ['super'],
		],
		'sysconfig'     => [
			'default'   => ['super'],
			'browse'    => ['super'],
			'save'      => ['super'],
			'apply'     => ['super'],
			'cancel'    => ['super'],
			'testemail' => ['super'],
		],
		'tasks'         => [
			// Explicitly allowed tasks. Not adding other tasks means they are implicitly disallowed, even to superusers.
			'default'   => ['super'],
			'browse'    => ['super'],
			'publish'   => ['super'],
			'unpublish' => ['super'],
			'remove'    => ['super'],
		],
		'userconsent' => [
			'*' => ['*'],
		],
		'users' => [
			// Explicitly allowed tasks. Using * because they have their own access control (I can view / edit myself).
			// Not adding other tasks means they are implicitly disallowed, even to superusers.
			'*'            => ['ø'],
			'pwreset'      => ['~'],
			'confirmreset' => ['~'],
			'register'     => ['~'],
			'activate'     => ['~'],
			'browse'       => ['super'],
			'default'      => ['super'],
			'add'          => ['super'],
			'remove'       => ['super'],
			'block'        => ['super'],
			'unblock'      => ['super'],
			'copy'         => ['ø'],
			'edit'         => ['*'],
			'read'         => ['*'],
			'save'         => ['*'],
			'apply'        => ['*'],
			'cancel'       => ['*'],
		],
		'updatesummarytasks' => [
			'*' => ['*']
		],
	];

	/**
	 * Make sure the current user may run what Controller::execute() is about to run for this task.
	 *
	 * The view is always this controller's, never something taken from the request. The task is checked both as it was
	 * requested and as it will run, see getExecutedTasks(). All of them have to be allowed.
	 *
	 * @param   string  $task  The task given to execute()
	 *
	 * @throws  AccessDenied
	 */
	protected function aclCheck(string $task): void
	{
		$viewName = strtolower($this->getName());

		// The rules may use the other form of the name, e.g. `log` for the Logs controller.
		if (!isset($this->aclChecks[$viewName]))
		{
			$viewName = Inflector::isSingular($viewName) ? Inflector::pluralize($viewName)
				: Inflector::singularize($viewName);
		}

		foreach ($this->getExecutedTasks($task) as $executedTask)
		{
			if (!$this->hasAccess($executedTask, $viewName))
			{
				throw new AccessDenied();
			}
		}
	}

	/**
	 * The names under which a requested task has to be allowed.
	 *
	 * AWF does not always run the task by the name it was requested: the data controllers replace `default` with a task
	 * which depends on the request, and a name the controller does not know runs its default page.
	 *
	 * @param   string  $task  The requested task
	 *
	 * @return  string[]
	 */
	private function getExecutedTasks(string $task): array
	{
		$task  = strtolower($task);
		$tasks = [$task];

		if ($task === 'default' && $this instanceof DataController)
		{
			$task    = strtolower($this->getCrudTask());
			$tasks[] = $task;
		}

		if (!isset($this->taskMap[$task]))
		{
			$tasks[] = 'default';
		}

		return array_unique($tasks);
	}

	/**
	 * Do the access rules allow the current user this task of this view?
	 *
	 * This only looks up the rules. Use aclCheck() to decide about a request.
	 */
	protected function hasAccess(string $task, string $view): bool
	{
		$view = strtolower($view);
		$task = strtolower($task);

		// Determine the configured privileges
		$requiredPrivileges = $this->aclChecks[$view][$task]
		                      ?? $this->aclChecks[$view]['*']
		                         ?? $this->aclChecks['*'][$task]
		                            ?? $this->aclChecks['*']['*']
		                               ?? [];

		// No ACLs for the entire view, or the specific task (without a '*' task fallback)? Implicitly forbidden.
		if (empty($requiredPrivileges))
		{
			return false;
		}

		$user = $this->container->userManager->getUser();

		// Special case: explicitly forbidden. Uses the 'ø' privilege.
		$isExplicitlyForbidden = array_reduce(
			$requiredPrivileges,
			fn($carry, $privilege) => $carry || $privilege === 'ø',
			false
		);

		if ($isExplicitlyForbidden)
		{
			return false;
		}

		// Special case: guest-only access.
		$guestOnly = array_reduce(
			$requiredPrivileges,
			fn(bool $carry, ?string $privilege) => $carry || $privilege === '~',
			false
		);

		if ($guestOnly)
		{
			return !$user->getId();
		}

		// Special case: public access. Requires the '#' privilege.
		if (!$user->getId())
		{
			return array_reduce(
				$requiredPrivileges,
				fn($carry, $privilege) => $carry && $privilege === '#',
				true
			);
		}

		$id = $this->input->getInt('id', 0);

		// The toolbar actions of the sites list name their sites in `cid` alone. Only the tasks which act on every entry
		// of that list are decided by it.
		$bySelection = in_array($task, ['remove', 'publish', 'unpublish'], true)
		               && !empty(array_filter($this->input->get('cid', [], 'array')));

		// Per-site privileges for the Site view
		if (in_array($view, ['sites', 'site']) && (!empty($id) || $bySelection))
		{
			return $this->hasAccessToSites($requiredPrivileges, $id);
		}

		// Global privileges for everything else. A per-site privilege has no site here, so it is denied.
		return array_reduce(
			$requiredPrivileges,
			fn($carry, $privilege) => $carry || $this->hasGlobalPrivilege($user, (string) $privilege),
			false
		);
	}

	/**
	 * Does the user have a privilege which is not about a particular site?
	 *
	 * @param   \Akeeba\Panopticon\Library\User\User  $user       The user to check
	 * @param   string                                  $privilege  The ACL token, e.g. `super`
	 *
	 * @return  bool
	 * @since   __DEPLOY_VERSION__
	 */
	private function hasGlobalPrivilege(\Akeeba\Panopticon\Library\User\User $user, string $privilege): bool
	{
		return match ($privilege)
		{
			'*' => true,
			// A public (`#`) task has no further requirement for guests (handled earlier). A logged-in user has
			// always needed to be a Superuser for it, as the old Superuser privilege implied every other one.
			'#', 'super' => $user->isSuperUser(),
			'addsites' => $user->canAddSites(),
			// view, manage, publish, and anything we do not know: fail closed
			default => false,
		};
	}

	/**
	 * Does the current user have all the privileges on every site the request names?
	 *
	 * DataController acts on `cid` in preference to `id`, and several tasks read `id` from the URL, which form data
	 * overrides in the request as a whole. Checking just one of these is not enough.
	 *
	 * @param   array  $requiredPrivileges  ACL tokens, see the list at the top of this trait.
	 * @param   int    $id                  The `id` of the request as a whole.
	 *
	 * @return  bool
	 */
	private function hasAccessToSites(array $requiredPrivileges, int $id): bool
	{
		$user    = $this->container->userManager->getUser();
		$siteIds = $id ? [$id] : [];

		if ($urlId = $this->input->get->getInt('id', 0))
		{
			$siteIds[] = $urlId;
		}

		foreach ($this->input->get('cid', [], 'array') as $value)
		{
			if (in_array($value, [null, '', 0, '0'], true))
			{
				continue;
			}

			// The database would happily read a number out of a string such as "12abc"
			if (!is_scalar($value) || !ctype_digit((string) $value))
			{
				return false;
			}

			$siteIds[] = (int) $value;
		}

		foreach (array_unique($siteIds) as $siteId)
		{
			foreach ($requiredPrivileges as $privilege)
			{
				$allowed = match ($privilege)
				{
					'*', '#' => true,
					'super' => $user->isSuperUser(),
					'addsites' => $user->canAddSites(),
					'view' => $user->canViewSite($siteId),
					'manage' => $user->canManageSite($siteId),
					'publish' => $user->canPublishSite($siteId),
					// Unknown tokens fail closed
					default => false,
				};

				if (!$allowed)
				{
					return false;
				}
			}
		}

		return true;
	}
}
