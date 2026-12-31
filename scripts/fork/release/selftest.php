<?php
/**
 * Self-test of make-update-json.php and check-release.php. Keys are generated for this run only and never stored.
 */

declare(strict_types=1);

define('AKEEBA', 1);

$work = sys_get_temp_dir() . '/release-selftest-' . bin2hex(random_bytes(4));
mkdir($work);

$keys = [];

foreach (['a', 'b', 'x', 'root', 'reserve'] as $name)
{
	$pair = sodium_crypto_sign_keypair();
	$id   = random_bytes(8);

	$keys[$name] = [
		'public' => base64_encode('Ed' . $id . sodium_crypto_sign_publickey($pair)),
		'secret' => sodium_crypto_sign_secretkey($pair),
		'id'     => $id,
	];
}

$trust = '--root-key=' . escapeshellarg($keys['root']['public']) . ' --root-key=' . escapeshellarg($keys['reserve']['public']);

function delegation(string $dir, int $version = 1, string $root = 'root'): void
{
	global $keys;

	file_put_contents("$dir/keys.json", json_encode([
		'schema' => 1, 'product' => 'panopticon-community-keys', 'version' => $version,
		'issued' => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
		'expires' => gmdate('Y-m-d\TH:i:s\Z', time() + 180 * 86400),
		'keys' => [$keys['a']['public'], $keys['b']['public']],
	], JSON_THROW_ON_ERROR));
	sign($dir, 'keys.json', $root);
}

// What minisign writes
function sign(string $dir, string $file, string $key = 'a', ?string $named = null): void
{
	global $keys;

	$signature = sodium_crypto_sign_detached(
		sodium_crypto_generichash(file_get_contents("$dir/$file"), '', 64), $keys[$key]['secret']
	);
	$comment = "timestamp:1\tfile:" . ($named ?? $file) . "\thashed";

	file_put_contents(
		"$dir/$file.minisig", "untrusted comment: test\n" . base64_encode('ED' . $keys[$key]['id'] . $signature)
		. "\ntrusted comment: $comment\n"
		. base64_encode(sodium_crypto_sign_detached($signature . $comment, $keys[$key]['secret'])) . "\n"
	);
}

function package(string $dir, string $version, string $build = 'release', ?string $hash = null): void
{
	is_dir($dir) || mkdir($dir);
	delegation($dir);
	$name = "panopticon-$version.zip";
	$zip  = new ZipArchive();
	$zip->open("$dir/$name", ZipArchive::CREATE | ZipArchive::OVERWRITE);
	$zip->addFromString(
		'version.php',
		"<?php\nconst AKEEBA_PANOPTICON_VERSION  = '$version';\nconst AKEEBA_PANOPTICON_MINPHP   = '8.3.0';\n"
	);
	$anchor = 'src/Library/SelfUpdate/TrustAnchor.php';
	$zip->addFile(dirname(__DIR__, 3) . '/' . $anchor, $anchor);
	$zip->close();
	file_put_contents("$dir/notes.md", 'Notes');
	file_put_contents(
		"$dir/panopticon-$version.build-info.txt",
		"file: $name\nsha256: " . ($hash ?? hash_file('sha256', "$dir/$name")) . "\nversion: $version\nbuild: $build\n"
		. 'release_eligible: ' . ($build === 'release' ? 'yes' : 'no') . "\n"
	);
}

$failures = 0;
$cases    = 0;

function expect(string $label, int $code, string $text, string $script, string $arguments): void
{
	global $failures, $cases;

	$cases++;
	$file = str_starts_with($script, '/') ? "$script.php" : __DIR__ . "/$script.php";
	exec(PHP_BINARY . ' ' . escapeshellarg($file) . " $arguments 2>&1", $output, $status);
	$output = implode("\n", $output);

	if ($status === $code && str_contains($output, $text))
	{
		echo "PASS $label\n";

		return;
	}

	$failures++;
	echo "FAIL $label (exit $status)\n$output\n";
}

function make(string $label, int $code, string $text, string $arguments): void
{
	global $trust;

	expect($label, $code, $text, 'make-update-json', "$arguments $trust");
}

function check(string $label, int $code, string $text, string $arguments, ?string $with = null): void
{
	global $trust;

	expect($label, $code, $text, 'check-release', "$arguments " . ($with ?? $trust));
}

$url = fn(string $version) => "--url=https://github.com/test/test/releases/download/v$version/panopticon-$version.zip";
$new = fn(string $dir, string $version) => "--dir=$dir --zip=panopticon-$version.zip --no-upgrade-from --no-db-min --notes=notes.md " . $url($version);

// --- a first release, signed and checked
$one = "$work/one";
package($one, '3.0.0-beta.1');
make('first issue needs the switch', 1, '--previous', $new($one, '3.0.0-beta.1'));
make('placeholder address', 1, 'placeholder',
	"--dir=$one --first --zip=panopticon-3.0.0-beta.1.zip --no-upgrade-from --no-db-min --notes=notes.md --url=https://updates.example/panopticon-3.0.0-beta.1.zip");
make('http address', 1, 'non-HTTPS',
	"--dir=$one --first --zip=panopticon-3.0.0-beta.1.zip --no-upgrade-from --no-db-min --notes=notes.md --url=http://github.com/panopticon-3.0.0-beta.1.zip");
make('address with a query', 1, 'query',
	"--dir=$one --first --zip=panopticon-3.0.0-beta.1.zip --no-upgrade-from --no-db-min --notes=notes.md '--url=https://github.com/panopticon-3.0.0-beta.1.zip?token=1'");
make('more than 90 days', 1, '--days', $new($one, '3.0.0-beta.1') . ' --first --days=91');
make('first release', 0, 'minisign -S', $new($one, '3.0.0-beta.1') . ' --first');
sign($one, 'update.json');
sign($one, 'panopticon-3.0.0-beta.1.zip');
check('signed folder', 0, 'RELEASE FILES OK', "--dir=$one");
// A copy of the tools whose trust anchor holds placeholders again
$tree = "$work/placeholder-tree";
mkdir("$tree/scripts/fork/release", 0700, true);
mkdir("$tree/src/Library/SelfUpdate", 0700, true);

foreach (['scripts/fork/release/lib.php', 'scripts/fork/release/check-release.php', ...array_map(
	fn(string $file) => 'src/Library/SelfUpdate/' . basename($file), glob(dirname(__DIR__, 3) . '/src/Library/SelfUpdate/*.php')
)] as $file)
{
	copy(dirname(__DIR__, 3) . '/' . $file, "$tree/$file");
}

$anchorFile = "$tree/src/Library/SelfUpdate/TrustAnchor.php";
$patched    = preg_replace(
	'/ROOT_KEYS = \[.*?\];/s', "ROOT_KEYS = ['PLACEHOLDER-ROOT-KEY-MAIN', 'PLACEHOLDER-ROOT-KEY-RESERVE'];",
	file_get_contents($anchorFile), -1, $replaced
);
$replaced === 1 || exit("FAIL cannot restore the placeholders\n");
file_put_contents($anchorFile, $patched);
expect('placeholder public keys', 1, 'placeholders', "$tree/scripts/fork/release/check-release", "--dir=$one");
check('built-in roots reject test signatures', 1, 'unknown_key', "--dir=$one", '');
check('unknown key', 1, 'unknown_key', "--dir=$one", '--root-key=' . escapeshellarg($keys['x']['public']));

// --- refusals of the generator
foreach ([
	'test build'        => ['3.0.0-beta.2', 'test', null, 'not a release build'],
	'wrong hash'        => ['3.0.0-beta.2', 'release', str_repeat('0', 64), 'SHA-256'],
	'alpha is not offered' => ['3.0.0-alpha.1', 'release', null, 'wrong_channel'],
	'fork version'      => ['3.0.0-fork.1', 'release', null, 'wrong_channel'],
] as $label => [$version, $build, $hash, $message])
{
	$dir = "$work/neg-" . md5($label);
	package($dir, $version, $build, $hash);
	make($label, 1, $message, $new($dir, $version) . ' --first');
}

// --- the next release
$two = "$work/two";
package($two, '3.0.0');
$previous = "--previous=$one/update.json";
sleep(1);
make('issued not higher', 1, 'later than', $new($two, '3.0.0') . " $previous --issued=" . json_decode(file_get_contents("$one/update.json"))->issued);
make('stable release keeps the beta entry', 0, 'beta: 3.0.0-beta.1', $new($two, '3.0.0') . " $previous");
sign($two, 'update.json');
sign($two, 'panopticon-3.0.0.zip', 'b');
copy("$one/panopticon-3.0.0-beta.1.zip", "$two/panopticon-3.0.0-beta.1.zip");
copy("$one/panopticon-3.0.0-beta.1.zip.minisig", "$two/panopticon-3.0.0-beta.1.zip.minisig");
check('two releases', 0, '2 releases', "--dir=$two $previous --compare=$two");
check('not the signed original', 1, 'differs', "--dir=$two --compare=$one");
check('previous is newer', 1, 'rollback', "--dir=$one --previous=$two/update.json");

// The signature of the previous file is required: a modified download must not be signed again.
$three = "$work/three";
mkdir($three);
delegation($three);
copy("$two/update.json", "$three/previous.json");
copy("$one/update.json.minisig", "$three/previous.json.minisig");
make('previous with a wrong signature', 1, 'signature refused', "--dir=$three --renew --previous=$three/previous.json");

$renew = "$work/renew";
mkdir($renew);
delegation($renew);
sleep(1); // issued must be later than in the previous file
make('recall', 0, 'Written', "--dir=$renew --recall=3.0.0-beta.1 --previous=$two/update.json");
$recalled = count(json_decode(file_get_contents("$renew/update.json"))->releases);
$cases++;
$recalled === 1 ? print("PASS recall removes the entry\n") : ($failures++ . print("FAIL recall removes the entry\n"));
unlink("$renew/update.json");
$low = "$work/low";
package($low, '2.9.0');
make('lower version', 1, 'not higher', $new($low, '2.9.0') . " --previous=$two/update.json");

$next = "$work/next";
package($next, '3.1.0');
$withLimits = str_replace('--no-upgrade-from --no-db-min', '--upgrade-from=3.0.0 --db-min=mysql:8.0.0,mariadb:10.6.1', $new($next, '3.1.0'));
make('unknown retained release', 1, 'unknown --keep', "$withLimits --previous=$two/update.json --keep=9.9.9");
make('keep an intermediate version', 0, 'stable: 3.0.0 ', "$withLimits --previous=$two/update.json --keep=3.0.0");
sign($next, 'update.json');
$again = "$work/again";
mkdir($again);
delegation($again);
sleep(1);
make('renew keeps upgrade requirement', 0, 'upgrade_from', "--dir=$again --renew --previous=$next/update.json");
$data = json_decode(file_get_contents("$again/update.json"));
$cases++;
if (count($data->releases) !== 3 || $data->releases[2]->db_min->mysql !== '8.0.0')
{
	$failures++;
	echo "FAIL renewal lost a version or database constraint\n";
}

// --- tampered or wrong files
$bad = function (string $label, string $message, callable $change) use ($work, $two) {
	$dir = "$work/bad-" . md5($label);
	mkdir($dir);

	foreach (glob("$two/*") as $file)
	{
		copy($file, "$dir/" . basename($file));
	}

	$change($dir);
	check($label, 1, $message, "--dir=$dir");
};
$rewrite = fn(callable $edit) => function (string $dir) use ($edit) {
	$data = json_decode(file_get_contents("$dir/update.json"), true);
	$edit($data);
	file_put_contents("$dir/update.json", json_encode($data));
	sign($dir, 'update.json');
};

$bad('tampered key list', 'invalid_signature', fn($d) => file_put_contents("$d/keys.json", ' ', FILE_APPEND));
$bad('release cannot sign key list', 'unknown_key', fn($d) => sign($d, 'keys.json', 'a'));
$bad('root cannot sign metadata', 'unknown_key', fn($d) => sign($d, 'update.json', 'root'));
$bad('reserve needs explicit confirmation', '--reserve-root', fn($d) => sign($d, 'keys.json', 'reserve'));
$bad('changed package', 'SHA-256', fn($d) => file_put_contents(
	"$d/panopticon-3.0.0.zip", strrev(file_get_contents("$d/panopticon-3.0.0.zip"))
));
$bad('unsigned change of update.json', 'invalid_signature', fn($d) => file_put_contents("$d/update.json", ' ', FILE_APPEND));
$bad('beta offered as stable', 'wrong_channel', $rewrite(function (array &$d) {
	$d['releases'] = [array_merge($d['releases'][0], ['channel' => 'stable'])];
}));
$bad('expired', 'expired', $rewrite(function (array &$d) {
	$d['issued']  = gmdate('Y-m-d\TH:i:s\Z', time() - 100 * 86400);
	$d['expires'] = gmdate('Y-m-d\TH:i:s\Z', time() - 10 * 86400);
}));
$bad('valid for 100 days', 'more than 90', $rewrite(function (array &$d) {
	$d['expires'] = gmdate('Y-m-d\TH:i:s\Z', time() + 100 * 86400);
}));
$bad('signature of another file', 'does not name', fn($d) => sign($d, 'panopticon-3.0.0.zip', 'a', 'other.zip'));
$bad('unsigned package', 'file not found', fn($d) => unlink("$d/panopticon-3.0.0.zip.minisig"));

exec('rm -rf ' . escapeshellarg($work));
echo "\nrelease self-test: $cases cases, $failures failures\n";
exit($failures === 0 ? 0 : 1);
