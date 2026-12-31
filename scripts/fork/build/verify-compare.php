<?php
/**
 * Exact content/metadata check of a fork release ZIP (P03-01a). Runs INSIDE the throw-away verification container
 * (no network), called by verify-zip.sh. It parses the raw ZIP structure itself and does not extract anything.
 *
 * Usage: php verify-compare.php ZIP EXPECTED_LIST EPOCH MANIFEST
 *
 * EXPECTED_LIST is written by `package-zip.php --match-list` (tracked files of the build commit that pass
 * package-rules.txt, with their git object IDs). MANIFEST is written by `package-zip.php --manifest` at build time
 * (SHA-256 per packaged file). The ZIP must contain exactly these entries plus the GENERATED paths below, nothing else:
 *
 *   - every expected file and directory is present (missing = FAIL), file mode equals the git mode (0644/0755);
 *   - the CONTENT of every tracked file equals its git blob of the build commit (git object ID computed from the ZIP
 *     content), except the documented generated overlaps: version.php and media/js/*.min.js(.map);
 *   - every other entry must match a generated pattern (extra = FAIL);
 *   - the entry set and the SHA-256 of every file equal the manifest (covers all generated areas, which have no git
 *     blob); the manifest is bound to the ZIP by manifest_sha256 in the build-info (checked by verify-zip.sh), but the
 *     manifest is produced by the same build, so it only detects changes made AFTER the build, not a bad build;
 *   - every parent directory of every entry is a directory entry of the ZIP;
 *   - vendor/** is limited to vendor/autoload.php, vendor/.htaccess, vendor/web.config, direct files of vendor/composer/
 *     and the install paths of the packages listed in vendor/composer/installed.json (each install-path must normalize to
 *     vendor/<package name>), which in turn must equal the non-dev packages of composer.lock (name and version);
 *     vendor/bin is rejected;
 *   - mtime (DOS time, TZ=UTC) of every entry equals SOURCE_DATE_EPOCH rounded down to an even second;
 *     an extended timestamp field, if present, must equal it exactly;
 *   - unix mode of files is 0644 or 0755, of directories 0755; creator system is Unix;
 *   - no extra fields other than the extended timestamp (0x5455) in the central and local headers
 *     (this excludes uid/gid and other owner information), no entry comment, no archive comment, no ZIP64;
 *   - the physical layout is strict: the local headers are walked in central directory order and the local header
 *     offset of every entry must equal the running position (span = 30 + name + extra + compressed size), so there is
 *     no gap, overlap or hidden local entry; the local entries must end exactly at the central directory offset and the
 *     central directory must end exactly at the end record (no garbage); data descriptors (flag bit 3) are rejected;
 *     the local name, flags, method, time, date, CRC-32 and sizes must equal the central entry.
 *
 * Not covered: a coordinated forgery of ZIP, manifest and build-info together. Without a rebuild this stays undetected;
 * the manifest-independent release gate is a rebuild of the same commit and a byte comparison of the ZIP SHA-256.
 *
 * Generated paths come from the actual build code:
 *   vendor/**                       composer install + dump-autoload, copy-static vendor/.htaccess|web.config,
 *                                   copyPackageLock (vendor/composer/package-lock.json)
 *   version.php                     package-zip.php from build/templates/version.php
 *   licenses/npm/*                  copyNodeDependencies (licence texts from node_modules)
 *   media/{ace,choices,altcha,petite-vue,tinymce,webfonts}/**
 *                                   copyNodeDependencies (composer.json extra copy-static, node_modules sources)
 *   media/css/fontawesome(.min).css copyNodeDependencies
 *   media/js/bootstrap.bundle.*     copyNodeDependencies
 *   media/js/*.min.js(.map)         minifyJs (composer.json extra minify-js)
 * Tracked files that live under these paths are additionally compared by mode like every expected file.
 */

const PROBLEM_LIMIT = 40;

$problems = [];
$problemCount = 0;

function problem(string $text): void
{
	global $problems, $problemCount;
	$problemCount++;

	if (count($problems) < PROBLEM_LIMIT)
	{
		$problems[] = $text;
	}
}

if ($argc !== 5 || !ctype_digit($argv[3]))
{
	fwrite(STDERR, "usage: verify-compare.php ZIP EXPECTED_LIST EPOCH MANIFEST\n");
	exit(2);
}

[, $zipPath, $listPath, $epochArg, $manifestPath] = $argv;
$epoch = (int) $epochArg;

$generated = [
	'#^vendor(/|$)#',
	'#^version\.php$#',
	'#^licenses/npm(/|$)#',
	'#^media/(ace|choices|altcha|petite-vue|tinymce|webfonts)(/|$)#',
	'#^media/css/fontawesome(\.min)?\.css$#',
	'#^media/js/bootstrap\.bundle\.[^/]+$#',
	'#^media/js/[^/]+\.min\.js(\.map)?$#',
];

// Tracked files that the build regenerates in place (minifyJs, version.php template): their content is not compared
// with the git blob, only with the build manifest.
$blobExempt = [
	'#^version\.php$#',
	'#^media/js/[^/]+\.min\.js(\.map)?$#',
];

$isBlobExempt = static function (string $path) use ($blobExempt): bool
{
	foreach ($blobExempt as $re)
	{
		if (preg_match($re, $path))
		{
			return true;
		}
	}

	return false;
};

$isGenerated = static function (string $path) use ($generated): bool
{
	foreach ($generated as $re)
	{
		if (preg_match($re, $path))
		{
			return true;
		}
	}

	return false;
};

// --- Expected list -------------------------------------------------------------------------------------------------
$expectedLines = file($listPath, FILE_IGNORE_NEW_LINES);

if ($expectedLines === false || !$expectedLines)
{
	fwrite(STDERR, "Cannot read the expected list\n");
	exit(2);
}

$expected = [];

foreach ($expectedLines as $line)
{
	$parts = explode("\t", $line, 4);

	if (count($parts) !== 4 || !in_array($parts[0], ['d', 'f'], true)
		|| ($parts[0] === 'f' && !preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', $parts[2])))
	{
		fwrite(STDERR, "Unparseable expected list line\n");
		exit(2);
	}

	$expected[$parts[3]] = [$parts[0], octdec($parts[1]), $parts[2]];
}

// --- Build manifest ------------------------------------------------------------------------------------------------
$manifestLines = file($manifestPath, FILE_IGNORE_NEW_LINES);

if ($manifestLines === false || !$manifestLines)
{
	fwrite(STDERR, "Cannot read the build manifest\n");
	exit(2);
}

$manifest = [];

foreach ($manifestLines as $line)
{
	$parts = explode("\t", $line, 3);

	if (count($parts) !== 3 || !(($parts[0] === 'd' && $parts[1] === '-') || ($parts[0] === 'f' && preg_match('/^[0-9a-f]{64}$/', $parts[1]))))
	{
		fwrite(STDERR, "Unparseable manifest line\n");
		exit(2);
	}

	$manifest[$parts[2]] = [$parts[0], $parts[1]];
}

// --- Raw ZIP parsing -----------------------------------------------------------------------------------------------
$data = file_get_contents($zipPath);

if ($data === false || strlen($data) < 22)
{
	fwrite(STDERR, "Cannot read the ZIP\n");
	exit(2);
}

$eocd = strrpos($data, "PK\x05\x06");

if ($eocd === false || strlen($data) - $eocd !== 22)
{
	fwrite(STDERR, "FAIL: no end-of-central-directory record at the end of the file (archive comment or garbage)\n");
	exit(1);
}

$end = unpack('vdisk/vcdDisk/ventriesDisk/ventries/VcdSize/VcdOffset/vcommentLen', substr($data, $eocd + 4, 18));

if ($end['disk'] !== 0 || $end['cdDisk'] !== 0 || $end['entriesDisk'] !== $end['entries'] || $end['commentLen'] !== 0
	|| $end['entries'] === 0xFFFF || $end['cdOffset'] === 0xFFFFFFFF || $end['cdSize'] === 0xFFFFFFFF)
{
	fwrite(STDERR, "FAIL: multi-disk, ZIP64 or archive comment is not accepted\n");
	exit(1);
}

$archive = new ZipArchive();

if ($archive->open($zipPath, ZipArchive::RDONLY) !== true)
{
	fwrite(STDERR, "Cannot open the ZIP for content checks\n");
	exit(2);
}

/** Streams a ZIP entry and returns [sha256, git object ID for the given algorithm, bytes read] or null. */
$hashEntry = static function (string $name, int $declaredSize, int $oidLength) use ($archive): ?array
{
	$stream = $archive->getStream($name);

	if ($stream === false)
	{
		return null;
	}

	$sha  = hash_init('sha256');
	$blob = hash_init($oidLength === 64 ? 'sha256' : 'sha1');
	hash_update($blob, 'blob ' . $declaredSize . "\0");
	$read = 0;

	while (!feof($stream))
	{
		$chunk = fread($stream, 1 << 20);

		if ($chunk === false)
		{
			fclose($stream);

			return null;
		}

		$read += strlen($chunk);
		hash_update($sha, $chunk);
		hash_update($blob, $chunk);
	}

	fclose($stream);

	return [hash_final($sha), hash_final($blob), $read];
};

$checkExtra = static function (string $extra, string $where, bool $local) use ($epoch): void
{
	$pos = 0;
	$len = strlen($extra);

	while ($pos < $len)
	{
		if ($len - $pos < 4)
		{
			problem("$where: truncated extra field");

			return;
		}

		$header = unpack('vid/vsize', substr($extra, $pos, 4));
		$pos   += 4;

		if ($header['size'] > $len - $pos)
		{
			problem("$where: truncated extra field");

			return;
		}

		$body = substr($extra, $pos, $header['size']);
		$pos += $header['size'];

		if ($header['id'] !== 0x5455)
		{
			problem(sprintf('%s: unexpected extra field 0x%04x', $where, $header['id']));

			continue;
		}

		$flags = $header['size'] >= 1 ? ord($body[0]) : 0;

		if (($flags & 6) !== 0 || !($flags & 1) || ($local && $header['size'] !== 5) || $header['size'] < 5)
		{
			problem("$where: extended timestamp with access/creation time or without modification time");

			continue;
		}

		$mtime = unpack('Vtime', substr($body, 1, 4))['time'];

		if ($mtime !== $epoch)
		{
			problem("$where: extended timestamp $mtime != $epoch");
		}
	}
};

$dosEpoch = $epoch - ($epoch % 2);
$pos      = $end['cdOffset'];
$localPos = 0;
$seen     = [];
$kinds    = [];
$extraEntries = 0;

for ($i = 0; $i < $end['entries']; $i++)
{
	if (substr($data, $pos, 4) !== "PK\x01\x02" || $pos + 46 > $eocd)
	{
		fwrite(STDERR, "FAIL: corrupt central directory\n");
		exit(1);
	}

	$h = unpack(
		'vmadeBy/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnameLen/vextraLen/vcommentLen/vdisk/vintAttr/VextAttr/Voffset',
		substr($data, $pos + 4, 42)
	);

	$name  = substr($data, $pos + 46, $h['nameLen']);
	$extra = substr($data, $pos + 46 + $h['nameLen'], $h['extraLen']);
	$pos  += 46 + $h['nameLen'] + $h['extraLen'] + $h['commentLen'];

	$isDir = str_ends_with($name, '/');
	$path  = rtrim($name, '/');
	$where = json_encode($name);

	if ($h['commentLen'] !== 0)
	{
		problem("$where: entry comment");
	}

	if (($h['madeBy'] >> 8) !== 3)
	{
		problem("$where: creator system is not Unix");
	}

	if (($h['flags'] & 1) !== 0)
	{
		problem("$where: encrypted");
	}

	// mtime
	$time  = $h['time'];
	$date  = $h['date'];
	$stamp = gmmktime($time >> 11, ($time >> 5) & 63, ($time & 31) * 2, ($date >> 5) & 15, $date & 31, 1980 + ($date >> 9));

	if ($stamp !== $dosEpoch)
	{
		problem("$where: mtime " . gmdate('Y-m-d H:i:s', $stamp) . ' != SOURCE_DATE_EPOCH ' . gmdate('Y-m-d H:i:s', $dosEpoch));
	}

	// mode
	$mode  = $h['extAttr'] >> 16;
	$type  = $mode & 0170000;
	$perms = $mode & 07777;

	if ($isDir)
	{
		if ($type !== 0040000 || $perms !== 0755)
		{
			problem(sprintf('%s: directory mode %06o, expected 040755', $where, $mode));
		}
	}
	elseif ($type !== 0100000 || ($perms !== 0644 && $perms !== 0755))
	{
		problem(sprintf('%s: file mode %06o, expected 0100644 or 0100755', $where, $mode));
	}

	// extra fields (central and local)
	$checkExtra($extra, "$where (central)", false);

	if ($h['offset'] !== $localPos)
	{
		problem("$where: local header offset {$h['offset']} != running position $localPos (gap, overlap, hidden data or reordered entries)");
	}

	if (($h['flags'] & 8) !== 0)
	{
		problem("$where: data descriptor (flag bit 3) is not accepted");
	}

	if ($h['offset'] + 30 > $end['cdOffset'] || substr($data, $h['offset'], 4) !== "PK\x03\x04")
	{
		problem("$where: local header missing");
		$localPos = $end['cdOffset'];
	}
	else
	{
		$l = unpack(
			'vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnameLen/vextraLen',
			substr($data, $h['offset'] + 4, 26)
		);
		$localName = substr($data, $h['offset'] + 30, $l['nameLen']);

		if ($localName !== $name)
		{
			problem("$where: local header name " . json_encode($localName) . ' differs from the central directory name');
		}

		foreach (['flags', 'method', 'time', 'date', 'crc', 'csize', 'size'] as $field)
		{
			if ($l[$field] !== $h[$field])
			{
				problem("$where: local header $field {$l[$field]} differs from the central directory ({$h[$field]})");
			}
		}

		$checkExtra(substr($data, $h['offset'] + 30 + $l['nameLen'], $l['extraLen']), "$where (local)", true);
		$localPos = $h['offset'] + 30 + $l['nameLen'] + $l['extraLen'] + $h['csize'];
	}

	// set comparison
	if (isset($seen[$path]))
	{
		problem("$where: duplicate entry");
	}

	$seen[$path]  = true;
	$kinds[$path] = $isDir ? 'd' : 'f';

	// content: SHA-256 against the manifest, git object ID against the tracked blob
	if (!$isDir)
	{
		$oidLength = isset($expected[$path]) && strlen($expected[$path][2]) === 64 ? 64 : 40;
		$hashes    = $hashEntry($name, $h['size'], $oidLength);

		if ($hashes === null || $hashes[2] !== $h['size'])
		{
			problem("$where: content cannot be read or its size differs from the header");
		}
		else
		{
			if (!isset($manifest[$path]))
			{
				problem("$where: not in the build manifest");
			}
			elseif ($manifest[$path][0] !== 'f' || $manifest[$path][1] !== $hashes[0])
			{
				problem("$where: content differs from the build manifest (sha256)");
			}

			if (isset($expected[$path]) && $expected[$path][0] === 'f' && !$isBlobExempt($path) && $hashes[1] !== $expected[$path][2])
			{
				problem("$where: content differs from the git blob of the build commit");
			}
		}
	}
	elseif (!isset($manifest[$path]) || $manifest[$path][0] !== 'd')
	{
		problem("$where: directory not in the build manifest");
	}

	if (isset($expected[$path]))
	{
		[$expectedType, $expectedMode] = $expected[$path];

		if (($expectedType === 'd') !== $isDir)
		{
			problem("$where: file/directory type differs from the build commit");
		}
		elseif (!$isDir && $perms !== $expectedMode)
		{
			problem(sprintf('%s: mode %04o differs from the git mode %04o', $where, $perms, $expectedMode));
		}
	}
	elseif ($isGenerated($path))
	{
		$extraEntries++;
	}
	else
	{
		problem("$where: not in the build commit and not a documented generated path");
	}
}

if ($pos !== $end['cdOffset'] + $end['cdSize'])
{
	problem('central directory size does not match the end record');
}

if ($localPos !== $end['cdOffset'])
{
	problem("local entries end at $localPos but the central directory starts at {$end['cdOffset']} (hidden data or gap between local data and central directory)");
}

if ($end['cdOffset'] + $end['cdSize'] !== $eocd)
{
	problem('central directory end does not meet the end-of-central-directory record (garbage or gap before it)');
}

// parent directories must be directory entries of the ZIP
foreach ($kinds as $path => $kind)
{
	for ($dir = dirname($path); $dir !== '.' && $dir !== '/' && $dir !== ''; $dir = dirname($dir))
	{
		if (($kinds[$dir] ?? null) !== 'd')
		{
			problem("missing parent directory entry $dir/ of $path");
			break;
		}
	}
}

// manifest entries missing from the ZIP
foreach ($manifest as $path => [$kind])
{
	if (!isset($kinds[$path]))
	{
		problem("in the build manifest but missing from the ZIP: $path");
	}
}

// vendor/** against installed.json and composer.lock
$readJson = static function (string $name) use ($archive): ?array
{
	$raw = $archive->getFromName($name);

	if ($raw === false)
	{
		return null;
	}

	$decoded = json_decode($raw, true);

	return is_array($decoded) ? $decoded : null;
};

$installed = $readJson('vendor/composer/installed.json');
$lock      = $readJson('composer.lock');
$pkgPaths  = [];

if ($installed === null || $lock === null || !isset($installed['packages'], $lock['packages']) || ($installed['dev'] ?? null) !== false)
{
	problem('vendor/composer/installed.json or composer.lock missing/unreadable, or installed.json is a dev install');
}
else
{
	$lockVersions      = array_column($lock['packages'], 'version', 'name');
	$installedVersions = array_column($installed['packages'], 'version', 'name');

	ksort($lockVersions);
	ksort($installedVersions);

	if ($lockVersions !== $installedVersions)
	{
		problem('installed.json packages differ from the non-dev packages of composer.lock');
	}

	foreach ($installed['packages'] as $package)
	{
		$segments = [];

		foreach (explode('/', 'vendor/composer/' . ($package['install-path'] ?? '')) as $segment)
		{
			if ($segment === '..')
			{
				array_pop($segments);
			}
			elseif ($segment !== '' && $segment !== '.')
			{
				$segments[] = $segment;
			}
		}

		$target = implode('/', $segments);

		// The normalized install path must be exactly vendor/<package name> (no metapackage or custom installer paths
		// exist in this build; an exception would have to be listed here explicitly).
		if (!isset($package['install-path']) || !isset($package['name']) || !is_string($package['name'])
			|| $target !== 'vendor/' . $package['name'])
		{
			problem('installed.json package ' . json_encode($package['name'] ?? '?') . ' has an install-path that is not vendor/<name>');

			continue;
		}

		$pkgPaths[$target] = true;
	}
}

$ancestors = [];

foreach (array_keys($pkgPaths) as $target)
{
	for ($dir = dirname($target); $dir !== 'vendor' && $dir !== '.'; $dir = dirname($dir))
	{
		$ancestors[$dir] = true;
	}
}

foreach ($kinds as $path => $kind)
{
	if ($path !== 'vendor' && !str_starts_with($path, 'vendor/'))
	{
		continue;
	}

	$ok = false;

	if ($path === 'vendor' || $path === 'vendor/composer')
	{
		$ok = $kind === 'd';
	}
	elseif ($kind === 'f' && in_array($path, ['vendor/autoload.php', 'vendor/.htaccess', 'vendor/web.config'], true))
	{
		$ok = true;
	}
	elseif ($kind === 'f' && dirname($path) === 'vendor/composer')
	{
		$ok = true;
	}
	elseif ($kind === 'd' && isset($ancestors[$path]))
	{
		$ok = true;
	}
	else
	{
		for ($dir = $path; $dir !== 'vendor' && $dir !== '.'; $dir = dirname($dir))
		{
			if (isset($pkgPaths[$dir]))
			{
				$ok = $dir !== 'vendor/bin' && !str_starts_with($path, 'vendor/bin/');
				break;
			}
		}
	}

	if (!$ok)
	{
		problem("vendor path without a package assignment in installed.json: $path");
	}
}

$missing = 0;

foreach ($expected as $path => $info)
{
	if (!isset($seen[$path]))
	{
		$missing++;
		problem("missing from the ZIP: $path" . ($info[0] === 'd' ? '/' : ''));
	}
}

printf(
	"entries=%d expected(tracked, rule-filtered)=%d generated-extra=%d missing=%d problems=%d\n",
	$end['entries'], count($expected), $extraEntries, $missing, $problemCount
);

foreach ($problems as $text)
{
	echo "FAIL $text\n";
}

if ($problemCount > count($problems))
{
	printf("... and %d more\n", $problemCount - count($problems));
}

exit($problemCount === 0 ? 0 : 1);
