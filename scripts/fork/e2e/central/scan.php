<?php
/*
 * Looks for every secret in /e2e-secrets (raw, URL encoded, base64) in the given files and directories. Prints only the
 * name of the secret and the file, never the value. Exit code 1 if anything was found.
 */
PHP_SAPI === 'cli' || exit(1);
$secrets = [];

foreach (glob('/e2e-secrets/*') as $file)
{
	$value = trim(file_get_contents($file));
	strlen($value) >= 12 || exit(2);
	$secrets[basename($file)] = array_unique([$value, rawurlencode($value), base64_encode($value)]);
}

$found = $scanned = 0;

foreach (array_slice($argv, 1) as $path)
{
	$files = is_dir($path)
		? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS))
		: (is_file($path) ? [new SplFileInfo($path)] : []);

	foreach ($files as $file)
	{
		$scanned++;
		$content = file_get_contents($file->getPathname());

		foreach ($secrets as $name => $forms)
		{
			foreach ($forms as $form)
			{
				if (str_contains($content, $form))
				{
					$found++;
					echo "secret '$name' found in {$file->getPathname()}\n";
					break;
				}
			}
		}
	}
}

echo "scanned $scanned files for ", count($secrets), " secrets, $found hits\n";
exit($found || !$scanned || !$secrets ? 1 : 0);
