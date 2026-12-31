<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\User;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Library\Password\HIBPCheck;
use Akeeba\Panopticon\Library\Permissions\AccessPolicy;
use Akeeba\Panopticon\Library\Permissions\RemovedPrivileges;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Model\Groups;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Model\Trait\UserAvatarTrait;
use Awf\Container\ContainerAwareInterface;
use Awf\Container\ContainerAwareTrait;
use Awf\Registry\Registry;
use Psr\Log\LoggerInterface;

class User extends \Awf\User\User implements ContainerAwareInterface
{
	use UserAvatarTrait;
	use ContainerAwareTrait;

	/** @var array<string, true> Removed privilege names we already warned about. */
	private array $warnedRemoved = [];

	/** @var array<int, array{role: SiteRole, all_sites: bool, site_emails: bool}> */
	private array $groupGrants = [];

	public function __construct()
	{
		// Set up a default container for this object
		$this->setContainer(Factory::getContainer());
	}

	public function bind(&$data)
	{
		parent::bind($data);

		$this->groupGrants     = $this->loadGroupGrants();
	}

	/**
	 * What would be written if this object was saved now, without modifying it. The parameters are decoded JSON.
	 *
	 * @return  array{username: string, name: string, email: string, password: string, parameters: object}
	 */
	public function getStorableState(): array
	{
		$parameters = clone $this->getParameters();

		// The privilege plugins write all their flags when saving, also those which were not stored.
		foreach ($this->privileges as $name => $plugin)
		{
			foreach ($plugin->getPrivilegeNames() as $key)
			{
				$parameters->set('acl.' . $name . '.' . $key, $plugin->getPrivilege($key, false));
			}
		}

		return [
			'username'   => (string) $this->username,
			'name'       => (string) $this->name,
			'email'      => (string) $this->email,
			'password'   => (string) $this->password,
			'parameters' => self::decodeParameters(self::encodeParameters($parameters->toObject())),
		];
	}

	/**
	 * Take over the values of a stored row, keeping the parameters object which others may hold.
	 *
	 * @param   array  $row  The columns of the user account
	 */
	public function setStoredState(array $row): void
	{
		foreach (['id', 'username', 'name', 'email', 'password'] as $column)
		{
			$this->$column = $row[$column];
		}

		$groups     = json_encode($this->getParameters()->get('usergroups', []));
		$parameters = $this->getParameters()->toObject();

		foreach (array_keys(get_object_vars($parameters)) as $key)
		{
			unset($parameters->{$key});
		}

		foreach (get_object_vars((new Registry($row['parameters']))->toObject()) as $key => $value)
		{
			$parameters->{$key} = $value;
		}

		$this->readPrivileges();

		if (json_encode($this->getParameters()->get('usergroups', [])) !== $groups)
		{
			$this->groupGrants = $this->loadGroupGrants();
		}
	}

	/**
	 * Set the privileges to what the parameters say. A flag which is not there is not set.
	 */
	public function readPrivileges(): void
	{
		foreach ($this->privileges as $name => $plugin)
		{
			foreach ($plugin->getPrivilegeNames() as $key)
			{
				$plugin->setPrivilege($key, $this->getParameters()->get('acl.' . $name . '.' . $key, false));
			}
		}
	}

	public static function decodeParameters(?string $parameters): object
	{
		// Through the registry, which also reads the values of very old versions.
		$json = self::encodeParameters((new Registry($parameters))->toObject());

		return json_decode($json) ?: new \stdClass;
	}

	public static function encodeParameters(object $parameters): string
	{
		return json_encode($parameters, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
	}

	public function getPrivilege($privilege, $default = false)
	{
		// Privileges removed in 2.6.0 fail closed, whatever the user's stored data says. Even for Superusers.
		if (is_string($privilege) && RemovedPrivileges::isRemoved($privilege))
		{
			$this->warnAboutRemovedPrivilege($privilege);

			return false;
		}

		$result = parent::getPrivilege($privilege, $default);

		// The flags are strict: "false", "no" and the like are not set. The SQL conditions say the same.
		if ($privilege === 'panopticon.super' || $privilege === 'panopticon.selfserve')
		{
			$result = AccessPolicy::isFlagSet($result);
		}

		// The panopticon.super privilege magically grants you all other privileges
		if ($privilege !== 'panopticon.super')
		{
			return $result || $this->getPrivilege('panopticon.super', false);
		}

		return $result;
	}

	/**
	 * Is this user a Superuser?
	 *
	 * @return  bool
	 * @since   __DEPLOY_VERSION__
	 */
	public function isSuperUser(): bool
	{
		return (bool) $this->getPrivilege('panopticon.super');
	}

	/**
	 * Does this user have the Self-serve flag? Being a Superuser does not imply it.
	 *
	 * @return  bool
	 * @since   __DEPLOY_VERSION__
	 */
	public function isSelfServe(): bool
	{
		return AccessPolicy::isFlagSet(parent::getPrivilege('panopticon.selfserve'));
	}

	/**
	 * What each of the user's groups gives them: the role, whether it applies to all sites, whether its members get
	 * site emails.
	 *
	 * @return  array<int, array{role: SiteRole, all_sites: bool, site_emails: bool}>  Keyed by group ID
	 * @since   __DEPLOY_VERSION__
	 */
	public function getGroupGrants(): array
	{
		return $this->groupGrants;
	}

	/**
	 * May this user add sites? Superusers and Self-serve users.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canAddSites(): bool
	{
		return $this->getContainer()->accessPolicy->canAddSites($this);
	}

	/**
	 * May this user see the site, its extensions and its reports, and reload its information?
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canViewSite(Site|int $site): bool
	{
		return $this->getContainer()->accessPolicy->canView($this, $site);
	}

	/**
	 * May this user edit the site, run updates, backups and scans on it, and delete it?
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canManageSite(Site|int $site): bool
	{
		return $this->getContainer()->accessPolicy->canManage($this, $site);
	}

	/**
	 * May this user publish or unpublish the site? Never through Self-serve ownership alone.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canPublishSite(Site|int $site): bool
	{
		return $this->getContainer()->accessPolicy->canPublish($this, $site);
	}

	/**
	 * May this user change a site's groups or owner (also through Batch)? Superusers only.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canChangeSiteGroupsOrOwner(): bool
	{
		return $this->getContainer()->accessPolicy->canChangeGroupsOrOwner($this);
	}

	/**
	 * Can this user manage at least some site? Superusers, Self-serve users and members of a Manager group.
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function canManageAnySite(): bool
	{
		return $this->getContainer()->accessPolicy->canManageAnySite($this);
	}

	/**
	 * Is this user a member of any group whose role is Manager (all-sites groups included)?
	 *
	 * @since  __DEPLOY_VERSION__
	 */
	public function isInManagerGroup(): bool
	{
		return $this->getContainer()->accessPolicy->isInManagerGroup($this);
	}

	public function setPassword($password)
	{
		$this->setPreparedPassword($this->preparePassword($password));
	}

	/** Check and hash before entering a critical section. */
	public function preparePassword(string $password): string
	{
		if (
			$this->getContainer()->appConfig->get('password_hibp', 1)
			&& (new HIBPCheck($this->getContainer()))->isPasswordLeaked($password)
		)
		{
			throw new \RuntimeException(
				$this->getContainer()->language->text('PANOPTICON_SYSERROR_LEAKED_PASSWORD')
			);
		}

		return password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
	}

	/** Only accept the result of preparePassword(), never form input. */
	public function setPreparedPassword(string $hash): void
	{
		if (password_get_info($hash)['algo'] !== PASSWORD_BCRYPT)
		{
			throw new \InvalidArgumentException('Invalid password hash.');
		}

		$this->password = $hash;
	}


	/**
	 * Log, once per name for this user object, that code asked for a privilege removed in 2.6.0.
	 *
	 * @param   string  $privilege  The removed privilege name
	 *
	 * @return  void
	 * @since   __DEPLOY_VERSION__
	 */
	private function warnAboutRemovedPrivilege(string $privilege): void
	{
		if (isset($this->warnedRemoved[$privilege]))
		{
			return;
		}

		$this->warnedRemoved[$privilege] = true;

		try
		{
			/** @var LoggerInterface $logger */
			$logger = $this->getContainer()->loggerFactory->get('panopticon');
			$logger->warning(
				sprintf(
					'%s was removed in Panopticon 2.6.0; use %s instead.',
					$privilege,
					RemovedPrivileges::replacementFor($privilege)
				)
			);
		}
		catch (\Throwable)
		{
			// Logging must never break an access check.
		}
	}

	/**
	 * Load the 2.6.0 grants of the user's groups. Group IDs may be stored as numbers or as strings. Deleted groups
	 * are skipped.
	 *
	 * @return  array<int, array{role: SiteRole, all_sites: bool, site_emails: bool}>
	 */
	private function loadGroupGrants(): array
	{
		$groupIds = [];

		foreach ((array) ($this->getParameters()->get('usergroups', []) ?: []) as $gid)
		{
			if ((is_int($gid) || is_string($gid)) && ctype_digit((string) $gid) && (int) $gid > 0)
			{
				$groupIds[] = (int) $gid;
			}
		}

		$groupIds = array_values(array_unique($groupIds));

		if (empty($groupIds))
		{
			return [];
		}

		$db    = $this->getContainer()->db;
		$query = $db->getQuery(true)
			->select(array_map($db->quoteName(...), ['id', 'role', 'all_sites', 'site_emails']))
			->from($db->quoteName('#__groups'))
			->where($db->quoteName('id') . ' IN(' . implode(',', array_map($db->quote(...), $groupIds)) . ')');

		$grants = [];

		foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row)
		{
			$role = SiteRole::fromStored($row->role);

			$grants[(int) $row->id] = [
				'role'        => $role,
				'all_sites'   => !empty($row->all_sites),
				'site_emails' => Groups::siteEmailsFor($role, $row->site_emails),
			];
		}

		return $grants;
	}
}
