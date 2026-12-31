<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Model\Exception\AkeebaBackupCannotConnectException;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\RefreshSiteInfo;
use Akeeba\Panopticon\Tests\Integration\ConnectorTokenFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Application\ApplicationServiceProvider;
use Awf\Input\Input;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/** The stored Akeeba Backup connection never leads the connector token away from the site. */
class AkeebaBackupConnectionTest extends AbstractControllerIntegrationTestCase
{
	use ConnectorTokenFixtures;

	private const OTHER_TOKEN = 'b3RoZXItY29ubmVjdG9yLXRva2Vu';

	private const OTHER_HOST = 'other.example.test';

	/** @var RequestInterface[] */
	private array $requests = [];

	private mixed $savedMvcConfig = [];

	protected function setUp(): void
	{
		parent::setUp();

		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}

		$this->savedMvcConfig          = $this->container['mvc_config'] ?? [];
		$this->container['mvc_config'] = [];
		$this->container->cacheFactory->pool('akeebabackup')->clear();
		$this->requests = [];
		$this->stubHttp($this->respond(...));
	}

	protected function tearDown(): void
	{
		$this->restoreHttp();
		$this->container['mvc_config'] = $this->savedMvcConfig;
		$this->container->cacheFactory->pool('akeebabackup')->clear();

		parent::tearDown();
		$this->purgeCommittedAccessFixtures();
	}

	private function respond(RequestInterface $request): Response
	{
		$this->requests[] = $request;
		$path             = $request->getUri()->getPath();

		if (str_ends_with($path, '/v1/panopticon/akeebabackup/info'))
		{
			return new Response(
				200, [], '{"data":{"attributes":{"installed":true,"version":"10.4.0","api":3,"secret":"SITE-SECRET",'
				. '"endpoints":{"v3":["listed"]}}}}'
			);
		}

		if (str_contains($path, '/v3/akeebabackup/'))
		{
			return new Response(
				200, [], str_ends_with($path, '/getVersion')
				? '{"status":200,"data":{"api":500,"component":"10.4.0"}}'
				: '{"status":200,"data":[]}'
			);
		}

		if (str_ends_with($path, '/v1/extensions'))
		{
			return $request->hasHeader('X-Joomla-Token')
				? new Response(
					200, [], '{"data":[{"attributes":{"name":"Panopticon","type":"component","status":1,"enabled":1}}]}'
				)
				: new Response(401, [], '{"errors":[{"title":"Forbidden"}]}');
		}

		return new Response(200, [], '{"data":[]}');
	}

	public static function foreignEndpoints(): array
	{
		return [
			'other host'      => ['https://' . self::OTHER_HOST, 'api/index.php'],
			'other port'      => ['https://%HOST%:8443', 'api/index.php'],
			'no encryption'   => ['http://%HOST%', 'api/index.php'],
			'other directory' => ['https://%HOST%', 'elsewhere/api/index.php'],
			'path in host'    => ['https://%HOST%/elsewhere', 'api/index.php'],
		];
	}

	#[DataProvider('foreignEndpoints')]
	public function testAStoredForeignEndpointGetsNoToken(string $host, string $apiEndpoint): void
	{
		$id   = $this->makeTokenSite('super');
		$host = str_replace('%HOST%', $this->siteHost, $host);
		$this->storeEndpoint($id, $host, $apiEndpoint, self::TOKEN);

		try
		{
			// The scheduled task and the site refresh use the connection as it is stored
			$this->load($id)->akeebaBackupGetBackups(false, 0, 1, true);
			$this->fail('The stored connection must be refused');
		}
		catch (AkeebaBackupCannotConnectException)
		{
		}

		$this->assertSame([], $this->requests);
	}

	#[DataProvider('foreignEndpoints')]
	public function testAStoredForeignEndpointIsDetectedAnew(string $host, string $apiEndpoint): void
	{
		$id   = $this->makeTokenSite('super');
		$host = str_replace('%HOST%', $this->siteHost, $host);
		$this->storeEndpoint($id, $host, $apiEndpoint, self::TOKEN);

		$this->load($id)->akeebaBackupGetBackups(false);

		$this->assertTokenOnlyWentToTheSite(self::TOKEN);
		$endpoint = json_decode($this->storedSite($id)->config)->akeebabackup->endpoint;
		$this->assertSame($this->siteHost, parse_url($endpoint->host, PHP_URL_HOST));
		$this->assertSame('api/index.php', $endpoint->apiEndpoint);
	}

	public function testARemovedTokenIsNotTakenFromTheStoredConnection(): void
	{
		$id = $this->makeTokenSite('super');
		$this->storeEndpoint($id, 'https://' . $this->siteHost, 'api/index.php', self::TOKEN);
		$this->patchConfig($id, fn(object $config) => $config->config->apiKey = '');
		$this->patchConfig($id, fn(object $config) => $config->akeebabackup->endpoint->secret = '');

		try
		{
			$this->load($id)->akeebaBackupGetBackups(false, 0, 1, true);
			$this->fail('There is nothing left to authenticate with');
		}
		catch (AkeebaBackupCannotConnectException)
		{
		}

		$this->assertSame([], $this->requests);
	}

	public static function legitimateAddresses(): array
	{
		return [
			'site root'     => ['https://%HOST%/api', 'https://%HOST%', 'api/index.php'],
			'without index' => ['https://%HOST%/api', 'https://%HOST%', 'api'],
			'subdirectory'  => ['https://%HOST%/sub/dir/api', 'https://%HOST%', 'sub/dir/api/index.php'],
			'default port'  => ['https://%HOST%/api', 'https://%HOST%:443', 'api/index.php'],
			'port'          => ['https://%HOST%:8443/api', 'https://%HOST%:8443', 'api/index.php'],
			'host case'     => ['https://%HOST%/api', 'https://%UPPERHOST%', 'api/index.php'],
		];
	}

	#[DataProvider('legitimateAddresses')]
	public function testTheStoredConnectionOfTheSiteIsUsed(string $url, string $host, string $apiEndpoint): void
	{
		$id      = $this->makeTokenSite('super');
		$replace = ['%HOST%' => $this->siteHost, '%UPPERHOST%' => strtoupper($this->siteHost)];
		$this->setUrl($id, strtr($url, $replace));
		$this->storeEndpoint($id, strtr($host, $replace), $apiEndpoint, self::TOKEN);

		$this->load($id)->akeebaBackupGetBackups(false, 0, 1, true);

		$this->assertCount(1, $this->requests);
		$this->assertSame(self::TOKEN, $this->requests[0]->getHeaderLine('X-Joomla-Token'));
		$this->assertStringStartsWith('/' . $apiEndpoint . '/v3/', $this->requests[0]->getUri()->getPath());
	}

	public function testDetectionWorksForASiteInASubdirectory(): void
	{
		$id = $this->makeTokenSite('super');
		$this->setUrl($id, 'https://' . $this->siteHost . '/sub/api');

		$this->load($id)->akeebaBackupGetBackups(false);

		$endpoint = json_decode($this->storedSite($id)->config)->akeebabackup->endpoint;
		$this->assertSame('sub/api/index.php', $endpoint->apiEndpoint);
		$this->assertTokenOnlyWentToTheSite(self::TOKEN);
	}

	public static function connectionChanges(): array
	{
		return [
			'other host'    => ['url', 'https://' . self::OTHER_HOST . '/api'],
			'other path'    => ['url', 'https://%HOST%/sub/api'],
			'other token'   => ['config.apiKey', self::NEW_TOKEN],
			'removed token' => ['config.apiKey', null],
			'other type'    => ['cmsType', 'wordpress'],
		];
	}

	/** This is how the command line changes a site */
	#[DataProvider('connectionChanges')]
	public function testSavingOtherConnectionSettingsForgetsTheBackupConnection(string $key, ?string $value): void
	{
		$id = $this->makeTokenSite('super');
		$this->storeEndpoint($id, 'https://' . $this->siteHost, 'api/index.php', self::TOKEN);
		$value = $value === null ? null : str_replace('%HOST%', $this->siteHost, $value);
		$site  = $this->load($id);

		if ($key === 'url')
		{
			$site->setFieldValue($key, $value);
		}
		else
		{
			$config = $site->getConfig();
			$config->set($key, $value);
			$site->setFieldValue('config', $config->toString('JSON'));
		}

		$site->save();

		$this->assertNoBackupConnection($id);
	}

	#[DataProvider('connectionChanges')]
	public function testAnApiRequestWithOtherConnectionSettingsForgetsTheBackupConnection(
		string $key, ?string $value
	): void
	{
		$id = $this->makeTokenSite('super');
		$this->storeEndpoint($id, 'https://' . $this->siteHost, 'api/index.php', self::TOKEN);
		$value = $value === null ? null : str_replace('%HOST%', $this->siteHost, $value);

		$this->load($id)->applyApiPayload($key === 'url' ? ['url' => $value] : ['config' => [$key => $value]], false);

		$this->assertNoBackupConnection($id);
	}

	public function testSavingAnythingElseKeepsTheBackupConnection(): void
	{
		$id = $this->makeTokenSite('super');
		$this->storeEndpoint($id, 'https://' . $this->siteHost, 'api/index.php', self::TOKEN);
		$before = json_decode($this->storedSite($id)->config)->akeebabackup;

		$this->load($id)->applyApiPayload(['name' => 'Access site renamed', 'notes' => 'x'], false);
		$this->assertTrue($this->save($id, ['apiToken' => '', 'url' => 'https://' . $this->siteHost . '/']));

		$this->assertEquals($before, json_decode($this->storedSite($id)->config)->akeebabackup);
	}

	/** The form cannot remove a token, and WordPress has no API v3 */
	public static function formChanges(): array
	{
		return array_intersect_key(self::connectionChanges(), array_flip(['other host', 'other path', 'other token']));
	}

	#[DataProvider('formChanges')]
	public function testTheFormKeepsWhatItJustDetected(string $key, string $value): void
	{
		$id = $this->makeTokenSite('super');
		$this->installAkeebaBackup($id);
		$this->storeEndpoint($id, 'https://' . $this->siteHost, 'api/index.php', self::TOKEN);
		$value = str_replace('%HOST%', $this->siteHost, $value);

		$this->assertTrue($this->save($id, $key === 'url' ? ['url' => $value] : ['apiToken' => $value]));

		$config   = json_decode($this->storedSite($id)->config);
		$endpoint = $config->akeebabackup->endpoint;
		$this->assertSame(parse_url($this->storedSite($id)->url, PHP_URL_HOST), parse_url($endpoint->host, PHP_URL_HOST));
		$this->assertSame($config->config->apiKey, $endpoint->token);
		$this->assertNotEmpty($config->akeebabackup->info);
	}

	public function testANewTokenForAnUnreachableSiteIsStillSaved(): void
	{
		$id = $this->makeTokenSite('super');
		$this->installAkeebaBackup($id);
		$this->storeEndpoint($id, 'https://' . $this->siteHost, 'api/index.php', self::TOKEN);
		$this->stubHttp(fn(): Response => new Response(500));

		$this->assertTrue($this->save($id, ['apiToken' => self::NEW_TOKEN]));

		$this->assertSame(self::NEW_TOKEN, $this->storedToken($id));
		$this->assertNull(json_decode($this->storedSite($id)->config)->akeebabackup->endpoint ?? null);
	}

	public static function corrections(): array
	{
		return [
			'address restored, token entered in the form' => [true, 'form'],
			'address restored, token sent to the API'     => [true, 'api'],
			'address and token corrected in the form'     => [false, 'form'],
			'address and token corrected through the API' => [false, 'api'],
		];
	}

	#[DataProvider('corrections')]
	public function testACorrectedTokenNeverReachesAnEarlierAddress(bool $restored, string $through): void
	{
		$id       = $this->makeTokenSite('manager');
		$original = 'https://' . $this->siteHost . '/api';
		$other    = 'https://' . self::OTHER_HOST . '/api';
		$manager  = (int) $this->container->userManager->getUser()->getId();

		// The manager points the site elsewhere, with a token of their own
		$this->assertTrue($this->save($id, ['apiToken' => self::OTHER_TOKEN, 'url' => $other]));
		$this->assertStringContainsString(self::OTHER_HOST, $this->storedSite($id)->config);

		if ($restored)
		{
			$this->load($id)->applyApiPayload(
				['url' => $original, 'config' => ['config.apiKey' => self::OTHER_TOKEN]], false
			);
		}

		$this->accessLoginAs((int) $this->makeAccessUser('super')->getId());
		$this->requests = [];
		$url            = $restored ? [] : ['url' => $original];

		if ($through === 'form')
		{
			$this->assertTrue($this->save($id, ['apiToken' => self::TOKEN] + $url));
		}
		else
		{
			$this->load($id)->applyApiPayload($url + ['config' => ['config.apiKey' => self::TOKEN]], false);
		}

		$this->load($id)->akeebaBackupGetBackups(false);
		$this->accessLoginAs($manager);

		$this->assertTokenOnlyWentToTheSite(self::TOKEN);
		$this->assertNotContains(
			self::OTHER_HOST, array_map(fn(RequestInterface $r) => $r->getUri()->getHost(), $this->requests)
		);
	}

	public function testAManagerCannotChangeTheTypeAloneThroughTheApi(): void
	{
		$id     = $this->makeTokenSite('manager');
		$before = $this->storedSite($id);

		try
		{
			$this->load($id)->applyApiPayload(['config' => ['cmsType' => 'wordpress']], false);
			$this->fail('The request must be refused');
		}
		catch (RuntimeException $e)
		{
			$this->assertSame(422, $e->getCode(), $e->getMessage());
		}

		$this->assertEquals($before, $this->storedSite($id));
	}

	public function testAnAddressStoredMeanwhileDoesNotCountAsUnchanged(): void
	{
		$id    = $this->makeTokenSite('manager');
		$site  = $this->load($id);
		$other = 'https://' . self::OTHER_HOST . '/api';
		$this->setUrl($id, $other);

		try
		{
			$site->applyApiPayload(['url' => $other], false);
			$this->fail('The request must be refused');
		}
		catch (RuntimeException $e)
		{
			$this->assertSame(422, $e->getCode(), $e->getMessage());
		}
	}

	public function testTheSiteRefreshFindsAForgottenBackupConnectionAgain(): void
	{
		$id = $this->makeTokenSite('super');
		$this->installAkeebaBackup($id);
		$site = $this->load($id);

		(new \ReflectionMethod(RefreshSiteInfo::class, 'getLatestBackup'))
			->invoke(new RefreshSiteInfo($this->container), $site);

		// The refresh saves the configuration of the object it was given
		$this->assertNotEmpty($site->getConfig()->get('akeebabackup.info'));
		$this->assertNotEmpty($site->getConfig()->get('akeebabackup.endpoint'));
		$this->assertStringContainsString('akeebabackup', (string) $site->getFieldValue('config'));
		$this->assertTokenOnlyWentToTheSite(self::TOKEN);
	}

	public static function otherAddresses(): array
	{
		return [
			'other port'   => ['https://%HOST%:8443/api'],
			'user name'    => ['https://someone@%HOST%/api'],
			'other scheme' => ['http://%HOST%/api'],
			'other path'   => ['https://%HOST%/sub/api'],
		];
	}

	#[DataProvider('otherAddresses')]
	public function testAManagerNeedsTheTokenForAnotherAddressThroughTheApi(string $url): void
	{
		$id     = $this->makeTokenSite('manager');
		$before = $this->storedSite($id);

		try
		{
			$this->load($id)->applyApiPayload(['url' => str_replace('%HOST%', $this->siteHost, $url)], false);
			$this->fail('The request must be refused');
		}
		catch (RuntimeException $e)
		{
			$this->assertSame(422, $e->getCode(), $e->getMessage());
		}

		$this->assertEquals($before, $this->storedSite($id));
		$this->assertSame([], $this->requests);
	}

	public function testRemovingTheTokenThenChangingTheAddressLeavesNoCopyBehind(): void
	{
		$id = $this->makeTokenSite('manager');
		$this->storeEndpoint($id, 'https://' . $this->siteHost, 'api/index.php', self::TOKEN);

		$this->load($id)->applyApiPayload(['config' => ['config.apiKey' => null]], false);
		$this->load($id)->applyApiPayload(['url' => 'https://' . self::OTHER_HOST . '/api'], false);

		$this->assertNoBackupConnection($id);
		$this->assertStringNotContainsString(
			self::TOKEN, json_encode(json_decode($this->storedSite($id)->config)->akeebabackup)
		);
		$this->assertSame([], $this->requests);
	}

	private function installAkeebaBackup(int $id): void
	{
		$this->patchConfig(
			$id, fn(object $config) => $config->extensions->list->{'43'} = (object) [
				'extension_id' => 43, 'type' => 'package', 'element' => 'pkg_akeebabackup', 'name' => 'Akeeba Backup',
			]
		);
	}

	private function load(int $id): Site
	{
		return $this->container->mvcFactory->makeTempModel('Site')->findOrFail($id);
	}

	private function setUrl(int $id, string $url): void
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->update($db->quoteName('#__sites'))
			->set($db->quoteName('url') . ' = ' . $db->quote($url))
			->where($db->quoteName('id') . ' = ' . $id);
		$db->setQuery($query)->execute();
	}

	private function patchConfig(int $id, callable $patch): void
	{
		$config = json_decode($this->storedSite($id)->config);
		$patch($config);

		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->update($db->quoteName('#__sites'))
			->set($db->quoteName('config') . ' = ' . $db->quote(json_encode($config)))
			->where($db->quoteName('id') . ' = ' . $id);
		$db->setQuery($query)->execute();
	}

	private function storeEndpoint(int $id, string $host, string $apiEndpoint, string $token): void
	{
		$this->patchConfig(
			$id, function (object $config) use ($host, $apiEndpoint, $token) {
				$config->akeebabackup = (object) [
					'info'     => (object) ['installed' => true, 'api' => 3, 'secret' => 'SITE-SECRET'],
					'endpoint' => (object) [
						'host' => $host, 'apiEndpoint' => $apiEndpoint, 'apiVersion' => 3, 'token' => $token,
						'secret' => 'SITE-SECRET', 'verb' => 'GET',
					],
				];
			}
		);
	}

	private function assertNoBackupConnection(int $id): void
	{
		$backup = json_decode($this->storedSite($id)->config)->akeebabackup;

		$this->assertNull($backup->info ?? null);
		$this->assertNull($backup->endpoint ?? null);
	}

	private function assertTokenOnlyWentToTheSite(string $token): void
	{
		$sent = array_filter(
			$this->requests, fn(RequestInterface $r) => str_contains(serialize($r->getHeaders()), $token)
		);

		$this->assertNotEmpty($sent);

		foreach ($sent as $request)
		{
			$this->assertSame('https', $request->getUri()->getScheme());
			$this->assertSame($this->siteHost, $request->getUri()->getHost());
			$this->assertNull($request->getUri()->getPort());
		}
	}

	private function save(int $id, array $input): bool
	{
		$site  = $this->load($id);
		$input = new Input(
			array_replace(
				[
					'view' => 'sites', 'task' => 'save', 'id' => $id, 'url' => $site->url, 'name' => $site->name,
					'enabled' => 'on', 'config' => ['cmsType' => 'joomla'],
				], $input
			)
		);

		$original = $this->container->input;
		unset($this->container['input']);
		$this->container['input'] = fn() => $input;

		try
		{
			$controller = new Sites($this->container);

			return (new \ReflectionMethod($controller, 'applySave'))->invoke($controller);
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $original;
		}
	}
}
