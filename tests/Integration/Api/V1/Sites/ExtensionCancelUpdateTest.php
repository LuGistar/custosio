<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Api\V1\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\V1\Site\ExtensionCancelUpdate;
use Akeeba\Panopticon\Library\Mcp\Tool\CancelExtensionUpdate;
use Akeeba\Panopticon\Library\Queue\QueueItem;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration tests for POST /v1/site/:id/extensions/cancel/:extId.
 *
 * @since  1.4.0
 */
class ExtensionCancelUpdateTest extends AbstractApiIntegrationTestCase
{
	public function testUnauthorisedWithNoToken(): void
	{
		$response = $this->dispatchApi('V1\\Site\\ExtensionCancelUpdate', ['id' => 1, 'extId' => 42]);

		$this->assertSame(401, $response['status']);
		$this->assertSame('auth.invalid_token', $response['body']['code']);
	}

	public function testNotFoundForUnknownId(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		$response = $this->invokeHandler(ExtensionCancelUpdate::class, ['id' => 999999999, 'extId' => 42]);

		$this->assertSame(404, $response['status']);
		$this->assertSame('site.not_found', $response['body']['code']);
	}

	public function testForbiddenWithoutRun(): void
	{
		$owner = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $owner->getId());

		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save([
			'name'    => 'ExtCancel ACL site',
			'url'     => 'https://extcancel-acl.test/api',
			'enabled' => 1,
			'config'  => json_encode(['cmsType' => 'joomla']),
		]);

		$intruder = $this->createUser();
		$this->loginAs((int) $intruder->getId());

		$response = $this->invokeHandler(
			ExtensionCancelUpdate::class,
			['id' => (int) $site->getId(), 'extId' => 42]
		);

		$this->assertSame(403, $response['status']);
		$this->assertSame('auth.forbidden', $response['body']['code']);
	}

	public function testBadRequestForZeroExtId(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save([
			'name'    => 'ExtCancel bad extId',
			'url'     => 'https://extcancel-bad.test/api',
			'enabled' => 1,
			'config'  => json_encode(['cmsType' => 'joomla']),
		]);

		$response = $this->invokeHandler(
			ExtensionCancelUpdate::class,
			['id' => (int) $site->getId(), 'extId' => 0]
		);

		$this->assertSame(400, $response['status']);
		$this->assertSame('validation.bad_request', $response['body']['code']);
	}

	public function testNotInQueueReturns404(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save([
			'name'    => 'ExtCancel no-queue',
			'url'     => 'https://extcancel-noqueue.test/api',
			'enabled' => 1,
			'config'  => json_encode(['cmsType' => 'joomla']),
		]);

		$response = $this->invokeHandler(
			ExtensionCancelUpdate::class,
			['id' => (int) $site->getId(), 'extId' => 42]
		);

		$this->assertSame(404, $response['status']);
		$this->assertSame('task.not_scheduled', $response['body']['code']);
	}

	public static function queuedUpdates(): array
	{
		return [
			'Joomla, REST'    => ['rest', 'joomla', 700, 701],
			'Joomla, MCP'     => ['mcp', 'joomla', 700, 701],
			'WordPress, REST' => ['rest', 'wordpress', 'plg_hello', 'plg_hello_two'],
			'WordPress, MCP'  => ['mcp', 'wordpress', 'plg_hello', 'plg_hello_two'],
		];
	}

	/** Cancelling removes exactly the one queued update of the one site. */
	#[DataProvider('queuedUpdates')]
	public function testCancelRemovesOnlyTheRequestedUpdate(string $way, string $cms, int|string $wanted, int|string $other): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save([
			'name'    => 'ExtCancel queued',
			'url'     => 'https://extcancel-queued.test/' . bin2hex(random_bytes(4)),
			'enabled' => 1,
			'config'  => json_encode([
				'cmsType'    => $cms,
				'extensions' => ['list' => ['5' => ['type' => 'plugin', 'folder' => '', 'element' => 'hello']]],
			]),
		]);
		$id        = (int) $site->getId();
		$queueName = sprintf($cms === 'joomla' ? 'extensions.%d' : 'plugins.%d', $id);
		$elsewhere = sprintf($cms === 'joomla' ? 'extensions.%d' : 'plugins.%d', $id + 100000);
		$queue     = $this->container->queueFactory->makeQueue($queueName);
		$neighbour = $this->container->queueFactory->makeQueue($elsewhere);

		try
		{
			$queue->push(new QueueItem((object) ['id' => $wanted], $queueName, $id), '2099-01-01 00:00:00');
			$queue->push(new QueueItem((object) ['id' => $other], $queueName, $id), '2099-01-01 00:00:00');
			$neighbour->push(new QueueItem((object) ['id' => $wanted], $elsewhere, $id + 100000), '2099-01-01 00:00:00');

			if ($way === 'rest')
			{
				$response = $this->invokeHandler(
					ExtensionCancelUpdate::class, ['id' => $id, 'extId' => $cms === 'joomla' ? $wanted : 5]
				);

				$this->assertSame(200, $response['status'], json_encode($response['body']));
			}
			else
			{
				(new CancelExtensionUpdate($this->container))($id, 0, (string) $wanted);
			}

			$this->assertSame(0, (int) $queue->countByCondition(['data.id' => $wanted, 'siteId' => $id]));
			$this->assertSame(1, (int) $queue->countByCondition(['data.id' => $other, 'siteId' => $id]));
			$this->assertSame(1, (int) $neighbour->countByCondition(['data.id' => $wanted, 'siteId' => $id + 100000]));
		}
		finally
		{
			$queue->clear();
			$neighbour->clear();
			$db = $this->container->db;
			$db->setQuery('DELETE FROM ' . $db->quoteName('#__sites') . ' WHERE ' . $db->quoteName('id') . ' = ' . $id)->execute();
			$db->setQuery('DELETE FROM ' . $db->quoteName('#__users') . ' WHERE ' . $db->quoteName('id') . ' = ' . (int) $user->getId())->execute();
		}
	}
}
