<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Application;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application\BootstrapUtilities;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * A refused or unknown page is not a server error.
 */
class ErrorStatusTest extends AbstractUnitTestCase
{
	public static function codes(): array
	{
		return [
			'refused'             => [403, 500, 403],
			'not found'           => [404, 500, 404],
			'unavailable'         => [503, 500, 503],
			'no code'             => [0, 500, 500],
			'database error code' => [1062, 500, 500],
			'other status kept'   => [403, 405, 405],
		];
	}

	#[DataProvider('codes')]
	public function testStatusOfAnUncaughtException(int $code, int $rendered, int $expected): void
	{
		$this->assertSame(
			$expected, BootstrapUtilities::getErrorStatus(new RuntimeException('x', $code), $rendered)
		);
	}
}
