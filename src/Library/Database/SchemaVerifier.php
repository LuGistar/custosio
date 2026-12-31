<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Database;

defined('AKEEBA') || die;

use Awf\Database\Installer;
use RuntimeException;
use SimpleXMLElement;

/**
 * Checks, after a schema update, that the structural changes of the schema file have really been applied.
 *
 * The installer silently ignores the errors of actions marked with canfail="1" (e.g. ALTER TABLE without the ALTER
 * privilege), and does nothing at all when it cannot read the schema file. This checks the outcome instead: every
 * table and column an action creates when it is "missing" must exist, and an ALTER TABLE action which runs while a
 * query returns 0 must not be pending any more. Indices, constraints and data changes are not checked.
 *
 * @since __DEPLOY_VERSION__
 */
class SchemaVerifier extends Installer
{
	/**
	 * Returns the tables, columns and table changes which are still missing.
	 *
	 * @return  string[]  "#__table", "#__table.column" or "#__table (ALTER TABLE not applied)"
	 *
	 * @throws  RuntimeException  When there is no readable schema file
	 * @since   __DEPLOY_VERSION__
	 */
	public function getPendingChanges(): array
	{
		$xml = $this->findSchemaXml();

		if (empty($xml) || !$xml->sql)
		{
			throw new RuntimeException('Could not read the database schema definition.');
		}

		// The installer caches the table list; it must be read again after the update.
		$this->nukeCache();

		$db      = $this->getContainer()->db;
		$tables  = array_map(strtolower(...), $db->getTableList());
		$pending = [];

		foreach ($xml->sql->children() as $action)
		{
			$table = (string) $action['table'];

			foreach ($action->condition as $condition)
			{
				if ($table === '' || ((string) $condition['operator'] ?: 'and') !== 'and')
				{
					continue;
				}

				$type  = (string) $condition['type'];
				$value = (string) $condition['value'];

				if ($type === 'missing' && $value === '')
				{
					// Not conditionMet(): servers with lower_case_table_names fold an uppercase prefix.
					if (!in_array(strtolower($db->replacePrefix($table)), $tables))
					{
						$pending[] = $table;
					}
				}
				elseif ($type === 'missing' && $this->conditionMet($table, $condition))
				{
					$pending[] = $table . '.' . $value;
				}
				elseif ($type === 'equals' && $value === '0' && $this->isTableChange($action)
					&& $this->conditionMet($table, $condition))
				{
					$pending[] = $table . ' (ALTER TABLE not applied)';
				}
			}
		}

		return array_values(array_unique($pending));
	}

	private function isTableChange(SimpleXMLElement $action): bool
	{
		return stripos(trim((string) $action->query), 'ALTER TABLE') === 0;
	}
}
