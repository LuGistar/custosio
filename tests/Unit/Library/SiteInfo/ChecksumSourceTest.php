<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\SiteInfo;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\SiteInfo\ChecksumSource;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ChecksumSourceTest extends AbstractUnitTestCase
{
	public function testAnHttpsAddressIsUsableAndLosesTrailingSlashes(): void
	{
		$this->assertSame('https://example.com/sums', ChecksumSource::baseUrl(' https://example.com/sums// '));
		$this->assertSame('HTTPS://example.com:8443', ChecksumSource::baseUrl('HTTPS://example.com:8443/'));
	}

	public static function unusable(): array
	{
		return array_map(fn($x) => [$x], [
			null, false, 5, ['https://example.com'], '', '   ', 'example.com/sums', 'http://example.com/sums',
			'ftp://example.com', 'file:///tmp/sums', 'https://', 'https:///sums', 'https://user@example.com',
			'https://user:pass@example.com', 'https://example.com/?a=1', 'https://example.com/#a',
			'https://exa mple.com', "https://example.com/a\nb", 'https://example.com\\a',
		]);
	}

	#[DataProvider('unusable')]
	public function testAnythingElseIsNotUsable(mixed $value): void
	{
		$this->assertNull(ChecksumSource::baseUrl($value));
	}
}
