<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\Uptime;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Uptime\UptimeStatus;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class UptimeStatusTest extends AbstractUnitTestCase
{
	public static function urlProvider(): array
	{
		return [
			['https://status.example.test/x?a=1&b=2', 'https://status.example.test/x?a=1&b=2'],
			['HTTP://status.example.test', 'HTTP://status.example.test'],
			['javascript:alert(1)', null],
			[' javascript:alert(1)', null],
			['data:text/html,x', null],
			['//status.example.test', null],
			[null, null],
		];
	}

	#[DataProvider('urlProvider')]
	public function testDetailsUrlIsAWebAddress(?string $given, ?string $expected): void
	{
		$this->assertSame($expected, (new UptimeStatus(['detailsUrl' => $given]))->detailsUrl);

		$status             = new UptimeStatus();
		$status->detailsUrl = $given;

		$this->assertSame($expected, $status->detailsUrl);
	}
}
