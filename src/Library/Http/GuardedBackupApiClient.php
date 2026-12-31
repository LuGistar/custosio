<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Http;

defined('AKEEBA') || die;

use Akeeba\BackupJsonApi\HttpAbstraction\HttpClientGuzzle;
use Akeeba\BackupJsonApi\Options;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\RequestOptions;
use LogicException;
use Psr\Http\Message\UriInterface;

/**
 * Akeeba Backup JSON API client whose requests go through the HTTP factory.
 *
 * The library's own client creates a bare Guzzle client, without the Forbidden IP Ranges policy, and offers no way to
 * replace it. The request is therefore repeated here; the request options are those of the library.
 */
class GuardedBackupApiClient extends HttpClientGuzzle
{
	private const CONNECT_TIMEOUT = 5;

	private const TIMEOUT = 300;

	public function __construct(private readonly HttpFactory $httpFactory, Options $options)
	{
		parent::__construct($options);
	}

	/**
	 * Not used by the application, which does not download backup archives.
	 *
	 * @throws  LogicException  Always, as the library's implementation would bypass the HTTP factory.
	 */
	public function downloadToFile(string $url, mixed $fp, int $from = 0, int $to = 0): void
	{
		throw new LogicException('Downloading backup archives is not supported.');
	}

	/** @inheritDoc */
	protected function getRawResponse(string $verb, string $apiMethod, array $data = []): string
	{
		$url = $this->makeURL($apiMethod, $data);

		$this->logger->debug(sprintf('Sending Akeeba Backup / Akeeba Solo JSON API request for method %s with %s', $apiMethod, $verb));
		// API version 2 carries the secret in the query: log neither the query nor the values.
		$this->logger->debug('URL: ' . self::withoutSecrets(new Uri($url)));
		$this->logger->debug('>> Data keys: ' . implode(', ', array_keys($data)));

		$client  = $this->httpFactory->makeClient(cache: false, singleton: false);
		$options = [
			RequestOptions::ALLOW_REDIRECTS => [
				'max'         => $this->getMaxRedirects(),
				'strict'      => true,
				'referer'     => true,
				'protocols'   => ['http', 'https'],
				// The request headers carry the credential: vet every hop before it is sent.
				'on_redirect' => function ($request, $response, $uri): void
				{
					// Both end up in log messages and in the exception; only the target's scheme and host matter.
					$this->assertRedirectAllowed(
						self::withoutSecrets($request->getUri()), self::withoutSecrets($uri)
					);
				},
			],
			RequestOptions::CONNECT_TIMEOUT => self::CONNECT_TIMEOUT,
			RequestOptions::HEADERS         => $this->getRequestHeaders(),
			RequestOptions::READ_TIMEOUT    => self::TIMEOUT,
			RequestOptions::SYNCHRONOUS     => true,
			RequestOptions::TIMEOUT         => self::TIMEOUT,
			RequestOptions::VERIFY          => $this->options->capath,
		];

		if ($verb == 'POST')
		{
			$options[RequestOptions::FORM_PARAMS] = $this->getQueryStringParameters($apiMethod, $data);
			$response                             = $client->post($url, $options);
		}
		else
		{
			$response = $client->get($url, $options);
		}

		return (string) $response->getBody();
	}

	/**
	 * The URL without the parts which may carry a credential.
	 */
	private static function withoutSecrets(UriInterface $uri): string
	{
		return (string) $uri->withUserInfo('')->withQuery('')->withFragment('');
	}
}
