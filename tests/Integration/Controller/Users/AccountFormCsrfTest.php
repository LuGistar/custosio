<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Users;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Login;
use Akeeba\Panopticon\Controller\Users;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\User\User;

/**
 * The forms of the logged-out account pages need the anti-CSRF token when submitted, but not when opened.
 */
class AccountFormCsrfTest extends AbstractControllerIntegrationTestCase
{
	use AccountFlowTrait;

	private const NEW_PASSWORD = 'Zr5$mB8!qW3#nK6@yHd1';

	private User $user;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpAccountFlow(['pwreset_mintime' => 0]);
		$this->user = $this->createUser();
		$this->loginAs(0);
	}

	protected function tearDown(): void
	{
		$this->tearDownAccountFlow();

		parent::tearDown();
	}

	private function refused(string $task, array $input): void
	{
		$controller = $this->dispatch(Users::class, $task, ['view' => 'users'] + $input, false);
		[$url, $message] = $this->outcome($controller);

		$this->assertStringContainsString('task=' . $task, html_entity_decode($url));
		$this->assertStringNotContainsString('token=', $url);
		$this->assertSame($this->container->language->text('PANOPTICON_APP_ERR_FORM_EXPIRED'), $message);
	}

	public function testExpiredLoginReturnsToLoginWithoutCountingAFailure(): void
	{
		$controller = $this->dispatch(Login::class, 'login', ['view' => 'login', 'token' => 'expired']);
		[$url, $message] = $this->outcome($controller);

		$this->assertStringContainsString('view=login', $url);
		$this->assertSame($this->container->language->text('PANOPTICON_APP_ERR_FORM_EXPIRED'), $message);
		$this->assertEmpty($this->logged->getArrayCopy());
	}

	private function reload(): User
	{
		return $this->container->userManager->getUser($this->user->getId());
	}

	public function testResetRequestNeedsTheToken(): void
	{
		$this->refused('pwreset', ['username' => $this->user->getUsername(), 'email' => $this->user->getEmail()]);

		$this->assertNull($this->reload()->getParameters()->get('pwreset.secret'));
		$this->assertSame([], $this->mails());
	}

	public function testResetRequestWithTheTokenIsAccepted(): void
	{
		$this->dispatch(
			Users::class, 'pwreset', [
				'view' => 'users', 'username' => $this->user->getUsername(), 'email' => $this->user->getEmail(),
				'token' => $this->csrfToken(),
			]
		);

		$this->assertCount(1, $this->mails('pwreset'));
	}

	public function testSettingTheNewPasswordNeedsTheToken(): void
	{
		$secret = random_bytes(64);
		$user   = $this->reload();
		$user->getParameters()->set('pwreset.secret', base64_encode($secret));
		$user->getParameters()->set('pwreset.timestamp', time());
		$this->container->userManager->saveUser($user);
		$token = hash_hmac('sha1', implode(':', [$user->getEmail(), $user->getUsername(), $user->getPassword()]), $secret);
		$input = ['id' => $user->getId(), 'token' => $token, 'password' => self::NEW_PASSWORD];

		$this->refused('confirmreset', $input);
		$this->assertFalse(password_verify(self::NEW_PASSWORD, $this->reload()->getPassword()));

		// The mailed link and the form of the page it opens: the reset token is not the anti-CSRF token.
		$this->dispatch(Users::class, 'confirmreset', ['view' => 'users'] + $input + [$this->csrfToken() => 1], false);
		$this->assertTrue(password_verify(self::NEW_PASSWORD, $this->reload()->getPassword()));
	}

	public function testRegistrationNeedsTheToken(): void
	{
		$name = 'csrf_' . bin2hex(random_bytes(4));

		$this->refused(
			'register', [
				'username' => $name, 'email' => $name . '@example.test', 'name' => 'Person',
				'password' => self::NEW_PASSWORD, 'password2' => self::NEW_PASSWORD,
			]
		);

		$this->assertSame([], $this->rowsFor($name));
	}

	public function testOpeningAResetLinkNeedsNoToken(): void
	{
		ob_start();

		try
		{
			$this->dispatch(
				Users::class, 'confirmreset',
				['view' => 'users', 'id' => $this->user->getId(), 'token' => str_repeat('a', 40)], false
			);
		}
		finally
		{
			$html = ob_get_clean();
		}

		$this->assertStringContainsString('name="' . $this->csrfToken() . '" value="1"', $html);
	}
}
