<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Composer;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Composer\InstallationScript;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;

/**
 * The static assets come from node_modules, which the .gitignore of a Git clone lists. They must be copied anyway.
 */
class InstallationScriptCopyFilesTest extends AbstractUnitTestCase
{
	private string $root;

	protected function setUp(): void
	{
		parent::setUp();

		$this->root = sys_get_temp_dir() . '/pnpt-copyfiles-' . bin2hex(random_bytes(6));

		// A real .git directory makes this a repository as far as the .gitignore handling of the Finder goes.
		mkdir($this->root . '/.git', 0755, true);
		mkdir($this->root . '/node_modules/pkg/sub', 0755, true);
		file_put_contents($this->root . '/.gitignore', "/node_modules\n");
		file_put_contents($this->root . '/node_modules/pkg/sub/asset.js', 'asset');
	}

	protected function tearDown(): void
	{
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ($items as $item)
		{
			$item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
		}

		rmdir($this->root);

		parent::tearDown();
	}

	public function testCopiesFilesWhichGitIgnores(): void
	{
		$this->assertTrue($this->copyFiles(['*.js']));
		$this->assertFileExists($this->root . '/media/sub/asset.js');
	}

	public function testReportsWhenNothingMatches(): void
	{
		$this->assertFalse($this->copyFiles(['*.css']));
	}

	public function testStrictModeThrowsWhenNothingMatches(): void
	{
		$this->expectException(\RuntimeException::class);

		$this->copyFiles(['*.css'], true);
	}

	private function copyFiles(array $names, bool $strict = false): bool
	{
		return (bool) (new \ReflectionMethod(InstallationScript::class, 'copyFiles'))
			->invoke(null, $this->root . '/node_modules/pkg', $this->root . '/media', $names, null, $strict);
	}
}
