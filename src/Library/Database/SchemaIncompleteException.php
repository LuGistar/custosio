<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Database;

defined('AKEEBA') || die;

use RuntimeException;

/**
 * The schema update ran, but tables, columns or table changes are still missing.
 *
 * @since __DEPLOY_VERSION__
 */
class SchemaIncompleteException extends RuntimeException
{
	/**
	 * @param   string[]  $pending  As returned by SchemaVerifier::getPendingChanges()
	 */
	public function __construct(private readonly array $pending)
	{
		parent::__construct(
			'The database update is incomplete. Missing: ' . implode(', ', $pending)
			. '. Check the privileges of the database user (ALTER, CREATE) and the free space of the database server.'
		);
	}

	/**
	 * @return  string[]
	 */
	public function getPending(): array
	{
		return $this->pending;
	}
}
