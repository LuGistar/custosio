<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Database;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Database\SchemaVerifier;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;

/**
 * Errors which the schema installer ignores must still be detected. Read-only: none of these tests runs DDL.
 */
class SchemaVerifierTest extends AbstractIntegrationTestCase
{
	public function testAnUpToDateDatabaseHasNoPendingChanges(): void
	{
		$verifier = new SchemaVerifier($this->container);
		$verifier->setXmlDirectory(APATH_ROOT . '/src/schema');

		$this->assertSame([], $verifier->getPendingChanges());
	}

	public function testReportsMissingTablesAndColumns(): void
	{
		$pending = $this->verifyActions(
			'<action table="#__sites" canfail="1"><condition type="missing" value="pnpt_absent"/>'
			. '<query>ALTER TABLE `#__sites` ADD COLUMN `pnpt_absent` INT</query></action>'
			. '<action table="#__sites" canfail="1"><condition type="missing" value="name"/>'
			. '<query>ALTER TABLE `#__sites` ADD COLUMN `name` INT</query></action>'
			. '<action table="#__pnpt_absent" canfail="0"><condition type="missing"/>'
			. '<query>CREATE TABLE `#__pnpt_absent` (`id` INT)</query></action>'
		);

		$this->assertSame(['#__sites.pnpt_absent', '#__pnpt_absent'], $pending);
	}

	public function testReportsAPendingTableChangeButNoPendingData(): void
	{
		$condition = '<condition type="equals" value="0">SELECT 0</condition>';

		$pending = $this->verifyActions(
			'<action table="#__reports" canfail="1">' . $condition
			. '<query>ALTER TABLE `#__reports` MODIFY COLUMN `action` TEXT</query></action>'
			. '<action table="#__groups" canfail="1">' . $condition
			. '<query>INSERT INTO `#__groups` (`title`) VALUES (\'x\')</query></action>'
		);

		$this->assertSame(['#__reports (ALTER TABLE not applied)'], $pending);
	}

	public function testAnUnreadableSchemaIsAnError(): void
	{
		$verifier = new SchemaVerifier($this->container);
		$verifier->setXmlDirectory(APATH_ROOT . '/tests/no-such-directory');

		$this->expectException(\RuntimeException::class);

		$verifier->getPendingChanges();
	}

	private function verifyActions(string $actions): array
	{
		$meta = simplexml_load_file(APATH_ROOT . '/src/schema/mysql.xml')->meta->asXML();
		$file = tempnam(sys_get_temp_dir(), 'pnpschema');
		file_put_contents($file, '<schema>' . $meta . '<sql>' . $actions . '</sql></schema>');

		try
		{
			$verifier = new SchemaVerifier($this->container);
			$verifier->setForcedFile($file);

			return $verifier->getPendingChanges();
		}
		finally
		{
			unlink($file);
		}
	}
}
