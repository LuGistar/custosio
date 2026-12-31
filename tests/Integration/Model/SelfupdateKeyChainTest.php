<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\SelfUpdate\UpdateError;
use Akeeba\Panopticon\Library\SelfUpdate\VerificationException;
use Akeeba\Panopticon\Model\Selfupdate;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\FaultyDriverTrait;
use Akeeba\Panopticon\Tests\Integration\SelfupdateHarnessTrait;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;

final class SelfupdateKeyChainTest extends AbstractIntegrationTestCase
{
	use SelfupdateHarnessTrait;
	use FaultyDriverTrait;

	protected function setUp(): void
	{
		parent::setUp();
		$this->setUpSelfupdate();
		$this->configureFeed();
	}

	protected function tearDown(): void
	{
		$this->restoreDriver();
		$this->tearDownSelfupdate();
		parent::tearDown();
	}

	private function queueChain(
		array $changes = [], string $root = 'main', string $release = 'release', array $feed = [], ?array $releases = null
	): void
	{
		$this->queueKeys($this->keysJson($changes), $root);
		$json = $this->feedJson($releases ?? [$this->release()], $feed);
		$this->mock->append(new Response(200, [], $json), new Response(200, [], $this->sign($json, $release)));
	}

	private function readState(string $key): ?string
	{
		$db = $this->container->db;
		$query = $db->getQuery(true)->select($db->quoteName('value'))->from($db->quoteName('#__akeeba_common'))
			->where($db->quoteName('key') . ' = ' . $db->quote($key));

		return $db->setQuery($query)->loadResult();
	}

	private function counterKey(string $root = 'main'): string
	{
		return 'selfupdate.keys.' . bin2hex($this->rootId($root));
	}

	private function writeState(string $key, string $value): void
	{
		$db = $this->container->db;
		$db->setQuery(
			'REPLACE INTO ' . $db->quoteName('#__akeeba_common') . ' (' . $db->quoteName('key') . ', '
			. $db->quoteName('value') . ') VALUES (' . $db->quote($key) . ', ' . $db->quote($value) . ')'
		)->execute();
	}

	private function deleteState(string $key): void
	{
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)->delete($db->quoteName('#__akeeba_common'))
				->where($db->quoteName('key') . ' = ' . $db->quote($key))
		)->execute();
	}

	/** A model whose clock is the given variable. */
	private function modelWithClock(int &$now): Selfupdate
	{
		$model = $this->partialSelfupdateModel(['now']);
		$model->method('now')->willReturnCallback(static function () use (&$now) { return $now; });

		return $model;
	}

	private function assertRefused(UpdateError $expected, Selfupdate $model, bool $force = false): void
	{
		$info = $model->getUpdateInformation($force);
		$this->assertSame($expected, $info->error);
		$this->assertFalse($info->hasUpdate);
	}

	public static function refusedMetadata(): array
	{
		return [
			'cannot be fetched' => ['404', UpdateError::Unreachable],
			'too large'         => ['large', UpdateError::Unreachable],
			'not JSON'          => ['broken', UpdateError::InvalidMetadata],
			'changed'           => ['changed', UpdateError::InvalidSignature],
			'without signature' => ['unsigned', UpdateError::Unreachable],
		];
	}

	#[DataProvider('refusedMetadata')]
	public function testCounterPersistsEvenWhenReleaseMetadataIsRefused(string $how, UpdateError $expected): void
	{
		$this->queueKeys($this->keysJson(['version' => 12]));
		$json = match ($how) {
			'large'  => $this->feedJson([$this->release()], ['padding' => str_repeat('x', 65536)]),
			'broken' => '{',
			default  => $this->feedJson([$this->release()]),
		};
		$this->mock->append(
			$how === '404' ? new Response(404) : new Response(200, [], $how === 'changed' ? $json . ' ' : $json),
			$how === 'unsigned' ? new Response(404) : new Response(200, [], $this->sign($json))
		);

		$this->assertRefused($expected, $this->selfupdateModel());
		$this->assertSame('0000000012', $this->readState($this->counterKey()));
		$this->assertNull($this->readState('selfupdate.issued'));
	}

	public static function rootKeyNames(): array
	{
		return ['main root' => ['main'], 'reserve root' => ['reserve']];
	}

	#[DataProvider('rootKeyNames')]
	public function testReleaseMetadataSignedByARootKeyIsRefused(string $root): void
	{
		$this->queueChain(release: $root);

		$this->assertRefused(UpdateError::UnknownKey, $this->selfupdateModel());
		$this->assertNull($this->readState('selfupdate.issued'));
	}

	public function testHalfUploadRecoversAfterFiveMinutes(): void
	{
		$now   = time();
		$model = $this->modelWithClock($now);
		$this->queueChain();
		$this->assertTrue($model->getUpdateInformation()->hasUpdate);

		// The new key list is on the server, update.json is still signed with the old key.
		$rotated = ['version' => 4, 'keys' => [$this->publicKey('replacement')]];
		$this->queueChain($rotated);
		$this->assertRefused(UpdateError::UnknownKey, $model, true);
		$this->assertCount(8, $this->history);

		$this->queueChain($rotated, 'main', 'replacement');
		$now += 299;
		$this->assertRefused(UpdateError::UnknownKey, $model);
		$this->assertCount(8, $this->history);

		$now += 1;
		$this->assertTrue($model->getUpdateInformation()->hasUpdate);
		$this->assertCount(12, $this->history);
	}

	public function testCounterAndRootRankCannotGoBack(): void
	{
		$model = $this->selfupdateModel();

		foreach ([[9, null], [10, null], [9, UpdateError::KeysRollback]] as [$version, $expected])
		{
			$this->queueChain(['version' => $version]);
			$info = $model->getUpdateInformation(true);
			$this->assertSame($expected, $info->error);
		}

		$this->assertSame('0000000010', $this->readState($this->counterKey()));
		$this->queueChain(['version' => 1], 'reserve');
		$this->assertTrue($model->getUpdateInformation(true)->hasUpdate);
		$this->queueChain(['version' => 999999999]);
		$this->assertSame(UpdateError::KeysRollback, $model->getUpdateInformation(true)->error);
	}

	public function testReleaseKeyCanChangeButTheOldKeyStopsWorking(): void
	{
		$model = $this->selfupdateModel();
		$this->queueChain();
		$this->assertTrue($model->getUpdateInformation()->hasUpdate);

		$replacement = ['version' => 4, 'keys' => [$this->publicKey('replacement')]];
		$this->queueChain($replacement);
		$this->assertSame(UpdateError::UnknownKey, $model->getUpdateInformation(true)->error);
		$this->assertSame('0000000004', $this->readState($this->counterKey()));

		$this->queueChain($replacement, 'main', 'replacement');
		$this->assertTrue($model->getUpdateInformation(true)->hasUpdate);
	}

	public function testOldCacheShapeUnderNewKeyIsRefetched(): void
	{
		$model = $this->selfupdateModel();
		$key = (new \ReflectionMethod(Selfupdate::class, 'cacheKey'))->invoke($model);
		$pool = $this->container->cacheFactory->pool('system');
		$pool->save($pool->getItem($key)->set(['time' => time(), 'json' => null, 'signature' => null]));

		$this->queueChain();
		$this->assertTrue($model->getUpdateInformation()->hasUpdate);
		$this->assertCount(4, $this->history);
	}

	public static function counterRaces(): array
	{
		return [
			'main advanced' => ['main', 4, false],
			'reserve accepted' => ['reserve', 1, false],
			'main advanced without a write' => ['main', 4, true],
			'reserve accepted without a write' => ['reserve', 1, true],
		];
	}

	#[DataProvider('counterRaces')]
	public function testCounterChangesBetweenReadsAreRejected(string $root, int $version, bool $alreadyStored): void
	{
		$this->queueChain();
		$before = $alreadyStored ? [$this->rootId() => 3] : [];
		$after  = [$this->rootId() => 3, $this->rootId($root) => $version];

		if ($root === 'main')
		{
			$after[$this->rootId()] = $version;
		}

		$model = $this->partialSelfupdateModel(['readKeyCounters', 'storeMaximum', 'readLastIssued']);
		$model->expects($this->exactly(2))->method('readKeyCounters')->willReturn($before, $after);
		$model->expects($alreadyStored ? $this->never() : $this->once())->method('storeMaximum');
		$model->expects($this->never())->method('readLastIssued');

		$this->assertSame(UpdateError::KeysRollback, $model->getUpdateInformation()->error);
	}

	public function testWriteWithoutEffectIsStorageFailure(): void
	{
		$this->queueChain();
		$model = $this->partialSelfupdateModel(['storeMaximum', 'readLastIssued']);
		$model->expects($this->once())->method('storeMaximum');
		$model->expects($this->never())->method('readLastIssued');

		$this->assertSame(UpdateError::Storage, $model->getUpdateInformation()->error);
	}

	public function testCachedChainDoesNotWriteAgain(): void
	{
		$this->queueChain();
		$this->assertTrue($this->selfupdateModel()->getUpdateInformation()->hasUpdate);

		$model = $this->partialSelfupdateModel(['storeMaximum']);
		$model->expects($this->never())->method('storeMaximum');
		$this->assertTrue($model->getUpdateInformation()->hasUpdate);
		$this->assertCount(4, $this->history);
	}

	public static function issuedRaces(): array
	{
		return ['after a write' => [false], 'without a write' => [true]];
	}

	#[DataProvider('issuedRaces')]
	public function testAdvancingIssuedBetweenReadsRejectsTheOffer(bool $alreadyStored): void
	{
		$issued = gmdate('Y-m-d\TH:i:s\Z', time() - 60);
		$this->queueChain(feed: ['issued' => $issued]);
		$model = $this->partialSelfupdateModel(['readLastIssued']);
		$model->expects($this->exactly(2))->method('readLastIssued')
			->willReturn($alreadyStored ? $issued : null, '2099-01-01T00:00:00Z');

		$this->assertRefused(UpdateError::Rollback, $model);
		$this->assertSame($alreadyStored ? null : $issued, $this->readState('selfupdate.issued'));
	}

	public static function lostIssuedWrites(): array
	{
		return ['nothing stored' => [null], 'older value stored' => ['2020-01-01T00:00:00Z']];
	}

	#[DataProvider('lostIssuedWrites')]
	public function testLostWriteOfTheIssuedTimeIsStorageFailure(?string $stored): void
	{
		if ($stored !== null)
		{
			$this->writeState('selfupdate.issued', $stored);
		}

		$this->queueChain();
		$model = $this->partialSelfupdateModel(['storeIssued']);
		$model->expects($this->once())->method('storeIssued');

		$this->assertRefused(UpdateError::Storage, $model);
		$this->assertSame($stored, $this->readState('selfupdate.issued'));
	}

	public function testFailingWriteOfTheCounterIsStorageFailure(): void
	{
		$this->queueChain();
		$driver         = $this->useFaultyDriver();
		$driver->failOn = '/^INSERT INTO .*akeeba_common/';

		$this->assertRefused(UpdateError::Storage, $this->selfupdateModel());
		$this->assertNull($driver->failOn, 'The simulated failure must have happened');
		$this->assertNull($this->readState($this->counterKey()));
		$this->assertNull($this->readState('selfupdate.issued'));
	}

	public static function unreadableDatabaseVersions(): array
	{
		return [
			'not a version' => ["SELECT 'unknown'"],
			'NULL'          => ['SELECT NULL'],
			'query fails'   => ['SELECT pnpt_no_such_function()'],
		];
	}

	#[DataProvider('unreadableDatabaseVersions')]
	public function testUnreadableDatabaseVersionIsStorageFailure(string $statement): void
	{
		$this->queueChain(releases: [
			$this->release('99.0.0', ['db_min' => ['mysql' => '8.0.36', 'mariadb' => '10.11.6']]),
		]);
		$this->useFaultyDriver()->replace = ['SELECT VERSION()' => $statement];

		$this->assertRefused(UpdateError::Storage, $this->selfupdateModel());
	}

	public static function newerState(): array
	{
		return ['higher counter' => ['main', '0000000004'], 'reserve root accepted' => ['reserve', '0000000001']];
	}

	#[DataProvider('newerState')]
	public function testCachedChainObeysTheDatabaseWithoutARequest(string $root, string $value): void
	{
		$this->queueChain();
		$this->assertTrue($this->selfupdateModel()->getUpdateInformation()->hasUpdate);

		$this->writeState($this->counterKey($root), $value);

		$this->assertRefused(UpdateError::KeysRollback, $this->selfupdateModel());
		$this->assertCount(4, $this->history);
	}

	public function testRestoredDatabaseAcceptsTheNewFilesAndThenRefusesOlderOnes(): void
	{
		$model  = $this->selfupdateModel();
		$older  = ['issued' => gmdate('Y-m-d\TH:i:s\Z', time() - 200)];
		$newer  = ['issued' => gmdate('Y-m-d\TH:i:s\Z', time() - 100)];

		$this->queueChain(['version' => 8], feed: $newer);
		$this->assertTrue($model->getUpdateInformation(true)->hasUpdate);

		// A backup from before these files were seen.
		$this->writeState($this->counterKey(), '0000000002');
		$this->writeState('selfupdate.issued', '2020-01-01T00:00:00Z');

		$this->queueChain(['version' => 8], feed: $newer);
		$this->assertTrue($model->getUpdateInformation(true)->hasUpdate);
		$this->assertSame('0000000008', $this->readState($this->counterKey()));
		$this->assertSame($newer['issued'], $this->readState('selfupdate.issued'));

		$this->queueChain(['version' => 7], feed: $newer);
		$this->assertRefused(UpdateError::KeysRollback, $model, true);
		$this->queueChain(['version' => 8], feed: $older);
		$this->assertRefused(UpdateError::Rollback, $model, true);
	}

	public function testCacheEntryOfTheFirstFormatIsIgnored(): void
	{
		// Key and shape as written before the key chain: address and release key.
		$key  = 'selfupdate_' . hash(
				'sha256',
				$this->container->primaryUpdateUrl . "\n" . substr(base64_decode($this->publicKey()), 10)
			);
		$json = $this->feedJson([$this->release('98.0.0')]);
		$pool = $this->container->cacheFactory->pool('system');
		$pool->save($pool->getItem($key)->set(['time' => time(), 'json' => $json, 'signature' => $this->sign($json)]));
		$this->queueChain();

		$this->assertSame('99.0.0', $this->selfupdateModel()->getUpdateInformation()->latest?->version);
		$this->assertCount(4, $this->history);
	}

	public static function partialOverrides(): array
	{
		$cases = [];

		foreach ([
			['primaryUpdateUrl'], ['updateKeysUrl'], ['updateRootKeys'],
			['primaryUpdateUrl', 'updateKeysUrl'], ['primaryUpdateUrl', 'updateRootKeys'],
			['updateKeysUrl', 'updateRootKeys'],
		] as $set)
		{
			$cases['only ' . implode(' and ', $set)] = [$set];
		}

		return $cases;
	}

	#[DataProvider('partialOverrides')]
	public function testPartialOverrideIsNotConfiguredEvenWithTheOldKeySetting(array $set): void
	{
		foreach (array_diff(['primaryUpdateUrl', 'updateKeysUrl', 'updateRootKeys'], $set) as $name)
		{
			unset($this->container[$name]);
		}

		$this->container->updatePublicKeys = [$this->publicKey()];
		$this->queueChain();

		$info = $this->selfupdateModel()->getUpdateInformation(true);

		$this->assertTrue($info->notConfigured);
		$this->assertFalse($info->hasUpdate);
		$this->assertCount(0, $this->history);
	}

	public function testTheOldKeySettingDoesNotAddAReleaseKey(): void
	{
		$this->container->updatePublicKeys = [$this->publicKey('replacement')];
		$this->queueChain(release: 'replacement');

		$this->assertRefused(UpdateError::UnknownKey, $this->selfupdateModel());
	}

	public static function intermediateReleases(): array
	{
		return ['available' => [true], 'missing' => [false]];
	}

	#[DataProvider('intermediateReleases')]
	public function testReleaseWhichNeedsAnIntermediateStep(bool $available): void
	{
		$releases = [$this->release('99.0.0', ['upgrade_from' => '50.0.0'])];

		if ($available)
		{
			$releases[] = $this->release('60.0.0');
		}

		$this->queueChain(releases: $releases);
		$info = $this->selfupdateModel()->getUpdateInformation();

		$this->assertSame($available ? null : UpdateError::UpgradeStepRequired, $info->error);
		$this->assertSame($available, $info->hasUpdate);
		$this->assertSame($available ? '60.0.0' : '99.0.0', $info->latest?->version);
	}

	public function testCachedKeyListExpiresEvenWhenMetadataHasNotExpired(): void
	{
		$now = time();
		$this->queueChain(['expires' => gmdate('Y-m-d\TH:i:s\Z', $now + 5)]);
		$model = $this->modelWithClock($now);
		$this->assertTrue($model->getUpdateInformation()->hasUpdate);
		$now += 5;
		$this->assertSame(UpdateError::KeysExpired, $model->getUpdateInformation()->error);
		$this->assertCount(4, $this->history);
	}

	public static function damagedCounters(): array
	{
		$cases = [];

		foreach (['main', 'reserve'] as $root)
		{
			foreach (['abc', '3', '0000000000'] as $value)
			{
				$cases[$root . ' root: ' . $value] = [$root, $value];
			}
		}

		return $cases;
	}

	#[DataProvider('damagedCounters')]
	public function testDamagedCounterRefusesTheUpdateUntilTheRowIsDeleted(string $root, string $value): void
	{
		$this->writeState($this->counterKey($root), $value);
		$this->queueChain();
		$model = $this->selfupdateModel();

		$this->assertRefused(UpdateError::Storage, $model);
		$this->assertSame($value, $this->readState($this->counterKey($root)));
		$this->assertNull($this->readState($this->counterKey($root === 'main' ? 'reserve' : 'main')));
		$this->assertNull($this->readState('selfupdate.issued'));

		$this->deleteState($this->counterKey($root));
		$this->assertTrue($model->getUpdateInformation()->hasUpdate);
	}

	public function testRevocationBetweenDownloadAndInstallationPreventsExtraction(): void
	{
		$package = $this->zipBytes();
		$this->queueFeed(hash('sha256', $package));
		$this->mock->append(new Response(200, [], $package));
		$model = $this->selfupdateModel();
		$path  = $model->download();

		$this->queueChain(['version' => 4, 'keys' => [$this->publicKey('replacement')]]);
		try
		{
			$model->performInstall($path);
			$this->fail('A release signed by a revoked key must not be installed');
		}
		catch (\Akeeba\Panopticon\Library\SelfUpdate\UnverifiablePackageException $e)
		{
			$this->assertStringContainsString('unknown_key', $e->getMessage());
		}

		$this->assertNothingExtracted();
	}

	public function testOfferUsesTheRealDatabaseVersion(): void
	{
		foreach (['1.0.0' => null, '99.0.0' => UpdateError::DbTooOld] as $required => $expected)
		{
			$this->queueKeys();
			$json = $this->feedJson([$this->release('99.0.0', [
				'db_min' => ['mysql' => $required, 'mariadb' => $required],
			])]);
			$this->mock->append(new Response(200, [], $json), new Response(200, [], $this->sign($json)));
			$info = $this->selfupdateModel()->getUpdateInformation(true);
			$this->assertSame($expected, $info->error);
			$this->assertSame($expected === null, $info->hasUpdate);
		}
	}
}
