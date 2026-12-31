<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SelfUpdate;

defined('AKEEBA') || die;

/**
 * Verifies a detached minisign signature (the prehashed Ed25519 variant) with the sodium extension.
 */
final class Signature
{
	/**
	 * @param   string                $data       The signed bytes, exactly as received.
	 * @param   string                $signature  The contents of the `.minisig` file.
	 * @param   array<string,string>  $keys       Public keys indexed by key id, see TrustAnchor.
	 *
	 * @return  string  The eight raw bytes of the signing key ID.
	 * @throws  VerificationException
	 */
	public static function assertValid(string $data, string $signature, array $keys): string
	{
		// Lines end in LF or, as written by minisign on Windows, CRLF. Only that one CR is removed.
		$lines = explode("\n", $signature);

		if (end($lines) === '')
		{
			array_pop($lines);
		}

		$lines = array_map(fn(string $line) => str_ends_with($line, "\r") ? substr($line, 0, -1) : $line, $lines);

		if (count($lines) !== 4 || !str_starts_with($lines[0], 'untrusted comment: ')
		    || !str_starts_with($lines[2], 'trusted comment: '))
		{
			throw new VerificationException(UpdateError::InvalidSignature);
		}

		$main   = self::decode($lines[1]);
		$global = self::decode($lines[3]);

		// "ED", 8 bytes key id, 64 bytes signature. The legacy format "Ed" and every other algorithm are refused.
		if ($main === null || $global === null || strlen($main) !== 74 || strlen($global) !== 64
		    || !str_starts_with($main, 'ED'))
		{
			throw new VerificationException(UpdateError::InvalidSignature);
		}

		$id = substr($main, 2, 8);
		$key = $keys[$id] ?? null;

		if ($key === null)
		{
			throw new VerificationException(UpdateError::UnknownKey);
		}

		$bytes   = substr($main, 10);
		$comment = substr($lines[2], strlen('trusted comment: '));

		try
		{
			$valid = sodium_crypto_sign_verify_detached($bytes, sodium_crypto_generichash($data, '', 64), $key)
			         && sodium_crypto_sign_verify_detached($global, $bytes . $comment, $key);
		}
		catch (\SodiumException $e)
		{
			throw new VerificationException(UpdateError::InvalidSignature, $e);
		}

		if (!$valid)
		{
			throw new VerificationException(UpdateError::InvalidSignature);
		}

		return $id;
	}

	/** @return array{string, string}|null Raw key ID and public key from the second line of a minisign .pub file. */
	public static function parsePublicKey(mixed $value): ?array
	{
		$raw = self::decode($value);

		if ($raw === null || strlen($raw) !== 42 || !str_starts_with($raw, 'Ed'))
		{
			return null;
		}

		return [substr($raw, 2, 8), substr($raw, 10)];
	}

	/**
	 * Strict Base64 decoding: no white space, no missing padding. NULL when the value is not exactly Base64.
	 */
	public static function decode(mixed $value): ?string
	{
		if (!is_string($value))
		{
			return null;
		}

		$raw = base64_decode($value, true);

		return $raw !== false && base64_encode($raw) === $value ? $raw : null;
	}
}
