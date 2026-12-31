<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Http;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/**
 * What a server repeats of the credentials we sent is masked before anything else in the application sees it, so it
 * cannot reach a log, an email, a stored value or a page from there.
 */
class CredentialMaskingMiddlewareTest extends AbstractIntegrationTestCase
{
	private const TOKEN = 'MRKTOKEN/c2l0ZQ+Zm9yLXRlc3Q=';

	public function testBodyReasonPhraseAndHeadersAreMasked(): void
	{
		$response = $this->send(200, ['http_errors' => false]);

		foreach ([(string) $response->getBody(), $response->getReasonPhrase(), $response->getHeaderLine('X-Echo')] as $part)
		{
			$this->assertStringNotContainsString('MRKTOKEN', $part);
			$this->assertStringContainsString('***', $part);
		}

		$this->assertStringContainsString('harmless-text', (string) $response->getBody());
	}

	public function testTheMessageOfAnHttpErrorIsMasked(): void
	{
		try
		{
			$this->send(500);
			$this->fail('Expected an exception');
		}
		catch (ServerException $e)
		{
			$this->assertStringNotContainsString('MRKTOKEN', $e->getMessage());
			$this->assertStringNotContainsString('MRKTOKEN', (string) $e->getResponse()->getBody());
		}
	}

	public static function successfulJson(): array
	{
		return [
			'password like a key and a value' => [
				['auth' => ['user', 'panopticon']], '{"panopticon":{"name":"panopticon"},"ok":true}',
			],
			'token like a number'             => [
				['headers' => ['X-Joomla-Token' => '1234567890']], '{"size":1234567890,"id":[11234567890]}',
			],
			'list after a byte order mark'    => [
				['auth' => ['user', 'panopticon']], "\xEF\xBB\xBF\n[\"panopticon\"]",
			],
		];
	}

	#[DataProvider('successfulJson')]
	public function testASuccessfulJsonReplyIsNotChanged(array $options, string $body): void
	{
		$response = $this->reply(new Response(200, [], $body), $options);

		$this->assertSame($body, $response->getBody()->getContents());
	}

	public static function otherReplies(): array
	{
		return [
			'success which is not JSON'  => [200, '<p>panopticon</p>'],
			'success with cut off JSON'  => [200, '{"a":"panopticon"'],
			'success with a bare value'  => [200, '"panopticon"'],
			'refusal in JSON'            => [403, '{"a":"panopticon"}'],
			'server error in JSON'       => [500, '{"a":"panopticon"}'],
		];
	}

	#[DataProvider('otherReplies')]
	public function testOtherRepliesAreMasked(int $status, string $body): void
	{
		$response = $this->reply(
			new Response($status, [], $body), ['auth' => ['user', 'panopticon'], 'http_errors' => false]
		);

		$contents = $response->getBody()->getContents();

		$this->assertStringNotContainsString('panopticon', $contents);
		$this->assertStringContainsString('***', $contents);
	}

	public function testARedirectKeepsItsTarget(): void
	{
		$seen    = [];
		$handler = static function (RequestInterface $request) use (&$seen) {
			$seen[] = (string) $request->getUri();

			return Create::promiseFor(
				count($seen) === 1
					? new Response(302, ['Location' => '/moved?_akeebaAuth=SECRETWORD123', 'X-Echo' => 'SECRETWORD123'])
					: new Response(200, [], 'done')
			);
		};

		$echoed = null;
		$client = $this->container->httpFactory->makeClient(
			HandlerStack::create($handler), cache: false, singleton: false
		);
		$client->get(
			'https://93.184.216.34/api?_akeebaAuth=SECRETWORD123',
			[
				'allow_redirects' => [
					'on_redirect' => static function ($request, $response) use (&$echoed): void {
						$echoed = $response->getHeaderLine('X-Echo');
					},
				],
			]
		);

		$this->assertSame('https://93.184.216.34/moved?_akeebaAuth=SECRETWORD123', $seen[1]);
		$this->assertSame('***', $echoed);
	}

	/** The address the server redirected to does not get into the message of an error. */
	public function testTheMessageOfAnErrorAfterARedirectIsMasked(): void
	{
		$calls   = 0;
		$handler = static function (RequestInterface $request) use (&$calls) {
			return Create::promiseFor(
				++$calls === 1
					? new Response(302, ['Location' => '/moved?echo=' . $request->getHeaderLine('X-Joomla-Token')])
					: new Response(404)
			);
		};
		$client  = $this->container->httpFactory->makeClient(
			HandlerStack::create($handler), cache: false, singleton: false
		);

		try
		{
			$client->get('https://93.184.216.34/api', ['headers' => ['X-Joomla-Token' => 'MRKTOKENzzzzzzzz']]);
			$this->fail('Expected an exception');
		}
		catch (\GuzzleHttp\Exception\ClientException $e)
		{
			$this->assertStringNotContainsString('MRKTOKEN', $e->getMessage());
		}
	}

	private function reply(Response $reply, array $options): \Psr\Http\Message\ResponseInterface
	{
		$handler = static fn(RequestInterface $request) => Create::promiseFor($reply);
		$client  = $this->container->httpFactory->makeClient(
			HandlerStack::create($handler), cache: false, singleton: false
		);

		return $client->get('https://93.184.216.34/api', $options);
	}

	private function send(int $status, array $options = []): \Psr\Http\Message\ResponseInterface
	{
		$handler = static fn(RequestInterface $request) => Create::promiseFor(
			new Response(
				$status,
				['X-Echo' => $request->getHeaderLine('Authorization')],
				'harmless-text ' . json_encode(['seen' => $request->getHeaderLine('X-Joomla-Token')]),
				'1.1',
				'Refused ' . $request->getHeaderLine('X-Joomla-Token')
			)
		);

		$client = $this->container->httpFactory->makeClient(
			HandlerStack::create($handler), cache: false, singleton: false
		);

		return $client->get(
			'https://93.184.216.34/api',
			$options + ['headers' => ['Authorization' => 'Bearer ' . self::TOKEN, 'X-Joomla-Token' => self::TOKEN]]
		);
	}
}
