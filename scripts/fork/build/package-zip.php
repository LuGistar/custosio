<?php
/**
 * Deterministic release ZIP builder for the Panopticon community fork (P03-01a).
 *
 * Runs INSIDE the throw-away build container (PHP CLI + ext-zip), never on the host. It makes no network access.
 *
 * Usage:
 *   php package-zip.php --src=DIR --rules=FILE --version=X --epoch=N [--out=FILE] [--list=FILE] [--manifest=FILE] [--no-version-php]
 *
 * - Writes <src>/version.php from <src>/build/templates/version.php (##VERSION##, ##DATE##), unless
 *   --no-version-php is given (reference/dry-run mode).
 * - With --manifest, writes a manifest of the packaged entries, one per line, sorted by path:
 *   "d<TAB>-<TAB>path" (directory) or "f<TAB>SHA-256 of the file content<TAB>path" (file). verify-zip.sh compares the
 *   ZIP against it, and its hash is recorded in the build-info.
 * - Applies the allow/exclude rules (Ant-style patterns, ported from the removed upstream build file).
 * - Writes the sorted file list to --list and, with --out, the ZIP: entries sorted by path key (path without trailing "/"), every mtime =
 *   --epoch, directories 0755, files 0644 (0755 if the executable bit is set in the git export), no owner info.
 *
 * Verification mode (used by verify-zip.sh, no source tree needed, nothing is written but --list):
 *   php package-zip.php --match-list=LSTREE --rules=FILE --list=OUT
 *   LSTREE is the output of `git ls-tree -r -z <commit>`. OUT receives the expected tracked entries, one per line:
 *   "d<TAB>0755<TAB>-<TAB>path" or "f<TAB>0644|0755<TAB>git-object-id<TAB>path". A path is expected if it and all its parent directories
 *   pass the allow/exclude rules (same pruning as the scan below).
 */

declare(strict_types=1);

function fail(string $message): never
{
	fwrite(STDERR, "package-zip: ERROR: $message\n");
	exit(1);
}

$opts = getopt('', ['src:', 'rules:', 'version:', 'epoch:', 'out:', 'list:', 'manifest:', 'no-version-php', 'match-list:']);

$matchMode = isset($opts['match-list']);

foreach ($matchMode ? ['rules', 'list'] : ['src', 'rules', 'epoch'] as $required)
{
	if (empty($opts[$required]))
	{
		fail("Missing --$required");
	}
}

$src     = rtrim($opts['src'] ?? '', '/');
$epoch   = (int) ($opts['epoch'] ?? 0);
$version = $opts['version'] ?? '';

if (!$matchMode && (!is_dir($src) || is_link($src)))
{
	fail("Source directory $src does not exist");
}

if (!$matchMode && (!ctype_digit($opts['epoch']) || $epoch < 315532800 || $epoch > 4354819198))
{
	fail('--epoch must be a Unix timestamp after 1980-01-01 (ZIP/DOS time limit)');
}

if (!$matchMode && !isset($opts['no-version-php']))
{
	if (!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z][0-9A-Za-z.]*)?$/', $version))
	{
		fail("Invalid or missing --version '$version'");
	}

	$template = @file_get_contents("$src/build/templates/version.php");

	if ($template === false || !str_contains($template, '##VERSION##') || !str_contains($template, '##DATE##'))
	{
		fail('build/templates/version.php is missing or has no ##VERSION##/##DATE## token');
	}

	$content = str_replace(['##VERSION##', '##DATE##'], [$version, gmdate('Y-m-d', $epoch)], $template);

	if (is_link("$src/version.php") || file_put_contents("$src/version.php", $content) !== strlen($content))
	{
		fail('Cannot write version.php');
	}
}

// --- Rules -----------------------------------------------------------------------------------------------------
function globToRegex(string $pattern): string
{
	$re  = '';
	$len = strlen($pattern);

	for ($i = 0; $i < $len; $i++)
	{
		$c = $pattern[$i];

		if ($c === '*')
		{
			if (($pattern[$i + 1] ?? '') === '*')
			{
				$i++;
				// "**/" = zero or more directories
				if (($pattern[$i + 1] ?? '') === '/')
				{
					$i++;
					$re .= '(?:.*/)?';
				}
				else
				{
					$re .= '.*';
				}
			}
			else
			{
				$re .= '[^/]*';
			}
		}
		elseif ($c === '?')
		{
			$re .= '[^/]';
		}
		else
		{
			$re .= preg_quote($c, '#');
		}
	}

	return '#^' . $re . '$#';
}

/** Ant semantic: "dir/**" also matches "dir" itself. */
function compilePattern(string $pattern): string
{
	if (str_ends_with($pattern, '/**'))
	{
		$base = substr($pattern, 0, -3);

		return '#^(?:' . substr(globToRegex($base), 2, -2) . ')(?:/.*)?$#';
	}

	return globToRegex($pattern);
}

$allow   = [];
$exclude = [];

$rules = file($opts['rules'], FILE_IGNORE_NEW_LINES);

if ($rules === false)
{
	fail('Cannot read the package rules');
}

foreach ($rules as $line)
{
	$line = trim($line);

	if ($line === '' || $line[0] === '#')
	{
		continue;
	}

	if (!preg_match('/^(allow|exclude) (\S.*)$/', $line, $m))
	{
		fail("Unparseable rule line: $line");
	}

	$regex = compilePattern($m[2]);

	if ($m[1] === 'allow')
	{
		$allow[] = $regex;
	}
	else
	{
		$exclude[] = $regex;
	}
}

if (!$allow)
{
	fail('The rules file has no allow rule (allowlist is mandatory)');
}

function matchesAny(array $regexes, string $path): bool
{
	foreach ($regexes as $re)
	{
		if (preg_match($re, $path))
		{
			return true;
		}
	}

	return false;
}

// --- Verification mode: expected tracked entries ---------------------------------------------------------------------
if ($matchMode)
{
	$raw = file_get_contents($opts['match-list']);

	if ($raw === false || $raw === '')
	{
		fail('Cannot read the tree listing');
	}

	$passCache = [];
	$passes    = function (string $path) use (&$passes, &$passCache, $allow, $exclude): bool
	{
		if (!isset($passCache[$path]))
		{
			$parent = dirname($path);
			$ok     = matchesAny($allow, $path) && !matchesAny($exclude, $path)
			          && ($parent === '.' || $passes($parent));

			$passCache[$path] = $ok;
		}

		return $passCache[$path];
	};

	$files = [];
	$dirs  = [];

	foreach (explode("\0", rtrim($raw, "\0")) as $record)
	{
		if (!preg_match('/^([0-7]{6}) ([a-z]+) [0-9a-f]{40,64}\t(.+)$/s', $record, $m))
		{
			fail('Unparseable tree entry');
		}

		[, $mode, $type, $path] = $m;
		preg_match('/^[0-7]{6} [a-z]+ ([0-9a-f]{40,64})\t/', $record, $om);
		$oid = $om[1];

		for ($dir = dirname($path); $dir !== '.' && $dir !== '/' && $dir !== ''; $dir = dirname($dir))
		{
			if ($passes($dir))
			{
				$dirs[$dir] = true;
			}
		}

		if (!$passes($path))
		{
			continue;
		}

		if ($type !== 'blob' || $mode === '120000')
		{
			fail("Symbolic link or non-file in a packaged path: $path");
		}

		$files[$path] = [($mode === '100755') ? '0755' : '0644', $oid];
	}

	$lines = [];

	foreach ($dirs as $path => $true)
	{
		$lines[$path] = "d\t0755\t-\t$path";
	}

	foreach ($files as $path => [$mode, $oid])
	{
		$lines[$path] = "f\t$mode\t$oid\t$path";
	}

	ksort($lines, SORT_STRING);
	$out = implode("\n", $lines) . "\n";

	if (file_put_contents($opts['list'], $out) !== strlen($out))
	{
		fail('Cannot write the expected list');
	}

	fwrite(STDOUT, sprintf("package-zip: %d expected tracked entries (%d directories)\n", count($lines), count($dirs)));
	exit(0);
}

// --- Scan --------------------------------------------------------------------------------------------------------
$entries = [];

$walk = function (string $rel) use (&$walk, &$entries, $src, $allow, $exclude): void
{
	$abs   = $rel === '' ? $src : "$src/$rel";
	$names = scandir($abs, SCANDIR_SORT_NONE);

	if ($names === false)
	{
		fail("Cannot list directory: $rel");
	}

	foreach ($names as $name)
	{
		if ($name === '.' || $name === '..')
		{
			continue;
		}

		$relPath = $rel === '' ? $name : "$rel/$name";
		$absPath = "$src/$relPath";

		if (is_link($absPath))
		{
			// Fail closed: a symlink in the source could point outside the build tree.
			if (matchesAny($allow, $relPath) && !matchesAny($exclude, $relPath))
			{
				fail("Symbolic link in a packaged path: $relPath");
			}

			continue;
		}

		$isDir = is_dir($absPath);

		// All allow rules are rooted at top-level names, so a path that is not allowed is pruned with its subtree.
		if (!matchesAny($allow, $relPath))
		{
			continue;
		}

		if (matchesAny($exclude, $relPath))
		{
			continue;
		}

		if (preg_match('/[\x00-\x1f\x7f:\\\\]/', $name) || rtrim($name, ' .') !== $name
			|| (!$isDir && !is_file($absPath)))
		{
			fail("Invalid packaged entry: $relPath");
		}

		$entries[$relPath] = $isDir ? 'd' : 'f';

		if ($isDir)
		{
			$walk($relPath);
		}
	}
};

$walk('');
ksort($entries, SORT_STRING);

foreach (array_keys($entries) as $path)
{
	if (in_array($path, ['config.php', '.env', 'user_code/cacert.pem'], true)
	    || preg_match('#(^|/)\.git(/|$)#', $path))
	{
		fail("Forbidden path in package: $path");
	}
}

if (isset($opts['list']))
{
	$lines = [];

	foreach ($entries as $path => $type)
	{
		$lines[] = $type === 'd' ? "$path/" : $path;
	}

	$fileList = implode("\n", $lines) . "\n";

	if (file_put_contents($opts['list'], $fileList) !== strlen($fileList))
	{
		fail('Cannot write the package file list');
	}
}

if (isset($opts['manifest']))
{
	$lines = [];

	foreach ($entries as $path => $type)
	{
		if ($type === 'd')
		{
			$lines[] = "d\t-\t$path";

			continue;
		}

		$hash = hash_file('sha256', "$src/$path");

		if ($hash === false)
		{
			fail("Cannot hash $path");
		}

		$lines[] = "f\t$hash\t$path";
	}

	$manifest = implode("\n", $lines) . "\n";

	if (file_put_contents($opts['manifest'], $manifest) !== strlen($manifest))
	{
		fail('Cannot write the package manifest');
	}
}

if (!isset($opts['out']))
{
	fwrite(STDOUT, sprintf("package-zip: %d entries (no ZIP written)\n", count($entries)));
	exit(0);
}

// --- ZIP -----------------------------------------------------------------------------------------------------------
$zipFile = $opts['out'];
foreach (['LICENSE.txt', 'index.php', 'defines.php', 'version.php', 'composer.lock', 'cli/panopticon.php',
	'includes/bootstrap.php', 'languages/en-GB.ini', 'src/Application.php', 'src/schema/mysql.xml',
	'vendor/autoload.php', 'vendor/composer/installed.json', 'cache/.htaccess', 'cache/web.config',
	'log/.htaccess', 'log/web.config', 'tmp/.htaccess', 'tmp/web.config'] as $required)
{
	if (($entries[$required] ?? null) !== 'f')
	{
		fail("Missing required package file: $required");
	}
}

$zip = new ZipArchive();

if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::EXCL) !== true)
{
	fail("Cannot create $zipFile");
}

foreach ($entries as $path => $type)
{
	if ($type === 'd')
	{
		$name = "$path/";
		$added = $zip->addEmptyDir($name);
		$mode = 040755;
	}
	else
	{
		$name     = $path;
		$contents = file_get_contents("$src/$path");

		if ($contents === false)
		{
			fail("Cannot read $path");
		}

		$added = $zip->addFromString($name, $contents);
		$mode = (fileperms("$src/$path") & 0111) ? 0100755 : 0100644;
	}

	if (!$added || !$zip->setMtimeName($name, $epoch)
		|| !$zip->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, $mode << 16)
		|| !$zip->setCompressionName($name, $type === 'd' ? ZipArchive::CM_STORE : ZipArchive::CM_DEFLATE, 6))
	{
		fail("Cannot add ZIP entry: $name");
	}
}

if (!$zip->close())
{
	fail('Cannot finalize the ZIP');
}

fwrite(STDOUT, sprintf("package-zip: %d entries -> %s\n", count($entries), $zipFile));
