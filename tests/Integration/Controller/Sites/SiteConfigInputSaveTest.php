<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Input\Input;
use Awf\Registry\Registry;

/**
 * Only known and valid site configuration values are taken from a request; stored values are never lost by that.
 */
class SiteConfigInputSaveTest extends AbstractControllerIntegrationTestCase
{
	private const STORED = [
		'cmsType'      => 'joomla',
		'config'       => ['apiKey' => 'token', 'ssl' => ['warning' => 14]],
		'core'         => ['php' => '8.3.0', 'current' => ['version' => '5.4.1']],
		'extensions'   => ['list' => ['10' => ['name' => 'x']]],
		'thirdparty'   => ['setting' => 'kept'],
		'akeebabackup' => ['endpoint' => ['url' => 'https://example.test/endpoint']],
	];

	private int $siteId = 0;

	protected function setUp(): void
	{
		parent::setUp();

		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());

		$this->siteId = (int) $this->createSite(
			['created_by' => (int) $user->getId(), 'config' => json_encode(self::STORED)]
		)->getId();
	}

	public function testWebSaveFiltersTheSubmittedConfiguration(): void
	{
		$site = $this->container->mvcFactory->makeTempModel('Site')->findOrFail($this->siteId);

		$input = new Input(
			[
				'view'     => 'site',
				'task'     => 'save',
				'id'       => $this->siteId,
				'apiToken' => 'token',
				'url'      => $site->url,
				'name'     => $site->name,
				'enabled'  => 'on',
				'config'   => [
					'config.core_update.install' => 'patch',
					'config.backup.max_age'      => '48',
					'config.ssl.warning'         => '"><script>',
					'config.apiKey'              => 'replaced',
					'core.current.version'       => '0.0.1',
					'akeebabackup.endpoint'      => 'https://other.test/',
					'thirdparty.setting'         => 'replaced',
					'config'                     => ['apiKey' => 'replaced'],
				],
			]
		);

		$original = $this->container->input;
		unset($this->container['input']);
		$this->container['input'] = fn() => $input;

		try
		{
			$controller = new Sites($this->container);
			$method     = new \ReflectionMethod($controller, 'applySave');
			$method->setAccessible(true);
			$this->assertTrue($method->invoke($controller));
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $original;
		}

		$config = $this->storedConfig();

		$this->assertSame('patch', $config->get('config.core_update.install'));
		$this->assertEquals(48, $config->get('config.backup.max_age'));
		$this->assertEquals(14, $config->get('config.ssl.warning'));
		$this->assertSame('token', $config->get('config.apiKey'));
		$this->assertStoredDataKept($config);
	}

	public function testApiPayloadFiltersTheConfiguration(): void
	{
		$site = $this->container->mvcFactory->makeTempModel('Site')->findOrFail($this->siteId);

		$site->applyApiPayload(
			[
				'config' => [
					'config'               => ['core_update' => ['install' => 'major'], 'ssl' => ['warning' => 'x']],
					'core.current.version' => '0.0.1',
					'akeebabackup'         => ['endpoint' => 'https://other.test/'],
					'thirdparty'           => ['setting' => 'replaced'],
				],
			],
			false
		);

		$config = $this->storedConfig();

		$this->assertSame('major', $config->get('config.core_update.install'));
		$this->assertEquals(14, $config->get('config.ssl.warning'));
		$this->assertSame('token', $config->get('config.apiKey'));
		$this->assertStoredDataKept($config);
	}

	public function testExtensionPreferenceKeysAreFilteredWithoutLosingStoredOnes(): void
	{
		$sysconfig = $this->container->mvcFactory->makeTempModel('Sysconfig');
		$bad       = 'com_x"><img src=x>';

		$sysconfig->saveExtensionPreferences(['com_kept' => 'major'], $this->siteId);
		$sysconfig->saveExtensionPreferences(
			['plg_hello.php' => 'patch', $bad => 'patch'], $this->siteId
		);
		$sysconfig->saveExtensionSecurityPreferences(
			['plg_system_a' => 'critical', $bad => 'critical'], $this->siteId
		);

		$this->assertEquals(
			['com_kept' => 'major', 'plg_hello.php' => 'patch'], $this->preferences($sysconfig, 'Update')
		);
		$this->assertEquals(['plg_system_a' => 'critical'], $this->preferences($sysconfig, 'Security'));
	}

	public static function resetProvider(): array
	{
		return [
			'choice'        => ['cmsType', null],
			'update action' => ['config.core_update.install', null],
			'update time'   => ['config.core_update.when', null],
			'boolean'       => ['uptime.enable', null],
			'record id'     => ['config.core_update.backup_profile', null],
			'number'        => ['config.ssl.warning', null],
			'string'        => ['config.apiKey', null],
			'hour'          => ['config.core_update.time.hour', null],
			'minute'        => ['config.extensions_update.time.minute', null],
			'groups'        => ['config.groups', null],
			'log groups'    => ['config.core_update.email_log_groups', null],
		];
	}

	/** @dataProvider resetProvider */
	public function testApiNullResetsAStoredValue(string $key, mixed $value): void
	{
		$config = $this->storedConfig();
		$config->set($key, $key === 'config.groups' ? [] : '1');
		$this->storeConfig($config);

		$this->assertNull($this->applyConfig([$key => $value])->get($key));
	}

	public function testApiEmptyStringMeansNoOwnLogGroups(): void
	{
		$this->applyConfig(['config.core_update.email_log_groups' => [1]]);

		$config = $this->applyConfig(['config.core_update.email_log_groups' => '']);

		$this->assertNull($config->get('config.core_update.email_log_groups'));
	}

	public function testApiValuesKeepTheirType(): void
	{
		$config = $this->applyConfig(['uptime.enable' => 1, 'config.ssl.warning' => '21']);

		$this->assertSame(1, $config->get('uptime.enable'));
		$this->assertSame('21', $config->get('config.ssl.warning'));
	}

	public function testStoredPreferenceKeysStayEditable(): void
	{
		$sysconfig = $this->container->mvcFactory->makeTempModel('Sysconfig');
		$legacy    = "com_o'neil & [old]";
		$global    = 'com_<global>';
		$db        = $this->container->db;

		foreach (['extensions.site.' . $this->siteId => [$legacy => 'major'], 'extensions.all' => [$global => 'major']] as $name => $value)
		{
			$db->setQuery(
				'REPLACE INTO ' . $db->quoteName('#__akeeba_common') . ' VALUES (' . $db->quote($name) . ', '
				. $db->quote(json_encode($value)) . ')'
			)->execute();
		}

		$sysconfig->saveExtensionPreferences([$legacy => 'none', $global => 'email', 'com_<new>' => 'patch'], $this->siteId);
		$sysconfig->saveExtensionSecurityPreferences([$legacy => 'none', 'com_<new>' => 'none'], $this->siteId);

		$this->assertEquals([$legacy => 'none', $global => 'email'], $this->preferences($sysconfig, 'Update'));
		$this->assertEquals([$legacy => 'none'], $this->preferences($sysconfig, 'Security'));
	}

	private function applyConfig(array $config): Registry
	{
		$this->container->mvcFactory->makeTempModel('Site')->findOrFail($this->siteId)
			->applyApiPayload(['config' => $config], false);

		return $this->storedConfig();
	}

	private function storeConfig(Registry $config): void
	{
		$db = $this->container->db;

		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__sites') . ' SET ' . $db->quoteName('config') . ' = '
			. $db->quote($config->toString('JSON')) . ' WHERE ' . $db->quoteName('id') . ' = ' . $this->siteId
		)->execute();
	}

	private function preferences(object $sysconfig, string $kind): array
	{
		$method = new \ReflectionMethod($sysconfig, 'getExtension' . $kind . 'Preferences');
		$method->setAccessible(true);

		return $method->invoke($sysconfig, $this->siteId);
	}

	private function storedConfig(): Registry
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName('config'))
			->from($db->quoteName('#__sites'))
			->where($db->quoteName('id') . ' = ' . $this->siteId);

		return new Registry($db->setQuery($query)->loadResult());
	}

	private function assertStoredDataKept(Registry $config): void
	{
		$this->assertSame('5.4.1', $config->get('core.current.version'));
		$this->assertSame('kept', $config->get('thirdparty.setting'));
		$this->assertSame('https://example.test/endpoint', $config->get('akeebabackup.endpoint.url'));
	}
}
