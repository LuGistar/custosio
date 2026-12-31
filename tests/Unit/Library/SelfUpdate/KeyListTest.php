<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\SelfUpdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\SelfUpdate\KeyList;
use Akeeba\Panopticon\Library\SelfUpdate\Signature;
use Akeeba\Panopticon\Library\SelfUpdate\UpdateError;
use Akeeba\Panopticon\Library\SelfUpdate\VerificationException;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class KeyListTest extends AbstractUnitTestCase
{
	private const MAIN = '12345678';
	private const RESERVE = 'reserve!';
	private const RELEASE = 'release!';

	private static array $keypairs;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::$keypairs = [
			self::MAIN    => sodium_crypto_sign_keypair(),
			self::RESERVE => sodium_crypto_sign_keypair(),
			self::RELEASE => sodium_crypto_sign_keypair(),
		];
	}

	private static function roots(): array
	{
		return [
			self::MAIN    => sodium_crypto_sign_publickey(self::$keypairs[self::MAIN]),
			self::RESERVE => sodium_crypto_sign_publickey(self::$keypairs[self::RESERVE]),
		];
	}

	private static function publishedKey(string $id): string
	{
		return base64_encode('Ed' . $id . sodium_crypto_sign_publickey(self::$keypairs[$id]));
	}

	private static function json(array $overrides = []): string
	{
		return json_encode(array_replace([
			'schema'  => 1,
			'product' => 'panopticon-community-keys',
			'version' => 3,
			'issued'  => '2026-01-01T00:00:00Z',
			'expires' => '2027-01-01T00:00:00Z',
			'keys'    => [self::publishedKey(self::RELEASE)],
		], $overrides), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
	}

	private static function sign(string $data, string $id): string
	{
		$key     = sodium_crypto_sign_secretkey(self::$keypairs[$id]);
		$comment = 'timestamp:0';
		$main    = sodium_crypto_sign_detached(sodium_crypto_generichash($data, '', 64), $key);
		$global  = sodium_crypto_sign_detached($main . $comment, $key);

		return implode("\n", ['untrusted comment: Test fixture', base64_encode('ED' . $id . $main),
			'trusted comment: ' . $comment, base64_encode($global), '']);
	}

	private function assertRefused(UpdateError $expected, callable $verify): void
	{
		try
		{
			$verify();
		}
		catch (VerificationException $e)
		{
			$this->assertSame($expected, $e->error);

			return;
		}

		$this->fail('The key list must be refused');
	}

	public function testRootSignsAListAndTheReleaseKeySignsMetadata(): void
	{
		$json = self::json();
		$list = KeyList::verify($json, self::sign($json, self::MAIN), self::roots());
		$list->assertTimes(strtotime('2026-01-01T00:00:00Z'));
		$list->assertNotSuperseded([self::MAIN => 3, 'retired!' => 100], self::roots());

		$this->assertSame(self::MAIN, $list->rootId);
		$this->assertSame(3, $list->version);
		$this->assertSame('2026-01-01T00:00:00Z', $list->issued);
		$this->assertSame('2027-01-01T00:00:00Z', $list->expires);
		$this->assertSame(self::RELEASE, Signature::assertValid('metadata', self::sign('metadata', self::RELEASE), $list->keys));
	}

	public function testInvalidSignaturesAreRejectedAsInvalidKeyLists(): void
	{
		$json = self::json();
		$this->assertRefused(UpdateError::KeysInvalid, fn() =>
			KeyList::verify($json, self::sign($json, self::RELEASE), self::roots()));
		$this->assertRefused(UpdateError::KeysInvalid, fn() =>
			KeyList::verify($json . ' ', self::sign($json, self::MAIN), self::roots()));
	}

	public static function invalidLists(): array
	{
		return [
			'schema' => [['schema' => '1']],
			'product' => [['product' => 'another-updater']],
			'counter string' => [['version' => '3']],
			'counter float' => [['version' => 3.0]],
			'counter low' => [['version' => 0]],
			'counter high' => [['version' => 1000000000]],
			'bad date' => [['issued' => '2026-02-31T00:00:00Z']],
			'null byte in date' => [['issued' => "2026-01-01T00:00:00Z\0"]],
			'empty key list' => [['keys' => []]],
			'key object' => [['keys' => (object) []]],
			'invalid key' => [['keys' => ['bad key']]],
		];
	}

	#[DataProvider('invalidLists')]
	public function testMalformedListIsRejected(array $overrides): void
	{
		$this->assertRefused(UpdateError::KeysInvalid, fn() => KeyList::parse(self::json($overrides), self::roots()));
	}

	public function testRootKeysAndDuplicatesAreRejected(): void
	{
		$release   = self::publishedKey(self::RELEASE);
		$root      = self::publishedKey(self::MAIN);
		$key       = sodium_crypto_sign_publickey(self::$keypairs[self::RELEASE]);
		$rootBytes = sodium_crypto_sign_publickey(self::$keypairs[self::MAIN]);
		$secondKey = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
		$other     = base64_encode('Edother-id' . $secondKey);

		foreach ([
			[$root],
			[$release, $release],
			[$release, base64_encode('Edother-id' . $key)],
			[$release, base64_encode('Edrelease!' . $secondKey)],
			[$release, $other, $release],
			[$release, base64_encode('Edrelease!' . $rootBytes)],
			[base64_encode('Ed' . self::MAIN . $key)],
			[base64_encode('Edother-id' . $rootBytes)],
		] as $keys)
		{
			$this->assertRefused(UpdateError::KeysInvalid, fn() =>
				KeyList::parse(self::json(['keys' => $keys]), self::roots()));
		}

		$list = KeyList::parse(self::json(['keys' => [$release, $other]]), self::roots());
		$this->assertSame([self::RELEASE => $key, 'other-id' => $secondKey], $list->keys);
	}

	public function testReserveOutranksMainAndCountersCannotBeReduced(): void
	{
		$json    = self::json();
		$roots   = self::roots();
		$main    = KeyList::verify($json, self::sign($json, self::MAIN), $roots);
		$reserve = KeyList::verify($json, self::sign($json, self::RESERVE), $roots);

		$this->assertRefused(UpdateError::KeysRollback, fn() =>
			$main->assertNotSuperseded([self::MAIN => 4], $roots));
		$this->assertRefused(UpdateError::KeysRollback, fn() =>
			$main->assertNotSuperseded([self::RESERVE => 1], $roots));

		$reserve->assertNotSuperseded([self::MAIN => 999999999], $roots);
		$this->assertSame(self::RESERVE, $reserve->rootId);

		$unsigned = KeyList::parse($json, $roots);
		$this->assertNull($unsigned->rootId);
		$this->assertRefused(UpdateError::KeysInvalid, fn() => $unsigned->assertNotSuperseded([], $roots));
	}

	public function testTimesRespectTheBoundariesAndErrorOrder(): void
	{
		$roots  = self::roots();
		$list   = KeyList::parse(self::json(), $roots);
		$issued = strtotime($list->issued);

		$list->assertTimes($issued - 86400);
		$this->assertRefused(UpdateError::IssuedInFuture, fn() => $list->assertTimes($issued - 86401));
		$this->assertRefused(UpdateError::KeysExpired, fn() => $list->assertTimes(strtotime($list->expires)));

		foreach ([$list->issued, '2027-02-06T00:00:00Z'] as $expires)
		{
			$invalid = KeyList::parse(self::json(['expires' => $expires]), $roots);
			$this->assertRefused(UpdateError::KeysInvalid, fn() => $invalid->assertTimes($issued));
		}
	}
}
