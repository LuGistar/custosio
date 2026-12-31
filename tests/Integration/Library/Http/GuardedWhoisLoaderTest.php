<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Http;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Security\ForbiddenIpRanges;
use Akeeba\Panopticon\Library\Whois\GuardedCurlLoader;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Iodev\Whois\Exceptions\ConnectionException;

class GuardedWhoisLoaderTest extends AbstractIntegrationTestCase
{
	private mixed $originalRanges = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->originalRanges = $this->container->appConfig->get('forbidden_ip_ranges', []);
		$this->container->appConfig->set('forbidden_ip_ranges', ['169.254.0.0/16']);
		ForbiddenIpRanges::clearResolverCache();
	}

	protected function tearDown(): void
	{
		ForbiddenIpRanges::clearResolverCache();
		$this->container->appConfig->set('forbidden_ip_ranges', $this->originalRanges);

		parent::tearDown();
	}

	public function testForbiddenServerIsNotContacted(): void
	{
		$this->expectExceptionObject(new ConnectionException('WHOIS server is not reachable'));

		(new GuardedCurlLoader($this->container))->loadText('169.254.169.254', "example.com\r\n");
	}

	public function testServerNameWithAPortIsNotContacted(): void
	{
		$this->expectExceptionObject(new ConnectionException('WHOIS server is not reachable'));

		(new GuardedCurlLoader($this->container))->loadText('127.0.0.1:8080', "example.com\r\n");
	}

	public function testQueryGoesToTheCheckedAddress(): void
	{
		// The host's own name resolves elsewhere; the checked address is another one, where the server listens.
		$name = gethostname();
		$script = tempnam(sys_get_temp_dir(), 'whois');
		file_put_contents(
			$script,
			'<?php $s = stream_socket_server("tcp://127.0.0.2:43"); echo "ready\n";'
			. ' $c = stream_socket_accept($s, 30); fgets($c); fwrite($c, "pinned answer\n"); fclose($c);'
		);
		$process = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w']], $pipes);

		try
		{
			$this->assertSame("ready\n", fgets($pipes[1]));

			$property = new \ReflectionProperty(ForbiddenIpRanges::class, 'resolved');
			$property->setValue(null, [$name => [time() + 3600, ['127.0.0.2']]]);

			$this->assertStringContainsString(
				'pinned answer', (new GuardedCurlLoader($this->container))->loadText($name, "example.com\r\n")
			);
		}
		finally
		{
			proc_terminate($process);
			proc_close($process);
			unlink($script);
		}
	}
}
