<?php
/*
 * Network phase (run in a throwaway container): downloads the official Joomla packages and the signed update metadata
 * into /cache. Full packages are checked against the GitHub release digests, update packages against the hashes in
 * the signed metadata (the site verifies the signatures itself).
 */
PHP_SAPI === 'cli' || exit(1);
const PAIRS = ['5.4.12' => '5.4.11', '6.2.2' => '6.2.1'];

function get(string $url, ?string $file = null): string
{
	$ch = curl_init($url);
	$fp = $file ? fopen("$file.part", 'wb') : null;
	curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => true, CURLOPT_FAILONERROR => true, CURLOPT_TIMEOUT => 600,
		CURLOPT_USERAGENT => 'e2e-lab'] + ($fp ? [CURLOPT_FILE => $fp] : [CURLOPT_RETURNTRANSFER => true]));
	$body = curl_exec($ch);
	$body === false && throw new RuntimeException("$url: " . curl_error($ch));
	$fp && (fclose($fp) && rename("$file.part", $file));

	return $fp ? '' : $body;
}

function fetch(string $url, string $file, string $sha256): void
{
	is_file($file) && hash_file('sha256', $file) === $sha256 || get($url, $file);
	hash_file('sha256', $file) === $sha256 || throw new RuntimeException("checksum mismatch: $file");
	echo 'verified ', basename($file), " $sha256\n";
}

@mkdir('/cache/joomla', 0755, true);
@mkdir('/cache/tuf', 0755, true);

// The repository publishes consistent snapshots: snapshot and targets are requested by their version number.
foreach (['timestamp', 'snapshot', 'targets'] as $name)
{
	$body = get("https://update.joomla.org/cms/$name.json");
	$file = $name === 'timestamp' ? $name : json_decode($body)->signed->version . ".$name";
	file_put_contents("/cache/tuf/$file.json", $body);
	$name === 'targets' && file_put_contents('/cache/tuf/targets.json', $body);
}

// The whole chain of root keys: an older Joomla walks it one version at a time.
for ($n = 1; ; $n++)
{
	$file = "/cache/tuf/$n.root.json";

	try
	{
		is_file($file) || get("https://update.joomla.org/cms/$n.root.json", $file);
	}
	catch (RuntimeException $e)
	{
		break;
	}
}

echo 'root metadata chain up to version ', $n - 1, PHP_EOL;
$n > 1 || throw new RuntimeException('no root metadata');

$targets = json_decode(file_get_contents('/cache/tuf/targets.json'), true)['signed']['targets'];

foreach (PAIRS as $new => $old)
{
	foreach ([$old, $new] as $version)
	{
		$file = "/cache/joomla/Joomla_$version-Stable-Full_Package.zip";
		$sha  = "$file.sha256";

		if (!is_file($sha))
		{
			$release = json_decode(get("https://api.github.com/repos/joomla/joomla-cms/releases/tags/$version"), true);
			$asset   = array_column($release['assets'], null, 'name')[basename($file)];
			file_put_contents($sha, substr($asset['digest'], strlen('sha256:')));
		}

		fetch("https://github.com/joomla/joomla-cms/releases/download/$version/" . basename($file), $file, file_get_contents($sha));
	}

	$found = array_filter($targets, fn($t) => ($t['custom']['version'] ?? '') === $new);
	$entry = reset($found) ?: throw new RuntimeException("Joomla $new is not in the signed metadata");
	$url   = $entry['custom']['downloads'][0]['url'];
	$file  = '/cache/joomla/' . basename($url);
	is_file($file) && hash_file('sha512', $file) === $entry['hashes']['sha512'] || get($url, $file);
	hash_file('sha512', $file) === $entry['hashes']['sha512'] || throw new RuntimeException("sha512 mismatch: $file");
	echo 'verified ', basename($file), " against targets.json\n";
	file_put_contents("/cache/joomla/update-path-$new.txt", parse_url($url, PHP_URL_HOST) . parse_url($url, PHP_URL_PATH));
}
