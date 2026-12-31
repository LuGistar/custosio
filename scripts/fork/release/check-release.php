<?php
/**
 * Checks the signed files in a release folder, before the upload and again on a freshly downloaded copy.
 *
 *   --dir=D [--previous=FILE] [--compare=DIR_WITH_THE_SIGNED_ORIGINALS] [--root-key=RW...]
 *
 * The folder holds update.json, update.json.minisig and every package it names with its .minisig. No network access.
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';

use Akeeba\Panopticon\Library\SelfUpdate\Metadata;

$options = getopt('', ['dir:', 'previous:', 'compare:', 'root-key:', 'reserve-root'], $rest);

$rest === count($argv) || fail('unknown argument: ' . ($argv[$rest] ?? ''));

$dir  = $options['dir'] ?? fail('--dir is required');
$roots = trustedKeys($options);
$list  = delegationFor($dir, $roots, true, isset($options['reserve-root']));
$keys  = $list->keys;

$json = read(path($dir, 'update.json'));
assertSigned($json, path($dir, 'update.json.minisig'), $keys, 'update.json');

$previous = precedingRelease($options, $roots, $list);
$oldVersions = array_column($previous?->releases ?? [], null, 'version');

if ($previous === null)
{
	fwrite(STDERR, "WARN no previous release, ordering not checked\n");
}
$metadata = metadata($json, time(), $previous?->issued, 'update.json');

$previous === null || Metadata::timestamp($metadata->issued) > Metadata::timestamp($previous->issued)
	|| fail('issued is not later than in the previous file');

Metadata::timestamp($metadata->expires) <= Metadata::timestamp($list->expires) || fail('release outlives delegation');

echo "ok update.json: signature, format, channels, issued {$metadata->issued}, expires {$metadata->expires}\n";

foreach ($metadata->releases as $release)
{
	assertPublicUrl($release->downloadUrl);

	$name    = basename((string) parse_url($release->downloadUrl, PHP_URL_PATH));
	$package = path($dir, $name);

	$name === "panopticon-{$release->version}.zip" || fail("$name does not carry the version {$release->version}");
	filesize($package) === $release->size || fail("$name: size differs from update.json");
	hash_file('sha256', $package) === $release->sha256 || fail("$name: SHA-256 differs from update.json");

	$signature = assertSigned(read($package), path($dir, "$name.minisig"), $keys, $name);

	// minisign writes the file name into the signed comment: an old, genuine signature of another file is noticed.
	preg_match('/^trusted comment: (?:.*\s)?(?:file:)?' . preg_quote($name, '/') . '(?:\s|$)/m', $signature)
		|| fail("$name: the signed comment does not name this file");

	if (isset($oldVersions[$release->version]))
	{
		$old = $oldVersions[$release->version];
		$old->channel === $release->channel && $old->sha256 === $release->sha256 && $old->size === $release->size
			|| fail('retained package identity changed');
	}
	else
	{
		$archive = new ZipArchive();
		$archive->open($package, ZipArchive::RDONLY) === true || fail('cannot open package');
		checkAnchor($archive);
		$archive->close();
	}

	echo "ok {$release->channel} {$release->version}: size, SHA-256, signature ({$release->downloadUrl})\n";
}

if (isset($options['compare']))
{
	foreach (['keys.json', 'keys.json.minisig', 'update.json', 'update.json.minisig'] as $file)
	{
		read(path($options['compare'], $file)) === read(path($dir, $file))
			|| fail("$file differs from the signed original");
	}

	echo "ok identical to the signed originals\n";
}

echo 'RELEASE FILES OK (' . count($metadata->releases) . " releases)\n";
