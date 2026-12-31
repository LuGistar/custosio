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
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Mvc\Controller;
use Awf\Uri\Uri;

/**
 * Self-registration from the form to the usable account, without prepared users.
 */
class RegistrationFlowTest extends AbstractControllerIntegrationTestCase
{
	use AccountFlowTrait;

	private const PASSWORD = 'Qw8!zk4#Vn2@pL7$rTx9';

	private string $username;

	private string $email;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpAccountFlow([]);

		$suffix         = bin2hex(random_bytes(4));
		$this->username = 'reg_' . $suffix;
		$this->email    = 'reg_' . $suffix . '@example.test';

		$this->loginAs(0);
	}

	protected function tearDown(): void
	{
		$this->tearDownAccountFlow();

		parent::tearDown();
	}

	private function register(array $overrides = []): Controller
	{
		return $this->dispatch(
			Users::class, 'register', array_merge(
				[
					'view'      => 'users',
					'username'  => $this->username,
					'email'     => $this->email,
					'name'      => 'New Person',
					'password'  => self::PASSWORD,
					'password2' => self::PASSWORD,
					$this->csrfToken() => 1,
				], $overrides
			)
		);
	}

	public function testSelfRegistrationFromFormToActivatedAccount(): void
	{
		[, , $type] = $this->outcome($this->register());
		$this->assertSame('success', $type);

		$rows = $this->rowsFor($this->username);
		$this->assertCount(1, $rows, 'Exactly one account must be created');
		$id = array_key_first($rows);
		$this->assertTrue((bool) $rows[$id]['block']);
		$this->assertNotEmpty($rows[$id]['registration']['secret'] ?? null);

		$mails = $this->mails();
		$this->assertCount(1, $mails);
		$this->assertSame('registration_activate', $mails[0]['template']);
		$this->assertSame($id, (int) $mails[0]['recipient_id']);

		parse_str((string) parse_url($mails[0]['email_variables']['ACTIVATION_URL'], PHP_URL_QUERY), $query);
		$url = $mails[0]['email_variables']['ACTIVATION_URL'];
		$this->assertStringStartsWith('https://panel.example.test/pp/', $url);
		$this->assertMatchesRegularExpression('#[?&/]' . $id . '\b|id=' . $id . '\b#', $url);

		$token = $mails[0]['email_variables']['TOKEN'];
		$this->queued->exchangeArray([]);

		[, , $type] = $this->outcome(
			$this->dispatch(
				Users::class, 'activate', [
					'view' => 'users', 'id' => $id, 'token' => $token, 'username' => $this->username,
					'password' => self::PASSWORD,
				]
			)
		);
		$this->assertSame('success', $type);

		$rows = $this->rowsFor($this->username);
		$this->assertCount(1, $rows);
		$this->assertFalse((bool) $rows[$id]['block']);
		$this->assertEmpty(array_filter($rows[$id]['registration'] ?? [], fn($x) => $x !== null));

		$mails = $this->mails('registration_approved');
		$this->assertCount(1, $mails);
		$this->assertSame($id, (int) $mails[0]['recipient_id']);
		$this->assertStringStartsWith('https://panel.example.test/pp/', $mails[0]['email_variables']['LOGIN_URL']);
	}

	public function testRegistrationForAdminApprovalMailsUserAndSuperUsers(): void
	{
		$this->container->appConfig->set('user_registration', 'admin');

		$this->register();

		$rows = $this->rowsFor($this->username);
		$this->assertCount(1, $rows);
		$id = array_key_first($rows);
		$this->assertTrue((bool) $rows[$id]['block']);

		$pending = $this->mails('registration_pending_admin');
		$this->assertCount(1, $pending);
		$this->assertSame($id, (int) ($pending[0]['recipient_id'] ?? 0));

		$notify = $this->mails('registration_notify_admin');
		$this->assertCount(1, $notify);
		$this->assertSame('superusers', $notify[0]['audience']);
	}

	public function testRegistrationDoesNotExposeMailQueueErrors(): void
	{
		unset($this->container['queueFactory']);
		$this->container['queueFactory'] = new class {
			public function makeQueue(string $type): object
			{
				throw new \RuntimeException('SQLSTATE: private queue details', 503);
			}
		};

		[$url, $message, $type] = $this->outcome($this->register());

		$this->assertSame('error', $type);
		$this->assertStringContainsString('task=register', $url);
		$this->assertSame($this->container->language->text('PANOPTICON_USERS_ERR_REGISTRATION_UNAVAILABLE'), $message);
		$this->assertStringNotContainsString('SQLSTATE', json_encode($this->logged->getArrayCopy()));
		$this->assertCount(1, $this->rowsFor($this->username));
	}

	public function testRegistrationStillExplainsValidationErrors(): void
	{
		$lang = $this->container->language;
		[, $message] = $this->outcome($this->register(['password2' => 'different']));
		$this->assertSame($lang->text('PANOPTICON_USERS_ERR_PASSWORD_MISMATCH'), $message);

		[, $message] = $this->outcome($this->register(['name' => '']));
		$this->assertSame($lang->text('PANOPTICON_USERS_ERR_EMPTY_NAME'), $message);

		[, $message] = $this->outcome($this->register(['password' => 'Ab1!x', 'password2' => 'Ab1!x']));
		$this->assertSame($lang->text('PANOPTICON_USERS_ERR_PASSWORD_TOOSHORT'), $message);
		$this->assertSame([], $this->rowsFor($this->username));
	}

	public function testRegistrationNeedsAConfiguredSiteUrl(): void
	{
		$this->container->appConfig->set('live_site', '');
		$_SERVER['HTTP_HOST'] = 'attacker.example';
		Uri::reset();

		[, $message, $type] = $this->outcome($this->register());

		$this->assertSame('error', $type);
		$this->assertSame(
			$this->container->language->text('PANOPTICON_USERS_ERR_REGISTRATION_UNAVAILABLE'), $message
		);
		$this->assertStringNotContainsString('live_site', $message);
		$this->assertSame([], $this->rowsFor($this->username));
		$this->assertSame([], $this->mails());
		$this->assertNotEmpty(
			array_filter(
				$this->logged->getArrayCopy(),
				fn($x) => $x[0] === 'error' && str_contains($x[1], 'live_site')
			)
		);
	}

	public function testExpiryMailNeverCarriesTheRequestHost(): void
	{
		$this->register();
		$id = array_key_first($this->rowsFor($this->username));

		$user = $this->container->userManager->getUser($id);
		$user->getParameters()->set('registration.created', time() - 100 * 86400);
		$this->container->userManager->saveUser($user);
		$this->queued->exchangeArray([]);

		$this->container->appConfig->set('live_site', '');
		$_SERVER['HTTP_HOST'] = 'attacker.example';
		Uri::reset();

		$this->dispatch(
			Users::class, 'activate', [
				'view' => 'users', 'id' => $id, 'token' => 'x', 'username' => 'x', 'password' => 'x',
			]
		);

		$this->assertStringNotContainsString('attacker', json_encode($this->mails()));
	}

	public function testApplyOnANewUserReturnsToThatUser(): void
	{
		$admin = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $admin->getId());

		$original = $_POST;
		$_POST    = [
			'view' => 'users', 'username' => $this->username, 'name' => 'New Person', 'email' => $this->email,
			'password' => self::PASSWORD, 'password2' => self::PASSWORD,
		];

		try
		{
			$controller = $this->dispatch(Users::class, 'apply', $_POST);
		}
		finally
		{
			$_POST = $original;
		}

		$id = array_key_first($this->rowsFor($this->username));
		$this->assertStringContainsString('id=' . $id, (string) $this->outcome($controller)[0]);
	}
}
