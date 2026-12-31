<?php
/**
 * The update server side of the self-update lab. Runs in a container without network.
 *
 *   keygen [NAME]                   one throw-away signing key in /keys, prints the public key line
 *   delegate ROOT COUNTER RELEASE [SECONDS]
 *                                   writes /feed/keys.json and .minisig: ROOT signs the list naming the RELEASE key
 *   publish [--expires=SECONDS] [--signer=NAME] VERSION=FILE ...
 *                                   writes /feed/update.json and .minisig for packages in /feed/pkg
 *
 * Key generation, signing and the choice of the channel each happen in exactly one function below, so that the
 * key hierarchy and the channel selection can be replaced without touching the scenarios.
 */

declare(strict_types=1);

const KEY_DIR  = '/keys';
const FEED_DIR = '/feed';

/** The only place which creates keys */
function keygen(string $name): string
{
	$key = ['id' => random_bytes(8), 'pair' => sodium_crypto_sign_keypair()];
	file_put_contents(KEY_DIR . "/$name.key", $key['id'] . $key['pair']);
	chmod(KEY_DIR . "/$name.key", 0600);

	return base64_encode('Ed' . $key['id'] . sodium_crypto_sign_publickey($key['pair']));
}

/** The only place which signs: a `.minisig` file as minisign writes it */
function sign(string $data, string $signer): string
{
	$raw       = file_get_contents(KEY_DIR . "/$signer.key");
	$id        = substr($raw, 0, 8);
	$secretKey = sodium_crypto_sign_secretkey(substr($raw, 8));
	$signature = sodium_crypto_sign_detached(sodium_crypto_generichash($data, '', 64), $secretKey);
	$comment   = 'THROW-AWAY LAB KEY';

	return "untrusted comment: lab\n" . base64_encode('ED' . $id . $signature)
	       . "\ntrusted comment: $comment\n"
	       . base64_encode(sodium_crypto_sign_detached($signature . $comment, $secretKey)) . "\n";
}

/** The only place which decides the channel of a release */
function channelOf(string $version): string
{
	return str_contains($version, '-') ? 'beta' : 'stable';
}

$command = $argv[1] ?? '';

if ($command === 'keygen')
{
	echo keygen($argv[2] ?? 'release'), "\n";
	exit(0);
}

if ($command === 'delegate')
{
	[, , $root, $counter, $release] = $argv;
	$raw = file_get_contents(KEY_DIR . "/$release.key");
	$public = base64_encode('Ed' . substr($raw, 0, 8) . sodium_crypto_sign_publickey(substr($raw, 8)));
	$now = time();
	$json = json_encode([
		'schema'  => 1,
		'product' => 'panopticon-community-keys',
		'version' => (int) $counter,
		'issued'  => gmdate('Y-m-d\TH:i:s\Z', $now),
		'expires' => gmdate('Y-m-d\TH:i:s\Z', $now + (int) ($argv[5] ?? 31536000)),
		'keys'    => [$public],
	], JSON_THROW_ON_ERROR) . "\n";

	file_put_contents(FEED_DIR . '/keys.json', $json) === strlen($json) || exit(1);
	file_put_contents(FEED_DIR . '/keys.json.minisig', sign($json, $root)) || exit(1);
	exit(0);
}

$command === 'publish' || exit("usage: lab.php keygen [NAME] | delegate ROOT COUNTER RELEASE [SECONDS] | publish [--expires=S] [--signer=NAME] VERSION=FILE ...\n");

$expires  = 90 * 86400;
$signer   = 'release';
$releases = [];

foreach (array_slice($argv, 2) as $argument)
{
	if (str_starts_with($argument, '--expires='))
	{
		$expires = (int) substr($argument, 10);
		continue;
	}

	if (str_starts_with($argument, '--signer='))
	{
		$signer = substr($argument, 9);
		continue;
	}

	[$version, $file] = explode('=', $argument, 2);
	$path             = FEED_DIR . "/pkg/$file";
	$releases[]       = [
		'channel'  => channelOf($version),
		'version'  => $version,
		'download' => "https://updates.lab/download/$file",
		'sha256'   => hash_file('sha256', $path),
		'size'     => filesize($path),
		'php_min'  => '8.3.0',
		'notes'    => "Lab release $version",
	];
}

$now  = time();
$json = json_encode(
	[
		'schema'   => 1,
		'product'  => 'panopticon-community-central',
		'issued'   => gmdate('Y-m-d\TH:i:s\Z', $now),
		'expires'  => gmdate('Y-m-d\TH:i:s\Z', $now + $expires),
		'releases' => $releases,
	], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
) . "\n";

file_put_contents(FEED_DIR . '/update.json', $json);
file_put_contents(FEED_DIR . '/update.json.minisig', sign($json, $signer));
echo 'published issued=', gmdate('H:i:s', $now), ' signer=', $signer, "\n";
