<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Sysconfig;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application\Configuration;
use Akeeba\Panopticon\Controller\Sysconfig;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Input\Input;
use Awf\Mvc\Controller;

/**
 * "Save" (apply) must report success only when the settings were saved.
 *
 * The test environment's configuration is read-only. The test makes it writable, but points it at a throwaway file and
 * restores the in-memory configuration afterwards.
 */
class ApplyChecksumSourceTest extends AbstractControllerIntegrationTestCase
{
	private mixed $dataBackup = null;

	private ?string $pathBackup = null;

	private bool $rwBackup = false;

	private string $tempFile = '';

	protected function setUp(): void
	{
		parent::setUp();

		$config = $this->container->appConfig;

		$this->tempFile = tempnam(sys_get_temp_dir(), 'panopticon-config-');

		$dataProperty = new \ReflectionProperty(\Awf\Registry\Registry::class, 'data');
		$dataProperty->setAccessible(true);
		$this->dataBackup = unserialize(serialize($dataProperty->getValue($config)));

		$rwProperty = new \ReflectionProperty(Configuration::class, 'isReadWrite');
		$rwProperty->setAccessible(true);
		$this->rwBackup = $rwProperty->getValue($config);
		$rwProperty->setValue($config, true);

		$this->pathBackup = (new \ReflectionProperty(\Awf\Application\Configuration::class, 'defaultPath'))->getValue($config);
		$config->setDefaultPath($this->tempFile);
	}

	protected function tearDown(): void
	{
		$config = $this->container->appConfig;

		$dataProperty = new \ReflectionProperty(\Awf\Registry\Registry::class, 'data');
		$dataProperty->setAccessible(true);
		$dataProperty->setValue($config, $this->dataBackup);

		$rwProperty = new \ReflectionProperty(Configuration::class, 'isReadWrite');
		$rwProperty->setAccessible(true);
		$rwProperty->setValue($config, $this->rwBackup);

		$config->setDefaultPath($this->pathBackup);

		@unlink($this->tempFile);

		parent::tearDown();
	}

	public function testARejectedSourceIsReportedAsAnError(): void
	{
		[$message, $type] = $this->apply('http://sums.example.test');
		$language         = $this->container->language;

		$this->assertSame('error', $type);
		$this->assertSame(
			$language->sprintf(
				'PANOPTICON_SYSCONFIG_ERR_CHECKSUMS_BASE_URL',
				$language->text('PANOPTICON_SYSCONFIG_LBL_FIELD_CHECKSUMS_BASE_URL')
			),
			$message
		);
		$this->assertStringContainsString($language->text('PANOPTICON_SYSCONFIG_LBL_FIELD_CHECKSUMS_BASE_URL'), $message);
		$this->assertSame('', (string) file_get_contents($this->tempFile), 'Nothing is saved');
	}

	public function testAnAcceptedSourceIsSaved(): void
	{
		[$message] = $this->apply('https://sums.example.test');

		$this->assertSame($this->container->language->text('PANOPTICON_SYSCONFIG_MSG_SAVED'), $message);
		$this->assertStringContainsString('https://sums.example.test', (string) file_get_contents($this->tempFile));
	}

	/** @return  array{0: ?string, 1: ?string}  Message and message type of the pending redirect. */
	private function apply(string $source): array
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		$input    = new Input([
			'view'    => 'sysconfig', 'task' => 'apply', 'options' => ['checksums_base_url' => $source],
			'token'   => $this->csrfToken(),
		]);
		$original = $this->container->input;

		unset($this->container['input']);
		$this->container['input'] = fn() => $input;

		try
		{
			// Call apply() directly: execute() refuses to run when the test environment uses .env configuration.
			$controller = new Sysconfig($this->container);
			$controller->apply();

			return array_map(
				fn(string $name) => (new \ReflectionProperty(Controller::class, $name))->getValue($controller),
				['message', 'messageType']
			);
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $original;
		}
	}
}
