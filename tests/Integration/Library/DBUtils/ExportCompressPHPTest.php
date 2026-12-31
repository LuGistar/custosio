<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\DBUtils;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\DBUtils\Export;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Compression without the gzip program, which the other tests always find.
 */
class ExportCompressPHPTest extends AbstractIntegrationTestCase
{
	use DatabaseExportTrait;

	protected function setUp(): void
	{
		parent::setUp();

		$this->createDirectory();
	}

	protected function tearDown(): void
	{
		$this->removeDirectory();

		parent::tearDown();
	}

	public static function sizes(): array
	{
		return [
			'empty'              => [0],
			'exactly one chunk'  => [1048576],
			'several chunks'     => [2621440 + 7],
		];
	}

	#[DataProvider('sizes')]
	public function testTheCompressedFileHoldsTheWholeBackup(int $size): void
	{
		$file = $this->directory . '/backup.sql';
		$data = $size > 0 ? random_bytes($size) : '';
		file_put_contents($file, $data);

		(new \ReflectionMethod(Export::class, 'compressPurePHP'))
			->invoke(new Export($file, $this->container->db));

		$this->assertSame($data, gzdecode(file_get_contents($file . '.gz')));
		$this->assertSame([$file . '.gz'], glob($this->directory . '/*'));
		clearstatcache();
		$this->assertSame(0600, fileperms($file . '.gz') & 0777);
	}
}
