<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\SelfUpdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\SelfUpdate\DatabaseVersion;
use Akeeba\Panopticon\Library\SelfUpdate\Metadata;
use Akeeba\Panopticon\Library\SelfUpdate\UpdateError;
use Akeeba\Panopticon\Library\SelfUpdate\VerificationException;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The checks on the contents of update.json. The clock is passed in.
 */
class MetadataTest extends AbstractUnitTestCase
{
	private const ISSUED = '2027-01-10T12:00:00Z';

	private static function release(array $changes = []): array
	{
		return array_merge(
			[
				'channel'  => 'beta',
				'version'  => '3.0.0-beta.2',
				'download' => 'https://updates.example.invalid/p.zip',
				'sha256'   => str_repeat('a', 64),
				'size'     => 100,
				'php_min'  => '8.3.0',
				'notes'    => 'Notes',
			], $changes
		);
	}

	private static function document(array $changes = []): string
	{
		return json_encode(
			array_merge(
				[
					'schema'   => 1,
					'product'  => 'panopticon-community-central',
					'issued'   => self::ISSUED,
					'expires'  => '2027-04-10T12:00:00Z',
					'releases' => [self::release()],
				], $changes
			)
		);
	}

	private static function at(string $time): int
	{
		return (new \DateTimeImmutable($time))->getTimestamp();
	}

	private function assertRefused(UpdateError $expected, callable $action): void
	{
		try
		{
			$action();
		}
		catch (VerificationException $e)
		{
			$this->assertSame($expected, $e->error);

			return;
		}

		$this->fail('The information must be refused');
	}

	public function testTheSignedFixtureIsRead(): void
	{
		$metadata = Metadata::parse(file_get_contents(__DIR__ . '/fixtures/update.json'));
		$metadata->assertCurrent(self::at(self::ISSUED), null);
		$metadata->assertChannels();

		$release = $metadata->latestFor('3.0.0-beta.1');

		$this->assertSame('3.0.0-beta.2', $release->version);
		$this->assertSame('beta', $release->channel);
		$this->assertSame(12345678, $release->size);
		$this->assertSame('8.3.0', $release->phpMin);
		$this->assertSame('804f688afe562ad8e598a187ead134b6b85371994b745100cf28db36b7bae0c6', $release->sha256);
		$this->assertSame('https://updates.example.invalid/3.0.0-beta.2.html', $release->infoUrl);
	}

	public function testUnknownFieldsAreIgnoredAndTheInformationLinkIsOptional(): void
	{
		$metadata = Metadata::parse(
			self::document(['extra' => 1, 'releases' => [self::release(['extra' => [], 'sha256' => str_repeat('A', 64)])]])
		);

		$this->assertNull($metadata->releases[0]->infoUrl);
		$this->assertSame(str_repeat('a', 64), $metadata->releases[0]->sha256);
	}

	public static function invalidDocuments(): array
	{
		$release = fn(array $changes) => self::document(['releases' => [self::release($changes)]]);

		return [
			'not JSON'               => ['<html>'],
			'a list'                 => ['[1]'],
			'other schema'           => [self::document(['schema' => 2])],
			'schema as text'         => [self::document(['schema' => '1'])],
			'other product'          => [self::document(['product' => 'panopticon'])],
			'no issued'              => [self::document(['issued' => null])],
			'issued with offset'     => [self::document(['issued' => '2027-01-10T12:00:00+00:00'])],
			'issued overflows'       => [self::document(['issued' => '2027-13-10T12:00:00Z'])],
			'expires with newline'   => [self::document(['expires' => "2027-04-10T12:00:00Z\n"])],
			'releases not a list'    => [self::document(['releases' => (object) []])],
			'release not an object'  => [self::document(['releases' => ['3.0.0']])],
			'unknown channel'        => [$release(['channel' => 'nightly'])],
			'version twice'          => [self::document(['releases' => [self::release(), self::release()]])],
			'version not text'       => [$release(['version' => 2])],
			'http download'          => [$release(['download' => 'http://updates.example.invalid/p.zip'])],
			'download without host'  => [$release(['download' => 'https:///p.zip'])],
			'no checksum'            => [$release(['sha256' => null])],
			'short checksum'         => [$release(['sha256' => str_repeat('a', 63)])],
			'checksum and newline'   => [$release(['sha256' => str_repeat('a', 64) . "\n"])],
			'size as text'           => [$release(['size' => '100'])],
			'size zero'              => [$release(['size' => 0])],
			'no php_min'             => [$release(['php_min' => null])],
			'php_min not a version'  => [$release(['php_min' => 'PHP 8.3'])],
			'javascript information' => [$release(['info_url' => 'javascript:alert(1)'])],
			'no notes'               => [$release(['notes' => null])],
		];
	}

	#[DataProvider('invalidDocuments')]
	public function testAnInvalidDocumentIsRefused(string $json): void
	{
		$this->assertRefused(UpdateError::InvalidMetadata, fn() => Metadata::parse($json));
	}

	public static function currentTimes(): array
	{
		return [
			'when issued'             => [self::ISSUED, null],
			'24 hours ahead of time'  => ['2027-01-09T12:00:00Z', null],
			'last second'             => ['2027-04-10T11:59:59Z', null],
			'same as the last issued' => [self::ISSUED, self::ISSUED],
			'newer than the last'     => [self::ISSUED, '2027-01-09T00:00:00Z'],
		];
	}

	#[DataProvider('currentTimes')]
	public function testCurrentInformationIsAccepted(string $now, ?string $lastIssued): void
	{
		Metadata::parse(self::document())->assertCurrent(self::at($now), $lastIssued);

		$this->addToAssertionCount(1);
	}

	public static function outdatedInformation(): array
	{
		return [
			'issued in the future'  => [UpdateError::IssuedInFuture, [], '2027-01-09T11:59:59Z', null],
			'older than the last'   => [UpdateError::Rollback, [], self::ISSUED, '2027-01-10T12:00:01Z'],
			'expired'               => [UpdateError::Expired, [], '2027-04-10T12:00:00Z', null],
			'expires before issued' => [UpdateError::InvalidMetadata, ['expires' => self::ISSUED], self::ISSUED, null],
			'valid too long'        => [
				UpdateError::InvalidMetadata, ['expires' => '2027-05-10T12:00:01Z'], self::ISSUED, null,
			],
		];
	}

	#[DataProvider('outdatedInformation')]
	public function testOutdatedInformationIsRefused(
		UpdateError $expected, array $changes, string $now, ?string $lastIssued
	): void
	{
		$metadata = Metadata::parse(self::document($changes));

		$this->assertRefused($expected, fn() => $metadata->assertCurrent(self::at($now), $lastIssued));
	}

	public static function contradictions(): array
	{
		return [
			'pre-release as stable' => ['stable', '3.0.0-beta.1'],
			'stable as beta'        => ['beta', '3.0.0'],
			'beta without a dot'    => ['beta', '3.0.0-beta2'],
			'alpha in the feed'     => ['beta', '3.0.0-alpha.1'],
			'leading zero'          => ['beta', '3.0.0-beta02'],
			'fork build'            => ['stable', '3.0.0-fork.1'],
			'markup'                => ['stable', '3.0.0"><i>'],
			'trailing newline'      => ['stable', "3.0.0\n"],
		];
	}

	#[DataProvider('contradictions')]
	public function testAVersionContradictingItsChannelRejectsTheWholeFile(string $channel, string $version): void
	{
		$metadata = Metadata::parse(
			self::document(['releases' => [self::release(['channel' => $channel, 'version' => $version])]])
		);

		$this->assertRefused(UpdateError::WrongChannel, fn() => $metadata->assertChannels());
	}

	public function testADottedPreReleaseFitsTheBetaChannel(): void
	{
		$this->expectNotToPerformAssertions();

		foreach (['3.0.0-beta.2', '3.0.0-rc.10'] as $version)
		{
			Metadata::parse(self::document(['releases' => [self::release(['version' => $version])]]))->assertChannels();
		}
	}

	public static function offers(): array
	{
		return [
			'beta gets the higher beta'     => ['3.0.0-beta.1', '2.6.1', '3.0.0-beta.10', '3.0.0-beta.10'],
			'beta gets the stable release'  => ['3.0.0-rc.1', '3.0.0', '3.0.0-rc.1', '3.0.0'],
			'stable does not see the beta'  => ['3.0.0', '3.0.1', '3.1.0-beta.1', '3.0.1'],
			'stable without stable release' => ['3.0.0', null, '3.1.0-beta.1', null],
			'recall: nothing offered'       => ['3.0.0-beta.1', null, null, null],
			'alpha follows the beta channel' => ['3.0.0-alpha.3', null, '3.0.0-beta.1', '3.0.0-beta.1'],
			'alpha gets the stable release'  => ['3.0.0-alpha.3', '3.0.0', null, '3.0.0'],
		];
	}

	#[DataProvider('offers')]
	public function testTheOfferedRelease(string $installed, ?string $stable, ?string $beta, ?string $expected): void
	{
		$releases = [];

		foreach (['stable' => $stable, 'beta' => $beta] as $channel => $version)
		{
			if ($version !== null)
			{
				$releases[] = self::release(['channel' => $channel, 'version' => $version]);
			}
		}

		$metadata = Metadata::parse(self::document(['releases' => $releases]));
		$metadata->assertChannels();

		$this->assertSame($expected, $metadata->latestFor($installed)?->version);
	}

	public function testOnlyReleaseVersionsAreSupported(): void
	{
		foreach (['3.0.0', '3.0.1', '3.0.0-alpha.1', '3.0.0-alpha.12', '3.0.0-beta.1', '3.0.0-rc.10'] as $version)
		{
			$this->assertTrue(Metadata::isSupportedVersion($version), $version);
		}

		foreach (['dev', '0.0.0-dev', '2.6.0-fork.26', '3.0.0-alpha1', '3.0.0-alpha.0', '3.0.0-beta1', '3.0.0-beta.0', 'test', ''] as $version)
		{
			$this->assertFalse(Metadata::isSupportedVersion($version), $version);
		}
	}

	public function testOfferFallsBackToACompatibleIntermediateRelease(): void
	{
		$highest = self::release(['version' => '3.2.0', 'channel' => 'stable', 'upgrade_from' => '3.1.0']);
		$step    = self::release(['version' => '3.1.0', 'channel' => 'stable']);
		$loadDb  = fn() => $this->fail('No applicable release requires a database version');
		$metadata = Metadata::parse(self::document(['releases' => [$step, $highest]]));

		[$offer, $error] = $metadata->offerFor('3.0.0', null, '8.3.0', $loadDb);
		$this->assertSame('3.1.0', $offer?->version);
		$this->assertNull($error);

		$metadata = Metadata::parse(self::document(['releases' => [$highest]]));
		[$offer, $error] = $metadata->offerFor('3.0.0', null, '8.3.0', $loadDb);
		$this->assertSame('3.2.0', $offer?->version);
		$this->assertSame(UpdateError::UpgradeStepRequired, $error);
		$this->assertRefused(UpdateError::InvalidMetadata, fn() => $metadata->latestFor('3.0.0'));

		[$offer, $error] = $metadata->offerFor('3.2.1', null, '8.3.0', $loadDb);
		$this->assertSame('3.2.0', $offer?->version);
		$this->assertNull($error);
	}

	public function testOfferUsesTheDatabaseTypeAndReportsTheHighestObstacle(): void
	{
		$higher = self::release(['version' => '3.2.0', 'channel' => 'stable',
			'db_min' => ['mysql' => '8.0.36', 'mariadb' => '10.11.6']]);
		$lower = self::release(['version' => '3.1.0', 'channel' => 'stable', 'php_min' => '8.4.0']);
		$metadata = Metadata::parse(self::document(['releases' => [$higher, $lower]]));

		[$offer, $error] = $metadata->offerFor('3.0.0', null, '8.3.0', fn() => DatabaseVersion::parse('8.0.35'));
		$this->assertSame('3.2.0', $offer?->version);
		$this->assertSame(UpdateError::DbTooOld, $error);

		[$offer, $error] = $metadata->offerFor('3.0.0', null, '8.3.0',
			fn() => DatabaseVersion::parse('5.5.5-10.11.6-MariaDB'));
		$this->assertSame('3.2.0', $offer?->version);
		$this->assertNull($error);

		[$offer, $error] = $metadata->offerFor('3.0.0', null, '8.2.0',
			fn() => $this->fail('An ineligible PHP version must be checked before the database'));
		$this->assertSame('3.2.0', $offer?->version);
		$this->assertSame(UpdateError::PhpTooOld, $error);

		$this->assertRefused(UpdateError::Storage, fn() => $metadata->offerFor('3.0.0', null, '8.3.0',
			fn() => throw new VerificationException(UpdateError::Storage)));
	}

	public function testFallbackUsesTheSameDatabaseVersionForEachCandidate(): void
	{
		$metadata = Metadata::parse(self::document(['releases' => [
			self::release(['version' => '3.2.0', 'channel' => 'stable',
				'db_min' => ['mysql' => '8.0.36', 'mariadb' => '10.11.6']]),
			self::release(['version' => '3.1.0', 'channel' => 'stable',
				'db_min' => ['mysql' => '8.0.35', 'mariadb' => '10.11.5']]),
		]]));
		$reads = 0;
		[$offer, $error] = $metadata->offerFor('3.0.0', null, '8.3.0', static function () use (&$reads)
		{
			$reads++;

			return DatabaseVersion::parse('8.0.35');
		});

		$this->assertSame('3.1.0', $offer?->version);
		$this->assertNull($error);
		$this->assertSame(1, $reads);
	}

	public function testOfferUsesChannelOverrideOrTheInstalledVersion(): void
	{
		$metadata = Metadata::parse(self::document(['releases' => [
			self::release(['version' => '3.0.0', 'channel' => 'stable']),
			self::release(['version' => '3.1.0-rc.2']),
		]]));
		$loadDb = fn() => $this->fail('No release requires a database version');

		foreach (['3.0.0', '3.0.0-alpha.1', '3.0.0-beta.1', '3.0.0-rc.1'] as $installed)
		{
			foreach ([null, 'stable', 'beta'] as $channel)
			{
				$beta = $channel === 'beta' || ($channel === null && $installed !== '3.0.0');
				[$offer, $error] = $metadata->offerFor($installed, $channel, '8.3.0', $loadDb);
				$this->assertSame($beta ? '3.1.0-rc.2' : '3.0.0', $offer?->version);
				$this->assertNull($error);
			}
		}

		$this->assertSame([null, null], Metadata::parse(self::document([]))
			->offerFor('3.0.0', 'stable', '8.3.0', $loadDb));
		$this->assertSame([null, null], Metadata::parse(self::document(['releases' => []]))
			->offerFor('3.0.0', 'beta', '8.3.0', $loadDb));
	}

	public function testOptionalConstraintsRejectInvalidValues(): void
	{
		foreach ([
			['upgrade_from' => null],
			['upgrade_from' => 'dev'],
			['upgrade_from' => '3.0'],
			['upgrade_from' => '3.0.0-beta.2'],
			['upgrade_from' => '3.0.0'],
			['db_min' => null],
			['db_min' => '8.0.36'],
			['db_min' => ['mysql' => '8.0.36']],
			['db_min' => ['mysql' => '8.0', 'mariadb' => '10.11.6']],
			['db_min' => ['mysql' => '8.0.36', 'mariadb' => '10.11.6', 'other' => '2.0.0']],
		] as $constraints)
		{
			$this->assertRefused(UpdateError::InvalidMetadata, fn() =>
				Metadata::parse(self::document(['releases' => [self::release($constraints)]])));
		}

		$this->assertRefused(UpdateError::InvalidMetadata, fn() => Metadata::parse(self::document(['releases' => [
			self::release(),
			self::release(['channel' => 'stable']),
		]])));
	}
}
