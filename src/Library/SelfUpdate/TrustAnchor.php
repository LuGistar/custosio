<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SelfUpdate;

defined('AKEEBA') || die;

/** The addresses and ordered root keys of the signed update channel. */
final class TrustAnchor
{
	public const URL = 'https://updates.luluksa.de/panopticon/v1/central/update.json';
	public const KEYS_URL = 'https://updates.luluksa.de/panopticon/v1/keys.json';

	/** The second lines of the main and reserve minisign public keys, in ascending rank. */
	public const ROOT_KEYS = [
		'RWRglLlK17tnbaKdHAz7VW6eERFpCmy9QPOQjUpXJoq0L91F/7NL3Kvz',
		'RWQESm865k1cFUwUC+k3+e8WyOJNGFkROXoe5AP8iqwt9SQrw2Qq4frk',
	];

	public readonly string $url;
	public readonly string $keysUrl;

	/** @var array<string, string> Raw key ID to key bytes, in ascending rank. */
	public readonly array $rootKeys;

	public function __construct(mixed $url = null, mixed $keysUrl = null, mixed $rootKeys = null)
	{
		$builtIn = $url === null && $keysUrl === null && $rootKeys === null;

		$this->url      = self::parseUrl($builtIn ? self::URL : $url);
		$this->keysUrl  = self::parseUrl($builtIn ? self::KEYS_URL : $keysUrl);
		$this->rootKeys = self::parseKeys($builtIn ? self::ROOT_KEYS : $rootKeys);
	}

	public function isConfigured(): bool
	{
		return $this->url !== '' && $this->keysUrl !== '' && $this->rootKeys !== [];
	}

	private static function parseUrl(mixed $url): string
	{
		if (!is_string($url))
		{
			return '';
		}

		$url   = trim($url);
		$parts = parse_url($url);

		if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
		    || strtolower($parts['host']) === 'updates.example'
		    || isset($parts['user']) || isset($parts['fragment']))
		{
			return '';
		}

		return $url;
	}

	private static function parseKeys(mixed $publicKeys): array
	{
		if (!is_array($publicKeys) || !array_is_list($publicKeys) || count($publicKeys) < 1 || count($publicKeys) > 2)
		{
			return [];
		}

		$keys = [];

		foreach ($publicKeys as $publicKey)
		{
			$parsed = Signature::parsePublicKey($publicKey);

			if ($parsed === null)
			{
				return [];
			}

			[$id, $key] = $parsed;

			if (isset($keys[$id]) || in_array($key, $keys, true))
			{
				return [];
			}

			$keys[$id] = $key;
		}

		return $keys;
	}
}
