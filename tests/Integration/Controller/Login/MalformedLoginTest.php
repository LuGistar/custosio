<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Login;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Login;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Utils\Ip;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A login request whose fields are not text is a failed login, not an internal error.
 */
class MalformedLoginTest extends AbstractControllerIntegrationTestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		// Failures are recorded per address, and there is none on the command line
		Ip::setIp('192.0.2.7');
	}

	protected function tearDown(): void
	{
		Ip::setIp(null);
		$this->container->db->setQuery('DELETE FROM ' . $this->container->db->quoteName('#__login_failures'))->execute();

		parent::tearDown();
	}

	public static function fieldProvider(): array
	{
		return [
			'username' => [['username' => ['x'], 'password' => 'x']],
			'password' => [['username' => 'x', 'password' => ['x']]],
			'secret'   => [['username' => 'x', 'password' => 'x', 'secret' => ['x']]],
			'all'      => [['username' => ['x'], 'password' => ['x'], 'secret' => [['x']]]],
		];
	}

	#[DataProvider('fieldProvider')]
	public function testFieldsWhichAreNotTextAreAFailedLogin(array $fields): void
	{
		$this->loginAs(0);
		$before = $this->failures();

		$controller = $this->dispatch(Login::class, 'login', $fields + ['view' => 'login']);
		$redirect   = (new \ReflectionProperty(\Awf\Mvc\Controller::class, 'redirect'))->getValue($controller);

		$this->assertStringContainsString('login', (string) $redirect);
		$this->assertSame(0, (int) $this->container->userManager->getUser()->getId());
		$this->assertSame($before + 1, $this->failures());
	}

	private function failures(): int
	{
		$db = $this->container->db;

		return (int) $db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName('#__login_failures'))->loadResult();
	}
}
