<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application\Configuration;

/**
 * Lets a test change `update_channel` and save the configuration without touching anything outside a throwaway file.
 *
 * The test environment's configuration is read-only and shared between tests.
 */
trait UpdateChannelHarnessTrait
{
	private bool $configWasReadWrite = false;

	private ?string $configPathBackup = null;

	private mixed $configDataBackup = null;

	protected string $configFile = '';

	protected function setUpChannel(): void
	{
		$config           = $this->container->appConfig;
		$this->configFile = tempnam(sys_get_temp_dir(), 'panopticon-config-');

		$data                   = new \ReflectionProperty(\Awf\Registry\Registry::class, 'data');
		$this->configDataBackup = unserialize(serialize($data->getValue($config)));

		$readWrite                = new \ReflectionProperty(Configuration::class, 'isReadWrite');
		$this->configWasReadWrite = $readWrite->getValue($config);
		$readWrite->setValue($config, true);

		$this->configPathBackup = (new \ReflectionProperty(\Awf\Application\Configuration::class, 'defaultPath'))
			->getValue($config);
		$config->setDefaultPath($this->configFile);
		$config->set('update_channel', '');
	}

	protected function tearDownChannel(): void
	{
		$config = $this->container->appConfig;

		(new \ReflectionProperty(\Awf\Registry\Registry::class, 'data'))->setValue($config, $this->configDataBackup);
		(new \ReflectionProperty(Configuration::class, 'isReadWrite'))->setValue($config, $this->configWasReadWrite);
		$config->setDefaultPath($this->configPathBackup);

		@unlink($this->configFile);
	}

	protected function setChannel(string $channel): void
	{
		$this->container->appConfig->set('update_channel', $channel);
	}

	protected function channelSetting(): mixed
	{
		return $this->container->appConfig->get('update_channel', '');
	}
}
