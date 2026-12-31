<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\Error;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\AbstractUnitTestCase;

/**
 * The friendly error page does not repeat the messages of PHP's own errors, which name classes and files.
 */
class ErrorPageTest extends AbstractUnitTestCase
{
	private function page(string $kind): string
	{
		$cmd  = escapeshellarg(PHP_BINARY) . ' -d log_errors=0 -d display_errors=0 '
		        . escapeshellarg(__DIR__ . '/uncaught_error.php') . ' ' . escapeshellarg($kind);
		$proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$out  = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		proc_close($proc);

		return $out;
	}

	public function testErrorsOfPhpShowNoDetails(): void
	{
		$page = $this->page('php');

		$this->assertStringContainsString('There was an unrecoverable error', $page);
		$this->assertStringContainsString('An internal error occurred', $page);
		$this->assertStringNotContainsString('uncaught_error.php', $page);
		$this->assertStringNotContainsString('must be of type', $page);
	}

	public function testMessagesOfTheApplicationAreStillShown(): void
	{
		$page = $this->page('application');

		$this->assertStringContainsString('There was an unrecoverable error', $page);
		$this->assertStringContainsString('A message of the application', $page);
	}
}
