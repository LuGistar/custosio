<?php
/**
 * Shared by make-update-json.php and check-release.php. Signatures and update.json are judged by the product classes of
 * src/Library/SelfUpdate; the rules here are only the ones for publishing, which are stricter than what an
 * installation accepts.
 */

declare(strict_types=1);

use Akeeba\Panopticon\Library\SelfUpdate\KeyList;
use Akeeba\Panopticon\Library\SelfUpdate\Metadata;
use Akeeba\Panopticon\Library\SelfUpdate\Signature;
use Akeeba\Panopticon\Library\SelfUpdate\TrustAnchor;
use Akeeba\Panopticon\Library\SelfUpdate\VerificationException;

defined('AKEEBA') || define('AKEEBA', 1);

foreach (['VersionInformation', 'UpdateError', 'VerificationException', 'Signature', 'TrustAnchor', 'Metadata', 'KeyList', 'DatabaseVersion'] as $class)
{
	require dirname(__DIR__, 3) . '/src/Library/SelfUpdate/' . $class . '.php';
}

const MAX_DAYS = 90;

function fail(string $message): never
{
	fwrite(STDERR, "FAIL $message\n");
	exit(1);
}

/** A file directly in the release folder */
function path(string $dir, string $name): string
{
	$path = rtrim($dir, '/') . '/' . $name;

	is_file($path) || fail("file not found: $path");

	return $path;
}

function read(string $path): string
{
	is_file($path) || fail("file not found: $path");

	$data = file_get_contents($path);
	$data !== false || fail("cannot read: $path");

	return $data;
}

/** Only explicit test roots until an anchor with offline roots is available. */
function trustedKeys(array $options): array
{
	if (!isset($options['root-key']) && defined(TrustAnchor::class . '::ROOT_KEYS'))
	{
		$anchor = new TrustAnchor();
		$anchor->isConfigured() && count($anchor->rootKeys) === 2 || fail('built-in roots are placeholders');

		return $anchor->rootKeys;
	}

	$roots = [];

	foreach ((array) ($options['root-key'] ?? []) as $root)
	{
		[$id, $bytes] = Signature::parsePublicKey($root) ?? fail('invalid test root');
		!isset($roots[$id]) && !in_array($bytes, $roots, true) || fail('duplicate root');
		$roots[$id] = $bytes;
	}

	count($roots) >= 1 && count($roots) <= 2 || fail('built-in roots are placeholders, supply test roots');

	return $roots;
}

function assertSigned(string $data, string $signatureFile, array $keys, string $what): string
{
	$signature = read($signatureFile);

	try
	{
		Signature::assertValid($data, $signature, $keys);
	}
	catch (VerificationException $e)
	{
		fail("$what: signature refused ({$e->error->value})");
	}

	return $signature;
}

/** A published address is a real HTTPS address without credentials, query or fragment */
function assertPublicUrl(string $url): void
{
	$parts = parse_url($url);
	$host  = strtolower($parts['host'] ?? '');

	(is_array($parts) && ($parts['scheme'] ?? '') === 'https' && $host !== ''
	 && !preg_match('/(^|\.)example(\.(com|org|net))?$/', $host) && !preg_match('/[<>{}\s]|PLACEHOLDER|OWNER/', $url))
		|| fail("placeholder or non-HTTPS address: $url");

	!isset($parts['query']) && !isset($parts['fragment']) && !isset($parts['user'])
		|| fail('the address must not have a query, fragment or user name: ' . strtok($url, '?#'));
}

/**
 * Parses update.json with the product code.
 *
 * @param   int|null  $now  Also check that it is current at this time; NULL for an older file, which may have expired.
 */
function metadata(string $json, ?int $now, ?string $previousIssued, string $what): Metadata
{
	try
	{
		$metadata = Metadata::parse($json);
		$metadata->assertChannels();
		$now === null || $metadata->assertCurrent($now, $previousIssued);
	}
	catch (VerificationException $e)
	{
		fail("$what: refused ({$e->error->value})");
	}

	Metadata::timestamp($metadata->expires) - Metadata::timestamp($metadata->issued) <= MAX_DAYS * 86400
		|| fail("$what: valid for more than " . MAX_DAYS . ' days');

	return $metadata;
}

/** --previous: a signed update.json; returns it. Its signature file sits next to it. */
function previous(string $file, array $keys): Metadata
{
	$json = read($file);
	assertSigned($json, $file . '.minisig', $keys, 'previous update.json');

	return metadata($json, null, null, 'previous update.json');
}

/** Authenticate the delegation before reading release metadata. */
function delegationFor(string $dir, array $roots, bool $current, bool $reserve): KeyList
{
	$json = read(path($dir, 'keys.json'));
	strlen($json) <= 4096 || fail('oversized keys.json');
	$signature = assertSigned($json, path($dir, 'keys.json.minisig'), $roots, 'keys.json');
	strlen($signature) <= 4096 || fail('oversized keys.json signature');

	try
	{
		$list = KeyList::verify($json, $signature, $roots);

		if ($current)
		{
			$list->assertTimes(time());
			$list->rootId === (string) array_key_first($roots) || $reserve || fail('confirm --reserve-root');
		}

		return $list;
	}
	catch (VerificationException $e)
	{
		fail("keys.json: {$e->error->value}");
	}
}

function precedingRelease(array $options, array $roots, KeyList $current): ?Metadata
{
	if (!isset($options['previous']))
	{
		return null;
	}

	$file = $options['previous'];
	$old  = delegationFor(dirname($file), $roots, false, false);

	try
	{
		$current->assertNotSuperseded([$old->rootId => $old->version], $roots);
	}
	catch (VerificationException $e)
	{
		fail("key list rollback: {$e->error->value}");
	}

	return previous($file, $old->keys);
}

function checkAnchor(ZipArchive $zip): void
{
	$file = 'src/Library/SelfUpdate/TrustAnchor.php';
	$data = $zip->getFromName($file, 65537);
	$data !== false && str_replace("\r\n", "\n", $data) === str_replace("\r\n", "\n", read(dirname(__DIR__, 3) . '/' . $file))
		|| fail('TrustAnchor.php differs from the checked source');
}
