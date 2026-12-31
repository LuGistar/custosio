<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\CliCommand;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\GroupAdd;
use Akeeba\Panopticon\CliCommand\GroupList;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Model\Groups;
use Akeeba\Panopticon\CliCommand\UserAdd;
use Akeeba\Panopticon\CliCommand\UserCreate;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * user:create, user:add and group:add must exit with 0 when they succeed, and with a non-zero code (and an error
 * message) when they fail. The success check must not depend on the return value of AWF's saveUser(), which is void.
 *
 * @since 2.5.0
 */
class UserAndGroupExitCodeTest extends AbstractIntegrationTestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		// Skip the live haveibeenpwned.com call; it is irrelevant to what is being tested.
		$this->container->appConfig->set('password_hibp', 0);
	}

	public function testUserCreateSucceeds(): void
	{
		$username = $this->randomUsername();
		$tester   = $this->makeTester(new UserCreate(), 'user:create');

		$exitCode = $tester->execute($this->userOptions($username), ['interactive' => false]);

		$this->assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
		$this->assertStringContainsString('Successfully saved user', $tester->getDisplay());

		$user = $this->container->userManager->getUserByUsername($username);
		$this->assertNotEmpty($user);
		$this->assertTrue($user->getPrivilege('panopticon.super'));
	}

	public function testUserCreateFailsForExistingUserWithoutOverwrite(): void
	{
		$username = $this->randomUsername();
		$tester   = $this->makeTester(new UserCreate(), 'user:create');

		$this->assertSame(Command::SUCCESS, $tester->execute($this->userOptions($username), ['interactive' => false]));
		$this->assertSame(Command::FAILURE, $tester->execute($this->userOptions($username), ['interactive' => false]));
		$this->assertStringContainsString('already exists', $tester->getDisplay());
	}

	public function testUserAddSucceeds(): void
	{
		$username = $this->randomUsername();
		$tester   = $this->makeTester(new UserAdd(), 'user:add');

		$exitCode = $tester->execute(
			$this->userOptions($username) + ['--permission' => ['panopticon.selfserve']],
			['interactive' => false]
		);

		$this->assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
		$this->assertStringContainsString('Successfully saved user', $tester->getDisplay());

		$user = $this->container->userManager->getUserByUsername($username);
		$this->assertNotEmpty($user);
		$this->assertTrue($user->getPrivilege('panopticon.selfserve'));
		$this->assertFalse($user->getPrivilege('panopticon.super'));
	}

	/**
	 * @dataProvider removedPermissionProvider
	 */
	public function testUserAddRefusesRemovedPermissions(string $name, string $replacement): void
	{
		$username = $this->randomUsername();
		$tester   = $this->makeTester(new UserAdd(), 'user:add');

		$exitCode = $tester->execute(
			$this->userOptions($username) + ['--permission' => [$name]],
			['interactive' => false]
		);
		$display  = preg_replace('/\s+/', ' ', $tester->getDisplay());

		$this->assertSame(Command::FAILURE, $exitCode);
		$this->assertStringContainsString($name . ' was removed in Panopticon 2.6.0. Use ' . $replacement . ' instead.', $display);
		$this->assertEmpty($this->container->userManager->getUserByUsername($username));
	}

	public static function removedPermissionProvider(): array
	{
		return [
			['panopticon.view', 'membership of a group with the Viewer role (an all-sites group for every site)'],
			['panopticon.run', 'membership of a group with the Manager role'],
			['panopticon.admin', 'membership of a group with the Manager role'],
			['panopticon.addown', 'panopticon.selfserve'],
			['panopticon.editown', 'panopticon.selfserve'],
		];
	}

	public function testUserAddRefusesUnknownPermission(): void
	{
		$username = $this->randomUsername();
		$tester   = $this->makeTester(new UserAdd(), 'user:add');

		$exitCode = $tester->execute(
			$this->userOptions($username) + ['--permission' => ['panopticon.bogus']],
			['interactive' => false]
		);

		$this->assertSame(Command::FAILURE, $exitCode);
		$this->assertStringContainsString('Unknown permission', $tester->getDisplay());
		$this->assertEmpty($this->container->userManager->getUserByUsername($username));
	}

	public function testUserAddStoresSuperFlag(): void
	{
		$username = $this->randomUsername();
		$tester   = $this->makeTester(new UserAdd(), 'user:add');

		$this->assertSame(
			Command::SUCCESS,
			$tester->execute($this->userOptions($username) + ['--permission' => ['panopticon.super']], ['interactive' => false])
		);
		$this->assertTrue($this->container->userManager->getUserByUsername($username)->isSuperUser());
	}

	public function testUserAddFailsForExistingUserWithoutOverwrite(): void
	{
		$username = $this->randomUsername();
		$tester   = $this->makeTester(new UserAdd(), 'user:add');

		$this->assertSame(Command::SUCCESS, $tester->execute($this->userOptions($username), ['interactive' => false]));
		$this->assertSame(Command::FAILURE, $tester->execute($this->userOptions($username), ['interactive' => false]));
		$this->assertStringContainsString('already exists', $tester->getDisplay());
	}

	/**
	 * @dataProvider weakPasswordProvider
	 */
	public function testUserCommandsRejectWeakPasswords(string $password): void
	{
		foreach (['user:create' => new UserCreate(), 'user:add' => new UserAdd()] as $name => $command)
		{
			$username = $this->randomUsername();
			$tester   = $this->makeTester($command, $name);
			$input    = ['--password' => $password] + $this->userOptions($username);

			$this->assertSame(Command::FAILURE, $tester->execute($input, ['interactive' => false]), $name);
			$this->assertStringContainsString('password', strtolower($tester->getDisplay()));
			$this->assertEmpty($this->container->userManager->getUserByUsername($username), $name);

			if ($password !== '')
			{
				$this->assertStringNotContainsString($password, $tester->getDisplay(), $name);
			}
		}
	}

	public static function weakPasswordProvider(): array
	{
		return [
			'empty'            => [''],
			'former default'   => ['admin'],
			'too short'        => ['Ab1!Ab1!'],
			'known bad'        => ['password1234'],
			'repetitive'       => ['Ab1!Ab1!Ab1!Ab1!'],
			'too long'         => [str_repeat('Qw8!zk4#Vn2@pL7$rTx9', 13)],
		];
	}

	public function testOverwriteRejectsWeakPasswordAndKeepsTheOldOne(): void
	{
		foreach (['user:create' => new UserCreate(), 'user:add' => new UserAdd()] as $name => $command)
		{
			$username = $this->randomUsername();
			$tester   = $this->makeTester($command, $name);
			$input    = $this->userOptions($username);

			$this->assertSame(Command::SUCCESS, $tester->execute($input, ['interactive' => false]), $name);

			$weak = ['--password' => 'admin', '--overwrite' => true] + $input;

			$this->assertSame(Command::FAILURE, $tester->execute($weak, ['interactive' => false]), $name);
			$this->assertTrue(
				$this->container->userManager->getUserByUsername($username)
					->verifyPassword($input['--password']),
				$name
			);
		}
	}

	public function testInteractivePasswordPromptAppliesTheSharedRules(): void
	{
		foreach (['user:create' => new UserCreate(), 'user:add' => new UserAdd()] as $name => $command)
		{
			$username = $this->randomUsername();
			$tester   = $this->makeTester($command, $name);
			$input    = $this->userOptions($username);
			$strong   = $input['--password'];
			unset($input['--password']);

			// Refused first, then accepted and repeated
			$tester->setInputs(['Ab1!Ab1!Ab1!Ab1!', $strong, $strong]);

			$this->assertSame(Command::SUCCESS, $tester->execute($input), $tester->getDisplay());
			$this->assertStringContainsString('repeats the same characters', $tester->getDisplay(), $name);
			$this->assertTrue($this->container->userManager->getUserByUsername($username)->verifyPassword($strong), $name);
		}
	}

	public function testUserCreateIfNoSuperUserSkipsWhenOneExists(): void
	{
		$tester = $this->makeTester(new UserCreate(), 'user:create');
		$this->assertSame(Command::SUCCESS, $tester->execute($this->userOptions($this->randomUsername()), ['interactive' => false]));

		$username = $this->randomUsername();
		$input    = ['--password' => '', '--if-no-superuser' => true] + $this->userOptions($username);

		$this->assertSame(Command::SUCCESS, $tester->execute($input, ['interactive' => false]), $tester->getDisplay());
		$this->assertEmpty($this->container->userManager->getUserByUsername($username));
	}

	public function testUserCreateIfNoSuperUserRecognisesTheFlagStoredAsString(): void
	{
		$db = $this->container->db;
		$db->setQuery($db->getQuery(true)->delete($db->quoteName('#__users')))->execute();

		$existing = $this->makeTester(new UserCreate(), 'user:create');
		$this->assertSame(Command::SUCCESS, $existing->execute($this->userOptions($this->randomUsername()), ['interactive' => false]));

		// user:config:set writes strings
		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__users'))
				->set($db->quoteName('parameters') . ' = ' . $db->quote('{"acl":{"panopticon":{"super":"1"}}}'))
		)->execute();

		$username = $this->randomUsername();
		$input    = ['--if-no-superuser' => true] + $this->userOptions($username);

		$this->assertSame(Command::SUCCESS, $this->makeTester(new UserCreate(), 'user:create')->execute($input, ['interactive' => false]));
		$this->assertEmpty($this->container->userManager->getUserByUsername($username));
	}

	public function testUserCreateIfNoSuperUserCreatesTheFirstOne(): void
	{
		// The test transaction is rolled back, so removing every user is safe.
		$db = $this->container->db;
		$db->setQuery($db->getQuery(true)->delete($db->quoteName('#__users')))->execute();

		$tester   = $this->makeTester(new UserCreate(), 'user:create');
		$username = $this->randomUsername();
		$input    = ['--if-no-superuser' => true] + $this->userOptions($username);

		$weak = ['--password' => 'admin'] + $input;
		$this->assertSame(Command::FAILURE, $tester->execute($weak, ['interactive' => false]));
		$this->assertEmpty($this->container->userManager->getUserByUsername($username));

		$this->assertSame(Command::SUCCESS, $tester->execute($input, ['interactive' => false]), $tester->getDisplay());
		$this->assertTrue($this->container->userManager->getUserByUsername($username)->isSuperUser());
	}

	public function testGroupAddSucceeds(): void
	{
		$title  = 'Test group ' . bin2hex(random_bytes(4));
		$tester = $this->makeTester(new GroupAdd(), 'group:add');

		$exitCode = $tester->execute(
			['--title' => $title, '--role' => 'viewer'],
			['interactive' => false]
		);

		$this->assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
		$this->assertStringContainsString('Successfully saved group', $tester->getDisplay());

		$group = $this->findGroup($title);
		$this->assertNotNull($group);
		$this->assertSame(SiteRole::VIEWER, $group->getRole());
		$this->assertFalse($group->appliesToAllSites());
	}

	/**
	 * @dataProvider roleProvider
	 */
	public function testGroupAddRolesAndSiteEmailDefault(string $role, bool $expectedEmails): void
	{
		$title  = 'Test group ' . bin2hex(random_bytes(4));
		$tester = $this->makeTester(new GroupAdd(), 'group:add');

		$this->assertSame(Command::SUCCESS, $tester->execute(['--title' => $title, '--role' => $role], ['interactive' => false]));

		$group = $this->findGroup($title);
		$this->assertSame($role, $group->getRole()->value);
		$this->assertSame($expectedEmails, $group->receivesSiteEmails());
	}

	public static function roleProvider(): array
	{
		return [
			'none'    => ['none', false],
			'viewer'  => ['viewer', false],
			'manager' => ['manager', true],
		];
	}

	public function testGroupAddAllSites(): void
	{
		$title  = 'Test group ' . bin2hex(random_bytes(4));
		$tester = $this->makeTester(new GroupAdd(), 'group:add');

		$this->assertSame(Command::SUCCESS, $tester->execute(['--title' => $title, '--role' => 'manager', '--all-sites' => true], ['interactive' => false]));
		$this->assertTrue($this->findGroup($title)->appliesToAllSites());
	}

	public function testGroupAddSiteEmailsBothForms(): void
	{
		$tester = $this->makeTester(new GroupAdd(), 'group:add');

		$on = 'Test group ' . bin2hex(random_bytes(4));
		$this->assertSame(Command::SUCCESS, $tester->execute(['--title' => $on, '--role' => 'viewer', '--site-emails' => true], ['interactive' => false]));
		$this->assertTrue($this->findGroup($on)->receivesSiteEmails());

		$off = 'Test group ' . bin2hex(random_bytes(4));
		$this->assertSame(Command::SUCCESS, $tester->execute(['--title' => $off, '--role' => 'manager', '--no-site-emails' => true], ['interactive' => false]));
		$this->assertFalse($this->findGroup($off)->receivesSiteEmails());
	}

	public function testGroupAddRejectsInvalidRole(): void
	{
		$title  = 'Test group ' . bin2hex(random_bytes(4));
		$tester = $this->makeTester(new GroupAdd(), 'group:add');

		$this->assertSame(Command::FAILURE, $tester->execute(['--title' => $title, '--role' => 'admin'], ['interactive' => false]));
		$this->assertStringContainsString('Invalid role', $tester->getDisplay());
		$this->assertNull($this->findGroup($title));
	}

	public function testGroupAddRequiresRoleWhenNotInteractive(): void
	{
		$title  = 'Test group ' . bin2hex(random_bytes(4));
		$tester = $this->makeTester(new GroupAdd(), 'group:add');

		$this->assertSame(Command::FAILURE, $tester->execute(['--title' => $title], ['interactive' => false]));
		$this->assertNull($this->findGroup($title));
	}

	public function testGroupAddNoLongerAcceptsPrivilegeOption(): void
	{
		$tester = $this->makeTester(new GroupAdd(), 'group:add');

		$this->expectException(\Symfony\Component\Console\Exception\InvalidOptionException::class);
		$tester->execute(['--title' => 'x', '--privilege' => ['panopticon.view']], ['interactive' => false]);
	}

	public function testGroupAddFailsForExistingGroupWithoutOverwrite(): void
	{
		$title  = 'Test group ' . bin2hex(random_bytes(4));
		$tester = $this->makeTester(new GroupAdd(), 'group:add');
		$input  = ['--title' => $title, '--role' => 'viewer'];

		$this->assertSame(Command::SUCCESS, $tester->execute($input, ['interactive' => false]));
		$this->assertSame(Command::FAILURE, $tester->execute($input, ['interactive' => false]));
		$this->assertStringContainsString('already exists', $tester->getDisplay());
	}

	public function testGroupListShowsRoleColumns(): void
	{
		$title  = 'Test group ' . bin2hex(random_bytes(4));
		$tester = $this->makeTester(new GroupAdd(), 'group:add');
		$this->assertSame(Command::SUCCESS, $tester->execute(['--title' => $title, '--role' => 'manager', '--all-sites' => true], ['interactive' => false]));

		$list = $this->makeTester(new GroupList(), 'group:list');
		$this->assertSame(Command::SUCCESS, $list->execute(['--format' => 'json', '--search' => $title], ['interactive' => false]));

		$rows = json_decode($list->getDisplay(), true);
		$this->assertIsArray($rows, $list->getDisplay());
		$row = array_values(array_filter($rows, fn($r) => $r['title'] === $title))[0] ?? null;
		$this->assertNotNull($row);
		$this->assertSame('manager', $row['role']);
		$this->assertSame('yes', $row['all_sites']);
		$this->assertSame('yes', $row['site_emails']);
		$this->assertArrayNotHasKey('privileges', $row);
	}

	private function findGroup(string $title): ?Groups
	{
		$model = $this->container->mvcFactory->makeTempModel('Groups');
		$model->setState('search', $title);

		return $model->get(true)->filter(fn($x) => $x->title === $title)->first();
	}

	private function makeTester(Command $command, string $name): CommandTester
	{
		$application = new Application('Akeeba Panopticon CLI', 'test');
		$application->setAutoExit(false);
		$application->add($command);

		return new CommandTester($application->find($name));
	}

	private function randomUsername(): string
	{
		return 'testuser_' . bin2hex(random_bytes(4));
	}

	private function userOptions(string $username): array
	{
		return [
			'--username' => $username,
			'--password' => 'Tst_' . bin2hex(random_bytes(12)),
			'--email'    => $username . '@example.invalid',
		];
	}
}
