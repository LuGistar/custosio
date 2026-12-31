<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\SiteRefreshFailed;

/**
 * A refresh task which can say which of the sites it tried actually returned data.
 */
interface RefreshOutcomeInterface
{
	public function resetRefreshOutcome(): void;

	public function hasRefreshed(int $siteId): bool;

	/** @return  SiteRefreshFailed|null  Why the site failed, if something more specific than "no data" is known */
	public function getRefreshFailure(int $siteId): ?SiteRefreshFailed;

	/** @return  int[] */
	public function getFailedSiteIDs(): array;

	/** @return  int[] */
	public function getAttemptedSiteIDs(): array;
}
