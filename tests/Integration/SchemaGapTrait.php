<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration;

defined('AKEEBA') || die;

/**
 * Points the base path at a schema with one change which cannot be applied, as with a database user lacking ALTER.
 *
 * Call removeSchemaGap() in tearDown().
 */
trait SchemaGapTrait
{
	private ?string $gapPath = null;

	private mixed $gapOriginalBasePath = null;

	private function createSchemaGap(): void
	{
		$this->gapPath = sys_get_temp_dir() . '/pnp-gap-' . bin2hex(random_bytes(6));
		mkdir($this->gapPath . '/src/schema', 0777, true);

		$meta = simplexml_load_file(APATH_ROOT . '/src/schema/mysql.xml')->meta->asXML();

		file_put_contents(
			$this->gapPath . '/src/schema/mysql.xml',
			'<schema>' . $meta . '<sql><action table="#__akeeba_common" canfail="1">'
			. '<condition type="missing" value="pnpt_absent"/>'
			. '<query>ALTER TABLE `#__akeeba_common` ADD COLUMN</query></action></sql></schema>'
		);

		$this->gapOriginalBasePath = $this->container->basePath;
		unset($this->container['basePath']);
		$this->container['basePath'] = $this->gapPath;
	}

	private function removeSchemaGap(): void
	{
		if ($this->gapPath === null)
		{
			return;
		}

		unset($this->container['basePath']);
		$this->container['basePath'] = $this->gapOriginalBasePath;

		// A test may have removed the file to simulate an unreadable schema.
		@unlink($this->gapPath . '/src/schema/mysql.xml');
		rmdir($this->gapPath . '/src/schema');
		rmdir($this->gapPath . '/src');
		rmdir($this->gapPath);
		$this->gapPath = null;
	}
}
