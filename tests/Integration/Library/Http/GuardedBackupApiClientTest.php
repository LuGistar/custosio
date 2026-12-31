<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Http;

defined('AKEEBA') || die;

use Akeeba\BackupJsonApi\Options;
use Akeeba\Panopticon\Library\Http\GuardedBackupApiClient;
use Akeeba\Panopticon\Library\Security\ForbiddenHostException;
use Akeeba\Panopticon\Library\Security\ForbiddenIpRanges;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use GuzzleHttp\Exception\ConnectException;
use Akeeba\BackupJsonApi\Exception\UnsafeRedirect;
use Akeeba\Panopticon\Container;
use Akeeba\Panopticon\Library\Http\HttpFactory;
use Composer\CaBundle\CaBundle;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

class GuardedBackupApiClientTest extends AbstractIntegrationTestCase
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

	public function testForbiddenHostIsRefused(): void
	{
		$this->expectException(ForbiddenHostException::class);

		$this->client('http://169.254.169.254')->doQuery('getVersion');
	}

	public function testUnresolvableHostIsAConnectionError(): void
	{
		$this->seed('gone.invalid', []);

		$this->expectException(\Akeeba\BackupJsonApi\Exception\CommunicationError::class);
		$this->expectExceptionMessage('Could not resolve host: gone.invalid');

		$this->client('http://gone.invalid')->doQuery('getVersion');
	}

	public function testRequestGoesToTheCheckedAddress(): void
	{
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$port   = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
		fclose($socket);

		$router = tempnam(sys_get_temp_dir(), 'router');
		file_put_contents(
			$router,
			'<?php echo \'###{"encapsulation":1,"body":{"status":200,"data":"{\\"reached\\":true}"}}###\';'
		);
		$server = proc_open(
			[PHP_BINARY, '-S', "127.0.0.1:$port", $router],
			[1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
			$pipes
		);

		try
		{
			for ($i = 0; $i < 100 && !($probe = @stream_socket_client("tcp://127.0.0.1:$port", timeout: 1)); $i++)
			{
				usleep(50000);
			}

			$this->seed('pinned.invalid', ['127.0.0.1']);
			$client = $this->client("http://pinned.invalid:$port");
			$raw    = (new \ReflectionMethod($client, 'getRawResponse'))->invoke($client, 'GET', 'getVersion');

			$this->assertStringContainsString('reached', $raw);
		}
		finally
		{
			proc_terminate($server);
			proc_close($server);
			unlink($router);
		}
	}

	public function testRequestOptionsBodyAndCredentialAreThoseOfTheLibrary(): void
	{
		$this->seed('api.invalid', ['192.0.2.10']);
		$mock = new MockHandler([new Response(200, [], 'ok')]);

		$this->raw($this->mockedClient($mock, ['verb' => 'POST']), 'POST', ['profile' => 7]);

		$request = $mock->getLastRequest();
		$options = $mock->getLastOptions();

		$this->assertSame('POST', $request->getMethod());
		$this->assertSame('not-a-real-token', $request->getHeaderLine('X-Joomla-Token'));
		$this->assertSame('profile=7', (string) $request->getBody());
		$this->assertSame(CaBundle::getSystemCaRootBundlePath(), $options['verify']);
		$this->assertSame(300, $options['timeout']);
		$this->assertSame(5, $options['connect_timeout']);
	}

	public function testRedirectToAnotherDomainIsNotFollowed(): void
	{
		$this->seed('api.invalid', ['192.0.2.10']);
		$mock = new MockHandler([
			new Response(302, ['Location' => 'http://other.invalid/']),
			new Response(200, [], 'ok'),
		]);
		$this->seed('other.invalid', ['192.0.2.20'], keep: true);

		try
		{
			$this->raw($this->mockedClient($mock), 'GET');
			$this->fail('Expected the redirect to be refused');
		}
		catch (UnsafeRedirect)
		{
			$this->assertSame('api.invalid', $mock->getLastRequest()->getUri()->getHost());
		}
	}

	public function testTheSecretOfApiVersion2IsNeitherReportedNorLogged(): void
	{
		$this->seed('gone.invalid', []);
		$logger = new class extends \Psr\Log\AbstractLogger {
			public string $text = '';

			public function log($level, \Stringable|string $message, array $context = []): void
			{
				$this->text .= $message . "\n";
			}
		};
		$options = new Options([
			'host' => 'http://gone.invalid', 'endpoint' => 'remote.php', 'apiVersion' => 2,
			'secret' => 'SYNTHETIC-SECRET', 'logger' => $logger,
		]);

		try
		{
			(new GuardedBackupApiClient($this->container->httpFactory, $options))->doQuery('getVersion');
			$this->fail('Expected a connection error');
		}
		catch (\Akeeba\BackupJsonApi\Exception\CommunicationError $e)
		{
			for ($current = $e; $current !== null; $current = $current->getPrevious())
			{
				$this->assertStringNotContainsString('SYNTHETIC', $current->getMessage());

				if ($current instanceof ConnectException)
				{
					$this->assertStringNotContainsString('SYNTHETIC', (string) $current->getRequest()->getUri());
				}
			}

			$this->assertStringContainsString('gone.invalid', $logger->text);
			$this->assertStringNotContainsString('SYNTHETIC', $logger->text);
		}
	}

	public function testARefusedRedirectDoesNotRevealTheSecretOfApiVersion2(): void
	{
		$this->seed('api.invalid', ['192.0.2.10']);
		$this->seed('other.invalid', ['192.0.2.20'], keep: true);
		$logger = new class extends \Psr\Log\AbstractLogger {
			public string $text = '';

			public function log($level, \Stringable|string $message, array $context = []): void
			{
				$this->text .= $message . "\n";
			}
		};
		$mock   = new MockHandler([
			new Response(302, ['Location' => 'http://other.invalid/?_akeebaAuth=SYNTHETIC-SECRET']),
		]);
		$client = $this->mockedClient($mock, [
			'endpoint' => 'remote.php', 'apiVersion' => 2, 'token' => '', 'secret' => 'SYNTHETIC-SECRET',
			'logger' => $logger,
		]);

		try
		{
			$client->doQuery('getVersion');
			$this->fail('Expected the redirect to be refused');
		}
		catch (UnsafeRedirect $e)
		{
			for ($current = $e; $current !== null; $current = $current->getPrevious())
			{
				$this->assertStringNotContainsString('SYNTHETIC', $current->getMessage());
			}

			$this->assertStringContainsString('other.invalid', $logger->text);
			$this->assertStringNotContainsString('SYNTHETIC', $logger->text);
		}
	}

	private function mockedClient(MockHandler $mock, array $extra = []): GuardedBackupApiClient
	{
		$factory = new class($this->container, $mock) extends HttpFactory {
			public function __construct(Container $container, private readonly MockHandler $mock)
			{
				parent::__construct($container);
			}

			public function makeClient(
				?HandlerStack $stack = null, array $clientOptions = [], bool $cache = true, ?int $cacheTTL = null,
				bool $singleton = true
			): Client
			{
				return parent::makeClient(HandlerStack::create($this->mock), $clientOptions, false, null, false);
			}
		};

		return new GuardedBackupApiClient(
			$factory,
			new Options($extra + [
				'host' => 'http://api.invalid', 'endpoint' => 'api/index.php', 'apiVersion' => 3,
				'token' => 'not-a-real-token',
			])
		);
	}

	private function raw(GuardedBackupApiClient $client, string $verb, array $data = []): string
	{
		return (new \ReflectionMethod($client, 'getRawResponse'))->invoke($client, $verb, 'getVersion', $data);
	}

	private function client(string $host): GuardedBackupApiClient
	{
		return new GuardedBackupApiClient(
			$this->container->httpFactory,
			new Options(['host' => $host, 'secret' => 'not-a-real-secret'])
		);
	}

	private function seed(string $host, array $addresses, bool $keep = false): void
	{
		$property = new \ReflectionProperty(ForbiddenIpRanges::class, 'resolved');

		$property->setValue(null, ($keep ? $property->getValue() : []) + [$host => [time() + 3600, $addresses]]);
	}
}
