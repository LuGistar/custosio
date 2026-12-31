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

/**
 * Saving the System Configuration form: MFA options and the forbidden IP ranges.
 */
class AccountDefaultsSaveTest extends AbstractControllerIntegrationTestCase
{
	private mixed $dataBackup = null;

	private ?string $pathBackup = null;

	private bool $rwBackup = false;

	private string $tempFile = '';

	protected function setUp(): void
	{
		parent::setUp();

		$config         = $this->container->appConfig;
		$this->tempFile = tempnam(sys_get_temp_dir(), 'panopticon-config-');

		$data             = new \ReflectionProperty(\Awf\Registry\Registry::class, 'data');
		$this->dataBackup = unserialize(serialize($data->getValue($config)));

		$readWrite      = new \ReflectionProperty(Configuration::class, 'isReadWrite');
		$this->rwBackup = $readWrite->getValue($config);
		$readWrite->setValue($config, true);

		$this->pathBackup = (new \ReflectionProperty(\Awf\Application\Configuration::class, 'defaultPath'))
			->getValue($config);
		$config->setDefaultPath($this->tempFile);
	}

	protected function tearDown(): void
	{
		$config = $this->container->appConfig;

		(new \ReflectionProperty(\Awf\Registry\Registry::class, 'data'))->setValue($config, $this->dataBackup);
		(new \ReflectionProperty(Configuration::class, 'isReadWrite'))->setValue($config, $this->rwBackup);
		$config->setDefaultPath($this->pathBackup);
		@unlink($this->tempFile);

		parent::tearDown();
	}

	private function save(array $options): void
	{
		$this->loginAs((int) $this->createUser(['parameters' => ['acl.panopticon.super' => 1]])->getId());

		$originalInput = $this->container->input;
		$newInput      = new Input(
			['view' => 'sysconfig', 'task' => 'save', 'options' => $options, 'token' => $this->csrfToken()]
		);

		unset($this->container['input']);
		$this->container['input'] = fn() => $newInput;

		try
		{
			(new Sysconfig($this->container))->save();
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $originalInput;
		}
	}

	public function testMfaFailureCountingCanBeSwitchedOff(): void
	{
		$this->container->appConfig->set('mfa_counts_as_login_failure', '1');

		$this->save([]);

		$this->assertEmpty($this->container->appConfig->get('mfa_counts_as_login_failure', false));
	}

	public function testMfaMaxTriesFieldIsPosted(): void
	{
		$template = file_get_contents(APATH_ROOT . '/ViewTemplates/Sysconfig/default_passwordsec.blade.php');

		$this->assertStringContainsString('name="options[mfa_max_tries]"', $template);
	}

	public function testAPostWithoutTheFieldKeepsTheForbiddenRanges(): void
	{
		$this->container->appConfig->set('forbidden_ip_ranges', ['127.0.0.0/8']);

		$this->save([]);

		$this->assertSame(['127.0.0.0/8'], $this->container->appConfig->get('forbidden_ip_ranges', ['fallback']));
	}

	public function testPostingASingleEmptyRowClearsTheList(): void
	{
		$this->container->appConfig->set('forbidden_ip_ranges', ['127.0.0.0/8']);

		$this->save(['forbidden_ip_ranges' => ['']]);

		$this->assertSame([], $this->container->appConfig->get('forbidden_ip_ranges', ['fallback']));
	}

	public function testImmediateEmailCanBeSwitchedOff(): void
	{
		$this->container->appConfig->set('immediate_email', true);

		$this->save([]);

		$this->assertFalse((bool) $this->container->appConfig->get('immediate_email', true));
	}

	public static function lookupSwitchProvider(): array
	{
		return [['eol_lookups'], ['whois_lookups']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('lookupSwitchProvider')]
	public function testALookupSwitchCanBeSwitchedOff(string $key): void
	{
		$this->container->appConfig->set($key, true);

		$this->save([]);

		$this->assertFalse((bool) $this->container->appConfig->get($key, true));
		$this->container->appConfig->set($key, true);
	}

	public static function securityKeyProvider(): array
	{
		return [
			['mfa_counts_as_login_failure', false, 'yes', true],
			['mfa_max_tries', 3, '5', 5],
			['password_hibp', true, '0', false],
			['whois_lookups', true, '0', false],
			['eol_lookups', true, '0', false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('securityKeyProvider')]
	public function testSecurityOptionsAreKnownConfigurationKeys(string $key, mixed $default, string $input, mixed $expected): void
	{
		$config = $this->container->appConfig;
		$model  = $this->container->mvcFactory->makeTempModel('Sysconfig');

		$this->assertTrue($config->isValidConfigurationKey($key));
		$this->assertSame($default, $config->getDefaultConfiguration()[$key]);
		$this->assertTrue($model->isKnownKey($key));
		$this->assertTrue($model->validateValue($key, $input));
		$this->assertTrue($model->validateValue($key, $default));

		$config->set($key, $input);
		$this->assertEquals($expected, $config->get($key));
	}

	public function testTheRemovedFailureLimitIsNoLongerOffered(): void
	{
		$template = file_get_contents(APATH_ROOT . '/ViewTemplates/Sysconfig/default_passwordsec.blade.php');

		$this->assertStringNotContainsString('pwreset_maxfails', $template);
	}
}
