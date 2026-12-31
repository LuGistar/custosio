<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Users;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\User\AccountChanged;
use Akeeba\Panopticon\Library\User\SessionGuard;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;

class AccountPersistenceTest extends AbstractControllerIntegrationTestCase
{
	public function testLoginCleanupPreservesConcurrentAdministrativeChanges(): void
	{
		$manager = $this->container->userManager;
		$user    = $this->createUser(['parameters' => [
			'acl.panopticon.super' => true,
			'pwreset.secret'       => 'pending',
			'webpush.prompt_until' => 123,
			'usergroups'           => [1, 2],
		]]);
		$id = (int) $user->getId();
		$this->loginAs($id);

		try
		{
			$login = $manager->getUser();
			$admin = $manager->getUser($id);
			$admin->setPrivilege('panopticon.super', false);
			$admin->getParameters()->set('block', true);
			$admin->getParameters()->set('webpush.prompt_state', 'never');
			$admin->getParameters()->set('usergroups', [2]);
			$admin->setPassword(bin2hex(random_bytes(16)));
			$manager->saveUser($admin);

			$login->getParameters()->set('webpush.prompt_until', 0);
			$login->getParameters()->set('usergroups', [1, 2, 3]);
			$this->container->mvcFactory->makeTempModel('Login')->resetPasswordResetRequests();

			foreach ([$login, $manager->getUser($id)] as $account)
			{
				$this->assertTrue((bool) $account->getParameters()->get('block'));
				$this->assertFalse($account->isSuperUser());
				$this->assertSame($admin->getPassword(), $account->getPassword());
				$this->assertSame([2, 3], $account->getParameters()->get('usergroups'));
				$this->assertSame('never', $account->getParameters()->get('webpush.prompt_state'));
				$this->assertSame(0, $account->getParameters()->get('webpush.prompt_until'));
				$this->assertEmpty($account->getParameters()->get('pwreset.secret'));
			}
		}
		finally
		{
			$this->loginAs(0);
		}
	}

	public function testSavingPreferencesDoesNotRenewAnOldSession(): void
	{
		$manager = $this->container->userManager;
		$login   = $this->createUser();
		$guard   = new SessionGuard($this->container);
		$this->container->segment->set('user_id', $login->getId());
		$guard->stamp($login);

		try
		{
			$admin = $manager->getUser($login->getId());
			$admin->setPassword(bin2hex(random_bytes(16)));
			$manager->saveUser($admin);
			$login->getParameters()->set('webpush.prompt_until', 0);
			$manager->saveUser($login);
			$this->assertSame($admin->getPassword(), $login->getPassword());
			$this->assertFalse($guard->enforce());
		}
		finally
		{
			$this->container->segment->clear();
		}
	}

	public function testTwoPasswordChangesConflictWithoutCommittingTheCallersTransaction(): void
	{
		$manager = $this->container->userManager;
		$first   = $this->createUser();
		$second  = $manager->getUser($first->getId());
		$db      = $this->container->db;
		$db->setQuery('SAVEPOINT before_password_change')->execute();
		$first->setPassword(bin2hex(random_bytes(16)));
		$manager->saveUser($first);
		$second->setPassword(bin2hex(random_bytes(16)));

		try
		{
			$manager->saveUser($second);
			$this->fail('A conflicting password change was accepted.');
		}
		catch (AccountChanged $e)
		{
			$this->assertSame(409, $e->getCode());
		}

		$this->assertSame($first->getPassword(), $manager->getUser($first->getId())->getPassword());
		$db->setQuery('ROLLBACK TO SAVEPOINT before_password_change')->execute();
		$this->assertNotSame($first->getPassword(), $manager->getUser($first->getId())->getPassword());
	}

	public function testDeletedUserIsNotRecreated(): void
	{
		$user    = $this->createUser();
		$manager = $this->container->userManager;
		$manager->deleteUser($user->getId());
		$this->expectException(AccountChanged::class);
		$this->expectExceptionCode(404);
		$manager->saveUser($user);
	}
}
