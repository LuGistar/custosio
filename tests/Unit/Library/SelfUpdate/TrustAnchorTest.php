<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\SelfUpdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\SelfUpdate\Signature;
use Akeeba\Panopticon\Library\SelfUpdate\TrustAnchor;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class TrustAnchorTest extends AbstractUnitTestCase
{
	private const URL = 'https://updates.example.invalid/update.json';
	private const KEYS_URL = 'https://updates.example.invalid/keys.json';

	private static function fixture(string $name): string
	{
		return file_get_contents(__DIR__ . '/fixtures/' . $name);
	}

	private static function publicKey(string $name): string
	{
		return trim(explode("\n", self::fixture('test-key-' . $name . '.pub'))[1]);
	}

	public function testTheShippedAnchorHoldsTheMainAndTheReserveRootInThisOrder(): void
	{
		$anchor = new TrustAnchor();

		$this->assertTrue($anchor->isConfigured());
		$this->assertSame('https://updates.luluksa.de/panopticon/v1/central/update.json', $anchor->url);
		$this->assertSame('https://updates.luluksa.de/panopticon/v1/keys.json', $anchor->keysUrl);
		$this->assertSame(
			[
				'RWRglLlK17tnbaKdHAz7VW6eERFpCmy9QPOQjUpXJoq0L91F/7NL3Kvz',
				'RWQESm865k1cFUwUC+k3+e8WyOJNGFkROXoe5AP8iqwt9SQrw2Qq4frk',
			],
			TrustAnchor::ROOT_KEYS
		);
		$this->assertCount(2, $anchor->rootKeys);
	}

	public static function unusableAnchors(): array
	{
		$key = self::publicKey('a');

		return [
			'placeholder URL'        => ['https://updates.example/update.json', [$key]],
			'placeholder keys'       => [self::URL, ['PLACEHOLDER-ROOT-KEY-MAIN', 'PLACEHOLDER-ROOT-KEY-RESERVE']],
			'http'                   => ['http://updates.example.invalid/update.json', [$key]],
			'relative'               => ['update.json', [$key]],
			'not a string'           => [42, [$key]],
			'no keys'                => [self::URL, []],
			'keys not a list'        => [self::URL, $key],
			'one bad key of two'     => [self::URL, [$key, 'RWQ=']],
			'signature as key'       => [self::URL, [explode("\r\n", self::fixture('update.signed-by-a.minisig'))[1]]],
		];
	}

	#[DataProvider('unusableAnchors')]
	public function testAnUnusableAnchorIsNotConfigured(mixed $url, mixed $keys): void
	{
		$this->assertFalse((new TrustAnchor($url, self::KEYS_URL, $keys))->isConfigured());
	}

	public function testBothKeysAreKept(): void
	{
		$this->assertCount(2, (new TrustAnchor(self::URL, self::KEYS_URL, [self::publicKey('a'), self::publicKey('b')]))->rootKeys);
		$this->assertTrue((new TrustAnchor(self::URL, self::KEYS_URL, [self::publicKey('a')]))->isConfigured());
	}
	public function testPartialOverridesAndInvalidKeyListsDoNotConfigureAnAnchor(): void
	{
		$a = self::publicKey('a');
		$b = self::publicKey('b');
		[$id, $key] = Signature::parsePublicKey($a);
		[, $other]  = Signature::parsePublicKey($b);
		foreach ([
			new TrustAnchor(self::URL),
			new TrustAnchor(null, self::KEYS_URL),
			new TrustAnchor(null, null, [$a]),
			new TrustAnchor(self::URL, 'http://updates.example.invalid/keys.json', [$a]),
			new TrustAnchor(self::URL, self::KEYS_URL, [$a, $b, self::publicKey('c')]),
			new TrustAnchor(self::URL, self::KEYS_URL, [$a, base64_encode('Ed' . $id . $other)]),
			new TrustAnchor(self::URL, self::KEYS_URL, [$a, base64_encode('Eddistinct' . $key)]),
		] as $anchor)
		{
			$this->assertFalse($anchor->isConfigured());
		}
	}
}
