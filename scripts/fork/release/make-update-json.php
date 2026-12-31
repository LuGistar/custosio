<?php
/**
 * Writes <dir>/update.json. It never signs: it prints the minisign commands for the owner.
 *
 *   New release:  --dir=D --zip=NAME.zip --url=https://... --notes=FILE (--previous=FILE | --first) [--info-url=URL] [--keep=VERSION]
 *                 (--upgrade-from=VERSION | --no-upgrade-from) (--db-min=mysql:X.Y.Z,mariadb:X.Y.Z | --no-db-min)
 *   Renew:        --dir=D --renew --previous=FILE
 *   Recall:       --dir=D --recall=VERSION --previous=FILE
 *   Options:      --days=90 --issued=YYYY-MM-DDTHH:MM:SSZ --root-key=RW... (tests)
 */

declare(strict_types=1);

require __DIR__ . '/lib.php';

use Akeeba\Panopticon\Library\SelfUpdate\Metadata;

$options = getopt('', [
	'dir:', 'zip:', 'url:', 'notes:', 'info-url:', 'previous:', 'first', 'renew', 'recall:', 'days:', 'issued:',
	'root-key:', 'reserve-root', 'keep:', 'upgrade-from:', 'no-upgrade-from', 'db-min:', 'no-db-min',
], $rest);

$rest === count($argv) || fail('unknown argument: ' . ($argv[$rest] ?? ''));

$dir = $options['dir'] ?? fail('--dir is required');
is_dir($dir) || fail("no such folder: $dir");
$target = rtrim($dir, '/') . '/update.json';
!file_exists($target) && !file_exists("$target.minisig")
	|| fail("$target (or its signature) already exists; move it away, it may be the previous one");

$modes = (int) isset($options['zip']) + (int) isset($options['renew']) + (int) isset($options['recall']);
$modes === 1 || fail('give exactly one of --zip, --renew, --recall');
(isset($options['previous']) xor isset($options['first']))
	|| fail('give exactly one of --previous=<signed update.json> or --first (the very first issue)');
!isset($options['first']) || isset($options['zip']) || fail('--first needs --zip');

$roots    = trustedKeys($options);
$list     = delegationFor($dir, $roots, true, isset($options['reserve-root']));
$previous = precedingRelease($options, $roots, $list);
$releases = [];

foreach ($previous?->releases ?? [] as $release)
{
	$releases[$release->version] = array_filter([
		'channel'  => $release->channel,
		'version'  => $release->version,
		'download' => $release->downloadUrl,
		'sha256'   => $release->sha256,
		'size'     => $release->size,
		'php_min'  => $release->phpMin,
		'upgrade_from' => $release->upgradeFrom,
		'db_min'       => $release->dbMin,
		'info_url' => $release->infoUrl,
		'notes'    => $release->releaseNotes,
	], fn($value) => $value !== null);
}

$zip = null;

if (isset($options['recall']))
{
	isset($releases[$options['recall']]) || fail("the previous file has no {$options['recall']} release");
	unset($releases[$options['recall']]);
}
elseif (isset($options['zip']))
{
	$zip = basename($options['zip']);
	str_ends_with($zip, '.zip') || fail('--zip must name a .zip file in the release folder');
	$zipPath = path($dir, $zip);

	$info = [];

	foreach (explode("\n", read(path($dir, substr($zip, 0, -4) . '.build-info.txt'))) as $line)
	{
		[$key, $value] = array_pad(explode(': ', trim($line), 2), 2, '');
		$info[$key] = $value;
	}

	($info['file'] ?? '') === $zip || fail('the build-info belongs to another file');
	($info['build'] ?? '') === 'release' && ($info['release_eligible'] ?? '') === 'yes'
		|| fail('not a release build (build-info needs "build: release" and "release_eligible: yes")');

	$sha256 = hash_file('sha256', $zipPath);
	hash_equals((string) ($info['sha256'] ?? ''), $sha256) || fail('the ZIP does not match the SHA-256 of its build-info');

	$version = $info['version'] ?? '';
	$zip === "panopticon-$version.zip" || fail('the version of the build-info does not match the file name');

	$archive = new ZipArchive();
	$archive->open($zipPath, ZipArchive::RDONLY) === true || fail('cannot open the ZIP');
	$versionFile = (string) $archive->getFromName('version.php');
	checkAnchor($archive);
	$archive->close();

	preg_match("/const AKEEBA_PANOPTICON_VERSION\\s*=\\s*'([^']*)';/", $versionFile, $m) && $m[1] === $version
		|| fail('version.php in the ZIP does not contain the version of the build-info');
	preg_match("/const AKEEBA_PANOPTICON_MINPHP\\s*=\\s*'([^']*)';/", $versionFile, $m)
		|| fail('version.php in the ZIP has no minimum PHP version');
	$phpMin = $m[1];

	// A version which does not fit its channel (e.g. an alpha) is refused below by the product code.
	$channel = str_contains($version, '-') ? 'beta' : 'stable';

	$keep = (array) ($options['keep'] ?? []);

	foreach ($keep as $retained)
	{
		isset($releases[$retained]) && $releases[$retained]['channel'] === $channel || fail('unknown --keep version');
	}

	foreach ($releases as $oldVersion => $release)
	{
		if ($release['channel'] === $channel)
		{
			version_compare($version, $oldVersion, '>') || fail("$version is not higher than $oldVersion");

			if (!in_array($oldVersion, $keep, true))
			{
				unset($releases[$oldVersion]);
			}
		}
	}

	$url = $options['url'] ?? fail('--url is required');
	assertPublicUrl($url);
	basename((string) parse_url($url, PHP_URL_PATH)) === $zip || fail("the address must end in the file name $zip");

	$releases[$version] = [
		'channel'  => $channel,
		'version'  => $version,
		'download' => $url,
		'sha256'   => $sha256,
		'size'     => filesize($zipPath),
		'php_min'  => $phpMin,
	];

	(isset($options['upgrade-from']) xor isset($options['no-upgrade-from'])) || fail('choose --upgrade-from or --no-upgrade-from');
	(isset($options['db-min']) xor isset($options['no-db-min'])) || fail('choose --db-min or --no-db-min');

	if (isset($options['upgrade-from']))
	{
		$releases[$version]['upgrade_from'] = $options['upgrade-from'];
	}

	if (isset($options['db-min']))
	{
		preg_match('/^mysql:([0-9.]+),mariadb:([0-9.]+)$/D', $options['db-min'], $matches) || fail('invalid --db-min');
		$releases[$version]['db_min'] = ['mysql' => $matches[1], 'mariadb' => $matches[2]];
	}

	if (isset($options['info-url']))
	{
		assertPublicUrl($options['info-url']);
		$releases[$version]['info_url'] = $options['info-url'];
	}

	$releases[$version]['notes'] = read(path($dir, basename($options['notes'] ?? fail('--notes is required'))));
}

$days = $options['days'] ?? (string) MAX_DAYS;
ctype_digit($days) && $days >= 1 && $days <= MAX_DAYS || fail('--days must be 1 to ' . MAX_DAYS);

$issued    = $options['issued'] ?? gmdate('Y-m-d\TH:i:s\Z');
$timestamp = Metadata::timestamp($issued) ?? fail('--issued must look like 2027-01-10T12:00:00Z');

$previous === null || $timestamp > Metadata::timestamp($previous->issued)
	|| fail("issued ($issued) must be later than in the previous file ({$previous->issued})");

$expiry = $timestamp + (int) $days * 86400;

if ($expiry > Metadata::timestamp($list->expires))
{
	fwrite(STDERR, "WARN shortening validity to match keys.json\n");
	$expiry = Metadata::timestamp($list->expires);
}

$expiry - max(time(), $timestamp) >= 30 * 86400 || fail('need at least 30 days, renew keys.json first');

$json = json_encode(
	[
		'schema'   => 1,
		'product'  => 'panopticon-community-central',
		'issued'   => $issued,
		'expires'  => gmdate('Y-m-d\TH:i:s\Z', $expiry),
		'releases' => array_values($releases),
	], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
) . "\n";

// The installation reads at most 64 KiB.
strlen($json) <= 65536 || fail('update.json would exceed 64 KiB; shorten the release notes');
metadata($json, time(), $previous?->issued, 'new update.json');

$handle = fopen($target, 'xb') ?: fail('cannot create update.json');
fwrite($handle, $json) === strlen($json) && fclose($handle) || fail("cannot write $target");

echo $json, "\nWritten: update.json (not signed)\n";

foreach ($releases as $release)
{
	echo "  {$release['channel']}: {$release['version']}  sha256 {$release['sha256']}\n";
}

echo "\nCompare the versions and SHA-256 with the acceptance report. Then:\n";

if ($zip !== null)
{
	echo "  1. Sign the package OFFLINE: minisign -S -s L:\\release.key -m $zip\n";
	echo "  2. Upload the package and its .minisig as release assets, download the package again and compare the hash.\n";
	echo "  3. Only then sign OFFLINE: minisign -S -s L:\\release.key -m update.json\n";
	echo "  4. Check the folder (release.sh check), then upload update.json and update.json.minisig.\n";
}
else
{
	echo "  Sign OFFLINE: minisign -S -s L:\\release.key -m update.json, then run release.sh check and upload both files.\n";
}
