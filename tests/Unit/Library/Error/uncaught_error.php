<?php
/**
 * Sets up Panopticon's real error pages and renders the one for an error of PHP itself, or of the application. Run in a
 * child process by ErrorPageTest.
 */
define('AKEEBA', 1);

require dirname(__DIR__, 4) . '/defines.php';
require APATH_ROOT . '/vendor/autoload.php';

\Akeeba\Panopticon\Application\BootstrapUtilities::applyExceptionsHandler();

try
{
	if (($argv[1] ?? '') === 'application')
	{
		throw new RuntimeException('A message of the application');
	}

	(static fn(string $text) => $text)([]);
}
catch (Throwable $e)
{
	// The exception handler uses the plain text renderer on the command line. This is the page a browser gets.
	echo (new Symfony\Component\ErrorHandler\ErrorRenderer\HtmlErrorRenderer(false))->render($e)->getAsString();
}
