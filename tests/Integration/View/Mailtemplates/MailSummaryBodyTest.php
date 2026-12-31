<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Mailtemplates;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\ExtensionsUpdate;
use Akeeba\Panopticon\Task\PluginsUpdate;
use Akeeba\Panopticon\Task\UpdateSummaryEmail;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;

/**
 * The rendered report bodies of the emails: data reported by a site is escaped in the HTML body, and left as it is in
 * the plain-text body.
 */
class MailSummaryBodyTest extends AbstractIntegrationTestCase
{
	public static function languages(): array
	{
		return ['generic' => ['en-GB'], 'German override' => ['de-DE']];
	}

	#[DataProvider('languages')]
	public function testScheduledSummary(string $language): void
	{
		$task = new UpdateSummaryEmail($this->container);
		$item = fn(string $authorUrl): array => [
			'id' => '<x9>', 'type' => 'component', 'name' => 'Name & Co', 'author' => 'Author & Sons',
			'author_url' => $authorUrl, 'current' => '1.0', 'new' => '2.0', 'security' => null,
		];
		$values = [
			'site'                   => $this->makeSite('<x9>'),
			'coreUpdate'             => (object) ['current' => '<x9>', 'latest' => '<x9>'],
			'reportCoreUpdates'      => true,
			'reportExtensionUpdates' => true,
			'extensionUpdates'       => [
				$item('javascript:alert(1)'), $item('data:text/html,x'), $item('www.example.org'),
				$item('https://example.org/?a=1&b=2'),
			],
		];

		foreach ($values as $property => $value)
		{
			(new ReflectionProperty($task, $property))->setValue($task, $value);
		}

		[$html, $text] = (new ReflectionMethod($task, 'getRenderedResultsForEmail'))->invoke($task, $language);

		$this->assertStringNotContainsString('<x9', $html);
		$this->assertStringNotContainsString('href="javascript', $html);
		$this->assertStringNotContainsString('href="data', $html);
		$this->assertStringContainsString('href="http://www.example.org"', $html);
		$this->assertStringContainsString('href="https://example.org/?a=1&amp;b=2"', $html);
		$this->assertSame(2, substr_count($html, '<a '));
		$this->assertStringContainsString('Name & Co', $text);
		$this->assertStringContainsString('Author & Sons', $text);
		$this->assertStringNotContainsString('&amp;', $text);

		// The core update branch without an available update prints the installed version
		(new ReflectionProperty($task, 'coreUpdate'))->setValue($task, null);
		[$html] = (new ReflectionMethod($task, 'getRenderedResultsForEmail'))->invoke($task, $language);
		$this->assertStringNotContainsString('<x9', $html);
	}

	public static function updateResults(): array
	{
		return [
			'extensions'        => [ExtensionsUpdate::class, 'en-GB', 'component'],
			'extensions German' => [ExtensionsUpdate::class, 'de-DE', 'component'],
			'plugins'           => [PluginsUpdate::class, 'en-GB', 'plugin'],
		];
	}

	#[DataProvider('updateResults')]
	public function testUpdateResults(string $class, string $language, string $type): void
	{
		$task   = new $class($this->container);
		$result = fn(string $status, string $type): array => [
			'type' => $type, 'name' => 'Name & Co', 'status' => $status,
			'messages' => [['type' => 'info', 'message' => 'one & "two"']],
			'oldVersion' => '1 & 0', 'newVersion' => '2 & 0',
		];

		[$html, $text] = (new ReflectionMethod($task, 'getRenderedResultsForEmail'))->invoke(
			$task, $language,
			[$result('success', $type), $result('error', $type), $result('success', '<x9>')],
			$this->makeSite('Site & <x9>')
		);

		$this->assertStringNotContainsStringIgnoringCase('<x9', $html);
		$this->assertStringContainsString('one &amp; &quot;two&quot;', $html);
		$this->assertStringContainsString('one & "two"', $text);
		// The German override does not print version numbers
		if ($language === 'en-GB')
		{
			$this->assertStringContainsString('1 & 0', $text);
		}

		$this->assertStringContainsString('Site & <x9>', $text);
		$this->assertStringNotContainsString('&amp;', $text);
		$this->assertStringNotContainsString('&quot;', $text);
	}

	private function makeSite(string $name): Site
	{
		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->bind(
			[
				'id'     => 1,
				'name'   => $name,
				'url'    => 'https://www.example.invalid/api',
				'config' => json_encode(['cmsType' => 'joomla', 'core' => ['current' => ['version' => '<x9>']]]),
			]
		);

		return $site;
	}
}
