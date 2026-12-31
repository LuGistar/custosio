<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\SoftwareVersions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use Akeeba\Panopticon\Library\Cache\CacheFactory;
use Akeeba\Panopticon\Library\Http\HttpFactory;
use Akeeba\Panopticon\Library\SoftwareVersions\PhpVersion;
use Akeeba\Panopticon\Library\SoftwareVersions\WordPressVersion;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * B28: the dashboard must not fail with HTTP 500 when endoflife.date cannot be reached or returns garbage.
 *
 * Everything is injected (cache, HTTP client, logger), so the tests are deterministic and need no network.
 */
class EolDataUnavailableTest extends AbstractUnitTestCase
{
	private int $requests = 0;

	/** @var string[] */
	private array $logged = [];

	public static function failureProvider(): array
	{
		return [
			'connection error (cURL error 6)' => [
				static fn() => throw new ConnectException(
					'cURL error 6: Could not resolve host: endoflife.date', new Request('GET', 'https://endoflife.date/')
				),
			],
			'HTTP 500'                        => [static fn() => new Response(500, [], 'Internal Server Error')],
			'HTTP 404'                        => [static fn() => new Response(404, [], 'Not found')],
			'broken JSON'                     => [static fn() => new Response(200, [], '{"cycle": [')],
			'JSON of the wrong type'          => [static fn() => new Response(200, [], '"hello"')],
			'empty body'                      => [static fn() => new Response(200, [], '')],
			'item without a cycle'            => [static fn() => new Response(200, [], '[{"foo": 1}]')],
			'item with an invalid date'       => [
				static fn() => new Response(
					200, [], '[{"cycle":"8.3","support":"nope","eol":"nope","releaseDate":"nope","latest":"8.3.1"}]'
				),
			],
		];
	}

	#[DataProvider('failureProvider')]
	public function testPhpVersionDegradesToUnknown(Closure $handler): void
	{
		$helper = new PhpVersion($this->makeContainer(), $this->makeClient($handler));

		$this->assertSame([], $helper->getPhpEolInformation());

		$info = $helper->getVersionInformation('8.3.1');
		$this->assertTrue($info->unknown);
		$this->assertFalse($info->eol);
		$this->assertTrue($helper->isEOL('8.3.1'), 'Unknown PHP versions keep being reported as EOL by isEOL()');
		$this->assertCount(1, $this->logged, 'The failure must be logged once');
	}

	/**
	 * Regression: the site page rendered with these getters, and a TypeError (null returned from a string method) was HTTP 500.
	 */
	#[DataProvider('failureProvider')]
	public function testPhpBranchGettersReturnNullWhenDataIsUnavailable(Closure $handler): void
	{
		$helper = new PhpVersion($this->makeContainer(), $this->makeClient($handler));

		$this->assertNull($helper->getLatestBranch());
		$this->assertNull($helper->getRecommendedSupportedBranch());
		$this->assertNull($helper->getMinimumSupportedBranch());
	}

	public function testPhpBranchGettersReturnBranchesInOrder(): void
	{
		$item   = static fn(string $c) => '{"cycle":"' . $c . '","support":"2025-12-31","eol":"2027-12-31","releaseDate":"2023-11-23","latest":"' . $c . '.1"}';
		$body   = '[' . implode(',', [$item('8.5'), $item('8.4'), $item('8.3')]) . ']';
		$helper = new PhpVersion($this->makeContainer(), $this->makeClient(static fn() => new Response(200, [], $body)));

		$this->assertSame('8.5', $helper->getLatestBranch());
		$this->assertSame('8.4', $helper->getRecommendedSupportedBranch());
		$this->assertSame('8.3', $helper->getMinimumSupportedBranch());
	}

	#[DataProvider('failureProvider')]
	public function testWordPressVersionDegradesToUnknown(Closure $handler): void
	{
		$helper = new WordPressVersion($this->makeContainer(), $this->makeClient($handler));

		$this->assertSame([], $helper->getWordPressEolInformation());

		$info = $helper->getVersionInformation('6.8.1');
		$this->assertTrue($info->unknown);
		$this->assertFalse($helper->isEOL('6.8.1'));
	}

	public function testFailureIsNotRetriedOnEveryCall(): void
	{
		$helper = new PhpVersion(
			$this->makeContainer(),
			$this->makeClient(
				static fn() => throw new ConnectException('cURL error 6', new Request('GET', 'https://endoflife.date/'))
			)
		);

		$helper->getPhpEolInformation();
		$helper->getPhpEolInformation();
		$helper->getVersionInformation('8.3.1');

		$this->assertSame(1, $this->requests, 'A failed fetch must be remembered for a short time');
	}

	public function testSuccessfulResponseIsParsedAndCached(): void
	{
		$body   = '[{"cycle":"8.3","support":"2025-12-31","eol":"2027-12-31","releaseDate":"2023-11-23","latest":"8.3.9"}]';
		$helper = new PhpVersion($this->makeContainer(), $this->makeClient(static fn() => new Response(200, [], $body)));

		$data = $helper->getPhpEolInformation();
		$helper->getPhpEolInformation();

		$this->assertSame(['8.3'], array_keys($data));
		$this->assertSame('8.3.9', $data['8.3']->latestVersion);
		$this->assertFalse($helper->getVersionInformation('8.3.1')->unknown);
		$this->assertSame(1, $this->requests);
		$this->assertSame([], $this->logged);
	}

	public function testWordPressSuccessfulResponseIsParsed(): void
	{
		$body   = '[{"cycle":"6.8","releaseDate":"2025-04-15","eol":false},{"cycle":"6.0","releaseDate":"2022-05-24","eol":"2023-01-01"}]';
		$helper = new WordPressVersion($this->makeContainer(), $this->makeClient(static fn() => new Response(200, [], $body)));

		$this->assertFalse($helper->getVersionInformation('6.8.2')->unknown);
		$this->assertFalse($helper->isEOL('6.8.2'));
		$this->assertTrue($helper->isEOL('6.0.1'));
	}

	private function makeContainer(): Container
	{
		$this->requests = 0;
		$this->logged   = [];

		$cacheFactory = $this->createStub(CacheFactory::class);
		$cacheFactory->method('pool')->willReturn(new ArrayAdapter());

		$httpFactory = $this->createStub(HttpFactory::class);
		$httpFactory->method('getDefaultRequestOptions')->willReturn([]);

		$test   = $this;
		$logger = $this->createStub(LoggerInterface::class);
		$logger->method('info')->willReturnCallback(
			function ($message) use ($test) {
				$test->logged[] = (string) $message;
			}
		);

		return new Container(
			[
				'cacheFactory' => $cacheFactory,
				'httpFactory'  => $httpFactory,
				'logger'       => $logger,
			]
		);
	}

	/**
	 * A minimal HTTP client; the handler returns a response or throws, as Guzzle would.
	 */
	private function makeClient(Closure $handler): ClientInterface
	{
		$test = $this;

		return new class($handler, $test) implements ClientInterface {
			public function __construct(private Closure $handler, private EolDataUnavailableTest $test)
			{
			}

			public function get(string $uri, array $options = []): Response
			{
				return $this->send(new Request('GET', $uri), $options);
			}

			public function send(\Psr\Http\Message\RequestInterface $request, array $options = []): \Psr\Http\Message\ResponseInterface
			{
				$this->test->countRequest();

				return ($this->handler)();
			}

			public function sendAsync(\Psr\Http\Message\RequestInterface $request, array $options = []): \GuzzleHttp\Promise\PromiseInterface
			{
				throw new \LogicException('Not used');
			}

			public function request(string $method, $uri, array $options = []): \Psr\Http\Message\ResponseInterface
			{
				return $this->send(new Request($method, $uri), $options);
			}

			public function requestAsync(string $method, $uri, array $options = []): \GuzzleHttp\Promise\PromiseInterface
			{
				throw new \LogicException('Not used');
			}

			public function getConfig(?string $option = null)
			{
				return null;
			}
		};
	}

	public function countRequest(): void
	{
		$this->requests++;
	}
}
