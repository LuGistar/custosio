<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Http;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use Akeeba\Panopticon\Exception\SiteConnection\RedirectedToAnotherAddress;
use Akeeba\Panopticon\Library\Security\ForbiddenHostException;
use Akeeba\Panopticon\Library\Security\ForbiddenIpRanges;
use Akeeba\Panopticon\Library\SiteInfo\SiteSecretsFilter;
use Awf\Uri\Uri;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\UriRedactor;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\Handler\ProxyEnv;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\UriComparator;
use Psr\Http\Message\UriInterface;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\RequestOptions;
use Kevinrob\GuzzleCache\CacheMiddleware;
use Kevinrob\GuzzleCache\KeyValueHttpHeader;
use Kevinrob\GuzzleCache\Storage\Psr6CacheStorage;
use Kevinrob\GuzzleCache\Strategy\GreedyCacheStrategy;
use Kevinrob\GuzzleCache\Strategy\PrivateCacheStrategy;
use LogicException;
use Psr\Http\Message\RequestInterface;

class HttpFactory
{
	/** @var  array<string, true>  The "host:port" pairs for which this process has fixed addresses. */
	private static array $pinned = [];

	private static bool $reportedNoPinning = false;

	/**
	 * Client option acknowledging that a caller-supplied `handler` bypasses the forbidden IP ranges guard.
	 *
	 * @see    self::guardAgainstHandlerOverride()
	 * @since  1.4.0
	 */
	public const OPTION_HANDLER_OVERRIDE_ACKNOWLEDGED = 'handler_I_KNOW_WHAT_I_AM_DOING';

	/**
	 * Request option: only follow redirects within the address of the request, whatever the request contains.
	 */
	public const OPTION_SAME_ADDRESS = 'panopticon_same_address';

	private const OPTION_ORIGIN = 'panopticon_origin';

	private const CREDENTIAL_HEADERS = [
		'Authorization', 'Proxy-Authorization', 'Cookie', 'X-Joomla-Token', 'X-Panopticon-Token', 'X-Akeeba-Auth',
	];

	private const CREDENTIAL_QUERY_PARAMETERS = [
		'_akeebaAuth', '_panopticon_token', 'key', 'password', 'secret', 'token',
	];

	private static $instances = [];

	public function __construct(private Container $container) {}

	/**
	 * Makes a new Guzzle HTTP client instance. All parameters are options.
	 *
	 * Supply a handler stack through `$stack`, never through a `handler` key in `$clientOptions`: the forbidden IP
	 * ranges guard is pushed onto `$stack`, whereas a handler in the client options replaces the entire stack and
	 * leaves the client unguarded. Doing the latter throws unless it is explicitly acknowledged.
	 *
	 * @param   HandlerStack|null  $stack          The handler stack to use.
	 * @param   array              $clientOptions  The client options.
	 * @param   bool               $cache          Whether to enable caching.
	 * @param   int|null           $cacheTTL       The cache TTL. Leave NULL to respect HTTP headers.
	 * @param   bool               $singleton      Whether to return a Singleton instance.
	 *
	 * @return  Client  The client instance.
	 * @throws  LogicException  If a handler is supplied through the client options without acknowledgement.
	 * @see     self::guardAgainstHandlerOverride()  For the `handler` key and its acknowledgement flag.
	 */
	public function makeClient(
		?HandlerStack $stack = null,
		array         $clientOptions = [],
		bool          $cache = true,
		?int          $cacheTTL = null,
		bool          $singleton = true
	): Client
	{
		$clientOptions = $this->guardAgainstHandlerOverride($clientOptions);

		/**
		 * A HandlerStack always contains closures, and client options may too (e.g. an on_redirect callback), neither
		 * of which can be serialised. Identify a supplied stack by object identity, and fall back to a non-memoisable
		 * signature when the options cannot be serialised, rather than letting the caller take a fatal error.
		 */
		$optionsSignature = empty($clientOptions) ? '*NULL*' : $this->getOptionsSignature($clientOptions);

		// Options which cannot be serialised cannot be compared, therefore such a client must not be memoised.
		if ($optionsSignature === null)
		{
			$singleton = false;
		}

		$signature = hash(
			'md5',
			($stack ? spl_object_id($stack) : '*NULL*')
			. '#' .
			($optionsSignature ?? '*UNSERIALISABLE*')
			. '#' .
			($cache ? 'cache' : 'no-cache')
		);

		if ($singleton && isset(self::$instances[$signature]))
		{
			return self::$instances[$signature];
		}

		$stack ??= HandlerStack::create();

		// Keep the response available to callers without copying its body into exception messages.
		$stack->remove('http_errors');
		$stack->unshift(\GuzzleHttp\Middleware::httpErrors(new class implements \GuzzleHttp\BodySummarizerInterface {
			public function summarize(\Psr\Http\Message\MessageInterface $message): ?string
			{
				return null;
			}
		}), 'http_errors');

		/**
		 * Requests which identify us are only followed within the address they were sent to. The first middleware sits
		 * above Guzzle's redirect middleware and remembers where the request was meant to go; the second one sits
		 * below it, therefore it sees every single hop. It is pushed before the cache so that a refused hop is never
		 * answered from it either.
		 */
		$stack->unshift($this->makeAddressRecorderMiddleware(), 'address-recorder');
		$stack->push($this->makeSameAddressMiddleware(), 'same-address');

		if ($cache)
		{
			$cachePool = new Psr6CacheStorage(
				$this->container->cacheFactory->pool('http')
			);

			if ($cacheTTL !== null && $cacheTTL > 0)
			{
				$greedyCacheStrategy = new GreedyCacheStrategy(
					$cachePool,
					$cacheTTL,
					new KeyValueHttpHeader(
						['Authorization', 'X-Joomla-Token']
					)
				);

				$stack->push(new CacheMiddleware($greedyCacheStrategy), 'greedy-cache');
			}
			else
			{
				$cacheStrategy = new PrivateCacheStrategy($cachePool);
				$stack->push(new CacheMiddleware($cacheStrategy), 'cache');
			}

		}

		/**
		 * Enforce the operator's forbidden IP ranges on every outbound request.
		 *
		 * This is pushed onto the stack, which places it below Guzzle's redirect middleware. The redirect middleware
		 * re-dispatches each hop through the handlers below it, therefore this guard is re-evaluated for every single
		 * redirect hop and not merely for the initial request. That is what closes the DNS-rebinding and
		 * redirect-pivot bypasses: without per-hop validation any save-time check is defeated by pointing at a
		 * permitted host which then 302s inward.
		 */
		$stack->push($this->makeForbiddenHostMiddleware(), 'forbidden-hosts');

		// Innermost, so that the cache, the error handling and the caller only ever see the masked response
		$stack->push($this->makeCredentialMaskingMiddleware(), 'credential-masking');

		$clientOptions = array_merge($clientOptions + ['handler' => $stack]);

		$client = new Client(
			$clientOptions
		);

		if ($singleton)
		{
			self::$instances[$signature] = $client;
		}

		return $client;
	}

	/**
	 * Refuse to build a client whose handler was smuggled in through the client options, bypassing the security guard.
	 *
	 * The `handler` key in the client options wins over the handler stack this factory assembles. A client built that
	 * way therefore has **no** forbidden IP ranges middleware on it, which silently reopens GHSA-6234-p3mh-7j3x. The
	 * `$stack` parameter is the supported way to supply a handler: this factory pushes the guard onto whatever stack it
	 * is given, so `$stack` is safe and the client options are not.
	 *
	 * This throws rather than warning. A warning is trivially lost — suppressed by the error handler, buried in a log
	 * nobody reads, or simply invisible in a CRON run — and the failure mode it would be reporting is a silently
	 * unguarded HTTP client. Since there is an explicit way to say "yes, I mean it", the default can afford to be
	 * absolute.
	 *
	 * A caller which genuinely needs an unguarded client says so by also passing
	 * `self::OPTION_HANDLER_OVERRIDE_ACKNOWLEDGED => true`. That key is always removed from the returned options: it is
	 * ours, not Guzzle's, and Guzzle would otherwise pass it down as a default request option to every request the
	 * client makes.
	 *
	 * @param   array  $clientOptions  The client options as supplied by the caller.
	 *
	 * @return  array  The client options, with our own flag stripped out.
	 * @throws  LogicException  If a handler is supplied through the client options without acknowledgement.
	 * @since   1.4.0
	 */
	private function guardAgainstHandlerOverride(array $clientOptions): array
	{
		$acknowledged = ($clientOptions[self::OPTION_HANDLER_OVERRIDE_ACKNOWLEDGED] ?? false) === true;

		/**
		 * Unset unconditionally, and before the memoisation signature is calculated. Leaving it in would both leak a
		 * non-Guzzle option into the client and needlessly split the memoisation cache between two otherwise identical
		 * clients which differ only by the presence of the acknowledgement.
		 */
		unset($clientOptions[self::OPTION_HANDLER_OVERRIDE_ACKNOWLEDGED]);

		if (!isset($clientOptions['handler']) || $acknowledged)
		{
			return $clientOptions;
		}

		/**
		 * A LogicException, not a RuntimeException: this is a coding error which is true on every single execution of
		 * the offending call site, not a condition which depends on the state of the world.
		 */
		throw new LogicException(
			sprintf(
				'Passing a "handler" in the client options to %s::makeClient() overrides the handler stack assembled '
				. 'by this factory, therefore the resulting client would have no forbidden IP ranges guard on it and '
				. 'would reopen GHSA-6234-p3mh-7j3x. Pass the handler stack in the $stack parameter instead — the '
				. 'guard is pushed onto it. If an unguarded client is genuinely intended, also pass "%s" => true to '
				. 'acknowledge that.',
				self::class,
				self::OPTION_HANDLER_OVERRIDE_ACKNOWLEDGED
			)
		);
	}

	/**
	 * Get a serialised signature for the client options, or NULL if they cannot be serialised.
	 *
	 * Client options may legitimately contain closures — an on_redirect callback, for instance — which serialize()
	 * refuses to handle.
	 *
	 * @param   array  $clientOptions  The client options.
	 *
	 * @return  string|null
	 * @since   1.4.0
	 */
	private function getOptionsSignature(array $clientOptions): ?string
	{
		try
		{
			return serialize($clientOptions);
		}
		catch (\Throwable)
		{
			return null;
		}
	}

	/**
	 * Create the middleware which notes down the address of a request before any redirect is followed.
	 *
	 * @return  callable
	 */
	private function makeAddressRecorderMiddleware(): callable
	{
		return fn(callable $handler): callable => function (RequestInterface $request, array $options) use ($handler) {
			// The request option insists on the same address for a request which carries nothing to identify us.
			$bound = ($options[self::OPTION_SAME_ADDRESS] ?? false) === true || $this->identifiesUs($request, $options);

			$options[self::OPTION_ORIGIN] = $bound ? $request->getUri() : null;

			return $handler($request, $options);
		};
	}

	/**
	 * Create the middleware which refuses to follow a redirect of a request identifying us to another scheme, host or
	 * port.
	 *
	 * @return  callable
	 */
	private function makeSameAddressMiddleware(): callable
	{
		return fn(callable $handler): callable => function (RequestInterface $request, array $options) use ($handler) {
			$origin = $options[self::OPTION_ORIGIN] ?? null;

			if ($origin instanceof UriInterface && UriComparator::isCrossOrigin($origin, $request->getUri()))
			{
				$this->refuseOtherAddress($request->getUri());
			}

			return $handler($request, $options);
		};
	}

	/**
	 * Does the request carry anything which identifies us or must not be shown to third parties?
	 *
	 * This has to be asked before the first redirect: Guzzle already drops some headers on the way.
	 */
	private function identifiesUs(RequestInterface $request, array $options): bool
	{
		if (!empty($options[RequestOptions::AUTH]))
		{
			return true;
		}

		foreach (self::CREDENTIAL_HEADERS as $header)
		{
			if ($request->hasHeader($header))
			{
				return true;
			}
		}

		// Form and JSON bodies contain passwords and keys, and are sent again by 307 and 308 redirects.
		if ($request->getBody()->getSize() !== 0 || $request->getUri()->getUserInfo() !== '')
		{
			return true;
		}

		parse_str($request->getUri()->getQuery(), $query);

		return array_intersect(self::CREDENTIAL_QUERY_PARAMETERS, array_keys($query)) !== [];
	}

	/**
	 * @throws  RedirectedToAnotherAddress  Always.
	 */
	private function refuseOtherAddress(UriInterface $target): never
	{
		// Only scheme, host and port: the rest of the address comes from the other side and may repeat a secret.
		$host    = preg_match('/^[\p{L}\p{N}._\-\[\]:]+$/u', $target->getHost()) === 1 ? $target->getHost() : '?';
		$address = $target->getScheme() . '://' . $host . ($target->getPort() === null ? '' : ':' . $target->getPort());

		throw new RedirectedToAnotherAddress(
			$this->container->language->sprintf('PANOPTICON_SITE_ERR_REDIRECTED', $address)
		);
	}

	/**
	 * Create the Guzzle middleware which refuses requests to operator-forbidden IP ranges.
	 *
	 * For direct connections it also fixes the addresses the transport connects to: the ones which were checked.
	 * A name without any address is then treated as unreachable. Through a proxy the proxy resolves the name.
	 *
	 * The configuration is read inside the request closure rather than when the middleware is built. Clients are
	 * memoised by signature, so reading it at build time would pin a stale policy for the lifetime of the process.
	 *
	 * @return  callable
	 * @since   1.4.0
	 */
	private function makeCredentialMaskingMiddleware(): callable
	{
		return static fn(callable $handler): callable => static function (RequestInterface $request, array $options) use (
			$handler
		) {
			return $handler($request, $options)->then(
				static function ($response) use ($request, $options) {
					// Short values would also match ordinary words of the reply the application works with
					$secrets = SiteSecretsFilter::requestSecrets($request);
					$mask    = static fn(string $text): string => SiteSecretsFilter::mask($text, $secrets, 8);

					if ($secrets === [])
					{
						return $response;
					}

					$response = $response->withStatus($response->getStatusCode(), $mask($response->getReasonPhrase()));

					$isRedirect = intdiv($response->getStatusCode(), 100) === 3;

					foreach ($response->getHeaders() as $name => $values)
					{
						// The redirect has to reach its target, which may repeat a part of our request
						if ($isRedirect && strcasecmp((string) $name, 'Location') === 0)
						{
							continue;
						}

						$masked = array_map($mask, $values);

						if ($masked !== $values)
						{
							$response = $response->withHeader($name, $masked);
						}
					}

					$body = $response->getBody();

					// Downloads are written to their destination as they arrive; large bodies are not messages
					if (!empty($options[RequestOptions::SINK]) || !empty($options[RequestOptions::STREAM])
					    || ($body->getSize() ?? 0) > 5242880)
					{
						return $response;
					}

					$text = (string) $body;

					/**
					 * A successful JSON reply is data we work with, in which a password may well look like any other
					 * word or number. Whatever shows or keeps text taken from it masks that text itself.
					 */
					$json      = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $text));
					$isDataSet = intdiv($response->getStatusCode(), 100) === 2
					             && (str_starts_with($json, '{') || str_starts_with($json, '['))
					             && json_validate($json);

					return $response->withBody(Utils::streamFor($isDataSet ? $text : $mask($text)));
				}
			);
		};
	}

	private function makeForbiddenHostMiddleware(): callable
	{
		return function (callable $handler): callable {
			return function (RequestInterface $request, array $options) use ($handler) {
				$forbidden = ForbiddenIpRanges::fromConfig($this->container);

				// The operator has emptied the list: the policy is off. Do no work — and no DNS lookup — when there are no ranges.
				if ($forbidden->isEmpty())
				{
					return $handler($request, $this->releasePins($request, $options));
				}

				$uri  = $request->getUri();
				$host = $uri->getHost();

				if ($host === '')
				{
					return $handler($request, $options);
				}

				/**
				 * Decided exactly like the cURL handler does it, including the exclusion list and the environment.
				 * The class is internal to Guzzle; PinnedConnectionTest covers its use.
				 */
				$proxy = ProxyEnv::resolveProxySelection($uri, $options[RequestOptions::PROXY] ?? null)->getProxy();

				// With socks4:// and socks5:// the name is resolved here, like for a direct connection.
				if ($proxy !== null && !preg_match('#^socks[45]://#i', $proxy))
				{
					/**
					 * Names are resolved and checked here even when the request goes through a proxy. A name which
					 * cannot be resolved here is let through; whatever the proxy resolves differently is not covered
					 * and has to be restricted on the proxy itself.
					 */
					if ($forbidden->isForbiddenHost($host))
					{
						$this->refuseHost($host);
					}

					return $handler($request, $this->releasePins($request, $options, $proxy));
				}

				// One lookup, whose result is both checked and connected to.
				$name      = ForbiddenIpRanges::canonicalHost($host);
				$addresses = $forbidden->resolveForConnection($name);

				foreach ($addresses as $address)
				{
					if ($forbidden->isForbiddenIp($address))
					{
						$this->refuseHost($host);
					}
				}

				if ($addresses === [])
				{
					// The same error as cURL's own, which callers treat as "unreachable".
					// Neither the message nor the attached request may carry credentials, which can be in the query.
					return Create::rejectionFor(
						new ConnectException(
							sprintf(
								'cURL error 6: Could not resolve host: %s (see https://curl.se/libcurl/c/libcurl-errors.html) for %s',
								$host, UriRedactor::redactUriForMessage($uri)
							),
							new Request(
								$request->getMethod(), $uri->withUserInfo('')->withQuery('')->withFragment('')
							)
						)
					);
				}

				$isLiteral = filter_var(trim($name, '[]'), FILTER_VALIDATE_IP) !== false;

				// The transport must see the very name which is pinned, e.g. the ASCII form of an international one.
				if (!$isLiteral && strcasecmp($name, $host) !== 0)
				{
					$request = $request->withUri($uri->withHost($name));
				}

				$options = $this->releasePins($request, $options, $proxy);

				return $handler($request, $isLiteral ? $options : $this->pinAddresses($request, $options, $addresses));
			};
		};
	}

	/**
	 * Refuse a request to a forbidden host.
	 *
	 * @throws  ForbiddenHostException  Always.
	 */
	private function refuseHost(string $host): never
	{
		/**
		 * The thrown message is generic so that it cannot be used to enumerate the operator's range list. The detail
		 * the operator needs in order to diagnose a complaint goes to the log instead.
		 */
		$this->container->loggerFactory->get('panopticon')->notice('Refused outbound request: forbidden host.');

		throw new ForbiddenHostException($host);
	}

	/**
	 * Make the transport connect to these addresses, and no others, for the host of the request.
	 *
	 * @param   array<string>  $addresses  The checked addresses of the request's host name.
	 *
	 * @return  array  The request options.
	 */
	private function pinAddresses(RequestInterface $request, array $options, array $addresses): array
	{
		// Without the cURL functions Guzzle uses PHP streams, which cannot be told which address to use.
		if (!function_exists('curl_exec') && !function_exists('curl_multi_exec'))
		{
			if (!self::$reportedNoPinning)
			{
				self::$reportedNoPinning = true;
				$this->container->loggerFactory->get('panopticon')->notice(
					'The cURL functions are not available: connections cannot be restricted to the checked addresses.'
				);
			}

			return $options;
		}

		// The stream handler rejects cURL options; let such a request go through cURL.
		unset($options[RequestOptions::STREAM]);

		$uri       = $request->getUri();
		$port      = $uri->getPort() ?? (strtolower($uri->getScheme()) === 'https' ? 443 : 80);
		$addresses = array_map(fn(string $ip) => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $addresses);

		/**
		 * The entry must not expire: cURL may repeat a long running request on a new connection, and would then look
		 * the name up itself. It therefore stays in the DNS cache of reused handles until the next request for the same
		 * host and port replaces it, or releasePins() removes it.
		 */
		$key                      = strtolower($uri->getHost()) . ':' . $port;
		self::$pinned[$key]       = true;
		$removals                 = array_diff($options['curl'][CURLOPT_RESOLVE] ?? [], ['-' . $key]);
		$options['curl'][CURLOPT_RESOLVE] = [
			...array_values(array_filter($removals, fn(string $entry) => str_starts_with($entry, '-'))),
			sprintf('%s:%d:%s', $uri->getHost(), $port, implode(',', $addresses)),
		];

		if (defined('CURLOPT_CONNECT_TO'))
		{
			unset($options['curl'][CURLOPT_CONNECT_TO]);
		}

		return $options;
	}

	/**
	 * Remove addresses fixed by earlier requests from the DNS cache, for a request which does not fix its own.
	 *
	 * This covers the target host and, when there is a proxy, the proxy's own host name.
	 *
	 * @return  array  The request options; unchanged unless an earlier request had fixed an address.
	 */
	private function releasePins(RequestInterface $request, array $options, ?string $proxy = null): array
	{
		// The stream handler has no DNS cache of this kind, and rejects cURL options.
		if (self::$pinned === [] || !empty($options[RequestOptions::STREAM]))
		{
			return $options;
		}

		$uri   = $request->getUri();
		$hosts = [
			[ForbiddenIpRanges::canonicalHost($uri->getHost()), $uri->getPort()
				?? (strtolower($uri->getScheme()) === 'https' ? 443 : 80)],
		];

		if ($proxy !== null)
		{
			$parts = parse_url(str_contains($proxy, '://') ? $proxy : 'http://' . $proxy) ?: [];
			// cURL's default ports for proxies
			$hosts[] = [
				$parts['host'] ?? '', $parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'https' ? 443 : 1080),
			];
		}

		foreach ($hosts as [$host, $port])
		{
			$key = strtolower($host) . ':' . $port;

			if (isset(self::$pinned[$key]))
			{
				$options['curl'][CURLOPT_RESOLVE][] = '-' . $key;
			}
		}

		return $options;
	}

	/**
	 * Get the default request options.
	 *
	 * This currently takes into account the following:
	 * - **Proxy settings** defined in the application configuration
	 * - **SSL CA bundle** defined in the AKEEBA_CACERT_PEM constant in the bootstrap.php file
	 *
	 * @return array
	 */
	public function getDefaultRequestOptions(): array
	{
		$options = [];

		$proxySettings = $this->getProxySettings();

		if (!empty($proxySettings))
		{
			$options[RequestOptions::PROXY] = $proxySettings;
		}

		if (defined('AKEEBA_CACERT_PEM'))
		{
			$options[RequestOptions::VERIFY] = AKEEBA_CACERT_PEM;
		}

		return $options;
	}

	/**
	 * Construct the Guzzle proxy settings based on the application configuration.
	 *
	 * @return array|null The proxy settings; NULL if no proxy is defined and/or requested.
	 * @see https://docs.guzzlephp.org/en/stable/request-options.html#proxy
	 */
	private function getProxySettings(): ?array
	{
		// Get the application configuration variables
		$config  = $this->container->appConfig;
		$enabled = $config->get('proxy_enabled', false);
		$host    = trim($config->get('proxy_host', ''));
		$port    = (int) $config->get('proxy_port', 0);
		$user    = $config->get('proxy_user', '');
		$pass    = $config->get('proxy_pass', '');
		$noProxy = $config->get('proxy_no', '');

		// Are we really enabled and ready to use a proxy server?
		$enabled = $enabled && !empty($host) && is_int($port) && $port > 0 && $port < 65536;

		if (!$enabled)
		{
			return null;
		}

		// Construct the proxy URL out of the individual components
		$proxyUri = new Uri('http://' . $host);
		$proxyUri->setPort($port);

		if (!empty($user) && !empty($pass))
		{
			$proxyUri->setUser($user);
			$proxyUri->setPass($pass);
		}

		$proxyUrl = $proxyUri->toString(['scheme', 'user', 'pass', 'host', 'port']);

		// Get the no proxy domain names
		if (!is_array($noProxy))
		{
			$noProxy = explode(',', $noProxy);
			$noProxy = array_map('trim', $noProxy);
			$noProxy = array_filter($noProxy);
		}

		// Construct and return the Guzzle proxy settings
		$proxySettings = [
			'http'  => $proxyUrl,
			'https' => $proxyUrl,
		];

		if (!empty($noProxy))
		{
			$proxySettings['no'] = $noProxy;
		}

		return $proxySettings;
	}
}