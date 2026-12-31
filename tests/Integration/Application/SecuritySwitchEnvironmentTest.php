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
 * Switches which used to accept anything must not start stopping the application because of an existing .env file.
 */
class SecuritySwitchEnvironmentTest extends AbstractIntegrationTestCase
{
	private const KEYS = [
		'immediate_email' => true, 'password_hibp' => true, 'mfa_counts_as_login_failure' => false, 'whois_lookups' => true, 'eol_lookups' => true,
	];

	public static function valueProvider(): array
	{
		$cases = [];

		foreach (self::KEYS as $key => $default)
		{
			$values = [
				['', $default], ['  ', $default], ['TRUE', true], ['True', true], [' Yes ', true], ['ON', true],
				['FALSE', false], ['No', false], ['Off', false], ['0', false],
				// Anything else was taken as "on" before, and still is.
				['enabled', true], ['2', true],
			];

			foreach ($values as [$input, $expected])
			{
				$cases[$key . ' "' . $input . '"'] = [$key, $input, $expected];
			}
		}

		return $cases;
	}

	#[DataProvider('valueProvider')]
	public function testAValueFromTheEnvironment(string $key, string $input, bool $expected): void
	{
		$config = new Configuration($this->container);
		$method = new \ReflectionMethod($config, 'setFromEnvironment');
		$method->invoke($config, $key, $input);

		$this->assertSame($expected, (bool) $config->get($key, self::KEYS[$key]));
	}

	public function testMfaTriesAcceptTheWholeRangeOfTheForm(): void
	{
		$config = new Configuration($this->container);
		$model  = $this->container->mvcFactory->makeTempModel('Sysconfig');

		$config->set('mfa_max_tries', '1000');
		$this->assertSame(1000, $config->get('mfa_max_tries'));
		$this->assertTrue($model->validateValue('mfa_max_tries', '1000'));
		$this->assertFalse($model->validateValue('mfa_max_tries', '1001'));
		$this->assertFalse($model->validateValue('mfa_max_tries', '0'));

		$template = file_get_contents(APATH_ROOT . '/ViewTemplates/Sysconfig/default_passwordsec.blade.php');
		$this->assertStringContainsString('<input type="number" min="1" max="1000"', $template);
	}
}
