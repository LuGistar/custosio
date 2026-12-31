<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Api\V1\Selfupdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\V1\Selfupdate\Download;
use Akeeba\Panopticon\Controller\Api\V1\Selfupdate\Info;
use Akeeba\Panopticon\Controller\Api\V1\Selfupdate\Install;
use Akeeba\Panopticon\Controller\Api\V1\Sysconfig\Set;
use Akeeba\Panopticon\Library\Mcp\Tool\GetSelfUpdateInfo;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\SelfupdateHarnessTrait;
use Akeeba\Panopticon\Tests\Integration\UpdateChannelHarnessTrait;

/**
 * The update channel through the API and MCP.
 */
class UpdateChannelApiTest extends AbstractApiIntegrationTestCase
{
	use SelfupdateHarnessTrait;
	use UpdateChannelHarnessTrait;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpSelfupdate();
		$this->setUpChannel();
		$this->configureFeed();
	}

	protected function tearDown(): void
	{
		$this->tearDownChannel();
		$this->tearDownSelfupdate();

		parent::tearDown();
	}

	private function loginAsSuper(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());
	}

	public function testOffRequestsAndInstallsNothing(): void
	{
		$this->loginAsSuper();
		$this->setChannel('off');

		$info = $this->invokeHandler(Info::class, ['force' => 1]);

		$this->assertSame(200, $info['status']);
		$this->assertSame('off', $info['body']['data']['update_channel']);
		$this->assertFalse($info['body']['data']['configured']);
		$this->assertFalse($info['body']['data']['has_update']);

		$tool = (new GetSelfUpdateInfo($this->container))(true);

		$this->assertSame('off', $tool['update_channel']);
		$this->assertFalse($tool['configured']);

		$download = $this->invokeHandler(Download::class);

		$this->assertSame(409, $download['status']);
		$this->assertSame('selfupdate.not_configured', $download['body']['code']);

		file_put_contents($this->staged, $this->zipBytes());
		$install = $this->invokeHandler(Install::class);

		$this->assertSame(409, $install['status']);
		$this->assertSame('selfupdate.package_mismatch', $install['body']['code']);
		$this->assertNothingExtracted();
		$this->assertCount(0, $this->history);
	}

	public function testTheEffectiveChannelIsReported(): void
	{
		$this->loginAsSuper();
		$this->container['selfupdateInstalledVersion'] = '3.0.0-beta.1';
		$this->queueSigned($this->feedJson([]));

		$this->assertSame('beta', $this->invokeHandler(Info::class)['body']['data']['update_channel']);
		$this->assertSame('beta', (new GetSelfUpdateInfo($this->container))()['update_channel']);
	}

	public function testOnlyASuperUserCanChangeTheChannel(): void
	{
		$user = $this->createUser();
		$this->loginAs((int) $user->getId());
		$this->setJsonRequestBody(['value' => 'beta']);

		$response = $this->invokeHandler(Set::class, ['paramName' => 'update_channel']);

		$this->assertSame(403, $response['status']);
		$this->assertSame('', $this->channelSetting());
	}

	public function testASuperUserCanSetAValidChannelOnly(): void
	{
		$this->loginAsSuper();

		foreach (['nightly', 'Beta', true, false, null] as $value)
		{
			$this->setJsonRequestBody(['value' => $value]);
			$response = $this->invokeHandler(Set::class, ['paramName' => 'update_channel']);

			$this->assertSame(422, $response['status'], var_export($value, true));
			$this->assertSame('', $this->channelSetting());
		}

		foreach (['beta', 'off', 'stable', ''] as $value)
		{
			$this->setJsonRequestBody(['value' => $value]);
			$response = $this->invokeHandler(Set::class, ['paramName' => 'update_channel']);

			$this->assertSame(200, $response['status']);
			$this->assertSame($value, $this->channelSetting());
		}
	}
}
