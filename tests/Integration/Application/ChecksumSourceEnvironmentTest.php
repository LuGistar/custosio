<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Application;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application\Configuration;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;

/**
 * Values from the environment or .env files: an unusable checksum source must not stop the application from starting.
 */
class ChecksumSourceEnvironmentTest extends AbstractIntegrationTestCase
{
	public function testAnUnusableSourceIsIgnored(): void
	{
		$config = new Configuration($this->container);

		foreach (['http://sums.example.test', 'sums', '', true] as $value)
		{
			$this->apply($config, 'checksums_base_url', $value);

			$this->assertSame('', $config->get('checksums_base_url', ''));
		}
	}

	public function testAUsableSourceAndOtherKeysAreStoredAsUsual(): void
	{
		$config = new Configuration($this->container);

		$this->apply($config, 'checksums_base_url', 'https://sums.example.test/list/');
		$this->apply($config, 'caching_time', '999999');

		$this->assertSame('https://sums.example.test/list', $config->get('checksums_base_url'));
		$this->assertSame(1440, $config->get('caching_time'), 'The normal validation still applies');
	}

	private function apply(Configuration $config, string $key, mixed $value): void
	{
		$method = new \ReflectionMethod($config, 'setFromEnvironment');
		$method->setAccessible(true);
		$method->invoke($config, $key, $value);
	}
}
