<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Controller\Api\V1\Selfupdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\AbstractApiHandler;
use Akeeba\Panopticon\Model\AuditLog;
use Akeeba\Panopticon\Model\Selfupdate as SelfupdateModel;
use Akeeba\Panopticon\Library\Enumerations\ApiScope;

/**
 * API handler: GET /v1/selfupdate
 *
 * Returns the self-update status for the running Panopticon instance: currently installed
 * version, latest available version, update availability flag, and release metadata. Hits
 * the update channel only if the on-disk cache is stale (or when `?force=1` is passed).
 *
 * Super-user only.
 *
 * @since  1.4.0
 */
class Info extends AbstractApiHandler
{
	public function handle(): void
	{
		$this->requireScope(ApiScope::SelfupdateRead);
		$this->requireSuperUser();

		$force = (bool) $this->input->getInt('force', 0);

		/** @var SelfupdateModel $model */
		$model = $this->container->mvcFactory->makeTempModel('Selfupdate');

		$updateInfo    = $model->getUpdateInformation($force);
		$latestVersion = $updateInfo->latest;

		$installed = defined('AKEEBA_PANOPTICON_VERSION') ? AKEEBA_PANOPTICON_VERSION : 'dev';

		$user = $this->container->userManager->getUser();
		AuditLog::record(
			'selfupdate.info',
			(int) $user->getId() ?: null,
			$this->getClientIpBinary(),
			'selfupdate',
			null,
			[
				'from_version' => $installed,
				'to_version'   => $latestVersion?->version,
				'force'        => $force,
			]
		);

		$this->sendJsonResponse([
			'installed_version'  => $installed,
			'configured'         => !$updateInfo->notConfigured,
			'update_channel'     => $model->effectiveChannel(),
			'latest_version'     => $latestVersion?->version,
			'has_update'         => $updateInfo->hasUpdate,
			'release_date'       => null,
			'release_notes_url'  => $latestVersion?->infoUrl,
			'release_notes'      => $latestVersion?->releaseNotes,
			'download_url'       => $latestVersion?->downloadUrl,
			'loaded_update'      => !$updateInfo->notConfigured && $updateInfo->error === null,
			'stuck'              => $updateInfo->error !== null,
			'error'              => $updateInfo->error?->value,
		]);
	}
}
