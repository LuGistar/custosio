<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Controller\Api\V1\Site\Status as ApiStatus;
use Akeeba\Panopticon\Library\Enumerations\HealthStatus;
use Akeeba\Panopticon\Library\Mcp\Tool\GetSiteStatus;
use Akeeba\Panopticon\Library\Passkey\Authentication;
use Akeeba\Panopticon\Library\SoftwareVersions\PhpVersion;
use Akeeba\Panopticon\Library\SoftwareVersions\WordPressVersion;
use Akeeba\Panopticon\Library\Task\Attribute\AsTask;
use Akeeba\Panopticon\Library\Task\Status as TaskStatus;
use Akeeba\Panopticon\Library\User\User;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\DomainExpiration;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use Akeeba\Panopticon\View\Sites\Html as SitesView;
use Awf\Application\ApplicationServiceProvider;
use Awf\Registry\Registry;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The switches for outgoing connections: switched off means that no request is made and nothing is reported as wrong.
 */
class OutboundSwitchesTest extends AbstractControllerIntegrationTestCase
{
	use StubHttpTrait;

	private array $original = [];

	private int $requests = 0;

	protected function setUp(): void
	{
		parent::setUp();

		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}

		foreach (['eol_lookups' => true, 'whois_lookups' => true, 'avatars' => false] as $key => $default)
		{
			$this->original[$key] = $this->container->appConfig->get($key, $default);
		}

		$this->requests = 0;
		$this->clearPools();
		$this->loginAs((int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId());
	}

	protected function tearDown(): void
	{
		$this->restoreHttp();
		$this->clearPools();

		foreach ($this->original as $key => $value)
		{
			$this->container->appConfig->set($key, $value);
		}

		parent::tearDown();
	}

	public function testNoRequestForSupportDatesWhileSwitchedOff(): void
	{
		$this->stubHttp(
			function (): Response {
				$this->requests++;

				return new Response(200, [], '[]');
			}
		);
		$this->container->appConfig->set('eol_lookups', false);

		$php       = new PhpVersion($this->container);
		$wordPress = new WordPressVersion($this->container);

		$this->assertSame([], $php->getPhpEolInformation());
		$this->assertTrue($php->getVersionInformation('7.0.0')->unknown);
		$this->assertFalse($php->isEOL('7.0.0'));
		$this->assertFalse($php->isSecurity('7.0.0'));
		$this->assertNull($php->getLatestBranch());
		$this->assertFalse($wordPress->isEOL('4.0.0'));
		$this->assertSame(0, $this->requests);

		// The positive control, which also shows that "off" left nothing behind in the cache
		$this->container->appConfig->set('eol_lookups', true);
		(new PhpVersion($this->container))->getPhpEolInformation();
		(new WordPressVersion($this->container))->getWordPressEolInformation();

		$this->assertSame(2, $this->requests);
	}

	public static function statusReaderProvider(): array
	{
		return ['API' => [ApiStatus::class], 'MCP' => [GetSiteStatus::class]];
	}

	#[DataProvider('statusReaderProvider')]
	public function testPhpStatusWhileSwitchedOff(string $class): void
	{
		$this->container->appConfig->set('eol_lookups', false);

		$reader = new $class($this->container, $this->container->input);

		$area = (new \ReflectionMethod($class, 'getPhpStatus'))
			->invoke($reader, new Registry(['core' => ['php' => '7.0.0']]));

		$this->assertSame(HealthStatus::Unknown->value, $area['status']);
		$this->assertSame('lookup_disabled', $area['detail']['reason']);
		$this->assertSame('7.0.0', $area['detail']['version']);
		$this->assertFalse($area['detail']['eol']);
	}

	public function testPhpCardIsNeutralWhileSwitchedOff(): void
	{
		$this->container->appConfig->set('eol_lookups', false);

		$html = (string) $this->siteView(['core' => ['php' => '7.0.0']])->loadAnyTemplate('Sites/item_php');

		$this->assertStringContainsString($this->text('PANOPTICON_SITE_LBL_EOL_LOOKUPS_OFF'), $html);
		$this->assertStringNotContainsString('alert-danger', $html);
		$this->assertStringNotContainsString('alert-warning', $html);
		$this->assertStringNotContainsString('text-warning', $html);
	}

	public static function domainLookupProvider(): array
	{
		return ['switched off' => [false, 0], 'switched on' => [true, 1]];
	}

	#[DataProvider('domainLookupProvider')]
	public function testDomainLookup(bool $enabled, int $expected): void
	{
		$this->container->appConfig->set('whois_lookups', $enabled);

		$site = new class($this->container) extends Site {
			public array $asked = [];

			public function getName()
			{
				return 'site';
			}

			protected function loadDomainInfo(string $domain, int $timeout): mixed
			{
				$this->asked[] = $domain;

				return null;
			}
		};
		$site->url = 'https://www.' . bin2hex(random_bytes(6)) . '.example.test/api';

		$this->assertNull($site->getWhoIsInformation());
		$this->assertCount($expected, $site->asked);
	}

	#[DataProvider('domainLookupProvider')]
	public function testDomainExpirationMail(bool $enabled, int $expected): void
	{
		$this->container->appConfig->set('whois_lookups', $enabled);

		$id = (int) $this->createSite(
			['config' => json_encode(['whois' => ['expiration' => time() + 5 * 86400]])]
		)->getId();

		$task = new #[AsTask(name: 'domainexpiration', description: 'PANOPTICON_TASKTYPE_DOMAINEXPIRATION')]
		class($this->container) extends DomainExpiration {
			public array $mailed = [];

			protected function sendExpirationNotification(Site $site): void
			{
				$this->mailed[] = (int) $site->getId();
			}
		};

		$result = $task((object) ['params' => new Registry(['ids' => [$id], 'warnDays' => 10])], new Registry());

		$this->assertCount($expected, $task->mailed);

		if (!$enabled)
		{
			$this->assertSame(TaskStatus::OK->value, $result);
		}
	}

	#[DataProvider('domainLookupProvider')]
	public function testDomainCardWithAnExpiredStoredDate(bool $enabled): void
	{
		$this->container->appConfig->set('whois_lookups', $enabled);

		$html = (string) $this->siteView(['whois' => ['created' => 1000000000, 'expiration' => 1100000000]])
			->loadAnyTemplate('Sites/item_whois');

		if ($enabled)
		{
			$this->assertStringContainsString('btn-outline-danger', $html);

			return;
		}

		$this->assertStringContainsString($this->text('PANOPTICON_SITE_LBL_WHOIS_LOOKUPS_OFF'), $html);
		$this->assertStringNotContainsString('danger', $html);
		$this->assertStringNotContainsString('warning', $html);
	}

	public static function avatarProvider(): array
	{
		return ['avatars off' => [false, 0], 'avatars on' => [true, 1]];
	}

	/**
	 * The WebAuthn library drops the icon itself, so what can be observed is that the address, which contains a hash of
	 * the e-mail address, is not even built.
	 */
	#[DataProvider('avatarProvider')]
	public function testPasskeyUserEntityBuildsNoAvatarAddressWhileAvatarsAreOff(bool $avatars, int $calls): void
	{
		$this->container->appConfig->set('avatars', $avatars);

		$user = $this->createPartialMock(User::class, ['getAvatar', 'getUsername', 'getName', 'getId']);
		$user->method('getUsername')->willReturn('someone');
		$user->method('getName')->willReturn('Some One');
		$user->method('getId')->willReturn(42);
		$user->expects($this->exactly($calls))->method('getAvatar')->willReturn('https://www.gravatar.com/avatar/x');

		(new Authentication())->getUserEntity($user);
	}

	private function text(string $key): string
	{
		return $this->container->language->text($key);
	}

	private function clearPools(): void
	{
		foreach (['system', 'whois'] as $pool)
		{
			$this->container->cacheFactory->pool($pool)->clear();
		}
	}

	private function siteView(array $config): SitesView
	{
		$site = $this->createSite(['config' => json_encode($config)]);
		$view = new SitesView($this->container);

		(function () use ($site) {
			$this->item       = $site;
			$this->siteConfig = $site->getConfig();
			$this->canEdit    = false;
		})->call($view);

		return $view;
	}
}
