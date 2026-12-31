<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\Connector;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Connector\DownloadAddress;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;

class DownloadAddressTest extends AbstractUnitTestCase
{
	public function testAPlaceholderOrUnsafeAddressIsNotLinked(): void
	{
		foreach (['https://UPDATES.EXAMPLE/connector/', 'http://updates.example.invalid/', '', 'connector/'] as $url)
		{
			$this->assertNull(DownloadAddress::get($url), $url);
		}
	}

	public function testARealAddressIsLinked(): void
	{
		$this->assertSame('https://updates.example.invalid/c/', DownloadAddress::get('https://updates.example.invalid/c/'));
	}

	/** The pages which offer the connector, or an update, must not send users to the archived upstream project */
	public function testNoDownloadLinkPointsUpstream(): void
	{
		$root = dirname(__DIR__, 4);

		foreach ([
			'ViewTemplates/Sites/form_connection.blade.php', 'ViewTemplates/Selfupdate/default_docker.blade.php',
			'src/CliCommand/SelfUpdateRun.php', 'docker-compose.yml',
		] as $file)
		{
			$this->assertStringNotContainsString('getpanopticon/', file_get_contents("$root/$file"), $file);
		}
	}
}
