<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SelfUpdate;

defined('AKEEBA') || die;

/**
 * The contents of update.json. Parse it only after its signature has been verified.
 *
 * The caller checks in this order: parse(), assertCurrent(), assertChannels(), latestFor().
 */
final class Metadata
{
	private const PRODUCT = 'panopticon-community-central';

	private const STABLE_VERSION = '/^\d+\.\d+\.\d+$/D';

	private const BETA_VERSION = '/^\d+\.\d+\.\d+-(beta|rc)\.[1-9]\d*$/D';

	/** Alphas are installed by hand: a valid installed version, never a release in update.json */
	private const ALPHA_VERSION = '/^\d+\.\d+\.\d+-alpha\.[1-9]\d*$/D';

	/** The time format of `issued` and `expires`; values in it sort like the times they stand for */
	private const TIME_FORMAT = 'Y-m-d\TH:i:s\Z';

	/**
	 * @param   VersionInformation[]  $releases
	 */
	private function __construct(
		public readonly string $issued,
		public readonly string $expires,
		public readonly array  $releases
	) {
	}

	/**
	 * Is this a version number self-update understands? Development builds (e.g. `dev`) are not.
	 */
	public static function isSupportedVersion(string $version): bool
	{
		return preg_match(self::STABLE_VERSION, $version) === 1 || preg_match(self::BETA_VERSION, $version) === 1
		       || preg_match(self::ALPHA_VERSION, $version) === 1;
	}

	/**
	 * Checks the format, the product and the type of every field.
	 *
	 * @throws  VerificationException
	 */
	public static function parse(string $json): self
	{
		$data = json_decode($json);

		self::ensure(
			$data instanceof \stdClass && ($data->schema ?? null) === 1 && ($data->product ?? null) === self::PRODUCT
			&& self::timestamp($data->issued ?? null) !== null && self::timestamp($data->expires ?? null) !== null
			&& is_array($data->releases ?? null)
		);

		$releases = [];

		foreach ($data->releases as $release)
		{
			self::ensure(
				$release instanceof \stdClass
				&& in_array($release->channel ?? null, ['stable', 'beta'], true)
				&& is_string($release->version ?? null)
				&& !isset($releases[$release->version])
				&& self::isHttpsUrl($release->download ?? null)
				&& is_string($release->sha256 ?? null) && preg_match('/^[0-9a-f]{64}$/iD', $release->sha256)
				&& is_int($release->size ?? null) && $release->size > 0
				&& is_string($release->php_min ?? null) && preg_match('/^\d+\.\d+(\.\d+)?$/D', $release->php_min)
				&& (!isset($release->info_url) || self::isHttpsUrl($release->info_url))
				&& is_string($release->notes ?? null)
			);

			$info               = new VersionInformation();
			$info->channel      = $release->channel;
			$info->version      = $release->version;
			$info->downloadUrl  = $release->download;
			$info->sha256       = strtolower($release->sha256);
			$info->size         = $release->size;
			$info->phpMin       = $release->php_min;
			$info->infoUrl      = $release->info_url ?? null;
			$info->releaseNotes = $release->notes;

			if (property_exists($release, 'upgrade_from'))
			{
				self::ensure(
					is_string($release->upgrade_from)
					&& self::isSupportedVersion($release->upgrade_from)
					&& version_compare($release->upgrade_from, $release->version, '<')
				);
				$info->upgradeFrom = $release->upgrade_from;
			}

			if (property_exists($release, 'db_min'))
			{
				$info->dbMin = self::parseDatabaseMinimum($release->db_min);
			}

			$releases[$release->version] = $info;
		}

		return new self($data->issued, $data->expires, array_values($releases));
	}

	/**
	 * Refuses information which is from the future, older than what was accepted before, or no longer valid.
	 *
	 * @param   int          $now         The current Unix time.
	 * @param   string|null  $lastIssued  The newest `issued` accepted so far.
	 *
	 * @throws  VerificationException
	 */
	public function assertCurrent(int $now, ?string $lastIssued): void
	{
		$issued  = self::timestamp($this->issued);
		$expires = self::timestamp($this->expires);

		if ($issued > $now + 86400)
		{
			throw new VerificationException(UpdateError::IssuedInFuture);
		}

		if ($lastIssued !== null && $issued < self::timestamp($lastIssued))
		{
			throw new VerificationException(UpdateError::Rollback);
		}

		self::ensure($expires > $issued && $expires - $issued <= 120 * 86400);

		if ($now >= $expires)
		{
			throw new VerificationException(UpdateError::Expired);
		}
	}

	/**
	 * A version number which contradicts its channel rejects the whole file.
	 *
	 * @throws  VerificationException
	 */
	public function assertChannels(): void
	{
		foreach ($this->releases as $release)
		{
			$pattern = $release->channel === 'stable' ? self::STABLE_VERSION : self::BETA_VERSION;

			if (preg_match($pattern, $release->version) !== 1)
			{
				throw new VerificationException(UpdateError::WrongChannel);
			}
		}
	}

	/**
	 * The highest version offered to the installed one. A pre-release follows the beta channel, which includes the
	 * stable releases; a stable installation only sees stable releases.
	 */
	public function latestFor(string $installed): ?VersionInformation
	{
		$latest = $this->visibleReleases($installed, null)[0] ?? null;

		// The legacy updater cannot verify these requirements. A newer release needs the new selection API.
		if ($latest !== null && version_compare($latest->version, $installed, '>'))
		{
			self::ensure($latest->upgradeFrom === null && $latest->dbMin === null);
		}

		return $latest;
	}

	/**
	 * @param   string|null                $channel   'stable' or 'beta'; NULL follows the installed version.
	 * @param   \Closure(): DatabaseVersion  $database  Read only if a candidate needs a database version.
	 * @return  array{?VersionInformation, ?UpdateError}
	 */
	public function offerFor(string $installed, ?string $channel, string $phpVersion, \Closure $database): array
	{
		$visible = $this->visibleReleases($installed, $channel);
		$latest  = $visible[0] ?? null;
		$error   = null;
		$db      = null;

		foreach ($visible as $release)
		{
			if (version_compare($release->version, $installed, '<='))
			{
				break;
			}

			$obstacle = null;

			if ($release->upgradeFrom !== null && version_compare($installed, $release->upgradeFrom, '<'))
			{
				$obstacle = UpdateError::UpgradeStepRequired;
			}
			elseif (version_compare($phpVersion, $release->phpMin, '<'))
			{
				$obstacle = UpdateError::PhpTooOld;
			}
			elseif ($release->dbMin !== null)
			{
				$db ??= $database();

				if (version_compare($db->version, $release->dbMin[$db->type], '<'))
				{
					$obstacle = UpdateError::DbTooOld;
				}
			}

			if ($obstacle === null)
			{
				return [$release, null];
			}

			$error ??= $obstacle;
		}

		return [$latest, $error];
	}

	/**
	 * Are pre-releases offered? Only on the `beta` channel, or without a channel to an installed pre-release.
	 *
	 * @param   string|null  $channel  'stable' or 'beta'; NULL follows the installed version.
	 */
	public static function followsBeta(string $installed, ?string $channel): bool
	{
		$prerelease = preg_match(self::BETA_VERSION, $installed) === 1
		              || preg_match(self::ALPHA_VERSION, $installed) === 1;

		return $channel === 'beta' || ($channel === null && $prerelease);
	}

	/** @return list<VersionInformation> Visible releases, highest version first. */
	private function visibleReleases(string $installed, ?string $channel): array
	{
		$beta    = self::followsBeta($installed, $channel);
		$visible = array_filter(
			$this->releases, static fn(VersionInformation $release) => $beta || $release->channel === 'stable'
		);
		usort(
			$visible,
			static fn(VersionInformation $a, VersionInformation $b) => version_compare($b->version, $a->version)
		);

		return $visible;
	}

	/** @return array{mysql: string, mariadb: string} */
	private static function parseDatabaseMinimum(mixed $value): array
	{
		self::ensure($value instanceof \stdClass && count(get_object_vars($value)) === 2);

		$minimum = [];

		foreach (['mysql', 'mariadb'] as $type)
		{
			$version = $value->$type ?? null;
			self::ensure(is_string($version) && preg_match('/^\d+\.\d+\.\d+$/D', $version) === 1);
			$minimum[$type] = $version;
		}

		return $minimum;
	}

	/**
	 * The Unix time of an exactly formatted timestamp, NULL for anything else.
	 */
	public static function timestamp(mixed $value): ?int
	{
		if (!is_string($value) || str_contains($value, "\0"))
		{
			return null;
		}

		$date = \DateTimeImmutable::createFromFormat('!' . self::TIME_FORMAT, $value, new \DateTimeZone('UTC'));

		// The round trip rejects overflowing values such as month 13.
		return $date !== false && $date->format(self::TIME_FORMAT) === $value ? $date->getTimestamp() : null;
	}

	private static function isHttpsUrl(mixed $url): bool
	{
		if (!is_string($url))
		{
			return false;
		}

		$parts = parse_url($url);

		return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && !empty($parts['host']);
	}

	private static function ensure(mixed $condition): void
	{
		if (!$condition)
		{
			throw new VerificationException(UpdateError::InvalidMetadata);
		}
	}
}
