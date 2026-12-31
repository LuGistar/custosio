<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Http;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\SiteConnection\RedirectedToAnotherAddress;
use Akeeba\Panopticon\Library\Security\ForbiddenIpRanges;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Utils;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/**
 * Requests which identify the caller are only followed within the address they were sent to.
 */
class RedirectOriginTest extends AbstractIntegrationTestCase
{
	private mixed $originalRanges = null;

	/** @var array<resource> */
	private array $processes = [];

	/** @var array<string> */
	private array $files = [];

	/** @var array<RequestInterface> */
	private array $sent = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->originalRanges = $this->container->appConfig->get('forbidden_ip_ranges', []);
		$this->container->appConfig->set('forbidden_ip_ranges', []);
		ForbiddenIpRanges::clearResolverCache();
	}

	protected function tearDown(): void
	{
		foreach ($this->processes as $process)
		{
			proc_terminate($process);
			proc_close($process);
		}

		foreach ($this->files as $file)
		{
			@unlink($file);
		}

		$this->container->appConfig->set('forbidden_ip_ranges', $this->originalRanges);

		parent::tearDown();
	}

	public static function otherAddressProvider(): array
	{
		return [
			'another host'   => ['https://site.invalid/api', 'https://other.invalid/api'],
			'www added'      => ['https://site.invalid/api', 'https://www.site.invalid/api'],
			'www removed'    => ['https://www.site.invalid/api', 'https://site.invalid/api'],
			'another port'   => ['https://site.invalid/api', 'https://site.invalid:8443/api'],
			'to plain HTTP'  => ['https://site.invalid/api', 'http://site.invalid/api'],
			'to encrypted'   => ['http://site.invalid/api', 'https://site.invalid/api'],
		];
	}

	public static function credentialProvider(): array
	{
		return [
			'Joomla token'     => [['headers' => ['X-Joomla-Token' => 'SYNTHETIC']]],
			'connector token'  => [['headers' => ['X-Panopticon-Token' => 'SYNTHETIC']]],
			'backup secret'    => [['headers' => ['X-Akeeba-Auth' => 'SYNTHETIC']]],
			'basic'            => [['auth' => ['someone', 'SYNTHETIC']]],
			'request body'     => [['form_params' => ['password' => 'SYNTHETIC']]],
			'query secret'     => [['query' => ['_akeebaAuth' => 'SYNTHETIC']]],
		];
	}

	#[DataProvider('otherAddressProvider')]
	public function testRedirectToAnotherAddressIsNotFollowed(string $from, string $to): void
	{
		$client = $this->client([new Response(302, ['Location' => $to]), new Response(200)]);

		try
		{
			$client->get($from, ['headers' => ['X-Joomla-Token' => 'SYNTHETIC']]);
			$this->fail('Expected the redirect to be refused');
		}
		catch (RedirectedToAnotherAddress $e)
		{
			$this->assertStringNotContainsString('SYNTHETIC', $e->getMessage());
			$this->assertStringContainsString((string) parse_url($to, PHP_URL_HOST), $e->getMessage());
		}

		$this->assertCount(1, $this->sent);
	}

	#[DataProvider('credentialProvider')]
	public function testEveryKindOfCredentialStaysAtItsAddress(array $options): void
	{
		$client = $this->client([new Response(307, ['Location' => 'https://other.invalid/']), new Response(200)]);

		$this->expectException(RedirectedToAnotherAddress::class);

		try
		{
			$client->post('https://site.invalid/', $options);
		}
		finally
		{
			$this->assertCount(1, $this->sent);
		}
	}

	public function testALaterHopToAnotherAddressIsNotFollowed(): void
	{
		$client = $this->client(
			[
				new Response(302, ['Location' => 'https://site.invalid/next']),
				new Response(302, ['Location' => 'https://other.invalid/']),
				new Response(302, ['Location' => 'https://site.invalid/back']),
				new Response(200),
			]
		);

		try
		{
			$client->get('https://site.invalid/', ['headers' => ['X-Joomla-Token' => 'SYNTHETIC']]);
			$this->fail('Expected the redirect to be refused');
		}
		catch (RedirectedToAnotherAddress)
		{
		}

		$this->assertSame(
			['https://site.invalid/', 'https://site.invalid/next'],
			array_map(fn(RequestInterface $r) => (string) $r->getUri(), $this->sent)
		);
	}

	public function testRedirectWithinTheAddressKeepsTheHeaders(): void
	{
		$client = $this->client([new Response(302, ['Location' => '/next']), new Response(200)]);

		$client->get('https://site.invalid/', ['headers' => ['X-Joomla-Token' => 'SYNTHETIC']]);

		$this->assertCount(2, $this->sent);
		$this->assertSame('SYNTHETIC', $this->sent[1]->getHeaderLine('X-Joomla-Token'));
	}

	public function testAnonymousRequestsFollowAnyRedirect(): void
	{
		$client = $this->client([new Response(301, ['Location' => 'https://other.invalid/']), new Response(200)]);

		$this->assertSame(200, $client->get('http://site.invalid/?page=1')->getStatusCode());
		$this->assertCount(2, $this->sent);
	}

	public function testAProbeMayInsistOnTheSameAddress(): void
	{
		$client = $this->client([new Response(301, ['Location' => 'https://other.invalid/']), new Response(200)]);

		$this->expectException(RedirectedToAnotherAddress::class);

		$client->get('https://site.invalid/', ['panopticon_same_address' => true]);
	}

	public function testConcurrentRequestsAreJudgedSeparately(): void
	{
		$client = $this->client([new Response(200), new Response(200)]);

		$results = Utils::settle(
			[
				$client->getAsync('https://one.invalid/', ['headers' => ['X-Joomla-Token' => 'SYNTHETIC']]),
				$client->getAsync('https://two.invalid/', ['headers' => ['X-Joomla-Token' => 'SYNTHETIC']]),
			]
		)->wait();

		$this->assertSame(['fulfilled', 'fulfilled'], array_column($results, 'state'));
	}

	public function testRealRedirectToAnotherServerSendsItNothing(): void
	{
		$log    = tempnam(sys_get_temp_dir(), 'received');
		$this->files[] = $log;
		$target = $this->startServer(
			"<?php file_put_contents('$log', json_encode(getallheaders()) . PHP_EOL, FILE_APPEND); echo 'B';"
		);
		$origin = $this->startServer(
			"<?php header('Location: http://127.0.0.1:$target/', true, 302);"
		);
		$client = $this->container->httpFactory->makeClient(cache: false, singleton: false);

		// Anonymous requests reach the other server: the fixture does record what arrives there.
		$this->assertSame('B', (string) $client->get("http://127.0.0.1:$origin/")->getBody());
		$this->assertCount(1, file($log));

		try
		{
			$client->get(
				"http://127.0.0.1:$origin/",
				['headers' => ['X-Joomla-Token' => 'SYNTHETIC', 'X-Panopticon-Token' => 'SYNTHETIC']]
			);
			$this->fail('Expected the redirect to be refused');
		}
		catch (RedirectedToAnotherAddress)
		{
		}

		$this->assertCount(1, file($log));
		$this->assertStringNotContainsString('SYNTHETIC', file_get_contents($log));
	}

	private function client(array $responses): \GuzzleHttp\Client
	{
		$mock  = new MockHandler($responses);
		$stack = HandlerStack::create(
			function (RequestInterface $request, array $options) use ($mock) {
				$this->sent[] = $request;

				return $mock($request, $options);
			}
		);

		return $this->container->httpFactory->makeClient(stack: $stack, cache: false, singleton: false);
	}

	private function startServer(string $script): int
	{
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$port   = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
		fclose($socket);

		$router = tempnam(sys_get_temp_dir(), 'router');
		file_put_contents($router, $script);
		$this->files[] = $router;

		$this->processes[] = proc_open(
			[PHP_BINARY, '-S', "127.0.0.1:$port", $router],
			[1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
			$pipes
		);

		for ($i = 0; $i < 100; $i++)
		{
			if ($connection = @stream_socket_client("tcp://127.0.0.1:$port", timeout: 1))
			{
				fclose($connection);

				return $port;
			}

			usleep(50000);
		}

		$this->fail('The test server did not start');
	}
}
