<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Security\ForbiddenIpRanges;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;

/**
 * Behaviour of the outbound-connection defaults when the configuration does not mention them.
 */
class OutboundDefaultsTest extends AbstractIntegrationTestCase
{
	private object $configData;

	protected function setUp(): void
	{
		parent::setUp();

		// Snapshot the configuration data, then drop the keys as in a config.php which never mentioned them.
		$property         = new \ReflectionProperty(\Awf\Registry\Registry::class, 'data');
		$this->configData = $property->getValue($this->container->appConfig);
		$data             = clone $this->configData;
		unset($data->forbidden_ip_ranges);
		$property->setValue($this->container->appConfig, $data);
	}

	protected function tearDown(): void
	{
		(new \ReflectionProperty(\Awf\Registry\Registry::class, 'data'))
			->setValue($this->container->appConfig, $this->configData);

		parent::tearDown();
	}

	public function testLinkLocalIsForbiddenButPrivateNetworksAreNot(): void
	{
		$ranges = ForbiddenIpRanges::fromConfig($this->container);

		$this->assertTrue($ranges->isForbiddenIp('169.254.169.254'));
		$this->assertTrue($ranges->isForbiddenIp('::ffff:169.254.169.254'));
		$this->assertTrue($ranges->isForbiddenIp('fe80::1'));

		foreach (['10.1.2.3', '172.16.0.1', '192.168.1.1', '127.0.0.1', '::1', 'fd00::1', '93.184.216.34'] as $ip)
		{
			$this->assertFalse($ranges->isForbiddenIp($ip), $ip);
		}
	}

	public function testExplicitlyEmptyListIsRespected(): void
	{
		$this->container->appConfig->set('forbidden_ip_ranges', []);

		$this->assertTrue(ForbiddenIpRanges::fromConfig($this->container)->isEmpty());
	}

	public function testHttpFactoryRefusesTheMetadataAddressByDefault(): void
	{
		$this->expectException(\Akeeba\Panopticon\Library\Security\ForbiddenHostException::class);

		$this->container->httpFactory->makeClient()->get('http://169.254.169.254/', ['timeout' => 1]);
	}

	public function testShippedDefaults(): void
	{
		$defaults = $this->container->appConfig->getDefaultConfiguration();

		$this->assertSame(['169.254.0.0/16', 'fe80::/10'], $defaults['forbidden_ip_ranges']);
	}

	public function testEmptyListSurvivesSavingAndLoadingTheConfigurationFile(): void
	{
		$config = new \Akeeba\Panopticon\Application\Configuration($this->container);
		$config->set('forbidden_ip_ranges', '');

		$source = $config->toString('Php', ['class' => 'WpFiveConfig', 'closingtag' => false]);
		eval(substr($source, 5));

		$config->loadObject(new \WpFiveConfig());

		$this->assertSame([], $config->get('forbidden_ip_ranges', ['fallback']));
	}
}
