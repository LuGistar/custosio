<?php
/*
 * Runs a PHP CLI script with secrets kept out of the process arguments: an argument (or "--opt=" value) written as
 * "@env:NAME" or "@file:/path" is replaced inside this process.
 */
PHP_SAPI === 'cli' || exit(1);
$script = $argv[1];
$args   = array_map(
	function (string $arg): string {
		return preg_replace_callback('/^((?:--[\w-]+=)?)@(env|file):(.+)$/', function (array $m): string {
			$value = $m[2] === 'env' ? getenv($m[3]) : @file_get_contents($m[3]);

			if ($value === false || trim($value) === '')
			{
				fwrite(STDERR, "argv.php: no value for {$m[2]}:{$m[3]}\n");
				exit(64);
			}

			return $m[1] . trim($value);
		}, $arg);
	},
	array_slice($argv, 2)
);
$_SERVER['argv'] = $argv = array_merge([$script], $args);
$_SERVER['argc'] = $argc = count($argv);
chdir(dirname($script));
require $script;
