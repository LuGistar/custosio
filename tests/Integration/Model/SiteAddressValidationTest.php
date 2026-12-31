<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * A site's address is checked as entered, before it is tidied up.
 */
class SiteAddressValidationTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	protected function setUp(): void
	{
		parent::setUp();

		$this->loginAs((int) $this->makeAccessUser('super')->getId());
	}

	protected function tearDown(): void
	{
		parent::tearDown();

		$this->purgeCommittedAccessFixtures();
	}

	public static function refusedProvider(): array
	{
		return array_map(
			fn(string $url) => [$url],
			[
				'javascript:alert(1)', 'mailto:someone@example.test', 'data:text/html,x', 'ftp://example.test',
				'file:///etc/passwd', 'http://', 'http:/example.test', 'https://exa mple.test', 'https://alert(1)',
				'https://example.test:port', 'https://[nonsense]/api', 'foo:bar',
			]
		);
	}

	public static function acceptedProvider(): array
	{
		return array_map(
			fn(string $url) => [$url],
			[
				'https://www.example.test', 'HTTP://example.test/sub/api', 'example.test/index.php/panopticon_api',
				'localhost:8080', '192.0.2.10/api', 'http://[2001:db8::1]:8080/api', '//example.test',
				'https://bücher.example.test/wp-json', 'https://user@example.test/api',
				'https://example.test/?/panopticon_api', 'https://my_host.example.test./a path',
			]
		);
	}

	#[DataProvider('refusedProvider')]
	public function testSomethingElseThanAWebAddressIsRefused(string $url): void
	{
		$before = $this->countSites();

		try
		{
			$this->container->mvcFactory->makeTempModel('Site')
				->applyApiPayload(['name' => 'Nonsense', 'url' => $url], true);
			$this->fail('The address must be refused');
		}
		catch (RuntimeException $e)
		{
			$this->assertSame(
				$this->container->language->text('PANOPTICON_SITES_ERR_URL_INVALID'), $e->getMessage()
			);
		}

		$this->assertSame($before, $this->countSites());
	}

	#[DataProvider('acceptedProvider')]
	public function testWebAddressesAreAccepted(string $url): void
	{
		$this->assertTrue(Site::isAcceptableUrl($url));
	}

	public function testChangingAnExistingSiteToSomethingElseIsRefused(): void
	{
		$site = $this->makeAccessSite(null);
		$url  = $site->url;

		try
		{
			$site->applyApiPayload(['url' => 'javascript:alert(1)'], false);
			$this->fail('The address must be refused');
		}
		catch (RuntimeException)
		{
			$this->assertSame($url, $this->storedUrl((int) $site->getId()));
		}
	}

	/**
	 * Records stored before the check existed are saved by background tasks and must keep working.
	 */
	public function testAnUnchangedStoredAddressDoesNotBlockSaving(): void
	{
		$site = $this->makeAccessSite(null);
		$db   = $this->container->db;
		$db->setQuery(
			'UPDATE ' . $db->quoteName('#__sites') . ' SET url = ' . $db->quote('http://old(1)/api')
			. ' WHERE id = ' . (int) $site->getId()
		)->execute();

		$site = $this->container->mvcFactory->makeTempModel('Site')->findOrFail((int) $site->getId());
		$site->save(['name' => 'Renamed']);

		$this->assertSame('http://old(1)/api', $this->storedUrl((int) $site->getId()));
	}

	/** An accepted address, and what is stored for it. */
	public static function storedProvider(): array
	{
		$cases = [
			'https://www.example.test'               => 'https://www.example.test/api',
			'HTTP://example.test/sub/api'            => 'http://example.test/sub/api',
			'example.test/index.php/panopticon_api'  => 'http://example.test/index.php/panopticon_api',
			'localhost:8080'                         => 'http://localhost:8080/api',
			'192.0.2.10/api'                         => 'http://192.0.2.10/api',
			'http://[2001:db8::1]:8080/api'          => 'http://[2001:db8::1]:8080/api',
			'//example.test'                         => 'http://example.test/api',
			'https://bücher.example.test/wp-json'    => 'https://bücher.example.test/wp-json/api',
			'https://user@example.test/api'          => 'https://user@example.test/api',
			'https://example.test/?/panopticon_api'  => 'https://example.test/index.php/panopticon_api',
			'https://my_host.example.test./a path'   => 'https://my_host.example.test./a path/api',
		];

		return array_map(null, array_keys($cases), array_values($cases));
	}

	#[DataProvider('storedProvider')]
	public function testAnAcceptedAddressIsStored(string $url, string $expected): void
	{
		$name = 'Access site ' . bin2hex(random_bytes(4));

		$this->container->mvcFactory->makeTempModel('Site')
			->applyApiPayload(['name' => $name, 'url' => $url], true);

		$db = $this->container->db;

		$this->assertSame(
			$expected,
			$db->setQuery('SELECT url FROM ' . $db->quoteName('#__sites') . ' WHERE name = ' . $db->quote($name))
				->loadResult()
		);
	}

	private function storedUrl(int $id): string
	{
		$db = $this->container->db;

		return (string) $db->setQuery('SELECT url FROM ' . $db->quoteName('#__sites') . ' WHERE id = ' . $id)
			->loadResult();
	}

	private function countSites(): int
	{
		$db = $this->container->db;

		return (int) $db->setQuery('SELECT COUNT(*) FROM ' . $db->quoteName('#__sites'))->loadResult();
	}
}
