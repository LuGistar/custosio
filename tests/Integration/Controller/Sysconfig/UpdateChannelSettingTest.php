<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Sysconfig;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sysconfig;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\UpdateChannelHarnessTrait;
use Awf\Input\Input;
use Awf\Mvc\Controller;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The update channel on the System Configuration page.
 */
class UpdateChannelSettingTest extends AbstractControllerIntegrationTestCase
{
	use UpdateChannelHarnessTrait;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpChannel();
	}

	protected function tearDown(): void
	{
		unset($this->container['selfupdateInstalledVersion']);
		$this->tearDownChannel();

		parent::tearDown();
	}

	private function loginAsSuper(): void
	{
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());
	}

	/** Calls the task directly: execute() refuses to run when the test environment uses .env configuration. */
	private function runTask(string $task, array $input = []): array
	{
		$input    = new Input($input + ['view' => 'sysconfig', 'task' => $task, 'token' => $this->csrfToken()]);
		$original = $this->container->input;

		unset($this->container['input']);
		$this->container['input'] = fn() => $input;

		$level = ob_get_level();
		ob_start();

		try
		{
			$controller = new Sysconfig($this->container);
			$controller->$task();
		}
		finally
		{
			$output = '';

			while (ob_get_level() > $level)
			{
				$output = ob_get_clean() . $output;
			}

			unset($this->container['input']);
			$this->container['input'] = fn() => $original;
		}

		return [
			'output' => $output,
			'type'   => (new \ReflectionProperty(Controller::class, 'messageType'))->getValue($controller),
		];
	}

	public static function installedVersions(): array
	{
		return ['stable' => ['3.0.0', 'STABLE'], 'beta' => ['3.0.0-beta.1', 'BETA']];
	}

	#[DataProvider('installedVersions')]
	public function testSavingThePageUnchangedKeepsTheChannelUnset(string $installed, string $default): void
	{
		$this->loginAsSuper();
		$this->container['selfupdateInstalledVersion'] = $installed;

		$language = $this->container->language;
		$template = $this->renderSetting();

		$this->assertSame(
			1,
			preg_match('#<select[^>]*name="options\[update_channel]"[^>]*>(.*?)</select>#s', $template, $select)
		);
		$this->assertSame(4, substr_count($select[1], '<option'));
		$this->assertSame(1, preg_match('#<option[^>]*value=""[^>]*selected[^>]*>([^<]*)</option>#', $select[1], $option));
		$this->assertSame(
			$language->sprintf(
				'PANOPTICON_SYSCONFIG_OPT_UPDATE_CHANNEL_DEFAULT',
				$language->text('PANOPTICON_SELFUPDATE_CHANNEL_' . $default)
			),
			html_entity_decode(trim($option[1]), ENT_QUOTES | ENT_HTML5)
		);

		$this->assertNotSame('error', $this->runTask('apply', ['options' => ['update_channel' => '']])['type']);
		$this->assertSame('', $this->channelSetting());
	}

	private function renderSetting(): string
	{
		$view = $this->container->mvcFactory->makeView('Sysconfig');
		$view->setLayout('default');

		return $view->loadAnyTemplate('Sysconfig/default_selfupdate');
	}

	public function testAValidChannelIsSaved(): void
	{
		$this->loginAsSuper();

		$this->assertNotSame('error', $this->runTask('apply', ['options' => ['update_channel' => 'beta']])['type']);
		$this->assertSame('beta', $this->channelSetting());
		$this->assertStringContainsString('beta', (string) file_get_contents($this->configFile));
	}

	public function testAnInvalidChannelIsRejected(): void
	{
		$this->loginAsSuper();

		$this->assertSame('error', $this->runTask('apply', ['options' => ['update_channel' => 'aus']])['type']);
		$this->assertSame('', $this->channelSetting());
		$this->assertSame('', (string) file_get_contents($this->configFile), 'Nothing is saved');
	}

	public static function writingTasks(): array
	{
		return ['save' => ['save'], 'apply' => ['apply']];
	}

	#[DataProvider('writingTasks')]
	public function testOnlyASuperUserCanChangeTheChannel(string $task): void
	{
		$user = $this->createUser();
		$this->loginAs((int) $user->getId());

		try
		{
			$this->dispatch(Sysconfig::class, $task, ['options' => ['update_channel' => 'beta']]);
			$this->fail('Access must be denied');
		}
		catch (AccessDenied)
		{
		}

		$this->assertSame('', $this->channelSetting());
		$this->assertSame('', (string) file_get_contents($this->configFile));
	}
}
