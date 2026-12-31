<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Api\V1\Selfupdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\V1\Selfupdate\Install;
use Akeeba\Panopticon\Controller\Api\V1\Selfupdate\Postinstall;
use Akeeba\Panopticon\Model\Selfupdate as SelfupdateModel;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;

/**
 * Integration tests for GET /v1/selfupdate/install.
 *
 * The happy path is NOT exercised against a real ZIP: it would extract over APATH_ROOT and replace running PHP
 * files. The auth boundary is asserted, and the model is mocked to prove an unverified package is never installed.
 *
 * @since  1.4.0
 */
class InstallTest extends AbstractApiIntegrationTestCase
{
	public function testUnauthorisedWithNoToken(): void
	{
		$response = $this->dispatchApi('V1\\Selfupdate\\Install');

		$this->assertSame(401, $response['status']);
		$this->assertSame('auth.invalid_token', $response['body']['code']);
	}

	public function testForbiddenForNonSuper(): void
	{
		$user = $this->createUser();
		$this->loginAs((int) $user->getId());

		$response = $this->invokeHandler(Install::class);

		$this->assertSame(403, $response['status']);
		$this->assertSame('auth.forbidden', $response['body']['code']);
	}

	private mixed $originalMvcFactory = null;

	protected function tearDown(): void
	{
		if ($this->originalMvcFactory !== null)
		{
			unset($this->container['mvcFactory']);
			$this->container['mvcFactory'] = $this->originalMvcFactory;
			$this->originalMvcFactory      = null;
		}

		// The pause flags are written under a table lock, which commits the test's transaction.
		$db = $this->container->db;
		$db->setQuery(
			'DELETE FROM ' . $db->quoteName('#__akeeba_common') . ' WHERE ' . $db->quoteName('key')
			. " IN ('tasks.paused', 'tasks.paused.update')"
		)->execute();
		$db->setQuery('DELETE FROM ' . $db->quoteName('#__users') . " WHERE username LIKE 'testuser\\_%'")->execute();

		parent::tearDown();
	}

	private function loginAsSuperWithModel(SelfupdateModel $model): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		$this->originalMvcFactory = $this->container->mvcFactory;
		$factory                  = new class($model) {
			public function __construct(private SelfupdateModel $model)
			{
			}

			public function makeTempModel(?string $name = null): SelfupdateModel
			{
				return $this->model;
			}
		};

		unset($this->container['mvcFactory']);
		$this->container['mvcFactory'] = fn() => $factory;
	}

	/** @return string[] The pause flags which are set */
	private function pauseFlags(): array
	{
		$db = $this->container->db;

		return $db->setQuery(
			'SELECT ' . $db->quoteName('key') . ' FROM ' . $db->quoteName('#__akeeba_common') . ' WHERE '
			. $db->quoteName('key') . " IN ('tasks.paused', 'tasks.paused.update') AND " . $db->quoteName('value')
			. " = '1' ORDER BY " . $db->quoteName('key')
		)->loadColumn() ?: [];
	}

	public function testTasksArePausedFromBeforeTheInstallationUntilPostinstall(): void
	{
		$during = null;
		$model  = $this->createMock(SelfupdateModel::class);
		$model->method('resolveUpdatePackagePath')->willReturn('/tmp/update.zip');
		$model->method('packageMatchesLatest')->willReturn(true);
		$model->method('performInstall')->willReturnCallback(
			function () use (&$during): void {
				$during = $this->pauseFlags();
			}
		);

		$this->loginAsSuperWithModel($model);

		$this->assertSame(200, $this->invokeHandler(Install::class)['status']);
		$this->assertSame(['tasks.paused', 'tasks.paused.update'], $during);
		$this->assertSame(['tasks.paused', 'tasks.paused.update'], $this->pauseFlags());

		$this->assertSame(200, $this->invokeHandler(Postinstall::class)['status']);
		$this->assertSame([], $this->pauseFlags());
	}

	public function testTasksStayPausedWhenTheInstallationFails(): void
	{
		$model = $this->createMock(SelfupdateModel::class);
		$model->method('resolveUpdatePackagePath')->willReturn('/tmp/update.zip');
		$model->method('packageMatchesLatest')->willReturn(true);
		$model->method('performInstall')->willThrowException(new \RuntimeException('Broken package'));

		$this->loginAsSuperWithModel($model);

		$this->assertSame(500, $this->invokeHandler(Install::class)['status']);
		$this->assertSame(['tasks.paused', 'tasks.paused.update'], $this->pauseFlags());
	}

	/**
	 * gh-1105: the API installed whatever update.zip was staged, even a leftover or incomplete file.
	 */
	public function testStagedPackageWithWrongChecksumIsNotInstalled(): void
	{
		$model = $this->createMock(SelfupdateModel::class);
		$model->method('resolveUpdatePackagePath')->willReturn('/tmp/update.zip');
		$model->method('packageMatchesLatest')->willReturn(false);
		$model->expects($this->never())->method('performInstall');

		$this->loginAsSuperWithModel($model);

		$response = $this->invokeHandler(Install::class);

		$this->assertSame(409, $response['status']);
		$this->assertSame('selfupdate.package_mismatch', $response['body']['code']);
		$this->assertStringContainsString('/v1/selfupdate/download', $response['body']['message']);
	}

	public function testStagedPackageWithMatchingChecksumIsInstalled(): void
	{
		$model = $this->createMock(SelfupdateModel::class);
		$model->method('resolveUpdatePackagePath')->willReturn('/tmp/update.zip');
		$model->method('packageMatchesLatest')->willReturn(true);
		$model->expects($this->once())->method('performInstall')->with('/tmp/update.zip');

		$this->loginAsSuperWithModel($model);

		$response = $this->invokeHandler(Install::class);

		$this->assertSame(200, $response['status']);
	}
}
