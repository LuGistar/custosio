<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\Error;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Error\ErrorReport;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;

/**
 * The error report is built while the request is still running: very long values must not exhaust its time.
 */
class ErrorReportLargeValueTest extends AbstractUnitTestCase
{
	public function testVeryLongValuesAreScrubbedQuickly(): void
	{
		$long  = str_repeat('a', 100000);
		$start = microtime(true);

		$this->assertSame($long, ErrorReport::scrubString($long));
		$this->assertLessThan(3.0, microtime(true) - $start);
	}

	public function testSecretsAreStillRemoved(): void
	{
		$out = ErrorReport::scrubString(
			'https://someone:' . 'hidden1@example.test/ "api_token": "hidden2" x-password=hidden3 mytoken:hidden4'
		);

		foreach (['someone', 'hidden1', 'hidden2', 'hidden3', 'hidden4'] as $value)
		{
			$this->assertStringNotContainsString($value, $out);
		}

		$this->assertStringContainsString('@example.test', $out);
	}
}
