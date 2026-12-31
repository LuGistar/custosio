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

/**
 * The SQL backup of the base tables has to be loadable again.
 */
class ExportTest extends AbstractIntegrationTestCase
{
	private string $file = '';

	protected function tearDown(): void
	{
		$db = $this->container->db;
		$db->setQuery('DELETE FROM `#__groups` WHERE `title` = ' . $db->quote('NULL'))->execute();

		if ($this->file !== '')
		{
			@unlink($this->file);
		}

		parent::tearDown();
	}

	public function testTheExportCanBeLoadedAgain(): void
	{
		$db = $this->container->db;
		// The title is the text "NULL", which must stay a string; the privileges are a real NULL
		$db->setQuery(
			'INSERT INTO `#__groups` (`title`, `privileges`) VALUES (' . $db->quote('NULL') . ', NULL)'
		)->execute();
		$id = (int) $db->insertid();

		$this->file = sys_get_temp_dir() . '/pnpt-export-' . bin2hex(random_bytes(6)) . '.sql';
		$export     = new Export($this->file, $db);
		$export->setCompress(false);

		while ($export->execute())
		{
			// Step through the whole export
		}

		$sql = file_get_contents($this->file);

		$this->assertStringContainsString("('$id','NULL',NULL", $sql);
		// Without this a missing statement would pass the order check below, as strpos() returns false
		$this->assertStringContainsString('SET NAMES utf8mb4;', $sql);
		$this->assertLessThan(strpos($sql, 'INSERT INTO'), strpos($sql, 'SET NAMES utf8mb4;'));
	}
}
