<?php
/** Write unsigned keys.json for offline signing. Never reads a private key. */
declare(strict_types=1);

use Akeeba\Panopticon\Library\SelfUpdate\KeyList;
use Akeeba\Panopticon\Library\SelfUpdate\Metadata;
use Akeeba\Panopticon\Library\SelfUpdate\Signature;
use Akeeba\Panopticon\Library\SelfUpdate\VerificationException;

require __DIR__ . '/lib.php';

$options = getopt('', ['dir:', 'first', 'previous:', 'key:', 'root-key:', 'days:', 'issued:', 'reserve-root'], $end);
$end === count($argv) || fail('unknown argument');

foreach ($options as $name => $value)
{
	if (is_array($value) && !in_array($name, ['key', 'root-key'], true))
	{
		fail("duplicate --$name");
	}
}

(isset($options['first']) xor isset($options['previous'])) || fail('choose --first or --previous');
$dir = $options['dir'] ?? fail('missing --dir');
is_dir($dir) || fail('invalid directory');
$target = $dir . '/keys.json';
!file_exists($target) && !file_exists("$target.minisig") && !is_link("$target.minisig") || fail('output already exists');
$days = $options['days'] ?? '365';
preg_match('/^[1-9][0-9]{0,2}$/D', $days) && (int) $days <= 365 || fail('invalid --days');
$issued = $options['issued'] ?? gmdate('Y-m-d\TH:i:s\Z');
$time   = Metadata::timestamp($issued) ?? fail('invalid --issued');

$roots = trustedKeys($options);
$reserve = isset($options['reserve-root']);
!$reserve || count($roots) === 2 || fail('missing reserve root');

$fixtures = dirname(__DIR__, 3) . '/tests/Unit/Library/SelfUpdate/fixtures';
$blocked  = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixtures)) as $file)
{
	if ($file->getExtension() === 'pub')
	{
		$line = file($file->getPathname(), FILE_IGNORE_NEW_LINES)[1] ?? '';
		[$id, $bytes] = Signature::parsePublicKey($line) ?? fail('unreadable test public key');
		!isset($blocked[$id]) || $blocked[$id] === $bytes || fail('conflicting fixture ids');
		$blocked[$id] = $bytes;
	}
}

$blocked !== [] || fail('no test public keys found');

try
{
	$version = 1;
	$keys    = (array) ($options['key'] ?? []);

	if (isset($options['previous']))
	{
		$path = $options['previous'];
		$old  = KeyList::verify(read($path), read("$path.minisig"), $roots);
		$time > Metadata::timestamp($old->issued) || fail('issued must increase');
		$reserve || $old->rootId === (string) array_key_first($roots) || fail('reserve root required');
		$version = $old->version + 1;

		if (!$keys)
		{
			foreach ($old->keys as $id => $bytes)
			{
				$keys[] = base64_encode('Ed' . $id . $bytes);
			}
		}
	}

	$expires = gmdate('Y-m-d\TH:i:s\Z', $time + (int) $days * 86400);
	$json    = json_encode([
		'schema'  => 1,
		'product' => 'panopticon-community-keys',
		'version' => $version,
		'issued'  => $issued,
		'expires' => $expires,
		'keys'    => $keys,
	], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
	$list = KeyList::parse($json, $roots);
	$list->assertTimes(time());

	foreach ([$roots, $list->keys] as $set)
	{
		foreach ($set as $id => $bytes)
		{
			!isset($blocked[$id]) && !in_array($bytes, $blocked, true) || fail('fixture key refused');
		}
	}
}
catch (VerificationException $e)
{
	fail($e->error->value);
}

// Publish the completed file without overwriting an existing list.
$temp = $target . '.' . bin2hex(random_bytes(12));
$handle = fopen($temp, 'xb') ?: fail('cannot create temporary file');
$written = fwrite($handle, $json);
$complete = fclose($handle) && $written === strlen($json);
$published = $complete && !file_exists("$target.minisig") && !is_link("$target.minisig") && link($temp, $target);
unlink($temp);
$published || fail('cannot create complete keys.json without overwriting existing files');
echo "Unsigned keys.json, version $version, expires $expires\n";
echo implode("\n", $keys) . "\n";
echo $reserve ? "Use the offline reserve root.\n" : "Use the offline main root.\n";
