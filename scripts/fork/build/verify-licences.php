<?php
/**
 * Checks that every third-party component of an extracted release (or of the program directory of an image) comes with
 * its licence text. Called by verify-zip.sh; needs no network and no configuration.
 *
 * Usage: php verify-licences.php ROOT
 *
 * - every package of vendor/composer/installed.json has a licence file in its folder, or a row in
 *   THIRD-PARTY-LICENSES which names "vendor/<package>" and a licence file under licenses/;
 * - every folder of media/ is known, every third-party component in media/ has its licence files, and so does every
 *   target of composer.json extra.copy-static under media/ (a newly copied library must be added here);
 * - THIRD-PARTY-LICENSES names every file under licenses/, every licence file it names exists, and the versions of the
 *   npm libraries are those of vendor/composer/package-lock.json.
 *
 * Exit: 0 complete, 1 something is missing, 2 usage.
 */

declare(strict_types=1);

if ($argc !== 2 || !is_dir($argv[1]))
{
	fwrite(STDERR, "usage: verify-licences.php ROOT\n");
	exit(2);
}

$root     = rtrim($argv[1], '/\\');
$problems = [];

$read = static function (string $path) use ($root): string {
	$file = $root . '/' . $path;

	return is_file($file) ? (string) file_get_contents($file) : '';
};

$present = static fn(string $path): bool => trim($read($path)) !== '';

$npm = static fn(string $file): string => 'licenses/npm/' . $file;
$own = static fn(string $file): string => 'licenses/vendored/' . $file;

// Third-party components under media/: path pattern => licence files which must be shipped with them
$media = [
	'#^media/tinymce/#'                                              => [
		$npm('tinymce-license.md'), $npm('tinymce-notices.txt'), $own('GPL-2.0.txt'),
		$own('dompurify-3.4.17-LICENSE'), $own('prismjs-1.30.0-LICENSE'), $own('prism-themes-1.9.0-LICENSE'),
		$own('babel-helpers-LICENSE'),
	],
	'#^media/choices/#'                                              => [$npm('choices-LICENSE'), $npm('fusejs-LICENSE')],
	'#^media/petite-vue/#'                                           => [$npm('petite-vue-LICENSE')],
	'#^media/altcha/#'                                               => [$npm('altcha-LICENSE.txt'), $own('svelte-5.57.0-LICENSE.md')],
	'#^media/ace/#'                                                  => [$npm('ace-LICENSE'), $own('requirejs-text-LICENSE')],
	'#^media/(webfonts/|css/fontawesome|images/globe-solid\.svg)#'   => [$npm('fontawesome-LICENSE.txt')],
	'#^media/js/bootstrap\.bundle\.#'                                => [$npm('bootstrap-LICENSE'), $npm('popperjs-LICENSE.md')],
	'#^media/css/(aegean|minty|scuderia|theme|wintercandy)\.#'       => [
		$npm('bootstrap-LICENSE'), $own('bootswatch-5.3.8-LICENSE'), $npm('choices-LICENSE'),
	],
	'#^media/js/system\.#'                                           => [$own('locutus-LICENSE')],
	'#^media/js/showon\.#'                                           => [$own('GPL-2.0.txt')],
	'#^media/mfa/images/flags(@2x)?\.png$#'                          => [$own('intl-tel-input-17.0.21-LICENSE')],
];

// Folders of media/ whose content is either covered above or part of this program
$mediaFolders = ['ace', 'altcha', 'choices', 'css', 'images', 'js', 'mfa', 'petite-vue', 'scss', 'tinymce', 'webfonts'];

// npm libraries whose code is shipped: name as in package-lock.json
$npmLibraries = [
	'@fortawesome/fontawesome-free', '@popperjs/core', 'ace-builds', 'altcha', 'bootstrap', 'choices.js', 'fuse.js',
	'petite-vue', 'tinymce',
];

foreach (['LICENSE.txt', 'NOTICE', 'THIRD-PARTY-LICENSES'] as $file)
{
	$present($file) || $problems[] = "missing or empty: $file";
}

$index = $read('THIRD-PARTY-LICENSES');

// --- media/ ---------------------------------------------------------------------------------------------------------
$files = [];

if (is_dir($root . '/media'))
{
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/media', FilesystemIterator::SKIP_DOTS)) as $item)
	{
		$files[] = 'media/' . str_replace('\\', '/', substr($item->getPathname(), strlen($root . '/media/')));
	}
}

$files !== [] || $problems[] = 'no files under media/';
$needed = [];

foreach ($files as $path)
{
	$parts = explode('/', $path);

	if (count($parts) < 3 || !in_array($parts[1], $mediaFolders, true))
	{
		$problems[] = "unknown entry under media/, add it and its licence to verify-licences.php: $path";

		continue;
	}

	foreach ($media as $pattern => $licences)
	{
		if (preg_match($pattern, $path))
		{
			foreach ($licences as $licence)
			{
				$needed[$licence] ??= $path;
			}
		}
	}
}

foreach ($needed as $licence => $path)
{
	$present($licence) || $problems[] = "missing licence text $licence, required by $path";
}

$composer = json_decode($read('composer.json'), true);

foreach ($composer['extra']['copy-static'] ?? [] as $copy)
{
	$to = trim($copy['to'] ?? '', '/');

	// A folder copy is described by the names it takes, e.g. "bootstrap.bundle.*" into media/js
	$targets = ($copy['type'] ?? 'file') === 'folder'
		? array_map(static fn(string $name) => $to . '/' . str_replace('*', 'x', $name), $copy['names'] ?? ['x'])
		: [$to];

	foreach ($targets as $target)
	{
		if (str_starts_with($target, 'media/')
		    && array_filter(array_keys($media), static fn(string $pattern) => preg_match($pattern, $target)) === [])
		{
			$problems[] = "composer.json copies a library to $target which has no licence entry in verify-licences.php";
		}
	}
}

// --- Composer packages ----------------------------------------------------------------------------------------------
$installed = json_decode($read('vendor/composer/installed.json'), true);
$packages  = $installed['packages'] ?? [];
$packages !== [] || $problems[] = 'vendor/composer/installed.json lists no packages';

foreach ($packages as $package)
{
	$name  = $package['name'];
	$found = false;

	foreach (is_dir("$root/vendor/$name") ? scandir("$root/vendor/$name") : [] as $file)
	{
		$found = $found || (preg_match('/^(licen[sc]e|copying|mit-license)/i', $file) && $present("vendor/$name/$file"));
	}

	if ($found)
	{
		continue;
	}

	if (!preg_match('#^.*`vendor/' . preg_quote($name, '#') . '`.*`(licenses/[^`]+)`.*$#m', $index, $match))
	{
		$problems[] = "no licence text for the Composer package $name";
	}
	elseif (!$present($match[1]))
	{
		$problems[] = "missing licence text $match[1], required by the Composer package $name";
	}
}

// --- The index ------------------------------------------------------------------------------------------------------
preg_match_all('#`(licenses/[^`]*[^`/])`#', $index, $matches);
$named = array_unique($matches[1]);

foreach ($named as $licence)
{
	$present($licence) || $problems[] = "missing licence text named in THIRD-PARTY-LICENSES: $licence";
}

foreach (['licenses/npm', 'licenses/vendored'] as $folder)
{
	foreach (is_dir("$root/$folder") ? array_diff(scandir("$root/$folder"), ['.', '..']) : [] as $file)
	{
		in_array("$folder/$file", $named, true) || $problems[] = "THIRD-PARTY-LICENSES does not name $folder/$file";
	}
}

$lock = json_decode($read('vendor/composer/package-lock.json'), true);

foreach ($npmLibraries as $library)
{
	$version = $lock['packages']["node_modules/$library"]['version'] ?? null;

	if ($version === null)
	{
		$problems[] = "vendor/composer/package-lock.json does not list $library";
	}
	elseif (!str_contains($index, "`$library` $version "))
	{
		$problems[] = "THIRD-PARTY-LICENSES does not list `$library` $version";
	}
}

if ($problems !== [])
{
	foreach (array_unique($problems) as $problem)
	{
		echo "FAIL licences: $problem\n";
	}

	exit(1);
}

printf(
	"ok licences: %d Composer packages, %d media files, %d licence texts\n", count($packages), count($files),
	count($named)
);
