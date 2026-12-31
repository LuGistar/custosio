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
use Akeeba\Panopticon\Library\SelfUpdate\UpdateError;
use Akeeba\Panopticon\Library\SelfUpdate\VerificationException;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Signature verification against files written by the real minisign; see fixtures/README.md (TEST keys only).
 */
class SignatureTest extends AbstractUnitTestCase
{
	private static function fixture(string $name): string
	{
		return file_get_contents(__DIR__ . '/fixtures/' . $name);
	}

	private static function publicKey(string $name): string
	{
		return trim(explode("\n", self::fixture('test-key-' . $name . '.pub'))[1]);
	}

	/** The key list an installation trusts: the active key A and the reserve key B */
	private static function trustedKeys(): array
	{
		$keys = [];

		foreach (['a', 'b'] as $name)
		{
			[$id, $key] = Signature::parsePublicKey(self::publicKey($name));
			$keys[$id]  = $key;
		}

		return $keys;
	}

	private function assertRefused(UpdateError $expected, string $data, string $signature): void
	{
		try
		{
			Signature::assertValid($data, $signature, self::trustedKeys());
		}
		catch (VerificationException $e)
		{
			$this->assertSame($expected, $e->error);

			return;
		}

		$this->fail('The signature must be refused');
	}

	public function testSodiumIsAvailable(): void
	{
		$this->assertTrue(extension_loaded('sodium'), 'These tests need the sodium extension');
	}

	public function testTheFixturesHaveTheLineEndingsTheyClaim(): void
	{
		$this->assertSame(4, substr_count(self::fixture('update.signed-by-a.minisig'), "\r\n"));
		$this->assertStringNotContainsString("\r", self::fixture('update.signed-by-a.lf.minisig'));
		$this->assertStringNotContainsString("\r", self::fixture('update.json'));
	}

	public static function validSignatures(): array
	{
		return [
			'CRLF as written on Windows' => ['update.signed-by-a.minisig'],
			'LF'                         => ['update.signed-by-a.lf.minisig'],
			'reserve key'                => ['update.signed-by-b.minisig'],
		];
	}

	#[DataProvider('validSignatures')]
	public function testAGenuineSignatureIsAccepted(string $file): void
	{
		Signature::assertValid(self::fixture('update.json'), self::fixture($file), self::trustedKeys());

		$this->addToAssertionCount(1);
	}

	public function testAnUnknownKeyIsRefused(): void
	{
		$this->assertRefused(
			UpdateError::UnknownKey, self::fixture('update.json'), self::fixture('update.signed-by-c.minisig')
		);
	}

	public function testTheLegacyFormatIsRefused(): void
	{
		$this->assertRefused(
			UpdateError::InvalidSignature, self::fixture('update.json'),
			self::fixture('update.legacy-format.minisig')
		);
	}

	public function testOneChangedByteIsRefused(): void
	{
		$data    = self::fixture('update.json');
		$data[5] = 'X';

		$this->assertRefused(UpdateError::InvalidSignature, $data, self::fixture('update.signed-by-a.minisig'));
	}

	public static function damagedSignatureFiles(): array
	{
		$good  = self::fixture('update.signed-by-a.minisig');
		$lines = explode("\r\n", $good);
		$other = explode("\r\n", self::fixture('update.signed-by-b.minisig'));

		// The signature of key B under the key id of key A
		$forged = base64_decode($lines[1]);
		$forged = base64_encode(substr($forged, 0, 10) . substr(base64_decode($other[1]), 10));

		$with = fn(int $line, string $value) => implode("\r\n", array_replace($lines, [$line => $value]));

		return [
			'changed trusted comment'  => [str_replace('fixture', 'FIXTURE', $good)],
			'foreign signature'        => [$with(1, $forged)],
			'foreign global signature' => [$with(3, $other[3])],
			'fifth line'               => [$good . "more\r\n"],
			'three lines'              => [implode("\r\n", array_slice($lines, 0, 3))],
			'empty'                    => [''],
			'two carriage returns'     => [str_replace("\r\n", "\r\r\n", $good)],
			'space after Base64'       => [$with(1, $lines[1] . ' ')],
			'no comment prefix'        => [$with(0, 'comment')],
			'no trusted prefix'        => [$with(2, 'comment')],
			'short signature'          => [$with(1, base64_encode(substr(base64_decode($lines[1]), 0, 73)))],
			'short global signature'   => [$with(3, base64_encode(substr(base64_decode($lines[3]), 0, 63)))],
			'HTML error page'          => ['<html><body>Not found</body></html>'],
		];
	}

	#[DataProvider('damagedSignatureFiles')]
	public function testADamagedSignatureFileIsRefused(string $signature): void
	{
		$this->assertRefused(UpdateError::InvalidSignature, self::fixture('update.json'), $signature);
	}
}
