<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SoftwareVersions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Library\Version\Version;
use DateInterval;
use DateTime;
use DateTimeZone;
use GuzzleHttp\ClientInterface;

class PhpVersion
{
	use EolDataTrait;

	private const API_ENDPOINT = 'https://endoflife.date/api/php.json';

	private DateTime $expiration;

	public function __construct(private ?Container $container = null, private ?ClientInterface $httpClient = null)
	{
		$this->container ??= Factory::getContainer();

		$today            = $this->container->dateFactory();
		$this->expiration = (clone $today)->add(new DateInterval('P1W'));

		if (empty($this->httpClient))
		{
			$interval = $today->diff($this->expiration);

			$this->httpClient = $this->container->httpFactory->makeClient(
				cacheTTL: $interval->days * 86400
			);
		}
	}

	public function getVersionInformation(string $version): object
	{
		$version = Version::create($version)->versionFamily();
		$phpInfo = $this->getPhpEolInformation();

		$ret = (object) [
			'unknown'   => true,
			'supported' => false,
			'eol'       => false,
			'latest'    => null,
			'dates'     => (object) [
				'activeSupport' => null,
				'eol'           => null,
			],
		];

		if (!array_key_exists($version, $phpInfo))
		{
			return $ret;
		}

		$ret->unknown = false;
		$ret->latest  = $phpInfo[$version]->latestVersion;
		$ret->dates   = (object) [
			'activeSupport' => $phpInfo[$version]->activeSupport,
			'eol'           => $phpInfo[$version]->eol,
		];

		$today          = $this->container->dateFactory();
		$ret->eol       = $ret->dates->eol->diff($today)->invert === 0;
		$ret->supported = !$ret->eol && !empty($ret->dates->activeSupport) && $ret->dates->activeSupport->diff($today)->invert === 1;

		return $ret;
	}

	public function getMinimumSupportedBranch(): ?string
	{
		$phpInfo = $this->getPhpEolInformation();

		// NULL when the EOL data is unavailable (B28 family) or has too few branches.
		return isset(array_keys($phpInfo)[2]) ? (string) array_keys($phpInfo)[2] : null;
	}

	public function getRecommendedSupportedBranch(): ?string
	{
		$phpInfo = $this->getPhpEolInformation();

		// NULL when the EOL data is unavailable (B28 family) or has too few branches.
		return isset(array_keys($phpInfo)[1]) ? (string) array_keys($phpInfo)[1] : null;
	}

	public function getLatestBranch(): ?string
	{
		$phpInfo = $this->getPhpEolInformation();

		// NULL when the EOL data is unavailable (B28 family) or has too few branches.
		return isset(array_keys($phpInfo)[0]) ? (string) array_keys($phpInfo)[0] : null;
	}

	public function isEOL(string $version): bool
	{
		$versionInformation = $this->getVersionInformation($version);

		// Without the lookups nothing is known about any version, which is no reason to warn.
		return $this->isEnabled() && ($versionInformation->unknown || $versionInformation->eol);
	}

	public function isSecurity(string $version): bool
	{
		$versionInformation = $this->getVersionInformation($version);

		return !$versionInformation->unknown && !$versionInformation->eol && !$versionInformation->supported;
	}

	public function getPhpEolInformation(): array
	{
		return $this->getEolData(
			self::API_ENDPOINT,
			'php_versions',
			function (array $rawData): array {
				$timezone = new DateTimeZone('UTC');
				$ret      = [];

				foreach ($rawData as $rawItem)
				{
					if (!is_object($rawItem) || !isset($rawItem->cycle, $rawItem->support, $rawItem->eol, $rawItem->releaseDate, $rawItem->latest))
					{
						throw new \UnexpectedValueException('Malformed PHP release entry');
					}

					$ret[$rawItem->cycle] = (object) [
						'activeSupport' => new DateTime($rawItem->support, $timezone),
						'eol'           => new DateTime($rawItem->eol, $timezone),
						'releaseDate'   => new DateTime($rawItem->releaseDate, $timezone),
						'latestVersion' => $rawItem->latest,
					];
				}

				return $ret;
			}
		);
	}
}
