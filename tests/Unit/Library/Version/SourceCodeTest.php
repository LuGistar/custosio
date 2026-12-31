<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\Version;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Version\SourceCode;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The "source code" link of the interface has to lead to the source code of the running version (AGPL, section 13). */
class SourceCodeTest extends AbstractUnitTestCase
{
	private const REPOSITORY = 'https://github.com/LuGistar/custosio';

	public static function versions(): array
	{
		return [
			'stable release'    => ['3.0.0', self::REPOSITORY . '/tree/v3.0.0'],
			'beta release'      => ['3.0.0-beta.1', self::REPOSITORY . '/tree/v3.0.0-beta.1'],
			'release candidate' => ['10.2.3-rc.4', self::REPOSITORY . '/tree/v10.2.3-rc.4'],
			'development build' => ['0.0.0-dev', self::REPOSITORY],
			'fork test build'   => ['2.6.0-fork.26', self::REPOSITORY],
			'test build of 3.x' => ['3.0.0-fork.1', self::REPOSITORY],
			'upstream number'   => ['2.6.0', self::REPOSITORY],
			'anything else'     => ['3.0.0"><script>', self::REPOSITORY],
		];
	}

	#[DataProvider('versions')]
	public function testUrl(string $version, string $expected): void
	{
		$this->assertSame($expected, SourceCode::url($version));
	}

	public function testTheFooterLinksTheSourceCodeOfThisFork(): void
	{
		$template = file_get_contents(dirname(__DIR__, 4) . '/templates/default/index.php');

		$this->assertStringContainsString('Library\Version\SourceCode::url()', $template);
		$this->assertStringNotContainsString('github.com/getpanopticon', $template);
	}
}
