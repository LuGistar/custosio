<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Passkey;

defined('AKEEBA') || die;

use ParagonIE\ConstantTime\Base64UrlSafe;

/**
 * A minimal WebAuthn authenticator: one ES256 credential, attestation "none". The responses are packed the way the
 * JavaScript of the application packs what the browser returns (mostly standard Base64).
 */
final class SoftwareAuthenticator
{
	private readonly \OpenSSLAsymmetricKey $key;

	public readonly string $credentialId;

	/** Signature counter; lower it to act like a copy made earlier */
	public int $counter = 0;

	public function __construct(?string $credentialId = null)
	{
		$this->key          = openssl_pkey_new(
			['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']
		);
		$this->credentialId = $credentialId ?? random_bytes(32);
	}

	public function register(string $rpId, string $challenge, string $origin): string
	{
		$ec = openssl_pkey_get_details($this->key)['ec'];
		// COSE: kty EC2, alg ES256, curve P-256, x, y
		$coseKey = "\xA5" . "\x01\x02" . "\x03\x26" . "\x20\x01"
		           . "\x21" . $this->bytes(str_pad($ec['x'], 32, "\0", STR_PAD_LEFT))
		           . "\x22" . $this->bytes(str_pad($ec['y'], 32, "\0", STR_PAD_LEFT));
		// Flags: user present, user verified, attested credential data
		$authData = hash('sha256', $rpId, true) . "\x45" . pack('N', $this->counter)
		            . str_repeat("\0", 16) . pack('n', strlen($this->credentialId)) . $this->credentialId . $coseKey;
		$attestationObject = "\xA3" . $this->text('fmt') . $this->text('none') . $this->text('attStmt') . "\xA0"
		                     . $this->text('authData') . $this->bytes($authData);

		return $this->pack(
			[
				'clientDataJSON'    => base64_encode($this->clientData('webauthn.create', $challenge, $origin)),
				'attestationObject' => base64_encode($attestationObject),
			]
		);
	}

	public function login(string $rpId, string $challenge, string $origin, ?string $userHandle): string
	{
		$authData   = hash('sha256', $rpId, true) . "\x05" . pack('N', ++$this->counter);
		$clientData = $this->clientData('webauthn.get', $challenge, $origin);
		openssl_sign($authData . hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

		return $this->pack(
			[
				'authenticatorData' => base64_encode($authData),
				'clientDataJSON'    => base64_encode($clientData),
				'signature'         => base64_encode($signature),
				'userHandle'        => $userHandle === null ? null : base64_encode($userHandle),
			]
		);
	}

	private function pack(array $response): string
	{
		$id = Base64UrlSafe::encodeUnpadded($this->credentialId);

		return base64_encode(
			json_encode(
				[
					'id'       => $id,
					'type'     => 'public-key',
					'rawId'    => base64_encode($this->credentialId),
					'response' => $response,
				]
			)
		);
	}

	private function clientData(string $type, string $challenge, string $origin): string
	{
		return json_encode(
			[
				'type'      => $type,
				'challenge' => Base64UrlSafe::encodeUnpadded($challenge),
				'origin'    => $origin,
			], JSON_UNESCAPED_SLASHES
		);
	}

	/** CBOR byte string */
	private function bytes(string $value): string
	{
		return $this->head(0x40, strlen($value)) . $value;
	}

	/** CBOR text string */
	private function text(string $value): string
	{
		return $this->head(0x60, strlen($value)) . $value;
	}

	private function head(int $majorType, int $length): string
	{
		return match (true)
		{
			$length < 24 => chr($majorType | $length),
			$length < 256 => chr($majorType | 24) . chr($length),
			default => chr($majorType | 25) . pack('n', $length),
		};
	}
}
