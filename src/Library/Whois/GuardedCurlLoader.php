<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Whois;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use Akeeba\Panopticon\Library\Security\ForbiddenIpRanges;
use Iodev\Whois\Exceptions\ConnectionException;
use Iodev\Whois\Loaders\CurlLoader;

/**
 * WHOIS transport which applies the Forbidden IP Ranges policy.
 *
 * It does not go through the HTTP factory, and the server it contacts may be named by another server's response.
 */
class GuardedCurlLoader extends CurlLoader
{
	public function __construct(private readonly Container $container, int $timeout = 3)
	{
		parent::__construct($timeout);
	}

	/** @inheritdoc */
	public function loadText($whoisHost, $query)
	{
		$forbidden = ForbiddenIpRanges::fromConfig($this->container);

		if ($forbidden->isEmpty())
		{
			return parent::loadText($whoisHost, $query);
		}

		$name      = ForbiddenIpRanges::canonicalHost((string) $whoisHost);
		$addresses = $forbidden->resolveForConnection($name);

		if ($addresses === [] || array_filter($addresses, $forbidden->isForbiddenIp(...)) !== [])
		{
			$this->container->loggerFactory->get('panopticon')->notice('Refused WHOIS query: host not allowed.');

			throw new ConnectionException('WHOIS server is not reachable');
		}

		// Connect to the checked addresses only.
		$this->setOptions(
			[
				CURLOPT_RESOLVE => [
					sprintf(
						'%s:43:%s',
						$name,
						implode(',', array_map(fn(string $ip) => str_contains($ip, ':') ? "[$ip]" : $ip, $addresses))
					),
				],
			]
		);

		return parent::loadText($name, $query);
	}
}
