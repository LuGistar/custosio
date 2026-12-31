<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Http;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Security\ForbiddenHostException;
use Akeeba\Panopticon\Library\Security\ForbiddenIpRanges;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;

/**
 * A direct connection uses exactly the addresses which were checked.
 *
 * All host names used here are unknown to the DNS. Their addresses are seeded into the resolver cache, therefore a
 * request which reaches a server can only have done so through the addresses handed to the transport.
 */
class PinnedConnectionTest extends AbstractIntegrationTestCase
{
	private mixed $originalRanges = null;

	/** @var array<resource> */
	private array $processes = [];

	/** @var array<string> */
	private array $files = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->originalRanges = $this->container->appConfig->get('forbidden_ip_ranges', []);
		$this->container->appConfig->set('forbidden_ip_ranges', ['169.254.0.0/16']);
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

		ForbiddenIpRanges::clearResolverCache();
		$this->container->appConfig->set('forbidden_ip_ranges', $this->originalRanges);

		parent::tearDown();
	}

	public static function pinProvider(): array
	{
		return [
			'http default port'    => ['http://pinned.invalid/x', 'pinned.invalid', ['192.0.2.10'], 'pinned.invalid:80:192.0.2.10'],
			'https default port'   => ['https://pinned.invalid/', 'pinned.invalid', ['192.0.2.10'], 'pinned.invalid:443:192.0.2.10'],
			'custom port'          => ['https://pinned.invalid:8443/', 'pinned.invalid', ['192.0.2.10'], 'pinned.invalid:8443:192.0.2.10'],
			'upper case'           => ['http://PINNED.Invalid/', 'pinned.invalid', ['192.0.2.10'], 'pinned.invalid:80:192.0.2.10'],
			'IPv4 and IPv6'        => [
				'http://pinned.invalid/', 'pinned.invalid', ['192.0.2.10', '2001:db8::1'],
				'pinned.invalid:80:192.0.2.10,[2001:db8::1]',
			],
			'internationalised'    => [
				'http://bücher.invalid/', 'xn--bcher-kva.invalid', ['192.0.2.10'], 'xn--bcher-kva.invalid:80:192.0.2.10',
			],
		];
	}

	/** @dataProvider pinProvider */
	public function testCheckedAddressesArePinned(string $url, string $host, array $addresses, string $expected): void
	{
		$this->seed($host, $addresses);
		$mock = new MockHandler([new Response(200)]);

		$this->client($mock)->get($url);

		$this->assertSame([$expected], $this->pins($mock));
		$this->assertSame($host, $mock->getLastRequest()->getUri()->getHost());
	}

	public function testEveryRedirectHopIsPinnedSeparately(): void
	{
		$this->seed('one.invalid', ['192.0.2.10']);
		$this->seed('two.invalid', ['192.0.2.20']);

		$seen = [];
		$mock = new MockHandler([
			new Response(302, ['Location' => 'https://two.invalid:8443/next']),
			new Response(200),
		]);
		$stack = HandlerStack::create(
			function ($request, array $options) use ($mock, &$seen) {
				$seen[] = $this->pinsFromOptions($options);

				return $mock($request, $options);
			}
		);

		$this->container->httpFactory->makeClient(stack: $stack, cache: false, singleton: false)
			->get('http://one.invalid/');

		$this->assertSame([['one.invalid:80:192.0.2.10'], ['two.invalid:8443:192.0.2.20']], $seen);
	}

	public function testUnresolvableNameIsNotConnectedTo(): void
	{
		$this->seed('gone.invalid', []);
		$mock = new MockHandler([new Response(200)]);

		try
		{
			$this->client($mock)->get('http://gone.invalid/');
			$this->fail('Expected a connection error');
		}
		catch (ConnectException $e)
		{
			$this->assertStringContainsString('Could not resolve host: gone.invalid', $e->getMessage());
		}

		$this->assertNull($mock->getLastRequest());
	}

	public function testUnresolvableNameRejectsAnAsynchronousRequest(): void
	{
		$this->seed('gone.invalid', []);
		$mock   = new MockHandler([new Response(200)]);
		$reason = null;

		$this->client($mock)->getAsync('http://gone.invalid/')
			->then(null, function ($e) use (&$reason) { $reason = $e; })
			->wait();

		$this->assertInstanceOf(ConnectException::class, $reason);
		$this->assertNull($mock->getLastRequest());
	}

	public function testUnresolvableRedirectTargetIsNotConnectedTo(): void
	{
		$this->seed('one.invalid', ['192.0.2.10']);
		$this->seed('gone.invalid', []);
		$mock = new MockHandler([
			new Response(302, ['Location' => 'http://gone.invalid/']),
			new Response(200),
		]);

		$this->expectException(ConnectException::class);

		$this->client($mock)->get('http://one.invalid/');
	}

	public function testForbiddenAddressAmongSeveralRefusesTheRequest(): void
	{
		$this->seed('mixed.invalid', ['192.0.2.10', '169.254.1.1']);

		$this->expectException(ForbiddenHostException::class);

		$this->client(new MockHandler([new Response(200)]))->get('http://mixed.invalid/');
	}

	public function testProxiedRequestIsNeitherPinnedNorRefusedForAnUnknownName(): void
	{
		$this->seed('gone.invalid', []);
		$mock = new MockHandler([new Response(200)]);

		$this->client($mock)->get('http://gone.invalid/', ['proxy' => ['http' => 'http://192.0.2.1:3128']]);

		$this->assertSame([], $this->pins($mock));
	}

	public function testHostExcludedFromTheProxyIsPinned(): void
	{
		$this->seed('pinned.invalid', ['192.0.2.10']);
		$mock = new MockHandler([new Response(200)]);

		$this->client($mock)->get(
			'http://pinned.invalid/',
			['proxy' => ['http' => 'http://192.0.2.1:3128', 'no' => ['pinned.invalid']]]
		);

		$this->assertSame(['pinned.invalid:80:192.0.2.10'], $this->pins($mock));
	}

	public function testDisabledPolicyLeavesTheRequestUnchanged(): void
	{
		$this->container->appConfig->set('forbidden_ip_ranges', []);
		$this->seed('gone.invalid', []);
		$mock = new MockHandler([new Response(200)]);

		$this->client($mock)->get('http://gone.invalid/', ['stream' => true]);

		$this->assertSame([], $this->pins($mock));
		$this->assertTrue($mock->getLastOptions()['stream']);
	}

	public function testRealConnectionUsesThePinnedAddressAndFallsBack(): void
	{
		$port = $this->startServer('127.0.0.1', 'A');
		// Nothing listens on 127.0.0.2
		$this->seed('pinned.invalid', ['127.0.0.2', '127.0.0.1']);

		$client = $this->container->httpFactory->makeClient(cache: false, singleton: false);

		$this->assertSame('A', (string) $client->get("http://pinned.invalid:$port/")->getBody());
		$this->assertSame('A', (string) $client->get("http://PINNED.invalid:$port/", ['stream' => true])->getBody());
	}

	public function testRealConnectionWithTrailingDotAndInternationalisedName(): void
	{
		$port = $this->startServer('127.0.0.1', 'A');
		$this->seed('pinned.invalid.', ['127.0.0.1']);
		$this->seed('xn--bcher-kva.invalid', ['127.0.0.1']);

		$client = $this->container->httpFactory->makeClient(cache: false, singleton: false);

		$this->assertSame('A', (string) $client->get("http://pinned.invalid.:$port/")->getBody());
		$this->assertSame('A', (string) $client->get("http://bücher.invalid:$port/")->getBody());
	}

	public function testRealConnectionOverIPv6(): void
	{
		$port = $this->startServer('[::1]', 'six');
		$this->seed('pinned.invalid', ['::1']);

		$client = $this->container->httpFactory->makeClient(cache: false, singleton: false);

		$this->assertSame('six', (string) $client->get("http://pinned.invalid:$port/")->getBody());
	}

	public function testALaterAddressReplacesTheEarlierPin(): void
	{
		$port = $this->startServer('127.0.0.1', 'A');
		$this->startServer('127.0.0.2', 'B', $port);

		$client = $this->container->httpFactory->makeClient(cache: false, singleton: false);

		$this->seed('pinned.invalid', ['127.0.0.1']);
		$this->assertSame('A', (string) $client->get("http://pinned.invalid:$port/")->getBody());

		$this->seed('pinned.invalid', ['127.0.0.2']);
		$this->assertSame('B', (string) $client->get("http://pinned.invalid:$port/")->getBody());
	}

	public function testCertificateIsFetchedFromThePinnedAddressUsingTheHostName(): void
	{
		$default = $this->makeCertificate('default.invalid');
		$wanted  = $this->makeCertificate('pinned.invalid');
		$port    = $this->startTlsServer($default, ['pinned.invalid' => $wanted]);
		$this->seed('pinned.invalid', ['127.0.0.2', '127.0.0.1']);

		/** @var \Akeeba\Panopticon\Model\Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->setFieldValue('url', "https://pinned.invalid:$port/api");

		$this->assertSame(['pinned.invalid'], $site->getCertificateInformation()?->commonName);
	}

	public function testUnresolvableErrorCarriesNoQueryOrCredentials(): void
	{
		$this->seed('gone.invalid', []);

		try
		{
			$this->client(new MockHandler([new Response(200)]))->post(
				(new Uri('http://gone.invalid/index.php?_akeebaAuth=SYNTHETIC-SECRET'))->withUserInfo('someone', 'pa55-word'),
				['headers' => ['X-Akeeba-Auth' => 'SYNTHETIC-TOKEN'], 'body' => 'secret=SYNTHETIC-BODY']
			);
			$this->fail('Expected a connection error');
		}
		catch (ConnectException $e)
		{
			$request = $e->getRequest();
			$exposed = $e->getMessage() . ' ' . $request->getUri() . ' ' . json_encode($request->getHeaders())
				. ' ' . $request->getBody();

			foreach (['SYNTHETIC', 'pa55-word'] as $secret)
			{
				$this->assertStringNotContainsString($secret, $exposed);
			}

			$this->assertStringContainsString('gone.invalid', $e->getMessage());
		}
	}

	public function testACallerCannotRedirectTheConnection(): void
	{
		$this->seed('pinned.invalid', ['192.0.2.10']);
		$mock = new MockHandler([new Response(200)]);

		$this->client($mock)->get(
			'http://pinned.invalid/', ['curl' => [CURLOPT_CONNECT_TO => ['pinned.invalid:80:169.254.1.1:80']]]
		);

		$this->assertArrayNotHasKey(CURLOPT_CONNECT_TO, $mock->getLastOptions()['curl']);
	}

	public function testAnEarlierPinIsRemovedWhenTheNextRequestIsNotPinned(): void
	{
		$this->seed('earlier.invalid', ['192.0.2.10']);
		$mock   = new MockHandler([new Response(200), new Response(200), new Response(200)]);
		$client = $this->client($mock);

		$client->get('http://earlier.invalid/');
		$client->get('http://earlier.invalid/', ['proxy' => ['http' => 'http://192.0.2.1:3128']]);
		$this->assertSame(['-earlier.invalid:80'], $this->pins($mock));

		$this->container->appConfig->set('forbidden_ip_ranges', []);
		$client->get('http://earlier.invalid/');
		$this->assertSame(['-earlier.invalid:80'], $this->pins($mock));
	}

	public function testAnEarlierPinOfTheProxyNameIsRemoved(): void
	{
		$this->seed('proxy.invalid', ['192.0.2.10']);
		$mock   = new MockHandler([new Response(200), new Response(200)]);
		$client = $this->client($mock);

		$client->get('http://proxy.invalid:3128/');
		$client->get('http://elsewhere.invalid/', ['proxy' => 'http://proxy.invalid:3128']);

		$this->assertSame(['-proxy.invalid:3128'], $this->pins($mock));
	}

	public function testRequestsWithoutAnEarlierPinAreUntouched(): void
	{
		$this->container->appConfig->set('forbidden_ip_ranges', []);
		$mock = new MockHandler([new Response(200)]);

		$this->client($mock)->get('http://never-pinned.invalid/', ['stream' => true]);

		$this->assertTrue($mock->getLastOptions()['stream']);
		$this->assertArrayNotHasKey('curl', $mock->getLastOptions());
	}

	public static function socksProvider(): array
	{
		// Whether the client resolves the name itself
		return [['socks4', true], ['socks5', true], ['SOCKS5', true], ['socks4a', false], ['socks5h', false]];
	}

	/** @dataProvider socksProvider */
	public function testSocksProxyWithLocalResolutionIsPinned(string $scheme, bool $local): void
	{
		$this->seed('socks.invalid', ['192.0.2.10']);
		$mock = new MockHandler([new Response(200)]);

		$this->client($mock)->get('http://socks.invalid/', ['proxy' => "$scheme://192.0.2.1:1080"]);

		$this->assertSame($local ? ['socks.invalid:80:192.0.2.10'] : [], array_values(
			array_filter($this->pins($mock), fn(string $pin) => $pin[0] !== '-')
		));
	}

	public function testSocksProxyIsAskedForTheCheckedAddress(): void
	{
		$port   = $this->freePort('127.0.0.1');
		$script = tempnam(sys_get_temp_dir(), 'socks');
		file_put_contents(
			$script,
			'<?php $s = stream_socket_server("tcp://127.0.0.1:' . $port . '"); echo "ready\n";'
			. ' $c = stream_socket_accept($s, 30); $hello = fread($c, 2); fread($c, ord($hello[1])); fwrite($c, "\5\0");'
			. ' $head = fread($c, 4); echo ord($head[3]) === 1 ? inet_ntop(fread($c, 4)) : "by name", "\n";'
			. ' fwrite($c, "\5\1\0\1\0\0\0\0\0\0"); fclose($c);'
		);
		$this->files[]     = $script;
		$this->processes[] = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w']], $pipes);
		$this->assertSame("ready\n", fgets($pipes[1]));
		$this->seed('socks.invalid', ['192.0.2.77']);

		try
		{
			$this->container->httpFactory->makeClient(cache: false, singleton: false)
				->get('http://socks.invalid/', ['proxy' => "socks5://127.0.0.1:$port", 'timeout' => 5]);
		}
		catch (\GuzzleHttp\Exception\GuzzleException)
		{
			// The test proxy refuses the connection after noting what it was asked for.
		}

		$this->assertSame("192.0.2.77\n", fgets($pipes[1]));
	}

	public function testCertificateNameHasNoTrailingDot(): void
	{
		$port = $this->startTlsServer(
			$this->makeCertificate('default.invalid'), ['pinned.invalid' => $this->makeCertificate('pinned.invalid')]
		);
		$this->seed('pinned.invalid.', ['127.0.0.1']);

		/** @var \Akeeba\Panopticon\Model\Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->setFieldValue('url', "https://pinned.invalid.:$port/api");

		$this->assertSame(['pinned.invalid'], $site->getCertificateInformation()?->commonName);
	}

	private function client(MockHandler $mock): \GuzzleHttp\Client
	{
		return $this->container->httpFactory->makeClient(
			stack: HandlerStack::create($mock), cache: false, singleton: false
		);
	}

	private function seed(string $host, array $addresses): void
	{
		$property = new \ReflectionProperty(ForbiddenIpRanges::class, 'resolved');
		$cache    = $property->getValue();

		$cache[$host] = [time() + 3600, $addresses];
		$property->setValue(null, $cache);
	}

	/** @return array<string>  The pins handed to the transport, without the expiry marker. */
	private function pins(MockHandler $mock): array
	{
		return $this->pinsFromOptions($mock->getLastOptions());
	}

	private function pinsFromOptions(array $options): array
	{
		return $options['curl'][CURLOPT_RESOLVE] ?? [];
	}

	private function freePort(string $address): int
	{
		$socket = stream_socket_server("tcp://$address:0");
		$port   = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
		fclose($socket);

		return $port;
	}

	private function startServer(string $address, string $body, ?int $port = null): int
	{
		$port   ??= $this->freePort($address);
		$router = tempnam(sys_get_temp_dir(), 'router');
		file_put_contents($router, "<?php echo '$body';");
		$this->files[] = $router;

		$this->processes[] = proc_open(
			[PHP_BINARY, '-S', "$address:$port", $router],
			[1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
			$pipes
		);

		for ($i = 0; $i < 100; $i++)
		{
			if ($socket = @stream_socket_client("tcp://$address:$port", timeout: 1))
			{
				fclose($socket);

				return $port;
			}

			usleep(50000);
		}

		$this->fail("The test server on $address:$port did not start");
	}

	private function makeCertificate(string $name): string
	{
		$key  = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr  = openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']);
		$cert = openssl_csr_sign($csr, null, $key, 2, ['digest_alg' => 'sha256']);
		openssl_x509_export($cert, $certPem);
		openssl_pkey_export($key, $keyPem);

		$file = tempnam(sys_get_temp_dir(), 'cert');
		file_put_contents($file, $certPem . $keyPem);
		$this->files[] = $file;

		return $file;
	}

	private function startTlsServer(string $default, array $sni): int
	{
		$port   = $this->freePort('127.0.0.1');
		$script = tempnam(sys_get_temp_dir(), 'tls');
		file_put_contents(
			$script,
			'<?php $s = stream_socket_server("tls://127.0.0.1:' . $port . '", $n, $e, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,'
			. ' stream_context_create(["ssl" => ' . var_export(['local_cert' => $default, 'SNI_server_certs' => $sni], true)
			. ']));'
			. ' echo "ready\n"; while (true) { $c = @stream_socket_accept($s, 30); if ($c) { fclose($c); } }'
		);
		$this->files[] = $script;

		$this->processes[] = proc_open(
			[PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes
		);
		$this->assertSame("ready\n", fgets($pipes[1]));

		return $port;
	}
}
