<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Model\Users;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use ArrayObject;
use Awf\Uri\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;

/**
 * Links in emails and push notifications are absolute addresses of this installation, with the base address once.
 */
class NotificationLinksTest extends AbstractIntegrationTestCase
{
	private const BASE = 'https://panel.example.test/panel/';

	private ArrayObject $queued;

	private mixed $originalQueueFactory;

	private array $originalConfig = [];

	private array $originalServer;

	protected function setUp(): void
	{
		parent::setUp();

		$this->queued               = $queued = new ArrayObject();
		$this->originalServer       = $_SERVER;
		$this->originalQueueFactory = $this->container->queueFactory;

		unset($this->container['queueFactory']);
		$this->container['queueFactory'] = new class ($queued) {
			public function __construct(private ArrayObject $queued) {}

			public function makeQueue(string $type): object
			{
				return new class ($this->queued, $type) {
					public function __construct(private ArrayObject $queued, private string $type) {}

					public function push(object $item, mixed $time = null): void
					{
						$this->queued[] = [$this->type, json_decode($item->getData())];
					}
				};
			}
		};

		foreach (['live_site' => '', 'immediate_email' => 1] as $key => $default)
		{
			$this->originalConfig[$key] = $this->container->appConfig->get($key, $default);
		}

		$this->container->appConfig->set('immediate_email', 0);
	}

	protected function tearDown(): void
	{
		foreach ($this->originalConfig as $key => $value)
		{
			$this->container->appConfig->set($key, $value);
		}

		unset($this->container['queueFactory']);
		$this->container['queueFactory'] = $this->originalQueueFactory;
		$_SERVER                         = $this->originalServer;
		Uri::reset();

		parent::tearDown();
	}

	public static function emailProvider(): array
	{
		$cases = [];

		foreach (['web', 'CLI'] as $mode)
		{
			$cases[$mode . ' administrator'] = [$mode, 'sendRegistrationNotifyAdminEmail', 'ADMIN_URL', 'users'];
			$cases[$mode . ' activation']    = [$mode, 'sendRegistrationActivateEmail', 'ACTIVATION_URL', 'activate'];
			$cases[$mode . ' login']         = [$mode, 'sendRegistrationApprovedEmail', 'LOGIN_URL', 'login'];
		}

		return $cases;
	}

	#[DataProvider('emailProvider')]
	public function testRegistrationEmailLinks(string $mode, string $method, string $variable, string $expected): void
	{
		$user = $this->createUser();
		$this->useRequestMode($mode);

		$model = $this->container->mvcFactory->makeTempModel('Users');
		(new ReflectionMethod(Users::class, $method))->invoke($model, $user);

		$this->assertCount(1, $this->queued);
		$this->assertAbsoluteLink($this->queued[0][1]->email_variables->$variable, $expected);
	}

	public static function modeProvider(): array
	{
		return ['web' => ['web'], 'CLI' => ['CLI']];
	}

	#[DataProvider('modeProvider')]
	public function testPushNotificationLink(string $mode): void
	{
		$user = $this->createUser();
		$db   = $this->container->db;
		$db->setQuery(
			'INSERT INTO ' . $db->quoteName('#__push_subscriptions') . ' (' . implode(
				',', $db->quoteName(['user_id', 'endpoint', 'key_p256dh', 'key_auth'])
			) . ') VALUES (' . (int) $user->getId() . ", 'https://push.example.test/x', 'k', 'a')"
		)->execute();
		$this->useRequestMode($mode);

		$model = $this->container->mvcFactory->makeTempModel('Users');
		$data  = new \Awf\Registry\Registry(['template' => 'site_down']);
		(new ReflectionMethod(Users::class, 'enqueueWebPush'))->invoke($model, $data, 42, [(int) $user->getId()]);

		$this->assertCount(1, $this->queued);
		$this->assertAbsoluteLink(json_decode($this->queued[0][1]->payload)->url, '42');
	}

	private function useRequestMode(string $mode): void
	{
		if ($mode === 'CLI')
		{
			$this->container->appConfig->set('live_site', rtrim(self::BASE, '/'));
		}
		else
		{
			$this->container->appConfig->set('live_site', '');
			unset($_SERVER['REQUEST_URI']);
			$_SERVER['HTTPS']       = 'on';
			$_SERVER['HTTP_HOST']   = 'panel.example.test';
			$_SERVER['SCRIPT_NAME'] = '/panel/index.php';
			$_SERVER['PHP_SELF']    = '/panel/index.php';
			$_SERVER['QUERY_STRING'] = '';
		}

		Uri::reset();
	}

	private function assertAbsoluteLink(string $url, string $expected): void
	{
		$this->assertStringStartsWith(self::BASE, $url);
		$this->assertSame(1, substr_count($url, '://'), $url);
		$this->assertSame(1, substr_count($url, 'panel.example.test'), $url);
		$this->assertStringContainsString($expected, $url);
	}
}
