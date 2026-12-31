<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SelfUpdate;

defined('AKEEBA') || die;

final class KeyList
{
	private const PRODUCT = 'panopticon-community-keys';
	private const DAY = 86400;

	public const MAX_VERSION = 999999999;

	private function __construct(
		public readonly ?string $rootId,
		public readonly int $version,
		public readonly string $issued,
		public readonly string $expires,
		public readonly array $keys
	)
	{
	}

	/** Verify the signature before parsing the list. */
	public static function verify(string $json, string $signature, array $rootKeys): self
	{
		try
		{
			$rootId = Signature::assertValid($json, $signature, $rootKeys);
		}
		catch (VerificationException $e)
		{
			throw new VerificationException(UpdateError::KeysInvalid, $e);
		}

		$list = self::parse($json, $rootKeys);

		return new self($rootId, $list->version, $list->issued, $list->expires, $list->keys);
	}

	/** Parse the format for release tooling. This does not verify a signature. */
	public static function parse(string $json, array $rootKeys): self
	{
		$data          = json_decode($json);
		$version       = $data->version ?? null;
		$issued        = $data->issued ?? null;
		$expires       = $data->expires ?? null;
		$publishedKeys = $data->keys ?? null;

		if (($data->schema ?? null) !== 1 || ($data->product ?? null) !== self::PRODUCT
		    || !is_int($version) || $version < 1 || $version > self::MAX_VERSION
		    || !self::isTimestamp($issued) || !self::isTimestamp($expires)
		    || !is_array($publishedKeys) || count($publishedKeys) < 1 || count($publishedKeys) > 2)
		{
			throw new VerificationException(UpdateError::KeysInvalid);
		}

		$keys = [];

		foreach ($publishedKeys as $publishedKey)
		{
			$parsed = Signature::parsePublicKey($publishedKey);

			if ($parsed === null)
			{
				throw new VerificationException(UpdateError::KeysInvalid);
			}

			[$id, $key] = $parsed;

			if (isset($keys[$id]) || isset($rootKeys[$id])
			    || in_array($key, $keys, true) || in_array($key, $rootKeys, true))
			{
				throw new VerificationException(UpdateError::KeysInvalid);
			}

			$keys[$id] = $key;
		}

		return new self(null, $version, $issued, $expires, $keys);
	}

	/** Reject older counters and any root outranked by a root already accepted on this installation. */
	public function assertNotSuperseded(array $counters, array $rootKeys): void
	{
		if ($this->rootId === null || !isset($rootKeys[$this->rootId]))
		{
			throw new VerificationException(UpdateError::KeysInvalid);
		}

		if (($counters[$this->rootId] ?? 0) > $this->version)
		{
			throw new VerificationException(UpdateError::KeysRollback);
		}

		$outranksSigner = false;

		foreach (array_keys($rootKeys) as $id)
		{
			if ($outranksSigner && isset($counters[$id]))
			{
				throw new VerificationException(UpdateError::KeysRollback);
			}

			$outranksSigner = $outranksSigner || (string) $id === $this->rootId;
		}
	}

	public function assertTimes(int $now): void
	{
		$issued  = Metadata::timestamp($this->issued);
		$expires = Metadata::timestamp($this->expires);

		if ($issued > $now + self::DAY)
		{
			throw new VerificationException(UpdateError::IssuedInFuture);
		}

		if ($expires <= $issued || $expires - $issued > 400 * self::DAY)
		{
			throw new VerificationException(UpdateError::KeysInvalid);
		}

		if ($now >= $expires)
		{
			throw new VerificationException(UpdateError::KeysExpired);
		}
	}

	private static function isTimestamp(mixed $value): bool
	{
		return is_string($value) && !str_contains($value, "\0") && Metadata::timestamp($value) !== null;
	}
}
