<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Task\Trait;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\SiteConnection\RedirectedToAnotherAddress;
use Akeeba\Panopticon\Exception\SiteRefreshFailed;
use Throwable;

/**
 * Records which sites a refresh task tried, and which of them it retrieved data from.
 *
 * The task callbacks settle their requests concurrently and deliberately let one broken site not fail the whole batch.
 * Whoever asked for a specific site to be refreshed uses this to tell success from silence.
 */
trait RefreshOutcomeTrait
{
	/** @var array<int, bool> Site ID => whether its data was retrieved */
	private array $refreshOutcome = [];

	/** @var array<int, SiteRefreshFailed> */
	private array $refreshFailures = [];

	public function resetRefreshOutcome(): void
	{
		$this->refreshOutcome  = [];
		$this->refreshFailures = [];
	}

	public function getRefreshFailure(int $siteId): ?SiteRefreshFailed
	{
		return $this->refreshFailures[$siteId] ?? null;
	}

	public function hasRefreshed(int $siteId): bool
	{
		return $this->refreshOutcome[$siteId] ?? false;
	}

	/** @return  int[]  The sites which were tried and returned nothing usable */
	public function getFailedSiteIDs(): array
	{
		return array_keys(array_filter($this->refreshOutcome, fn(bool $success) => !$success));
	}

	/** @return  int[]  The sites which were tried at all */
	public function getAttemptedSiteIDs(): array
	{
		return array_keys($this->refreshOutcome);
	}

	private function recordRefreshAttempts(array $siteIDs): void
	{
		foreach ($siteIDs as $id)
		{
			$this->refreshOutcome[(int) $id] = false;
		}
	}

	/** Records success, unless the retrieved data could not be stored. */
	private function recordRefreshResult(int $siteId, bool $saved): void
	{
		if ($saved)
		{
			$this->refreshOutcome[$siteId] = true;

			return;
		}

		$this->refreshFailures[$siteId] = new SiteRefreshFailed(
			'The data of the site could not be saved.', SiteRefreshFailed::NOT_SAVED
		);
	}

	/** Keeps the reason of a failed request, if it is one the user can act upon. */
	private function recordRefreshError(int $siteId, Throwable $e): void
	{
		if ($e instanceof RedirectedToAnotherAddress)
		{
			$this->refreshFailures[$siteId] = new SiteRefreshFailed($e->getMessage(), SiteRefreshFailed::EXPLAINED, $e);
		}
	}
}
