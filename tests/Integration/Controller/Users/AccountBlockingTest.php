<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Users;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Users;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Api\TokenAuthentication;
use Akeeba\Panopticon\Library\Notification\RecipientResolver;
use Akeeba\Panopticon\Library\User\SessionGuard;
use Akeeba\Panopticon\Model\Users as UsersModel;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\User\User;
use RuntimeException;

/**
 * Approving, blocking and unblocking accounts, and what a blocked account can still do.
 */
class AccountBlockingTest extends AbstractControllerIntegrationTestCase
{
	use AccountFlowTrait;

	private User $admin;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpAccountFlow(['user_registration' => 'admin']);

		$this->admin = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $this->admin->getId());
	}

	protected function tearDown(): void
	{
		unset($_SERVER['HTTP_AUTHORIZATION']);
		$this->container->segment->remove('user_id');
		$this->tearDownAccountFlow();

		parent::tearDown();
	}

	private function pending(string $type = 'admin', array $parameters = []): User
	{
		return $this->createUser(
			[
				'parameters' => array_merge(
					[
						'block'                             => true,
						'registration.created'              => time(),
						'registration.type'                 => $type,
						'registration.activation_tries'     => 0,
						'registration.secret'               => base64_encode('secret'),
					], $parameters
				),
			]
		);
	}

	private function reload(User $user): User
	{
		return $this->container->userManager->getUser($user->getId());
	}

	private function toggle(string $task, User $user): void
	{
		$this->dispatch(Users::class, $task, ['view' => 'users', 'cid' => [$user->getId()]]);
	}

	private function assertNoRegistrationValues(User $user): void
	{
		$parameters = $this->reload($user)->getParameters();

		foreach (['created', 'type', 'activation_tries', 'secret'] as $key)
		{
			$this->assertNull($parameters->get('registration.' . $key), $key);
		}
	}

	public function testSuperUserApprovesAPendingRegistration(): void
	{
		$user = $this->pending();

		$this->toggle('unblock', $user);

		$this->assertFalse((bool) $this->reload($user)->getParameters()->get('block'));
		$this->assertNoRegistrationValues($user);
		$mails = $this->mails('registration_approved');
		$this->assertCount(1, $mails);
		$this->assertSame((int) $user->getId(), (int) $mails[0]['recipient_id']);
	}

	public function testBlockingRemovesLeftOverRegistrationValues(): void
	{
		// Left over on an account approved by other means; the clean-up must not delete it once it is blocked.
		$user = $this->pending('self', ['block' => false, 'registration.created' => time() - 365 * 86400]);

		$this->toggle('block', $user);
		(new UsersModel($this->container))->cleanupStaleRegistrations();

		$this->assertNotNull($this->reload($user));
		$this->assertTrue((bool) $this->reload($user)->getParameters()->get('block'));
		$this->assertNoRegistrationValues($user);
	}

	public function testBlockingAPendingAccountLeavesItPending(): void
	{
		$user = $this->pending();

		$this->toggle('block', $user);

		$this->assertSame('admin', $this->reload($user)->getParameters()->get('registration.type'));
	}

	public function testOnlySuperUsersMayBlockAndUnblock(): void
	{
		$other  = $this->createUser();
		$target = $this->pending();
		$this->loginAs((int) $other->getId());

		foreach (['block', 'unblock'] as $task)
		{
			try
			{
				$this->toggle($task, $target);
				$this->fail($task . ' must be refused');
			}
			catch (AccessDenied)
			{
			}
		}

		$this->assertTrue((bool) $this->reload($target)->getParameters()->get('block'));
	}

	public function testBlockNeedsACsrfToken(): void
	{
		$user = $this->createUser();

		try
		{
			$this->dispatch(Users::class, 'block', ['view' => 'users', 'cid' => [$user->getId()]], false);
			$this->fail('A request without token must be refused');
		}
		catch (\Exception)
		{
		}

		$this->assertFalse((bool) $this->reload($user)->getParameters()->get('block'));
	}

	public function testNobodyCanBlockThemselves(): void
	{
		$this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);

		$this->toggle('block', $this->admin);

		$this->assertFalse((bool) $this->reload($this->admin)->getParameters()->get('block'));
	}

	public function testTheLastActiveSuperUserCanNotBeBlockedOrDeleted(): void
	{
		// Other tests may have left Super Users behind; only the ones made here count. Rolled back afterwards.
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)->delete($db->qn('#__users'))
				->where($db->qn('id') . ' != ' . (int) $this->admin->getId())
				->where($this->container->accessPolicy->superuserCondition())
		)->execute();

		$this->createUser(['parameters' => ['acl.panopticon.super' => 1, 'block' => true]]);
		$model = new UsersModel($this->container);

		$this->assertFalse($model->canSelfDelete((int) $this->admin->getId()));

		$this->loginAs(0);

		try
		{
			$model->setBlocked((int) $this->admin->getId(), true);
			$this->fail('Blocking the last active Super User must be refused');
		}
		catch (RuntimeException)
		{
		}

		$this->assertFalse((bool) $this->reload($this->admin)->getParameters()->get('block'));
	}

	public function testBlockingEndsAnExistingSession(): void
	{
		$user = $this->createUser();
		$this->container->segment->set('user_id', $user->getId());
		$guard = new SessionGuard($this->container);
		$guard->stamp($user);

		$this->assertTrue($guard->enforce());

		$this->loginAs((int) $this->admin->getId());
		$this->toggle('block', $user);

		$this->assertFalse($guard->enforce());
		$this->assertSame(0, (int) $this->container->segment->get('user_id', 0));
		$this->assertSame(0, (int) $this->container->userManager->getUser()->getId());
	}

	public function testBlockedAccountsCanNotUseApiTokens(): void
	{
		$user  = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$token = $this->createApiToken((int) $user->getId());
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token['token'];

		$this->assertSame((int) $user->getId(), (new TokenAuthentication($this->container))->authenticateRequest());

		$this->loginAs((int) $this->admin->getId());
		$this->toggle('block', $user);
		$this->loginAs(0);

		$this->assertNull((new TokenAuthentication($this->container))->authenticateRequest());
		$this->assertSame(0, (int) $this->container->userManager->getUser()->getId());
	}

	public function testBlockedAccountsCanNotResetTheirPasswordAndGetNoSiteMails(): void
	{
		$user  = $this->createUser(['parameters' => ['acl.panopticon.super' => 1, 'block' => true]]);
		$model = new UsersModel($this->container);

		$this->assertFalse($model->canResetPassword($this->reload($user)));

		$ids = array_map(
			fn($x) => (int) $x->id,
			(new RecipientResolver($this->container))->findUsers('superusers', null, null, ['id'])
		);

		$this->assertContains((int) $this->admin->getId(), $ids);
		$this->assertNotContains((int) $user->getId(), $ids);
	}
}
