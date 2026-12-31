<?php
/** Offline regression checks. Keys live only in this test process. */
declare(strict_types=1);

require __DIR__ . '/lib.php';

$dir = sys_get_temp_dir() . '/keys-' . bin2hex(random_bytes(8));
mkdir($dir, 0700) || fail('cannot create test folder');
$pair = sodium_crypto_sign_keypair();
$root = base64_encode('Edrootmain' . sodium_crypto_sign_publickey($pair));
$key  = base64_encode('Edrelease1' . sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
$test = trim(file(dirname(__DIR__, 3) . '/tests/Unit/Library/SelfUpdate/fixtures/test-key-a.pub')[1]);

function runKeys(bool $success, string ...$args): void
{
	global $dir, $root;

	$cmd = [PHP_BINARY, __DIR__ . '/make-keys-json.php', "--dir=$dir", "--root-key=$root", ...$args];
	$process = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
	$output  = stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	$status = proc_close($process);

	if ($status !== ($success ? 0 : 1))
	{
		fail("unexpected exit $status: $output");
	}
}

runKeys(false, '--first');
runKeys(false, '--first', "--key=$test");
runKeys(false, '--first', "--key=$root");
runKeys(false, '--first', "--key=$key", '--days=366');
runKeys(false, '--first', "--key=$key", '--reserve-root');
runKeys(false, '--first', "--key=$key", '--issued=2025-01-01T00:00:00Z', '--days=1');
runKeys(true, '--first', "--key=$key");
runKeys(false, '--first', "--key=$key");
rename("$dir/keys.json", "$dir/old.json");
$fixture = json_decode(read("$dir/old.json"), false, 512, JSON_THROW_ON_ERROR);
$fixture->issued  = '2025-01-01T00:00:00Z';
$fixture->expires = '2025-01-02T00:00:00Z';
$old = json_encode($fixture, JSON_THROW_ON_ERROR);
file_put_contents("$dir/old.json", $old);
runKeys(false, "--previous=$dir/old.json");
$private = sodium_crypto_sign_secretkey($pair);
$main    = sodium_crypto_sign_detached(sodium_crypto_generichash($old, '', 64), $private);
$global  = sodium_crypto_sign_detached($main . 'test', $private);
file_put_contents("$dir/old.json.minisig", implode("\n", [
	'untrusted comment: fixture', base64_encode('EDrootmain' . $main), 'trusted comment: test', base64_encode($global), '',
]));
runKeys(false, "--previous=$dir/old.json", '--issued=2025-01-01T00:00:00Z');
runKeys(true, "--previous=$dir/old.json");
$new = json_decode(read("$dir/keys.json"), false, 512, JSON_THROW_ON_ERROR);
$new->version === 2 && $new->keys === [$key] || fail('renewal changed the release key or lost the counter');
$reservePair = sodium_crypto_sign_keypair();
$reserve     = base64_encode('Edreserve!' . sodium_crypto_sign_publickey($reservePair));
rename("$dir/keys.json", "$dir/rotated.json");
$rotated = read("$dir/rotated.json");
$private = sodium_crypto_sign_secretkey($reservePair);
$main    = sodium_crypto_sign_detached(sodium_crypto_generichash($rotated, '', 64), $private);
$global  = sodium_crypto_sign_detached($main . 'test', $private);
file_put_contents("$dir/rotated.json.minisig", implode("\n", [
	'untrusted comment: fixture', base64_encode('EDreserve!' . $main), 'trusted comment: test', base64_encode($global), '',
]));
$later = gmdate('Y-m-d\TH:i:s\Z', time() + 60);
runKeys(false, "--previous=$dir/rotated.json", "--root-key=$reserve", "--issued=$later");
runKeys(true, "--previous=$dir/rotated.json", "--root-key=$reserve", "--issued=$later", '--reserve-root');
echo "OK: first issue, refusal cases and renewal of an expired signed list\n";
