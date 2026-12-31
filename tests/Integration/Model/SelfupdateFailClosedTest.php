<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use Akeeba\Panopticon\Library\Http\HttpFactory;
use Akeeba\Panopticon\Library\SelfUpdate\UpdateError;
use Akeeba\Panopticon\Library\SelfUpdate\UpdateInformation;
use Akeeba\Panopticon\Library\SelfUpdate\VersionInformation;
use Akeeba\Panopticon\Model\Selfupdate;
use Akeeba\Panopticon\Task\SelfUpdateFinder;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\SelfupdateHarnessTrait;
use Awf\Registry\Registry;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;

/**
 * The self-update is opt-in and refuses anything it cannot verify.
 *
 * No test touches the network: see SelfupdateHarnessTrait.
 */
class SelfupdateFailClosedTest extends AbstractIntegrationTestCase
{
	use SelfupdateHarnessTrait;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpSelfupdate();
	}

	protected function tearDown(): void
	{
		$this->tearDownSelfupdate();

		parent::tearDown();
	}

	/**
	 * Store a cache entry as an earlier installation, using another feed, would have left it.
	 */
	private function seedForeignCache(): void
	{
		$version              = new VersionInformation();
		$version->version     = '999.0.0';
		$version->downloadUrl = 'https://upstream.example.invalid/p.zip';
		$version->sha256      = str_repeat('a', 64);

		$info            = new UpdateInformation();
		$info->latest    = $version;
		$info->hasUpdate = true;

		$pool = $this->container->cacheFactory->pool('system');
		$item = $pool->getItem('updateInformation');
		$item->set($info);
		$pool->save($item);
	}

	private function installedVersion(Selfupdate $model, string $version): void
	{
		(new \ReflectionProperty(Selfupdate::class, 'currentVersion'))->setValue($model, $version);
	}

	private function assertRefused(callable $action): string
	{
		try
		{
			$action();
		}
		catch (\RuntimeException $e)
		{
			return $e->getMessage();
		}

		$this->fail('The action must be refused');
	}

	public function testWithoutAFeedNothingIsRequestedOrCached(): void
	{
		$this->configureNoFeed();

		$this->seedForeignCache();

		$model = $this->selfupdateModel();

		$this->assertFalse($model->isEnabled());
		$this->assertTrue($model->getUpdateInformation(true)->notConfigured);
		$this->assertNull($model->getLatestVersion(true));
		$this->assertFalse($model->hasUpdate(true));
		$this->assertStringContainsString('not configured', $this->assertRefused(fn() => $model->download()));
		$this->assertCount(0, $this->history);
		$this->assertFileDoesNotExist($this->staged);
	}

	public static function unusableFeeds(): array
	{
		return [
			'http'     => ['http://updates.example.invalid/update.json'],
			'ftp'      => ['ftp://updates.example.invalid/update.json'],
			'relative' => ['update.json'],
			'empty'    => [''],
		];
	}

	#[DataProvider('unusableFeeds')]
	public function testFeedWhichIsNotHttpsIsIgnored(string $url): void
	{
		$this->configureFeed($url);

		$model = $this->selfupdateModel();

		$this->assertFalse($model->isEnabled());
		$this->assertNull($model->getLatestVersion(true));
		$this->assertCount(0, $this->history);
	}

	public function testCacheOfAnotherFeedIsNotUsed(): void
	{
		$this->seedForeignCache();
		$this->configureFeed();
		$this->queueFeed(str_repeat('b', 64), '99.0.0');

		$this->assertSame('99.0.0', $this->selfupdateModel()->getLatestVersion()?->version);
	}

	public function testChangingTheKeysDropsTheCachedInformation(): void
	{
		$this->configureFeed();
		$this->queueFeed(str_repeat('b', 64), '99.0.0');
		$this->assertNotNull($this->selfupdateModel()->getLatestVersion());

		// The same address, but the signing key is no longer trusted.
		$this->container->updateRootKeys = [base64_encode('Ed' . random_bytes(40))];
		$this->requeueFeed();

		$this->assertSame(UpdateError::KeysInvalid, $this->selfupdateModel()->getUpdateInformation()->error);
	}

	public function testChangingTheFeedDropsItsCachedInformation(): void
	{
		$this->configureFeed('https://one.example.invalid/update.json');
		$this->queueFeed(str_repeat('b', 64), '99.0.0');
		$this->assertSame('99.0.0', $this->selfupdateModel()->getLatestVersion()?->version);

		$this->configureFeed('https://two.example.invalid/update.json');
		$this->queueFeed(str_repeat('c', 64), '98.0.0');
		$this->assertSame('98.0.0', $this->selfupdateModel()->getLatestVersion()?->version);
	}

	public function testBustCacheDropsTheCachedInformation(): void
	{
		$this->configureFeed();
		$this->queueFeed(str_repeat('b', 64), '99.0.0');
		$model = $this->selfupdateModel();
		$this->assertSame('99.0.0', $model->getLatestVersion()?->version);

		$model->bustCache();
		$this->queueFeed(str_repeat('b', 64), '99.1.0');

		$this->assertSame('99.1.0', $model->getLatestVersion()?->version);
	}

	public function testOwnFeedWithCorrectChecksumDownloadsAndExtracts(): void
	{
		$package = $this->zipBytes();
		$this->configureFeed();
		$this->queueFeed(hash('sha256', $package));
		$this->mock->append(new Response(200, [], $package));

		$this->requeueFeed();
		$this->requeueFeed();

		$model = $this->selfupdateModel();
		$path  = $model->download();

		$model->assertPackageVerified($path);
		$this->assertTrue($model->extract($path, $this->sandbox . '/target'));
		$this->assertSame('genuine', file_get_contents($this->sandbox . '/target/' . $this->marker));
		// Both signed documents before downloading and before each verification, plus the package.
		$this->assertCount(13, $this->history);
	}

	public static function unusableReleases(): array
	{
		$good = str_repeat('a', 64);

		return [
			'no checksum'          => [null, 'https://updates.example.invalid/p.zip'],
			'empty checksum'       => ['', 'https://updates.example.invalid/p.zip'],
			'short checksum'       => [substr($good, 1), 'https://updates.example.invalid/p.zip'],
			'non-hex checksum'     => [str_repeat('z', 64), 'https://updates.example.invalid/p.zip'],
			'checksum and newline' => [$good . "\n", 'https://updates.example.invalid/p.zip'],
			'http download'        => [$good, 'http://updates.example.invalid/p.zip'],
			'file download'        => [$good, 'file:///etc/hostname'],
		];
	}

	#[DataProvider('unusableReleases')]
	public function testUnverifiableReleaseIsNotDownloaded(?string $sha256, string $url): void
	{
		file_put_contents($this->staged, 'leftover');
		$this->configureFeed();
		$this->queueFeed($sha256, '99.0.0', $url);
		$this->mock->append(new Response(200, [], 'package'));

		$this->assertRefused(fn() => $this->selfupdateModel()->download());

		$this->assertCount(4, $this->history, 'Only the update information may be requested');
		$this->assertFileDoesNotExist($this->staged);
	}

	public function testDownloadWithAWrongChecksumLeavesNoFile(): void
	{
		$this->configureFeed();
		$this->queueFeed(hash('sha256', 'genuine'));
		$this->mock->append(new Response(200, [], 'tampered'));

		$this->assertRefused(fn() => $this->selfupdateModel()->download());

		$this->assertFileDoesNotExist($this->staged);
	}

	/**
	 * Packages live on a release host which answers with a redirect to another host. This runs through the real HTTP
	 * factory, whose guard only binds requests carrying credentials to their address.
	 */
	public function testDownloadFollowsARedirectToAnotherHttpsHost(): void
	{
		$package = $this->zipBytes();
		$this->configureFeed();
		$this->queueFeed(hash('sha256', $package), '99.0.0', 'https://github.example.invalid/releases/download/p.zip');
		$this->mock->append(
			new Response(302, ['Location' => 'https://assets.example.invalid/1?sig=abc&se=2027-01-01']),
			new Response(200, [], $package)
		);

		unset($this->container['httpFactory']);
		$this->container['httpFactory'] = fn($c) => new class($c, $this->mock, $this->history) extends HttpFactory {
			public function __construct(Container $container, private MockHandler $mock, private \ArrayObject $history)
			{
				parent::__construct($container);
			}

			public function makeClient(
				?HandlerStack $stack = null, array $clientOptions = [], bool $cache = true, ?int $cacheTTL = null,
				bool $singleton = true
			): Client {
				$stack = HandlerStack::create($this->mock);
				$stack->push(Middleware::history($this->history));

				return parent::makeClient($stack, $clientOptions, false, null, false);
			}
		};

		$ranges = $this->container->appConfig->get('forbidden_ip_ranges');
		// No name resolution for the test host names
		$this->container->appConfig->set('forbidden_ip_ranges', []);

		try
		{
			$path = $this->selfupdateModel()->download();
		}
		finally
		{
			$this->container->appConfig->set('forbidden_ip_ranges', $ranges);
		}

		$this->assertSame($package, file_get_contents($path));
		$this->assertSame('assets.example.invalid', $this->history[5]['request']->getUri()->getHost());
	}

	public function testDownloadRedirectingToHttpIsRefused(): void
	{
		$this->configureFeed();
		$this->queueFeed(hash('sha256', 'genuine'));
		$this->mock->append(new Response(302, ['Location' => 'http://updates.example.invalid/p.zip']));
		$this->mock->append(new Response(200, [], 'genuine'));

		try
		{
			$this->selfupdateModel()->download();
			$this->fail('A redirect to HTTP must not be followed');
		}
		catch (\Akeeba\Panopticon\Library\SelfUpdate\DownloadFailedException)
		{
		}

		$this->assertCount(5, $this->history);
		$this->assertFileDoesNotExist($this->staged);
	}

	public function testTransportErrorDoesNotRepeatWhatTheServerSent(): void
	{
		$this->configureFeed();
		$this->queueFeed(str_repeat('a', 64));
		$this->mock->append(new Response(404, [], '<i id=x>not here</i>'));

		$message = $this->assertRefused(fn() => $this->selfupdateModel()->download());

		$this->assertSame('The update package could not be downloaded.', $message);
		$this->assertFileDoesNotExist($this->staged);
	}

	public function testFeedRedirectingToHttpIsNotFollowed(): void
	{
		$this->configureFeed();
		$this->queueKeys();
		$this->mock->append(new Response(302, ['Location' => 'http://updates.example.invalid/update.json']));
		$this->queueFeed(str_repeat('a', 64));

		$this->assertNull($this->selfupdateModel()->getLatestVersion(true));
		$this->assertCount(3, $this->history);
	}

	/**
	 * Stage a verified package and return the model which downloaded it.
	 */
	private function downloaded(): Selfupdate
	{
		$package = $this->zipBytes();
		$this->configureFeed();
		$this->queueFeed(hash('sha256', $package));
		$this->mock->append(new Response(200, [], $package));

		$model = $this->selfupdateModel();
		$model->download();
		$this->requeueFeed();

		return $model;
	}

	public static function installEntryPoints(): array
	{
		return [
			'assertPackageVerified' => ['assertPackageVerified'],
			'extract'               => ['extract'],
			'performInstall'        => ['performInstall'],
		];
	}

	#[DataProvider('installEntryPoints')]
	public function testFileChangedAfterTheDownloadIsRefused(string $method): void
	{
		$model = $this->downloaded();
		file_put_contents($this->staged, $this->zipBytes('tampered'));

		$message = $this->assertRefused(fn() => $model->$method($this->staged));

		$this->assertStringContainsString('checksum', $message);
		$this->assertNothingExtracted();
		$this->assertFileDoesNotExist($this->staged);
	}

	public function testPackageIsRefusedOnceThereIsNoUpdate(): void
	{
		$model = $this->downloaded();
		$this->installedVersion($model, '99.0.0');

		$this->assertRefused(fn() => $model->extract($this->staged));
		$this->assertNothingExtracted();
	}

	public function testExtractWithoutAFeedIsRefused(): void
	{
		file_put_contents($this->staged, $this->zipBytes());

		$this->assertRefused(fn() => $this->selfupdateModel()->extract($this->staged));
		$this->assertNothingExtracted();
	}

	public static function versionOrder(): array
	{
		return [
			'next beta'                   => ['3.0.0-beta.1', '3.0.0-beta.2', true],
			'beta.10 newer than beta.2'   => ['3.0.0-beta.2', '3.0.0-beta.10', true],
			'beta to stable'              => ['3.0.0-rc.1', '3.0.0', true],
			'no step back'                => ['3.0.0-beta.2', '3.0.0-beta.1', false],
			'same version'                => ['3.0.0', '3.0.0', false],
			'older stable release'        => ['3.0.1', '3.0.0', false],
			'stable does not see betas'   => ['3.0.0', '3.1.0-beta.1', false],
		];
	}

	#[DataProvider('versionOrder')]
	public function testVersionOrder(string $installed, string $offered, bool $expected): void
	{
		$this->configureFeed();
		$this->queueFeed(str_repeat('a', 64), $offered);
		$model = $this->selfupdateModel();
		$this->installedVersion($model, $installed);

		$this->assertSame($expected, $model->hasUpdate());
	}

	/**
	 * Store an entry in the cache as an earlier request would have left it.
	 */
	private function seedCache(?string $json, int $time): void
	{
		$keys = $this->keysJson();
		$key  = (new \ReflectionMethod(Selfupdate::class, 'cacheKey'))->invoke($this->selfupdateModel());
		$pool = $this->container->cacheFactory->pool('system');
		$pool->save(
			$pool->getItem($key)->set(
				['time' => $time, 'keys' => $keys, 'keysSignature' => $this->sign($keys, 'main'),
				 'json' => $json, 'signature' => $json === null ? null : $this->sign($json)]
			)
		);
	}

	/**
	 * A model whose clock stands still at the given time.
	 */
	private function modelAt(int $now): Selfupdate
	{
		$model = $this->partialSelfupdateModel(['now']);
		$model->method('now')->willReturn($now);

		return $model;
	}

	private function storedIssued(): ?string
	{
		return $this->storedState('selfupdate.issued');
	}

	private function storedState(string $key): ?string
	{
		$db = $this->container->db;

		return $db->setQuery(
			$db->getQuery(true)
				->select($db->quoteName('value'))
				->from($db->quoteName('#__akeeba_common'))
				->where($db->quoteName('key') . ' = ' . $db->quote($key))
		)->loadResult();
	}

	private function assertState(UpdateError $expected, UpdateInformation $info): void
	{
		$this->assertSame($expected, $info->error);
		$this->assertFalse($info->hasUpdate);
	}

	private static function iso(int $offset): string
	{
		return gmdate('Y-m-d\TH:i:s\Z', time() + $offset);
	}

	public function testAChangedByteIsNotAccepted(): void
	{
		$this->configureFeed();
		$json = $this->feedJson([$this->release()]);
		$this->queueSigned(str_replace('Notes', 'Motes', $json), $this->sign($json));

		$this->assertState(UpdateError::InvalidSignature, $this->selfupdateModel()->getUpdateInformation());
		$this->assertNull($this->storedIssued());
	}

	public function testAMissingSignatureIsNotAccepted(): void
	{
		$this->configureFeed();
		$this->queueKeys();
		$this->mock->append(new Response(200, [], $this->feedJson([$this->release()])), new Response(404));

		$this->assertState(UpdateError::Unreachable, $this->selfupdateModel()->getUpdateInformation());
	}

	public function testDownloadWithAnUnreachableServerKeepsTheStagedPackage(): void
	{
		file_put_contents($this->staged, 'staged');
		$this->configureFeed();
		$this->mock->append(new Response(503));

		$this->assertRefused(fn() => $this->selfupdateModel()->download());
		$this->assertFileExists($this->staged);
	}

	public static function oversized(): array
	{
		return [
			'update.json over 64 KiB' => ['json'],
			'update signature over 4 KiB' => ['signature'],
			'keys.json over 4 KiB' => ['keys'],
			'key list signature over 4 KiB' => ['keysSignature'],
		];
	}

	#[DataProvider('oversized')]
	public function testAnOversizedFileIsNotAccepted(string $which): void
	{
		$this->configureFeed();
		$keys      = $this->keysJson($which === 'keys' ? ['padding' => str_repeat('x', 4096)] : []);
		$json      = $this->feedJson([$this->release()], $which === 'json' ? ['padding' => str_repeat('x', 65536)] : []);
		// Correctly signed: only the size is wrong.
		$documents = [
			'keys'          => $keys,
			'keysSignature' => $this->sign($keys, 'main'),
			'json'          => $json,
			'signature'     => $this->sign($json),
		];

		if ($which === 'keysSignature' || $which === 'signature')
		{
			$documents[$which] .= str_repeat("\n", 4096);
		}

		// All four are available, so that only the limit can stop the loading.
		foreach ($documents as $body)
		{
			$this->mock->append(new Response(200, [], $body));
		}

		$this->assertRefusedAtFile($which, ': the response is too large');
	}

	public static function unfetchableFiles(): array
	{
		$cases = [];

		foreach (['keys', 'keysSignature', 'json', 'signature'] as $which)
		{
			$cases[$which . ' 404']              = [$which, new Response(404), 'ClientException, HTTP 404'];
			$cases[$which . ' redirect to HTTP'] = [
				$which, new Response(302, ['Location' => 'http://updates.example.invalid/moved']), 'BadResponseException',
			];
		}

		return $cases;
	}

	#[DataProvider('unfetchableFiles')]
	public function testEachOfTheFourFilesIsRequired(string $which, Response $answer, string $cause): void
	{
		$this->configureFeed();
		$keys      = $this->keysJson();
		$json      = $this->feedJson([$this->release()]);
		$documents = [
			'keys'          => $keys,
			'keysSignature' => $this->sign($keys, 'main'),
			'json'          => $json,
			'signature'     => $this->sign($json),
		];

		foreach ($documents as $name => $body)
		{
			$this->mock->append($name === $which ? $answer : new Response(200, [], $body));
		}

		$this->assertRefusedAtFile($which, $cause);
	}

	/** Loading stops at this file; the key counter is only stored once both key documents are there. */
	private function assertRefusedAtFile(string $which, string $cause): void
	{
		$position = array_search($which, ['keys', 'keysSignature', 'json', 'signature'], true);

		[$info, $log] = $this->informationAndLog();

		$this->assertState(UpdateError::Unreachable, $info);
		$this->assertCount($position + 1, $this->history);
		$this->assertStringContainsString('warning: Cannot load the update information (' . $which . ')', $log);
		$this->assertStringContainsString($cause, $log);
		$this->assertSame(
			$position < 2 ? null : '0000000003',
			$this->storedState('selfupdate.keys.' . bin2hex($this->rootId()))
		);
	}

	public function testAPackageLargerThanSignedIsNotKept(): void
	{
		$package = $this->zipBytes();
		$this->configureFeed();
		$this->queueFeed(hash('sha256', $package));
		$this->mock->append(new Response(200, [], $package . 'x'));

		$message = $this->assertRefused(fn() => $this->selfupdateModel()->download());

		$this->assertStringContainsString('checksum', $message);
		$this->assertFileDoesNotExist($this->staged);
	}

	/**
	 * The sink is shared by all hops of a redirect; the body of an earlier hop must not end up in the file.
	 */
	public function testTheBodyOfARedirectIsDiscarded(): void
	{
		$package = $this->zipBytes();
		$this->configureFeed();
		$this->queueFeed(hash('sha256', $package));
		$this->mock->append(
			new Response(302, ['Location' => 'https://cdn.example.invalid/p.zip'], 'moved elsewhere'),
			new Response(200, [], $package)
		);

		$path = $this->selfupdateModel()->download();

		$this->assertSame($package, file_get_contents($path));
	}

	public function testExpiryAppliesToCachedInformation(): void
	{
		$now = time();
		$this->configureFeed();
		$this->seedCache(
			$this->feedJson([$this->release()], ['issued' => self::iso(-100), 'expires' => self::iso(100)]), $now
		);

		$this->assertNull($this->modelAt($now)->getUpdateInformation()->error);
		$this->assertState(UpdateError::Expired, $this->modelAt($now + 200)->getUpdateInformation());
		$this->assertCount(0, $this->history);
	}

	public static function unusableEntries(): array
	{
		return ['failed download' => [false], 'rejected information' => [true]];
	}

	#[DataProvider('unusableEntries')]
	public function testAnUnusableResultIsRememberedForFiveMinutesOnly(bool $rejected): void
	{
		$this->configureFeed();
		$json = $rejected ? $this->feedJson([$this->release()], ['schema' => 2]) : null;
		$this->queueFeed(str_repeat('a', 64));

		$now = time();

		$this->seedCache($json, $now - 299);
		$this->assertNotNull($this->modelAt($now)->getUpdateInformation()->error);
		$this->assertCount(0, $this->history);

		$this->seedCache($json, $now - 300);
		$this->assertNull($this->modelAt($now)->getUpdateInformation()->error);
		$this->assertCount(4, $this->history);
	}

	public function testOlderInformationThanSeenBeforeIsRefused(): void
	{
		$this->configureFeed();
		$newer = self::iso(-100);
		$this->queueSigned($this->feedJson([$this->release()], ['issued' => $newer]));
		$this->assertNull($this->selfupdateModel()->getUpdateInformation()->error);
		$this->assertSame($newer, $this->storedIssued());

		// The same information again is fine.
		$this->requeueFeed();
		$this->assertNull($this->selfupdateModel()->getUpdateInformation(true)->error);

		$this->queueSigned($this->feedJson([$this->release()], ['issued' => self::iso(-200)]));
		$this->assertState(UpdateError::Rollback, $this->selfupdateModel()->getUpdateInformation(true));
		$this->assertSame($newer, $this->storedIssued());
	}

	public function testNewerInformationMovesTheStoredIssuedTime(): void
	{
		$this->configureFeed();
		$this->queueSigned($this->feedJson([$this->release()], ['issued' => self::iso(-200)]));
		$this->assertNull($this->selfupdateModel()->getUpdateInformation(true)->error);

		$newer = self::iso(-100);
		$this->queueSigned($this->feedJson([$this->release()], ['issued' => $newer]));

		$this->assertNull($this->selfupdateModel()->getUpdateInformation(true)->error);
		$this->assertSame($newer, $this->storedIssued());
	}

	/**
	 * A concurrent request may have stored a newer value after this one read the row.
	 */
	public function testTheStoredIssuedTimeNeverGoesBack(): void
	{
		$store = new \ReflectionMethod(Selfupdate::class, 'storeIssued');
		$model = $this->selfupdateModel();

		$store->invoke($model, '2027-01-02T00:00:00Z', null);
		$store->invoke($model, '2027-01-01T00:00:00Z', null);

		$this->assertSame('2027-01-02T00:00:00Z', $this->storedIssued());
	}

	/**
	 * The transfer must stop at the signed size, not merely be checked afterwards.
	 */
	public function testThePackageIsNotAcceptedBeyondItsSignedSize(): void
	{
		$package = $this->zipBytes();
		$this->configureFeed();
		$this->queueFeed(hash('sha256', $package));
		$accepted = 0;
		$this->mock->append(function ($request, array $options) use (&$accepted) {
			for ($i = 0; $i < 100; $i++)
			{
				$written  = $options['sink']->write(str_repeat('x', 1000));
				$accepted += $written;

				// A short write is what makes cURL abort the transfer.
				if ($written < 1000)
				{
					break;
				}
			}

			return new Response(200);
		});

		$this->assertRefused(fn() => $this->selfupdateModel()->download());

		$this->assertSame(strlen($package) + 1, $accepted);
		$this->assertFileDoesNotExist($this->staged);
	}

	public static function unavailableFeeds(): array
	{
		return [
			'error status'   => [new Response(404, [], 'SERVER-SAID'), 'ClientException, HTTP 404'],
			'other success'  => [new Response(203, [], 'SERVER-SAID'), 'RuntimeException, HTTP 203'],
			'no connection'  => [new \RuntimeException('cURL error at ?token=SECRET'), 'RuntimeException'],
			'too large'      => [new Response(200, [], str_repeat('x', 70000)), 'the response is too large'],
		];
	}

	/**
	 * The log names the cause, but neither the address, nor what the server sent, nor the exception's message.
	 */
	#[DataProvider('unavailableFeeds')]
	public function testTheCauseOfAnUnavailableFeedIsLogged(Response|\Throwable $answer, string $cause): void
	{
		$this->configureFeed('https://updates.example.invalid/update.json?token=SECRET');
		$this->queueKeys();
		$this->mock->append($answer);

		[$info, $log] = $this->informationAndLog();

		$this->assertSame(UpdateError::Unreachable, $info->error);
		$this->assertStringContainsString('warning: Cannot load the update information (json)', $log);
		$this->assertStringContainsString($cause, $log);

		foreach (['SECRET', 'SERVER-SAID', 'token='] as $leak)
		{
			$this->assertStringNotContainsString($leak, $log);
		}
	}

	public function testTheCauseOfAStorageErrorIsLogged(): void
	{
		$this->configureFeed();
		$factory = $this->container->raw('cacheFactory');
		unset($this->container['cacheFactory']);
		$this->container['cacheFactory'] = fn() => new class {
			public function pool(string $name): never
			{
				// A code like the database's, which must not be reported as an HTTP status
				throw new \RuntimeException("Access denied for 'SECRET'", 1146);
			}
		};

		try
		{
			[$info, $log] = $this->informationAndLog();
		}
		finally
		{
			unset($this->container['cacheFactory']);
			$this->container['cacheFactory'] = $factory;
		}

		$this->assertSame(UpdateError::Storage, $info->error);
		$this->assertSame('warning: Cannot read or write the self-update state: RuntimeException', $log);
	}

	/**
	 * @return  array{UpdateInformation, string}  The update information and what went into the selfupdate log.
	 */
	private function informationAndLog(): array
	{
		$logger = new class extends AbstractLogger {
			public array $messages = [];

			public function log($level, \Stringable|string $message, array $context = []): void
			{
				$this->messages[] = $level . ': ' . $message;
			}
		};
		$original = $this->container->raw('loggerFactory');
		unset($this->container['loggerFactory']);
		$this->container['loggerFactory'] = fn() => new class($logger) {
			public function __construct(private AbstractLogger $logger) {}

			public function get(string $name): AbstractLogger
			{
				return $name === 'selfupdate' ? $this->logger : new class extends AbstractLogger {
					public function log($level, \Stringable|string $message, array $context = []): void {}
				};
			}
		};

		try
		{
			$info = $this->selfupdateModel()->getUpdateInformation(true);
		}
		finally
		{
			unset($this->container['loggerFactory']);
			$this->container['loggerFactory'] = $original;
		}

		return [$info, implode("\n", $logger->messages)];
	}

	public function testTheTaskWarnsAboutUnusableUpdateInformation(): void
	{
		$logger = new class extends AbstractLogger {
			public array $messages = [];

			public function log($level, \Stringable|string $message, array $context = []): void
			{
				$this->messages[] = $level . ': ' . $message;
			}
		};
		$this->configureFeed();
		$this->queueSigned($this->feedJson([]), 'not a signature');

		$task = new SelfUpdateFinder($this->container);
		$task->setLogger($logger);
		$task((object) [], new Registry());

		$log = implode("\n", $logger->messages);
		$this->assertStringContainsString('warning: Cannot check for Custosio updates: invalid_signature', $log);
		$this->assertStringNotContainsString('No updates are available', $log);
	}

	public static function refusedDocuments(): array
	{
		return [
			'from the future' => [UpdateError::IssuedInFuture, ['issued' => 90000], '99.0.0', []],
			'expired'         => [UpdateError::Expired, ['expires' => -1, 'issued' => -100], '99.0.0', []],
			'wrong channel'   => [UpdateError::WrongChannel, [], '99.0.0-beta.1', ['channel' => 'stable']],
		];
	}

	#[DataProvider('refusedDocuments')]
	public function testRefusedInformationDoesNotMoveTheIssuedTime(
		UpdateError $expected, array $offsets, string $version, array $release
	): void
	{
		$this->configureFeed();
		$this->queueSigned(
			$this->feedJson([$this->release($version, $release)], array_map(self::iso(...), $offsets))
		);

		$this->assertState($expected, $this->selfupdateModel()->getUpdateInformation());
		$this->assertNull($this->storedIssued());
	}

	public function testAnUnreadableIssuedTimeRefusesTheUpdate(): void
	{
		$db  = $this->container->db;
		$row = (object) ['key' => 'selfupdate.issued', 'value' => 'garbage'];
		$db->insertObject('#__akeeba_common', $row);
		$this->configureFeed();
		$this->queueFeed(str_repeat('a', 64));

		$this->assertState(UpdateError::Storage, $this->selfupdateModel()->getUpdateInformation());
	}

	public function testARecallIsNoError(): void
	{
		$this->configureFeed();
		$this->queueSigned($this->feedJson([]));

		$info = $this->selfupdateModel()->getUpdateInformation();

		$this->assertNull($info->error);
		$this->assertNull($info->latest);
		$this->assertFalse($info->hasUpdate);
	}

	public function testAReleaseForANewerPhpIsNotOffered(): void
	{
		$this->configureFeed();
		$this->queueSigned($this->feedJson([$this->release('99.0.0', ['php_min' => '99.0'])]));

		$info = $this->selfupdateModel()->getUpdateInformation();

		$this->assertState(UpdateError::PhpTooOld, $info);
		$this->assertSame('99.0.0', $info->latest?->version);
	}

	public function testADevelopmentBuildDoesNotUpdateItself(): void
	{
		$this->configureFeed();
		$this->container['selfupdateInstalledVersion'] = 'dev';

		$this->assertState(UpdateError::UnsupportedVersion, $this->selfupdateModel()->getUpdateInformation());
		$this->assertCount(0, $this->history);
	}

	public function testWithoutSodiumThereIsNoUpdate(): void
	{
		$this->configureFeed();
		$model = $this->partialSelfupdateModel(['hasSodium']);
		$model->method('hasSodium')->willReturn(false);

		$this->assertState(UpdateError::SodiumMissing, $model->getUpdateInformation());
		$this->assertCount(0, $this->history);
	}

	public function testARecalledReleaseIsNotInstalled(): void
	{
		$model = $this->downloaded();
		// downloaded() queued the reload; replace it with a recall.
		$this->mock->reset();
		$this->queueSigned($this->feedJson([]));

		$this->assertRefused(fn() => $model->extract($this->staged));
		$this->assertNothingExtracted();
	}

	public function testAFailedReloadRefusesTheInstallationAndKeepsThePackage(): void
	{
		$model = $this->downloaded();
		$this->mock->reset();
		$this->mock->append(new Response(503));

		$message = $this->assertRefused(fn() => $model->extract($this->staged));

		$this->assertStringContainsString('unreachable', $message);
		$this->assertNothingExtracted();
		$this->assertFileExists($this->staged);
	}

	public function testTaskWithoutAFeedSaysSo(): void
	{
		$this->configureNoFeed();

		$logger = new class extends AbstractLogger {
			public array $messages = [];

			public function log($level, \Stringable|string $message, array $context = []): void
			{
				$this->messages[] = (string) $message;
			}
		};

		$task = new SelfUpdateFinder($this->container);
		$task->setLogger($logger);
		$task((object) [], new Registry());

		$log = implode("\n", $logger->messages);
		$this->assertStringContainsString('not configured', $log);
		$this->assertStringNotContainsString('No updates are available', $log);
		$this->assertCount(0, $this->history);
	}

	public function testDockerFlagMirrorsTheConstant(): void
	{
		$this->assertSame(APATH_IN_DOCKER, $this->selfupdateModel()->isRunningInDocker());
	}
}
