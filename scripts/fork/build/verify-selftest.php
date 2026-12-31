<?php
/**
 * Negative tests for verify-compare.php (P03-01a). Runs INSIDE the verification container, called by verify-selftest.sh.
 *
 * Usage: php verify-selftest.php ZIP EXPECTED_LIST EPOCH MANIFEST
 *
 * Every mutation is applied to a private copy of the ZIP in /tmp; the original is never modified. The unmodified
 * baseline and an entry rewritten with identical content must pass, every other mutation must be rejected by verify-compare.php
 * with the expected message.
 *
 * Two kinds of mutations exist: ZipArchive mutations (libzip rewrites the archive, so only what libzip can express is
 * tested) and RAW byte mutations ('raw' cases below), which edit the ZIP bytes directly and keep the central directory
 * consistent where an attacker would: hidden local entry with an adjusted central directory offset, garbage before the end
 * record, gaps between entries, a local header that differs from the central directory (name, CRC-32), a data descriptor
 * flag and an extra field (uid/gid, 0x7875) that libzip itself would never write.
 */

if ($argc !== 5 || !ctype_digit($argv[3]))
{
	fwrite(STDERR, "usage: verify-selftest.php ZIP EXPECTED_LIST EPOCH MANIFEST\n");
	exit(2);
}

[, $source, $listPath, $epochArg, $manifestPath] = $argv;
$epoch   = (int) $epochArg;
$compare = __DIR__ . '/verify-compare.php';

// Pick victims from the expected list so that the tests do not depend on specific file names.
$plainFile = null;
$dirName   = null;

foreach (file($listPath, FILE_IGNORE_NEW_LINES) as $line)
{
	[$type, $mode, , $path] = explode("\t", $line, 4);

	if ($type === 'f' && $mode === '0644' && $plainFile === null && !str_contains($path, '/'))
	{
		$plainFile = $path;
	}

	if ($type === 'd' && $dirName === null && !str_contains($path, '/'))
	{
		$dirName = $path . '/';
	}
}

if ($plainFile === null || $dirName === null)
{
	fwrite(STDERR, "Cannot pick test victims from the expected list\n");
	exit(2);
}

$addEntry = static function (ZipArchive $zip, string $name, int $mode = 0100644, ?int $mtime = null) use ($epoch): void
{
	if (!$zip->addFromString($name, "selftest\n") || !$zip->setMtimeName($name, $mtime ?? $epoch)
		|| !$zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, $mode << 16))
	{
		throw new RuntimeException("Cannot add $name");
	}
};


/** Parses the raw ZIP structure: end record position, central directory offset/size and every central entry. */
$parseRaw = static function (string $data): array
{
	$eocd = strrpos($data, "PK\x05\x06");
	$end  = unpack('vdisk/vcdDisk/ventriesDisk/ventries/VcdSize/VcdOffset/vcommentLen', substr($data, $eocd + 4, 18));
	$pos  = $end['cdOffset'];
	$list = [];

	for ($i = 0; $i < $end['entries']; $i++)
	{
		$h = unpack('vnameLen/vextraLen/vcommentLen', substr($data, $pos + 28, 6));
		$o = unpack('Voffset', substr($data, $pos + 42, 4));
		$lh = unpack('vnameLen/vextraLen', substr($data, $o['offset'] + 26, 4));
		$list[] = [
			'cd'     => $pos,
			'offset' => $o['offset'],
			'name'   => substr($data, $pos + 46, $h['nameLen']),
			'lname'  => $lh['nameLen'],
			'lextra' => $lh['extraLen'],
		];
		$pos += 46 + $h['nameLen'] + $h['extraLen'] + $h['commentLen'];
	}

	return [$eocd, $end['cdOffset'], $list];
};

/** Inserts bytes at a position inside the local data area and keeps every central offset and the end record consistent. */
$insertAt = static function (string $data, int $at, string $bytes) use ($parseRaw): string
{
	[$eocd, $cdOffset, $list] = $parseRaw($data);
	$len = strlen($bytes);
	$new = substr($data, 0, $at) . $bytes . substr($data, $at);

	foreach ($list as $entry)
	{
		if ($entry['offset'] >= $at)
		{
			$new = substr_replace($new, pack('V', $entry['offset'] + $len), $entry['cd'] + $len + 42, 4);
		}
	}

	return substr_replace($new, pack('V', $cdOffset + $len), $eocd + $len + 16, 4);
};

$findEntry = static function (array $list, string $name): array
{
	foreach ($list as $entry)
	{
		if ($entry['name'] === $name)
		{
			return $entry;
		}
	}

	throw new RuntimeException("No central entry $name");
};

// description => [mutation, expected exit code, expected output fragment]
$cases = [
	'control: unmodified ZIP' => [
		static function (ZipArchive $z): void
		{
		}, 0, 'problems=0',
	],
	'control: LICENSE.txt rewritten with identical content and metadata' => [
		static function (ZipArchive $z) use ($epoch): void
		{
			$content = $z->getFromName('LICENSE.txt');

			if ($content === false || !$z->addFromString('LICENSE.txt', $content) || !$z->setMtimeName('LICENSE.txt', $epoch)
				|| !$z->setExternalAttributesName('LICENSE.txt', ZipArchive::OPSYS_UNIX, 0100644 << 16))
			{
				throw new RuntimeException('Cannot rewrite LICENSE.txt');
			}
		}, 0, 'problems=0',
	],
	'extra file in vendor/ (not a package path)' => [
		static fn (ZipArchive $z) => $addEntry($z, 'vendor/evil.php'), 1, 'vendor path without a package assignment',
	],
	'extra file vendor/bin/x' => [
		static fn (ZipArchive $z) => $addEntry($z, 'vendor/bin/x'), 1, 'vendor path without a package assignment',
	],
	'extra generated-pattern file media/js/evil.min.js (only the manifest knows)' => [
		static fn (ZipArchive $z) => $addEntry($z, 'media/js/evil.min.js'), 1, 'not in the build manifest',
	],
	'extra file in generated media/tinymce/plugins/' => [
		static fn (ZipArchive $z) => $addEntry($z, 'media/tinymce/plugins/evil.js'), 1, 'not in the build manifest',
	],
	'LICENSE.txt content changed, same metadata' => [
		static function (ZipArchive $z) use ($epoch): void
		{
			if (!$z->addFromString('LICENSE.txt', "tampered\n") || !$z->setMtimeName('LICENSE.txt', $epoch)
				|| !$z->setExternalAttributesName('LICENSE.txt', ZipArchive::OPSYS_UNIX, 0100644 << 16))
			{
				throw new RuntimeException('Cannot rewrite LICENSE.txt');
			}
		}, 1, 'git blob of the build commit',
	],
	'generated vendor/autoload.php content changed, same metadata' => [
		static function (ZipArchive $z) use ($epoch): void
		{
			if (!$z->addFromString('vendor/autoload.php', "<?php // tampered\n") || !$z->setMtimeName('vendor/autoload.php', $epoch)
				|| !$z->setExternalAttributesName('vendor/autoload.php', ZipArchive::OPSYS_UNIX, 0100644 << 16))
			{
				throw new RuntimeException('Cannot rewrite vendor/autoload.php');
			}
		}, 1, 'differs from the build manifest',
	],
	'generated file missing (vendor/autoload.php)' => [
		static fn (ZipArchive $z) => $z->deleteName('vendor/autoload.php'), 1, 'in the build manifest but missing from the ZIP',
	],
	'generated parent directory entry missing (vendor/composer/)' => [
		static fn (ZipArchive $z) => $z->deleteName('vendor/composer/'), 1, 'missing parent directory entry vendor/composer/',
	],
	'extra file in the root' => [
		static fn (ZipArchive $z) => $addEntry($z, 'evil.php'), 1, 'not in the build commit',
	],
	'extra file in an excluded directory (docs/)' => [
		static fn (ZipArchive $z) => $addEntry($z, 'docs/leak.txt'), 1, 'not in the build commit',
	],
	'extra file next to generated media (not *.min.js)' => [
		static fn (ZipArchive $z) => $addEntry($z, 'media/js/evil.js'), 1, 'not in the build commit',
	],
	"missing file ($plainFile)" => [
		static function (ZipArchive $z) use ($plainFile): void
		{
			if (!$z->deleteName($plainFile))
			{
				throw new RuntimeException('Cannot delete');
			}
		}, 1, "missing from the ZIP: $plainFile",
	],
	'wrong mtime on a file (+1 day)' => [
		static fn (ZipArchive $z) => $z->setMtimeName($plainFile, $epoch + 86400), 1, 'mtime',
	],
	'wrong mtime on a directory (-1 day)' => [
		static fn (ZipArchive $z) => $z->setMtimeName($dirName, $epoch - 86400), 1, 'mtime',
	],
	'file mode 0666' => [
		static fn (ZipArchive $z) => $z->setExternalAttributesName($plainFile, ZipArchive::OPSYS_UNIX, 0100666 << 16), 1, 'file mode',
	],
	'file mode 0777' => [
		static fn (ZipArchive $z) => $z->setExternalAttributesName($plainFile, ZipArchive::OPSYS_UNIX, 0100777 << 16), 1, 'file mode',
	],
	'executable bit differs from git (0755 instead of 0644)' => [
		static fn (ZipArchive $z) => $z->setExternalAttributesName($plainFile, ZipArchive::OPSYS_UNIX, 0100755 << 16), 1, 'git mode',
	],
	'directory mode 0775' => [
		static fn (ZipArchive $z) => $z->setExternalAttributesName($dirName, ZipArchive::OPSYS_UNIX, 040775 << 16), 1, 'directory mode',
	],
	'symlink instead of file' => [
		static fn (ZipArchive $z) => $z->setExternalAttributesName($plainFile, ZipArchive::OPSYS_UNIX, 0120777 << 16), 1, 'file mode',
	],
	// --- RAW byte mutations: the argument of the callable is the ZIP content, the result is the mutated content ---
	'raw r1: hidden local entry between the last data and the central directory, central offset adjusted' => [
		static function (string $data) use ($parseRaw): string
		{
			[$eocd, $cdOffset] = $parseRaw($data);
			$payload = "<?php echo 'hidden';\n";
			$name    = 'hidden.php';
			$local   = "PK\x03\x04" . pack('vvvvvVVVvv', 20, 0, 0, 0, 0x21, crc32($payload), strlen($payload), strlen($payload), strlen($name), 0)
				. $name . $payload;

			return substr($data, 0, $cdOffset) . $local . substr($data, $cdOffset, $eocd - $cdOffset)
				. substr($data, $eocd, 16) . pack('V', $cdOffset + strlen($local)) . substr($data, $eocd + 20);
		}, 1, 'hidden data or gap between local data and central directory', true,
	],
	'raw r2: 64 bytes of garbage between the central directory and the end record' => [
		static function (string $data) use ($parseRaw): string
		{
			[$eocd] = $parseRaw($data);

			return substr($data, 0, $eocd) . str_repeat('G', 64) . substr($data, $eocd);
		}, 1, 'garbage or gap before it', true,
	],
	'raw r4: local header name differs from the central name (LICENSE.php instead of LICENSE.txt)' => [
		static function (string $data) use ($parseRaw, $findEntry): string
		{
			$entry = $findEntry($parseRaw($data)[2], 'LICENSE.txt');

			return substr_replace($data, 'LICENSE.php', $entry['offset'] + 30, 11);
		}, 1, 'local header name', true,
	],
	'raw: local header CRC-32 differs from the central directory' => [
		static function (string $data) use ($parseRaw, $findEntry): string
		{
			$entry = $findEntry($parseRaw($data)[2], 'LICENSE.txt');

			return substr_replace($data, "\xDE\xAD\xBE\xEF", $entry['offset'] + 14, 4);
		}, 1, 'local header crc', true,
	],
	'raw: 16-byte gap between two local entries (all later offsets adjusted)' => [
		static function (string $data) use ($parseRaw, $insertAt): string
		{
			$list = $parseRaw($data)[2];

			return $insertAt($data, $list[3]['offset'], str_repeat("\0", 16));
		}, 1, 'local header offset', true,
	],
	'raw: 16-byte gap before the first local entry' => [
		static function (string $data) use ($insertAt): string
		{
			return $insertAt($data, 0, str_repeat("\0", 16));
		}, 1, 'local header offset', true,
	],
	'raw: data descriptor flag (bit 3) set in the central entry' => [
		static function (string $data) use ($parseRaw, $findEntry): string
		{
			$entry = $findEntry($parseRaw($data)[2], 'LICENSE.txt');
			$flags = unpack('v', substr($data, $entry['cd'] + 8, 2))[1];

			return substr_replace($data, pack('v', $flags | 8), $entry['cd'] + 8, 2);
		}, 1, 'data descriptor', true,
	],
	'raw: unix uid/gid extra field (0x7875) added to a local header' => [
		static function (string $data) use ($parseRaw, $findEntry, $insertAt): string
		{
			$entry = $findEntry($parseRaw($data)[2], 'LICENSE.txt');
			$extra = pack('vvCCVCV', 0x7875, 11, 1, 4, 1000, 4, 1000);
			$at    = $entry['offset'] + 30 + $entry['lname'] + $entry['lextra'];
			$data  = $insertAt($data, $at, $extra);

			return substr_replace($data, pack('v', $entry['lextra'] + strlen($extra)), $entry['offset'] + 28, 2);
		}, 1, 'unexpected extra field 0x7875', true,
	],
];

$failures = 0;
$index    = 0;

foreach ($cases as $description => $case)
{
	[$mutate, $wantExit, $wantText] = $case;
	$isRaw = $case[3] ?? false;
	$copy = sprintf('/tmp/selftest-%d.zip', ++$index);

	if (!copy($source, $copy))
	{
		fwrite(STDERR, "Cannot copy the ZIP\n");
		exit(2);
	}

	try
	{
		if ($isRaw)
		{
			if (file_put_contents($copy, $mutate((string) file_get_contents($source))) === false)
			{
				throw new RuntimeException('Cannot write the mutated ZIP');
			}
		}
		else
		{
			$zip = new ZipArchive();

			if ($zip->open($copy) !== true)
			{
				fwrite(STDERR, "Cannot open the copy\n");
				exit(2);
			}

			$mutate($zip);

			if (!$zip->close())
			{
				throw new RuntimeException('Cannot write the mutated ZIP');
			}
		}
	}
	catch (Throwable $e)
	{
		echo "ERROR  $description: mutation could not be applied: " . $e->getMessage() . "\n";
		$failures++;
		@unlink($copy);

		continue;
	}

	$output = [];
	exec(
		escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($compare) . ' ' . escapeshellarg($copy) . ' '
		. escapeshellarg($listPath) . ' ' . escapeshellarg((string) $epoch) . ' ' . escapeshellarg($manifestPath) . ' 2>&1',
		$output,
		$exit
	);
	@unlink($copy);

	$text = implode("\n", $output);
	$ok   = $exit === $wantExit && str_contains($text, $wantText);

	echo ($ok ? 'PASS   ' : 'FAIL   ') . $description . " (exit $exit)\n";

	if (!$ok)
	{
		$failures++;
		echo '       expected exit ' . $wantExit . " and \"$wantText\"; got:\n" . preg_replace('/^/m', '       ', substr($text, 0, 600)) . "\n";
	}
}

echo $failures === 0 ? "verify-selftest: all " . count($cases) . " cases as expected\n" : "verify-selftest: $failures case(s) FAILED\n";
exit($failures === 0 ? 0 : 1);
