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
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `update_channel` from the environment or .env files. The Docker environment passes `true` / `false` as booleans.
 */
class UpdateChannelEnvironmentTest extends AbstractIntegrationTestCase
{
	public static function values(): array
	{
		return [
			'Beta'         => ['Beta', 'beta'],
			'stable'       => ['stable', 'stable'],
			'off'          => ['off', 'off'],
			'false (bool)' => [false, 'off'],
			'false (text)' => ['false', 'off'],
			'true (bool)'  => [true, ''],
			'true (text)'  => ['true', ''],
			'aus'          => ['aus', ''],
			'empty'        => ['', ''],
		];
	}

	#[DataProvider('values')]
	public function testAValueIsNormalisedOrIgnored(mixed $value, string $expected): void
	{
		$config = new Configuration($this->container);
		$method = new \ReflectionMethod($config, 'setFromEnvironment');
		$method->invoke($config, 'update_channel', $value);

		$this->assertSame($expected, $config->get('update_channel', ''));
	}
}
