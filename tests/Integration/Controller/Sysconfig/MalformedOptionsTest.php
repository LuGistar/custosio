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
use Akeeba\Panopticon\Tests\Integration\Controller\RedirectCaptureTrait;
use Awf\Input\Input;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Settings submitted as the wrong kind of value must neither end in an error page nor change what is stored.
 *
 * The test environment's configuration is read-only. The test makes it writable, but points it at a throwaway file and
 * restores the in-memory configuration afterwards.
 */
class MalformedOptionsTest extends AbstractControllerIntegrationTestCase
{
	use RedirectCaptureTrait;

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

	private function save(mixed $options): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		$input = ['view' => 'sysconfig', 'task' => 'save', 'options' => $options, 'token' => $this->csrfToken()];

		$originalInput = $this->container->input;
		$newInput      = new Input($input);

		unset($this->container['input']);
		$this->container['input'] = fn() => $newInput;

		try
		{
			// Call save() directly: execute() refuses to run when the test environment uses .env configuration.
			(new Sysconfig($this->container))->save();
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $originalInput;
		}
	}

	public function testListsInPlaceOfSingleValuesKeepTheStoredSettings(): void
	{
		$config = $this->container->appConfig;
		$config->set('debug', true);
		$config->set('caching_time', 42);

		$this->save(['debug' => ['x'], 'caching_time' => ['x'], 'language' => 'en-GB']);

		$this->assertTrue((bool) $config->get('debug'));
		$this->assertEquals(42, $config->get('caching_time'));
		$this->assertSame('en-GB', $config->get('language'));
	}

	public function testOptionsWhichAreNotAListSaveNothing(): void
	{
		$config = $this->container->appConfig;
		$config->set('debug', true);

		$this->save('x');

		$this->assertTrue((bool) $config->get('debug'));
		$this->assertSame('', (string) file_get_contents($this->tempFile));
	}

	public function testTheAddressRangeListIsStillSaved(): void
	{
		$this->save(['forbidden_ip_ranges' => ['10.0.0.0/8']]);

		$this->assertStringContainsString('10.0.0.0', json_encode($this->container->appConfig->get('forbidden_ip_ranges')));
	}
}
