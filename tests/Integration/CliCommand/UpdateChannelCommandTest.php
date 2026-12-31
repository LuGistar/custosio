<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\CliCommand;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\Attribute\ConfigAssertion;
use Akeeba\Panopticon\CliCommand\ConfigSet;
use Akeeba\Panopticon\CliCommand\SelfUpdateCleanup;
use Akeeba\Panopticon\CliCommand\SelfUpdateNotify;
use Akeeba\Panopticon\CliCommand\SelfUpdateRun;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\SelfupdateHarnessTrait;
use Akeeba\Panopticon\Tests\Integration\UpdateChannelHarnessTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The update channel on the command line.
 */
class UpdateChannelCommandTest extends AbstractIntegrationTestCase
{
	use SelfupdateHarnessTrait;
	use UpdateChannelHarnessTrait;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpSelfupdate();
		$this->setUpChannel();
		$this->configureFeed();
	}

	protected function tearDown(): void
	{
		$this->tearDownChannel();
		$this->tearDownSelfupdate();

		parent::tearDown();
	}

	/** @return array{int, string} */
	private function runCommand(Command $command, array $input = []): array
	{
		$application = new Application('Akeeba Panopticon CLI', 'test');
		$application->setAutoExit(false);
		$application->add($command);

		$tester   = new CommandTester($application->find($command->getName()));
		$exitCode = $tester->execute($input, ['interactive' => false]);

		return [$exitCode, $tester->getDisplay()];
	}

	public function testRcConfigSetKeepsValuePrivate(): void
	{
		$command = new #[ConfigAssertion(false)] class extends ConfigSet {};
		$command->setName('config:set');

		[$code, $output] = $this->runCommand($command, ['key' => 'update_channel', 'value' => 'beta']);

		$this->assertSame(Command::SUCCESS, $code);
		$this->assertStringNotContainsString('beta', $output);
	}

	public static function values(): array
	{
		return [
			'Beta'   => ['Beta', 'beta'],
			'STABLE' => [' STABLE ', 'stable'],
			'off'    => ['off', 'off'],
			'false'  => ['false', 'off'],
			'FALSE'  => ['FALSE', 'off'],
			'empty'  => ['', ''],
			'true'   => ['true', null],
			'aus'    => ['aus', null],
		];
	}

	#[DataProvider('values')]
	public function testConfigSetNormalisesOrRejectsTheValue(string $value, ?string $stored): void
	{
		$this->setChannel('stable');

		/**
		 * The assertion reloads the test environment's .env files, which makes the configuration read-only again.
		 */
		$command = new #[ConfigAssertion(false)] class extends ConfigSet {};
		$command->setName('config:set');

		[$exitCode, $display] = $this->runCommand($command, ['key' => 'update_channel', 'value' => $value]);

		$this->assertSame($stored === null ? Command::FAILURE : Command::SUCCESS, $exitCode, $display);
		$this->assertSame($stored ?? 'stable', $this->channelSetting());
	}

	public function testRunRequestsNothingWhenOff(): void
	{
		$this->setChannel('off');

		foreach ([[], ['--force' => true]] as $input)
		{
			[$exitCode, $display] = $this->runCommand(new SelfUpdateRun(), $input);

			$this->assertSame(Command::FAILURE, $exitCode);
			$this->assertStringContainsString('switched off', $display);
		}

		$this->assertCount(0, $this->history);
	}

	public function testNotifyRequestsNothingWhenOff(): void
	{
		$this->setChannel('off');

		[$exitCode] = $this->runCommand(new SelfUpdateNotify());

		$this->assertSame(Command::SUCCESS, $exitCode);
		$this->assertCount(0, $this->history);
	}

	public function testCleanupStillRunsWhenOff(): void
	{
		$this->setChannel('off');

		// The clean-up reads the schema definition of the real installation.
		unset($this->container['basePath']);
		$this->container['basePath'] = APATH_ROOT;

		[$exitCode, $display] = $this->runCommand(new SelfUpdateCleanup());

		$this->assertSame(Command::SUCCESS, $exitCode);
		$this->assertStringContainsString('clean-up is now complete', $display);
		$this->assertCount(0, $this->history);
	}
}
