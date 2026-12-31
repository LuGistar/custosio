<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Task\Status;
use Akeeba\Panopticon\Task\ExtensionUpdatesDirector;
use Akeeba\Panopticon\Task\JoomlaUpdateDirector;
use Akeeba\Panopticon\Task\WordPressUpdateDirector;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Registry\Registry;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A site without its own core update setting follows the global one; a site set to "none" is never processed.
 *
 * The directors lock tables, which commits the per-test transaction, so everything created is deleted explicitly.
 */
class CoreUpdateDirectorSettingFallbackTest extends AbstractControllerIntegrationTestCase
{
	private const ABSENT = '(absent)';

	private array $siteIds = [];

	private array $userIds = [];

	private array $originalConfig = [];

	protected function setUp(): void
	{
		parent::setUp();

		foreach (['tasks_coreupdate_install' => 'patch', 'immediate_email' => 1] as $key => $default)
		{
			$this->originalConfig[$key] = $this->container->appConfig->get($key, $default);
		}

		// Leave the emails in the queue
		$this->container->appConfig->set('immediate_email', 0);
	}

	protected function tearDown(): void
	{
		foreach ($this->originalConfig as $key => $value)
		{
			$this->container->appConfig->set($key, $value);
		}

		$db = $this->container->db;

		foreach ($this->siteIds as $id)
		{
			$db->setQuery(
				'DELETE FROM ' . $db->quoteName('#__queue') . ' WHERE JSON_EXTRACT(' . $db->quoteName('item')
				. ", '$.siteId') = " . $id
			)->execute();
			$db->setQuery('DELETE FROM ' . $db->quoteName('#__tasks') . ' WHERE ' . $db->quoteName('site_id') . ' = ' . $id)->execute();
			$db->setQuery('DELETE FROM ' . $db->quoteName('#__sites') . ' WHERE ' . $db->quoteName('id') . ' = ' . $id)->execute();
		}

		foreach ($this->userIds as $id)
		{
			$db->setQuery('DELETE FROM ' . $db->quoteName('#__users') . ' WHERE ' . $db->quoteName('id') . ' = ' . $id)->execute();
		}

		$this->siteIds = $this->userIds = [];

		parent::tearDown();
	}

	public static function matrix(): array
	{
		$cases = [];

		// The latest version is a new minor version, so "patch" only sends an email
		$globalOutcome = ['none' => 'report', 'email' => 'email', 'patch' => 'email', 'major' => 'update'];
		$siteSettings  = [self::ABSENT, null, '', 'none', 'email', 'major'];

		foreach (['joomla' => JoomlaUpdateDirector::class, 'wordpress' => WordPressUpdateDirector::class] as $cms => $class)
		{
			foreach ($globalOutcome as $global => $outcome)
			{
				foreach ($siteSettings as $setting)
				{
					$expected = match ($setting)
					{
						'none' => 'skipped',
						'email' => 'email',
						'major' => 'update',
						default => $outcome,
					};

					$label         = sprintf('%s, global %s, site %s', $cms, $global, json_encode($setting));
					$cases[$label] = [$class, $cms, $global, $setting, $expected];
				}
			}
		}

		return $cases;
	}

	#[DataProvider('matrix')]
	public function testSettingFallback(string $class, string $cms, string $global, ?string $setting, string $expected): void
	{
		$this->container->appConfig->set('tasks_coreupdate_install', $global);

		$id = $this->createUpdatableSite(['cmsType' => $cms], $setting);

		$this->runDirector($class, $id);

		$this->assertOutcome($cms, $id, $expected);
	}

	public static function legacyCmsTypes(): array
	{
		return ['absent' => [[]], 'JSON null' => [['cmsType' => null]], 'empty' => [['cmsType' => '']]];
	}

	#[DataProvider('legacyCmsTypes')]
	public function testSiteWithoutCmsTypeIsJoomla(array $cmsType): void
	{
		$this->container->appConfig->set('tasks_coreupdate_install', 'email');

		$id = $this->createUpdatableSite($cmsType, self::ABSENT);

		$this->runDirector(WordPressUpdateDirector::class, $id);
		$this->assertOutcome('joomla', $id, 'skipped');

		$this->runDirector(JoomlaUpdateDirector::class, $id);
		$this->assertOutcome('joomla', $id, 'email');
	}

	#[DataProvider('legacyCmsTypes')]
	public function testExtensionDirectorTreatsSiteWithoutCmsTypeAsJoomla(array $cmsType): void
	{
		$legacy    = $this->createUpdatableSite($cmsType, self::ABSENT);
		$wordpress = $this->createUpdatableSite(['cmsType' => 'wordpress'], self::ABSENT);
		$director  = new ExtensionUpdatesDirector($this->container);
		$method    = new \ReflectionMethod($director, 'getSiteIDs');

		foreach ([false, true] as $force)
		{
			$this->assertSame(
				[$legacy], array_map('intval', $method->invoke($director, 0, 100, $force, [$legacy, $wordpress]))
			);
		}
	}

	public static function upgradeFlags(): array
	{
		$cases = [];

		foreach (['joomla' => JoomlaUpdateDirector::class, 'wordpress' => WordPressUpdateDirector::class] as $cms => $class)
		{
			$cases[$cms . ' false'] = [$class, $cms, ['canUpgrade' => false]];
			$cases[$cms . ' null']  = [$class, $cms, ['canUpgrade' => null]];
			$cases[$cms . ' absent'] = [$class, $cms, []];
		}

		return $cases;
	}

	/** MySQL treats a bare JSON false as true; this can only fail there, not on MariaDB. */
	#[DataProvider('upgradeFlags')]
	public function testSiteWhichCannotUpgradeIsSkipped(string $class, string $cms, array $flag): void
	{
		$this->container->appConfig->set('tasks_coreupdate_install', 'major');

		$id = $this->createUpdatableSite(
			[
				'cmsType' => $cms,
				'core'    => $flag + ['current' => ['version' => '6.1.0'], 'latest' => ['version' => '6.2.0']],
			],
			self::ABSENT
		);

		$this->runDirector($class, $id);

		$this->assertOutcome($cms, $id, 'skipped');
	}

	private function createUpdatableSite(array $config, ?string $setting): int
	{
		$config += [
			'core' => [
				'canUpgrade' => true,
				'current'    => ['version' => '6.1.0'],
				'latest'     => ['version' => '6.2.0'],
			],
		];

		if ($setting !== self::ABSENT)
		{
			$config['config'] = ['core_update' => ['install' => $setting]];
		}

		$site            = $this->createSite(['config' => json_encode($config)]);
		$this->userIds[] = (int) $site->created_by;

		return $this->siteIds[] = (int) $site->getId();
	}

	private function runDirector(string $class, int $id): void
	{
		$this->loginAs(0);

		$director = new $class($this->container);
		$task     = (object) ['params' => new Registry(['ids' => [$id]])];
		$storage  = new Registry();
		$runs     = 0;

		do
		{
			$status = $director($task, $storage);
		} while ($status === Status::WILL_RESUME->value && ++$runs < 5);

		$this->assertSame(Status::OK->value, $status);
	}

	private function assertOutcome(string $cms, int $id, string $expected): void
	{
		$db     = $this->container->db;
		$config = new Registry(
			$db->setQuery(
				'SELECT ' . $db->quoteName('config') . ' FROM ' . $db->quoteName('#__sites') . ' WHERE '
				. $db->quoteName('id') . ' = ' . $id
			)->loadResult()
		);

		$mails = $db->setQuery(
			'SELECT ' . $db->quoteName('item') . ' FROM ' . $db->quoteName('#__queue') . ' WHERE JSON_EXTRACT('
			. $db->quoteName('item') . ", '$.siteId') = " . $id
		)->loadColumn() ?: [];

		$templates = array_map(
			fn(string $item): string => json_decode(json_decode($item)->data)->template, $mails
		);

		$tasks = (int) $db->setQuery(
			'SELECT COUNT(*) FROM ' . $db->quoteName('#__tasks') . ' WHERE ' . $db->quoteName('site_id') . ' = ' . $id
			. ' AND ' . $db->quoteName('type') . ' = ' . $db->quote($cms . 'update') . ' AND '
			. $db->quoteName('enabled') . ' = 1'
		)->loadResult();

		$this->assertSame(
			$expected === 'skipped' ? null : '6.2.0', $config->get('core.lastAutoUpdateVersion'), 'selected'
		);
		$this->assertSame(
			match ($expected)
			{
				'email' => [$cms . 'update_found'],
				'update' => [$cms . 'update_will_install'],
				default => [],
			},
			$templates
		);
		$this->assertSame($expected === 'update' ? 1 : 0, $tasks, 'update task');
	}
}
