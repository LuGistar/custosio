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

/**
 * Fixtures and helpers for tests of database backups.
 */
trait DatabaseExportTrait
{
	private string $directory = '';

	private function createDirectory(): void
	{
		$this->directory = sys_get_temp_dir() . '/pnpt-export-' . bin2hex(random_bytes(6));
		mkdir($this->directory);
	}

	private function removeDirectory(): void
	{
		foreach (glob($this->directory . '/*') ?: [] as $file)
		{
			@unlink($file);
		}

		@rmdir($this->directory);
	}

	/**
	 * Rows for several batches of the sites table (10 rows each), with values which are easy to get wrong.
	 */
	private function createBackupData(): void
	{
		$db    = $this->container->db;
		$owner = (int) $this->createUser()->getId();

		for ($i = 1; $i <= 23; $i++)
		{
			$db->setQuery(
				'INSERT INTO `#__sites` (`name`, `url`, `created_by`, `notes`) VALUES ('
				. $db->quote("Site $i 'quoted' \u{1F600} äöü\nline") . ', ' . $db->quote("https://$i.example/") . ', '
				. $owner . ', ' . ($i % 2 ? 'NULL' : $db->quote('')) . ')'
			)->execute();
		}
	}

	private function runToEnd(Export $export): void
	{
		for ($i = 0; $i < 500; $i++)
		{
			if (!$export->execute())
			{
				return;
			}
		}

		$this->fail('The export does not finish.');
	}

	/** Sends the export through JSON, as a new request or CRON run does. */
	private function resume(Export $export): Export
	{
		return Export::fromJson(json_encode($export, JSON_THROW_ON_ERROR), $this->container->db);
	}

	/** Marks a column of the users table, to find backed up rows where they must not be. */
	private function markUserRows(): void
	{
		$this->container->db->setQuery("UPDATE `#__users` SET `password` = 'PNPTHASH'")->execute();
	}

	/** Looks into strings which hold JSON or base64 too. */
	private function assertHoldsNoRows(mixed $value): void
	{
		if (is_array($value) || is_object($value))
		{
			foreach ((array) $value as $item)
			{
				$this->assertHoldsNoRows($item);
			}

			return;
		}

		if (!is_string($value))
		{
			return;
		}

		$this->assertStringNotContainsString('PNPTHASH', $value);
		$this->assertStringNotContainsString('PNPTHASH', (string) base64_decode($value, true));

		if (is_array($decoded = json_decode($value, true)))
		{
			$this->assertHoldsNoRows($decoded);
		}
	}

	private function readBackup(string $file): string
	{
		$sql = str_ends_with($file, '.gz') ? gzdecode(file_get_contents($file)) : file_get_contents($file);

		return preg_replace('/^-- Base tables backup taken on .*$/m', '-- taken', $sql);
	}
}
