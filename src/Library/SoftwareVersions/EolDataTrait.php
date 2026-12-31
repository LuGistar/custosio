<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SoftwareVersions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Cache\CallbackController;
use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;
use Throwable;

/**
 * Fetches and caches End-of-Life data from endoflife.date without ever breaking the calling page.
 *
 * A self-hosted Panopticon may have no outbound network access, or the service may be down. In that case the data is
 * reported as unavailable (an empty array), which callers already treat as "unknown version". The failure is logged and
 * remembered for a short time so that the next page views do not each wait for another failing request.
 *
 * The using class must provide the `$container`, `$httpClient` and `$expiration` properties.
 *
 * @since  2.6.0-fork
 */
trait EolDataTrait
{
	/**
	 * How long, in seconds, an unsuccessful fetch is remembered before another attempt is made.
	 */
	private int $eolRetryDelay = 300;

	/**
	 * Has the operator left the requests to endoflife.date switched on?
	 */
	public function isEnabled(): bool
	{
		return (bool) $this->container->appConfig->get('eol_lookups', true);
	}

	/**
	 * Get End-of-Life data, or an empty array when it cannot be retrieved or parsed.
	 *
	 * @param   string    $endpoint  The URL of the endoflife.date JSON document.
	 * @param   string    $cacheId   The cache key of the successfully retrieved data.
	 * @param   callable  $parse     Converts the decoded JSON array to the array to cache. May throw on bad data.
	 *
	 * @return  array
	 * @throws  \Psr\Cache\CacheException
	 * @throws  \Psr\Cache\InvalidArgumentException
	 */
	private function getEolData(string $endpoint, string $cacheId, callable $parse): array
	{
		// Before the cache: switching the lookups back on must take effect immediately.
		if (!$this->isEnabled())
		{
			return [];
		}

		$cacheController = new CallbackController(
			container: $this->container,
			pool: $this->container->cacheFactory->pool('system'),
		);

		// The outer entry is short-lived: it is what prevents a retry on every request while the service is down.
		return $cacheController->get(
			function () use ($cacheController, $endpoint, $cacheId, $parse) {
				try
				{
					// A failing callback throws, therefore nothing is cached under the main key.
					return $cacheController->get(
						fn() => $this->fetchEolData($endpoint, $parse),
						id: $cacheId,
						expiration: $this->expiration
					);
				}
				catch (RuntimeException $e)
				{
					$this->container->logger->info(
						sprintf('End-of-Life data from %s is unavailable: %s', $endpoint, $e->getMessage())
					);

					return [];
				}
			},
			id: $cacheId . '_checked',
			expiration: $this->eolRetryDelay
		);
	}

	/**
	 * @throws  RuntimeException  When the request fails or the response is not usable.
	 */
	private function fetchEolData(string $endpoint, callable $parse): array
	{
		try
		{
			$options  = $this->container->httpFactory->getDefaultRequestOptions();
			$response = $this->httpClient->get($endpoint, $options);

			if ($response->getStatusCode() !== 200)
			{
				throw new RuntimeException('HTTP status ' . $response->getStatusCode());
			}

			$rawData = json_decode($response->getBody()->getContents(), false, 512, JSON_THROW_ON_ERROR);

			if (!is_array($rawData))
			{
				throw new RuntimeException('Unexpected response format');
			}

			return $parse($rawData);
		}
		catch (RuntimeException $e)
		{
			// Includes our own exceptions and Guzzle's transfer exceptions (which extend RuntimeException).
			throw $e;
		}
		catch (GuzzleException | \JsonException | \Exception | \TypeError $e)
		{
			throw new RuntimeException($e->getMessage(), 0, $e);
		}
	}
}
