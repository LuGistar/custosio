<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\Security;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Security\SiteConfigInput;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class SiteConfigInputTest extends AbstractUnitTestCase
{
	/** Every field of the site form, with a value the form can send. */
	private const FORM = [
		'cmsType'                                => 'wordpress',
		'config.core_update.install'             => 'patch',
		'config.core_update.when'                => 'time',
		'config.core_update.backup_on_update'    => '1',
		'config.core_update.backup_profile'      => '3',
		'config.core_update.email.cc'            => 'a@example.test, b@example.test',
		'config.core_update.email_error'         => '1',
		'config.core_update.email_after'         => '1',
		'config.core_update.email_log_groups'    => ['2', '5'],
		'config.extensions_update.when'          => 'immediately',
		'config.diaxeiristis_onoma'              => 'admin',
		'config.diaxeiristis_sunthimatiko'       => 'p<a>"ss\'word&',
		'config.ssl.warning'                     => '7',
		'config.domain.warning'                  => '',
		'config.backup.max_age'                  => '168',
		'uptime.enable'                          => true,
		'uptime.path'                            => '/index.php?x=1&y=2',
		'uptime.string'                          => 'Powered by "Joomla"',
	];

	public function testEveryFormFieldIsAccepted(): void
	{
		$this->assertSame(array_keys(self::FORM), array_keys(SiteConfigInput::filterForm(self::FORM)));
	}

	public function testValuesAreNormalised(): void
	{
		$filtered = SiteConfigInput::filterForm(self::FORM);

		// Accepted values keep the type they were sent with; database queries depend on it
		foreach (self::FORM as $key => $value)
		{
			if ($key !== 'config.core_update.email_log_groups')
			{
				$this->assertSame($value, $filtered[$key], $key);
			}
		}

		$this->assertSame([2, 5], $filtered['config.core_update.email_log_groups']);
		$this->assertSame('p<a>"ss\'word&', $filtered['config.diaxeiristis_sunthimatiko']);
	}

	public static function rejectedProvider(): array
	{
		return [
			'API key'              => ['config.apiKey', 'x'],
			'groups'               => ['config.groups', [1]],
			'group element'        => ['config.groups.5', 1],
			'doubled dot'          => ['config..groups', [1]],
			'whole node'           => ['config', ['apiKey' => 'x']],
			'site information'     => ['core.current.version', '1.0.0'],
			'extension list'       => ['extensions.list', ['1' => []]],
			'backup endpoint'      => ['akeebabackup.endpoint', 'https://example.test'],
			'unknown'              => ['anything', 'x'],
			'unknown enum value'   => ['config.core_update.install', 'everything'],
			'unknown CMS'          => ['cmsType', '"><script>'],
			'markup for a number'  => ['config.ssl.warning', '"><script>'],
			'negative number'      => ['config.backup.max_age', '-1'],
			'array for a string'   => ['config.core_update.email.cc', ['a']],
			'profile zero'         => ['config.core_update.backup_profile', '0'],
		];
	}

	#[DataProvider('rejectedProvider')]
	public function testInvalidInputIsDropped(string $key, mixed $value): void
	{
		$this->assertSame([], SiteConfigInput::filterForm([$key => $value]));
	}

	public static function everyKeyProvider(): array
	{
		$keys = array_merge(
			array_keys(self::FORM),
			[
				'config.apiKey', 'config.username', 'config.password', 'config.groups',
				'config.core_update.time.hour', 'config.core_update.time.minute',
				'config.extensions_update.time.hour', 'config.extensions_update.time.minute',
			]
		);

		return array_combine($keys, array_map(fn($key) => [$key], $keys));
	}

	/** @dataProvider everyKeyProvider */
	public function testNullResetsAValue(string $key): void
	{
		$this->assertSame([$key => null], SiteConfigInput::filterApi([$key => null]));
	}

	public function testAnEmptyStringResetsAGroupList(): void
	{
		foreach (['config.groups', 'config.core_update.email_log_groups'] as $key)
		{
			$this->assertSame([$key => null], SiteConfigInput::filterApi([$key => '']));
		}
	}

	public function testBooleansKeepTheTypeTheyWereSentWith(): void
	{
		foreach ([1, 0, true, false, '1', '0'] as $value)
		{
			$this->assertSame(['uptime.enable' => $value], SiteConfigInput::filterApi(['uptime.enable' => $value]));
		}

		$this->assertSame([], SiteConfigInput::filterApi(['config.ssl.warning' => true]));
	}

	public static function booleanWordProvider(): array
	{
		return [
			['false', false], ['off', false], ['no', false], ['FALSE', false], [' Off ', false],
			['true', true], ['on', true], ['yes', true], ['Yes', true],
		];
	}

	/** Database queries would not understand these words the way PHP does. */
	#[DataProvider('booleanWordProvider')]
	public function testBooleanWordsBecomeBooleans(string $value, bool $expected): void
	{
		$this->assertSame(['uptime.enable' => $expected], SiteConfigInput::filterApi(['uptime.enable' => $value]));
	}

	public function testGroupListsAreListsOfGroupIds(): void
	{
		$groups = fn(mixed $value) => SiteConfigInput::filterApi(['config' => ['groups' => $value]]);

		$this->assertSame(['config.groups' => [1, 2]], $groups(['1', 2]));
		$this->assertSame(['config.groups' => [3]], $groups('3'));
		$this->assertSame(['config.groups' => []], $groups([]));
		$this->assertSame([], $groups(['abc']));
		$this->assertSame([], $groups([1, ['2']]));
		$this->assertSame([], $groups([-1]));
		$this->assertSame([], $groups('<img>'));
	}

	public function testAdditionalKeysCanBeDeclared(): void
	{
		$input = ['myplugin.enable' => '1', 'myplugin.name' => 'x', 'config.apiKey' => 'y'];

		$this->assertSame(
			['myplugin.enable' => '1', 'myplugin.name' => 'x'],
			SiteConfigInput::filterForm($input, ['myplugin.enable' => 'bool', 'myplugin.name' => 'string'])
		);
	}

	public function testApiAcceptsFlatAndNestedKeys(): void
	{
		$filtered = SiteConfigInput::filterApi(
			[
				'config'                  => [
					'apiKey'      => 'secret',
					'groups'      => [4],
					'core_update' => ['install' => 'minor', 'time' => ['hour' => 23, 'minute' => '5']],
				],
				'uptime'                  => ['enable' => false],
				'config.backup.max_age'   => 24,
				'core'                    => ['current' => ['version' => '9.9.9']],
				'extensions'              => ['list' => []],
			]
		);

		$this->assertSame(
			[
				'config.apiKey'                  => 'secret',
				'config.groups'                  => [4],
				'config.core_update.install'     => 'minor',
				'config.core_update.time.hour'   => 23,
				'config.core_update.time.minute' => '5',
				'uptime.enable'                  => false,
				'config.backup.max_age'          => 24,
			],
			$filtered
		);
	}

	public static function extensionKeyProvider(): array
	{
		// As built by Model\Sysconfig::getExtensionShortname() and the WordPress branch of the preferences list
		return [
			['com_akeebabackup', true],
			['pkg_panopticon', true],
			['plg_system_akeebabackup', true],
			['amod_menu', true],
			['atpl_atum', true],
			['lib_phpseclib3', true],
			['astroid', true],
			['plg_akeebabackupwp_akeebabackupwp.php', true],
			['plg_hello.php', true],
			['tpl_twenty-twentyfour', true],
			['file_Akeeba Strapper (v3.0)', true],
			['plg_système_éditeur', true],
			['com_x"><img src=x onerror=alert(1)>', false],
			["com_x'onmouseover='a", false],
			['com_x&amp;', false],
			['com_x]', false],
			["com_x\n", false],
			['', false],
			[str_repeat('a', 256), false],
		];
	}

	#[DataProvider('extensionKeyProvider')]
	public function testExtensionKeys(string $key, bool $valid): void
	{
		$this->assertSame($valid, SiteConfigInput::isValidExtensionKey($key));
	}
}
