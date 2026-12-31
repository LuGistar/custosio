<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Task;

defined('AKEEBA') || die;

/**
 * A task which finishes its run even when parts of it failed, and can tell whoever asked for it which parts.
 *
 * The status returned to the scheduler is not affected.
 */
interface RunOutcomeInterface
{
	public function resetRunOutcome(): void;

	/** @return  string[]  What failed since the last reset */
	public function getRunFailures(): array;
}
