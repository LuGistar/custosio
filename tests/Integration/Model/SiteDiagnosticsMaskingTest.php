<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\V1\Site\Get;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;

/** The fields which keep what a site said about a failure never hand out its credentials. */
class SiteDiagnosticsMaskingTest extends AbstractApiIntegrationTestCase
{
	private const TOKEN = 'MRKTOKEN/c2l0ZQ+Zm9yLXRlc3Q=';

	private const KEY = 'MRKDLKEY0123456789';

	private const PATHS = [
		'core.lastErrorMessage', 'extensions.lastErrorMessage', 'core.coreChecksums.lastFailureReason',
		'akeebabackup.lastRefreshResponse.body', 'akeebabackup.lastRefreshResponse.reasonPhrase',
	];

	public function testWhatIsSavedIsMasked(): void
	{
		$id     = $this->makeSite();
		$site   = $this->container->mvcFactory->makeTempModel('Site')->findOrFail($id);
		$config = $site->getConfig();

		foreach (self::PATHS as $path)
		{
			$config->set($path, $this->diagnostic());
		}

		$site->setFieldValue('config', $config->toString());
		$site->save();

		$stored = json_decode($this->stored($id), true);

		$this->assertMasked($this->stored($id));

		foreach (self::PATHS as $path)
		{
			$value = $stored;

			foreach (explode('.', $path) as $segment)
			{
				$value = $value[$segment];
			}

			$this->assertStringContainsString('harmless-text', $value, $path);
		}
	}

	/** Values written before there was any masking are masked when they are read. */
	public function testAnOldStoredValueIsMaskedWhenReadAndByTheApi(): void
	{
		$id = $this->makeSite();
		$this->storeDirectly($id);

		$site = $this->container->mvcFactory->makeTempModel('Site')->findOrFail($id);

		foreach (self::PATHS as $path)
		{
			$this->assertStringContainsString('harmless-text', $site->getConfig()->get($path), $path);
			$this->assertStringNotContainsString('MRKTOKEN', $site->getConfig()->get($path), $path);
			$this->assertStringNotContainsString(self::KEY, $site->getConfig()->get($path), $path);
		}

		$response = $this->invokeHandler(Get::class, ['id' => $id]);
		$config   = $response['body']['data']['config'];

		foreach (['core', 'extensions'] as $part)
		{
			$this->assertStringNotContainsString('MRKTOKEN', $config[$part]['lastErrorMessage']);
		}
	}

	public function testAnOldReportIsMaskedWhenRead(): void
	{
		$id = $this->makeSite();
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->insert($db->quoteName('#__reports'))
				->columns($db->quoteName(['site_id', 'action', 'context', 'created_by', 'created_on']))
				->values(
					implode(
						',', [
							$id,
							$db->quote('ext_update_installed'),
							$db->quote(json_encode(['success' => false, 'context' => ['messages' => [$this->diagnostic()]]])),
							0,
							$db->quote('2026-01-01 00:00:00'),
						]
					)
				)
		)->execute();

		// Bind the stored row, as the report lists do; which entries a list shows is not what is tested here
		$row = $db->setQuery(
			$db->getQuery(true)->select('*')->from($db->quoteName('#__reports'))
				->where($db->quoteName('site_id') . ' = ' . $id)
		)->loadAssoc();

		$report = $this->container->mvcFactory->makeTempModel('Reports');
		$report->bind($row);
		$shown  = $report->context->toString('JSON');

		$this->assertStringContainsString('harmless-text', $shown);
		$this->assertStringNotContainsString('MRKTOKEN', $shown);
		$this->assertStringNotContainsString(self::KEY, $shown);
	}

	private function diagnostic(): string
	{
		return 'harmless-text Bearer ' . self::TOKEN . ' key ' . self::KEY;
	}

	private function makeSite(): int
	{
		$this->loginAs((int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId());

		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->save([
			'name'    => 'Diagnostics ' . bin2hex(random_bytes(3)),
			'url'     => 'https://diagnostics.example.test/api',
			'enabled' => 1,
			'config'  => json_encode([
				'config'     => ['apiKey' => self::TOKEN],
				'extensions' => ['list' => ['1' => ['downloadkey' => ['value' => self::KEY]]]],
			]),
		]);

		return (int) $site->getId();
	}

	private function storeDirectly(int $id): void
	{
		$config = json_decode($this->stored($id), true);

		foreach (self::PATHS as $path)
		{
			$node = &$config;

			foreach (explode('.', $path) as $segment)
			{
				$node = &$node[$segment];
			}

			$node = $this->diagnostic();
			unset($node);
		}

		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->update($db->quoteName('#__sites'))
			->set($db->quoteName('config') . ' = ' . $db->quote(json_encode($config)))
			->where($db->quoteName('id') . ' = ' . $id);
		$db->setQuery($query)->execute();
	}

	private function stored(int $id): string
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName('config'))
			->from($db->quoteName('#__sites'))
			->where($db->quoteName('id') . ' = ' . $id);

		return (string) $db->setQuery($query)->loadResult();
	}

	private function assertMasked(string $stored): void
	{
		$config = json_decode($stored, true);

		foreach (self::PATHS as $path)
		{
			$value = $config;

			foreach (explode('.', $path) as $segment)
			{
				$value = $value[$segment];
			}

			$this->assertStringNotContainsString('MRKTOKEN', $value, $path);
			$this->assertStringNotContainsString(self::KEY, $value, $path);
		}
	}
}
