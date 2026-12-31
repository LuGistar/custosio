<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Model\Trait;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\SiteConnection\APIAccessRefused;
use Akeeba\Panopticon\Exception\SiteConnection\APIApplicationHasPHPMessages;
use Akeeba\Panopticon\Exception\SiteConnection\APIApplicationIsBlocked;
use Akeeba\Panopticon\Exception\SiteConnection\APIApplicationIsBroken;
use Akeeba\Panopticon\Exception\SiteConnection\APIEndpointNotFound;
use Akeeba\Panopticon\Exception\SiteConnection\APIInvalidCredentials;
use Akeeba\Panopticon\Exception\SiteConnection\cURLError;
use Akeeba\Panopticon\Exception\SiteConnection\FrontendPasswordProtection;
use Akeeba\Panopticon\Exception\SiteConnection\InvalidHostName;
use Akeeba\Panopticon\Exception\SiteConnection\PanopticonConnectorNotEnabled;
use Akeeba\Panopticon\Exception\SiteConnection\SelfSignedSSL;
use Akeeba\Panopticon\Exception\SiteConnection\SSLCertificateProblem;
use Akeeba\Panopticon\Exception\SiteConnection\WebServicesInstallerNotEnabled;
use Awf\Uri\Uri;
use Exception;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use stdClass;
use Throwable;

trait SiteTestConnectionJoomlaTrait
{
	public function testConnectionJoomla(bool $getWarnings = true): array
	{
		/** @var \Akeeba\Panopticon\Container $container */
		$container = $this->container;
		$client    = $container->httpFactory->makeClient(cache: false, singleton: false);

		$session = $this->getContainer()->segment;
		$session->set('testconnection.step', null);
		$session->set('testconnection.http_status', null);
		$session->set('testconnection.body', null);
		$session->set('testconnection.headers', null);
		$session->set('testconnection.exception.type', null);
		$session->set('testconnection.exception.message', null);
		$session->set('testconnection.exception.file', null);
		$session->set('testconnection.exception.line', null);
		$session->set('testconnection.exception.trace', null);

		// Try to get index.php/v1/extensions unauthenticated
		try
		{
			$totalTimeout   = max(30, $this->container->appConfig->get('max_execution', 60) / 2);
			$connectTimeout = max(5, $totalTimeout / 5);

			$options                                  = $container->httpFactory->getDefaultRequestOptions();
			$options[RequestOptions::HEADERS]         = [
				'Accept'     => 'application/vnd.api+json',
				'User-Agent' => 'panopticon/' . AKEEBA_PANOPTICON_VERSION,
			];
			$options[RequestOptions::HTTP_ERRORS]     = false;
			$options[RequestOptions::CONNECT_TIMEOUT] = $connectTimeout;
			$options[RequestOptions::TIMEOUT]         = $totalTimeout;
			// The authenticated request would not be redirected elsewhere: say so before diagnosing another server.
			$options[\Akeeba\Panopticon\Library\Http\HttpFactory::OPTION_SAME_ADDRESS] = true;

			$session->set('testconnection.step', 'Unauthenticated access (can I even access the API at all?)');

			[$url,] = $this->getRequestOptions($this, '/index.php/v1/extensions');

			$response = $client->get($url, $options);
		}
		catch (GuzzleException $e)
		{
			$this->updateDebugInfoInSession(null, null, $e);

			$message = $e->getMessage();

			if (str_contains($message, 'self-signed certificate'))
			{
				throw new SelfSignedSSL('Self-signed certificate', previous: $e);
			}

			if (str_contains($message, 'SSL certificate problem'))
			{
				throw new SSLCertificateProblem('SSL certificate problem', previous: $e);
			}

			if (str_contains($message, 'Could not resolve host'))
			{
				$hostname = empty($this->url) ? '(no host provided)' : (new Uri($this->url))->getHost();
				throw new InvalidHostName(sprintf('Invalid hostname %s', $hostname));
			}

			// DO NOT MOVE! We also use the same flash variable to report Guzzle errors
			$this->container->segment->setFlash('site_connection_curl_error', $e->getMessage());

			if (str_contains($message, 'cURL error'))
			{
				throw new cURLError('Miscellaneous cURL Error', previous: $e);
			}

			// If we have no response object something went _really_ wrong. Throw it back and let the front-end handle it.
			if (!isset($response))
			{
				$this->container->segment->setFlash('site_connection_guzzle_error', $e->getMessage());

				throw $e;
			}
		}

		$bodyContent ??= $response?->getBody()?->getContents();
		$this->updateDebugInfoInSession($response ?? null, $bodyContent, $e ?? null);

		if (!isset($response))
		{
			throw new RuntimeException('No response to the unauthenticated API request probe.', 500);
		}

		if ($response->getStatusCode() === 403)
		{
			throw new APIApplicationIsBlocked('The API application is blocked (403)');
		}
		elseif ($response->getStatusCode() === 404)
		{
			throw $this->notFoundDiagnosis((string) $bodyContent);
		}
		elseif ($this->isHttpAuthenticationChallenge($response))
		{
			throw $this->passwordProtectionDiagnosis();
		}
		elseif ($response->getStatusCode() === 401 && !$this->isJsonApiError((string) $bodyContent))
		{
			throw $this->accessRefusedDiagnosis();
		}
		elseif ($response->getStatusCode() !== 401)
		{
			$this->container->segment->setFlash('site_connection_http_code', $response->getStatusCode());

			if (!str_contains($bodyContent, '{"errors":[{"title":"Forbidden"}]}'))
			{
				throw new APIApplicationIsBroken(
					sprintf('The API application does not work property (HTTP %d)', $response->getStatusCode())
				);
			}

			$canWorkAround = $this->jsonValidate($this->sanitizeJson($bodyContent));

			if (!$canWorkAround)
			{
				throw new APIApplicationHasPHPMessages('The API application prints PHP messages in front of its response');
			}
		}

		// Try to access index.php/v1/extensions **authenticated**
		[$url, $options] = $this->getRequestOptions($this, '/index.php/v1/extensions?page[limit]=2000');
		$options[RequestOptions::HTTP_ERRORS] = false;

		$session->set('testconnection.step', 'Authenticated access (can I get information out of the API?)');

		try
		{
			$response    = $client->get($url, $options);
			$bodyContent = $response?->getBody()?->getContents();
		}
		catch (GuzzleException $e)
		{
			$this->updateDebugInfoInSession($response ?? null, $bodyContent, $e);

			throw $e;
		}

		$this->updateDebugInfoInSession($response ?? null, $bodyContent, $e ?? null);

		if (!isset($response))
		{
			throw new RuntimeException('No response to the authenticated API request probe.', 500);
		}

		if ($response->getStatusCode() === 403)
		{
			throw new APIApplicationIsBlocked('The API application is blocked (403)');
		}
		elseif ($response->getStatusCode() === 404)
		{
			throw $this->notFoundDiagnosis((string) $bodyContent);
		}
		elseif ($response->getStatusCode() === 401)
		{
			/**
			 * Joomla answers a wrong token with `{"errors":[{"title":"Forbidden"}]}` and no authentication challenge.
			 * A web server which protects the site sends a challenge.
			 */
			if ($this->isHttpAuthenticationChallenge($response))
			{
				throw $this->passwordProtectionDiagnosis();
			}

			if (!$this->isJsonApiError((string) $bodyContent))
			{
				throw $this->accessRefusedDiagnosis();
			}

			throw new APIInvalidCredentials(
				'The API Token is invalid, or the user it belongs to is not allowed to use the API (HTTP 401).'
			);
		}
		elseif ($response->getStatusCode() !== 200)
		{
			$this->container->segment->setFlash('site_connection_http_code', $response->getStatusCode());

			throw new APIApplicationIsBroken(
				sprintf('The API application does not work property (HTTP %d)', $response->getStatusCode())
			);
		}

		try
		{
			$results = @json_decode($this->sanitizeJson($bodyContent ?? '{}'));
		}
		catch (Throwable)
		{
			$results = new stdClass();
		}

		if (!isset($results->data))
		{
			throw new APIApplicationIsBroken('The API application does not work property (not a JSON:API document)');
		}

		if (empty($results->data))
		{
			throw new WebServicesInstallerNotEnabled(
				'Cannot list installed extensions. Web Services - Installer is not enabled.'
			);
		}

		$this->ensureJoomlaConnectorEnabled($client);

		if (!$getWarnings)
		{
			return [];
		}

		$warnings = [];

		// Check if Akeeba Backup and its API plugin are enabled
		$allEnabled = array_reduce(
			array_filter(
				$results->data,
				fn(object $data) => str_contains($data->attributes?->name ?? '', 'Akeeba Backup')
				                    && (
					                    $data->attributes?->type === 'component'
					                    || (
						                    $data->attributes?->type === 'plugin'
						                    && $data->attributes?->folder === 'webservices'
					                    )
				                    )
			),
			fn(bool $carry, object $data) => $carry && $data->attributes?->status == 1,
			true
		);

		if (!$allEnabled)
		{
			$warnings[] = 'akeebabackup';
		}

		// Check for Admin Tools component
		$allEnabled = array_reduce(
			array_filter(
				$results->data,
				fn(object $data) => str_contains($data->attributes?->name ?? '', 'Admin Tools')
				                    && (
					                    $data->attributes?->type === 'component'
					                    || (
						                    $data->attributes?->type === 'plugin'
						                    && $data->attributes?->folder === 'system'
					                    )
				                    )
			),
			fn(bool $carry, object $data) => $carry && $data->attributes?->status == 1,
			true
		);

		if (!$allEnabled)
		{
			$warnings[] = 'admintools';
		}


		$session->set('testconnection.step', null);
		$this->updateDebugInfoInSession(null, null, null);

		return $warnings;
	}

	/**
	 * Is the connector installed and enabled? Display names play no part.
	 *
	 * Every `v1/panopticon/` route exists only while the web services plugin of the connector is enabled, and answers
	 * only while its component is. The update sites list is the cheapest one: reading it only queries the database of
	 * the site, whereas the extension routes make the site ask all its update servers.
	 *
	 * @param   \GuzzleHttp\Client  $client  The HTTP client of the connection test
	 *
	 * @return  void
	 * @throws  PanopticonConnectorNotEnabled  When the connector is missing or disabled
	 */
	private function ensureJoomlaConnectorEnabled(\GuzzleHttp\Client $client): void
	{
		// The Joomla 3 connector is the API which has just answered.
		if (str_ends_with(rtrim((string) $this->url, '/'), '/panopticon_api'))
		{
			return;
		}

		$this->getContainer()->segment->set('testconnection.step', 'Connector check (is the connector enabled?)');

		[$url, $options] = $this->getRequestOptions($this, '/index.php/v1/panopticon/updatesites?page[limit]=1');
		$options[RequestOptions::HTTP_ERRORS] = false;

		try
		{
			$response    = $client->get($url, $options);
			$bodyContent = (string) $response->getBody()->getContents();
		}
		catch (GuzzleException $e)
		{
			$this->updateDebugInfoInSession(null, null, $e);

			throw $e;
		}

		// A successful answer can contain the download keys of update sites: do not keep it
		$this->updateDebugInfoInSession($response, $response->getStatusCode() === 200 ? null : $bodyContent, null);

		// No such route (plugin disabled or not installed) or no such component (disabled)
		if ($response->getStatusCode() === 404)
		{
			throw new PanopticonConnectorNotEnabled(
				'Custosio Connect is not installed, or its component or plugin is not enabled'
			);
		}

		// The connector only serves Super Users
		if (in_array($response->getStatusCode(), [401, 403], true))
		{
			throw new APIInvalidCredentials(
				sprintf(
					'Custosio Connect refuses the user of this API Token (HTTP %d); it must be a Super User.',
					$response->getStatusCode()
				)
			);
		}

		$document = json_decode($this->sanitizeJson($bodyContent));

		if ($response->getStatusCode() !== 200 || !isset($document->data))
		{
			$this->container->segment->setFlash('site_connection_http_code', $response->getStatusCode());

			throw new APIApplicationIsBroken(
				sprintf('The API application does not work property (HTTP %d)', $response->getStatusCode())
			);
		}
	}

	private function isJsonApiError(string $body): bool
	{
		$document = json_decode($this->sanitizeJson($body), true);

		return is_array($document) && !empty($document['errors']) && is_array($document['errors']);
	}

	/**
	 * Only a "not found" which the API application itself reports says anything about its plugins. Anything else means
	 * the request never reached it. Joomla 3 sites keep the help about their own connector plugin.
	 */
	private function notFoundDiagnosis(string $body): RuntimeException
	{
		if ($this->isJsonApiError($body) || str_ends_with(rtrim((string) $this->url, '/'), '/panopticon_api'))
		{
			return new WebServicesInstallerNotEnabled(
				'Cannot list installed extensions. Web Services - Installer is not enabled.'
			);
		}

		return new APIEndpointNotFound(
			'This address does not answer like a Joomla API endpoint (HTTP 404). Please check the URL of the site.'
		);
	}

	private function accessRefusedDiagnosis(): APIAccessRefused
	{
		return new APIAccessRefused(
			'The server refused the request (HTTP 401) without saying whether the token or an access restriction is the reason.'
		);
	}

	private function isHttpAuthenticationChallenge(ResponseInterface $response): bool
	{
		return $response->getStatusCode() === 401
			&& preg_match('/^\s*(Basic|Digest|Negotiate|NTLM)\b/i', $response->getHeaderLine('WWW-Authenticate')) === 1;
	}

	private function passwordProtectionDiagnosis(): FrontendPasswordProtection
	{
		return new FrontendPasswordProtection(
			'The web server asks for a password before the API can be reached (HTTP 401).'
		);
	}

}
