<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use Akeeba\Panopticon\Library\SelfUpdate\DownloadFailedException;
use Akeeba\Panopticon\Library\SelfUpdate\DatabaseVersion;
use Akeeba\Panopticon\Library\SelfUpdate\KeyList;
use Akeeba\Panopticon\Library\SelfUpdate\Metadata;
use Akeeba\Panopticon\Library\SelfUpdate\Signature;
use Akeeba\Panopticon\Library\SelfUpdate\TrustAnchor;
use Akeeba\Panopticon\Library\SelfUpdate\UnverifiablePackageException;
use Akeeba\Panopticon\Library\SelfUpdate\UpdateError;
use Akeeba\Panopticon\Library\SelfUpdate\UpdateInformation;
use Akeeba\Panopticon\Library\SelfUpdate\VerificationException;
use Akeeba\Panopticon\Library\SelfUpdate\VersionInformation;
use Awf\Mvc\Model;
use Exception;
use FilesystemIterator;
use GuzzleHttp\Psr7\DroppingStream;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\RequestOptions;
use Psr\Cache\InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Contracts\Cache\CacheInterface;
use UnexpectedValueException;
use ZipArchive;

/**
 * Self-update (integrated update) Model
 *
 * @since  1.0.0
 */
class Selfupdate extends Model
{
	/** Transfer limits of the update information, in bytes */
	private const MAX_METADATA_SIZE = 65536;
	private const MAX_KEYS_SIZE = 4096;

	private const MAX_SIGNATURE_SIZE = 4096;

	/** How long the update information is cached, and how long an unusable one is, in seconds */
	private const CACHE_LIFETIME = 21600;

	private const ERROR_LIFETIME = 300;

	/** The row of #__akeeba_common holding the newest `issued` time accepted so far */
	private const ISSUED_KEY = 'selfupdate.issued';
	private const KEYS_KEY_PREFIX = 'selfupdate.keys.';

	/**
	 * Third-party dependency files which need to be removed before extracting the update package.
	 *
	 * This can also be used to remove files which, when present after the update file's extraction, would cause the
	 * application to fail.
	 */
	private const DEPS_FILES = [];

	/**
	 * Folders with third-party dependencies which need to be removed before extracting the update package.
	 *
	 * The idea is that the contents of these folders may vary wildly from one version of Panopticon to the next, and we
	 * do not want to have to figure out how to track the individual files and folders which need to be deleted.
	 *
	 * This can also be used to remove folders which, when present after the update file's extraction, would cause the
	 * application to fail.
	 */
	private const DEPS_FOLDERS = [
		'vendor',
		'media/ace',
		'media/choices',
		'media/tinymce',
	];

	/**
	 * Old files to delete AFTER the update is finished.
	 *
	 * The application must not break when these files are present.
	 */
	private const REMOVE_FILES = [
		// Obsolete file
		'phpinfo.php',
		// Moved traits in 1.0.5
		'src/Application/DefaultConfigurationTrait.php',
		'src/Model/AdminToolsIntegrationTrait.php',
		'src/Model/AkeebaBackupIntegrationTrait.php',
		'src/Model/FormatFilesizeTrait.php',
		'src/Model/UserAvatarTrait.php',
		'src/Task/AdminToolsTrait.php',
		'src/Task/ApiRequestTrait.php',
		'src/Task/EnqueueExtensionUpdateTrait.php',
		'src/Task/EnqueueJoomlaUpdateTrait.php',
		'src/Task/SiteNotificationemailTrait.php',
	];

	/**
	 * Old folders to delete AFTER the update is finished.
	 *
	 * The application must not break when these folders are present.
	 */
	private const REMOVE_FOLDERS = [
		'src/Library/JoomlaVersion',
		'src/Library/PhpVersion',
	];

	/**
	 * @var string The currently installed version
	 */
	private string $currentVersion;

	private TrustAnchor $anchor;

	/** The release the last successful package verification was made against */
	private ?VersionInformation $verifiedRelease = null;

	public function __construct(?Container $container = null)
	{
		parent::__construct($container);

		// The container values exist for user_code/bootstrap.php (own update server) and the tests.
		$this->currentVersion = (string) ($this->container['selfupdateInstalledVersion']
		                                  ?? (defined('AKEEBA_PANOPTICON_VERSION') ? AKEEBA_PANOPTICON_VERSION : 'dev'));
		$this->anchor         = new TrustAnchor(
			$this->container['primaryUpdateUrl'] ?? null,
			$this->container['updateKeysUrl'] ?? null,
			$this->container['updateRootKeys'] ?? null
		);
	}

	/**
	 * Are both update addresses and the ordered root keys configured, and are update checks not switched off?
	 *
	 * @return  bool
	 */
	public function isEnabled(): bool
	{
		return $this->channel() !== 'off' && $this->anchor->isConfigured();
	}

	/**
	 * The channel updates are actually taken from: 'off', 'stable' or 'beta' (which includes stable releases).
	 */
	public function effectiveChannel(): string
	{
		$channel = $this->channel();

		if ($channel === 'off')
		{
			return 'off';
		}

		return Metadata::followsBeta($this->currentVersion, $channel) ? 'beta' : 'stable';
	}

	/**
	 * Is the installed version a pre-release?
	 */
	public function isPrerelease(): bool
	{
		return Metadata::followsBeta($this->currentVersion, null);
	}

	/**
	 * Does this installation run inside our Docker image? Such installations are updated by replacing the image.
	 */
	public function isRunningInDocker(): bool
	{
		return defined('APATH_IN_DOCKER') && constant('APATH_IN_DOCKER');
	}

	/**
	 * Is the sodium extension available? There is no fallback for verifying signatures without it.
	 */
	public function hasSodium(): bool
	{
		return extension_loaded('sodium');
	}

	/**
	 * The current Unix time.
	 */
	protected function now(): int
	{
		return time();
	}

	/**
	 * Is this a well-formed absolute HTTPS URL with a host?
	 */
	private static function isHttpsUrl(?string $url): bool
	{
		if (!is_string($url) || trim($url) === '')
		{
			return false;
		}

		$parts = parse_url(trim($url));

		return is_array($parts)
		       && strtolower($parts['scheme'] ?? '') === 'https'
		       && !empty($parts['host']);
	}

	/**
	 * Is this a well-formed SHA-256 checksum in hexadecimal notation?
	 */
	private static function isSha256(?string $value): bool
	{
		return is_string($value) && preg_match('/^[0-9a-f]{64}$/iD', $value) === 1;
	}

	/**
	 * The cache key is bound to the trust anchor: information from another source or for other keys is never reused.
	 */
	private function cacheKey(): string
	{
		$parts = [$this->anchor->url, $this->anchor->keysUrl];

		foreach ($this->anchor->rootKeys as $id => $key)
		{
			$parts[] = base64_encode((string) $id . $key);
		}

		return 'selfupdate_v2_' . hash('sha256', implode("\n", $parts));
	}

	/**
	 * Request options for the update information and the package. Redirects must stay on HTTPS.
	 */
	private function getRequestOptions(float $timeout): array
	{
		$options = $this->container->httpFactory->getDefaultRequestOptions();

		$options[RequestOptions::TIMEOUT]         = $timeout;
		$options[RequestOptions::ALLOW_REDIRECTS] = ['max' => 5, 'protocols' => ['https']];

		return $options;
	}

	/**
	 * Downloads a URL into an open file, stopping as soon as the response exceeds the limit.
	 *
	 * @param   string    $url      The URL to download.
	 * @param   resource  $handle   The file to write to; it stays open.
	 * @param   int       $limit    The maximum size in bytes.
	 * @param   float     $timeout  Timeout in seconds.
	 *
	 * @return  bool  False when the response is larger than the limit.
	 * @throws  \Throwable  The transfer failed.
	 */
	private function transfer(string $url, $handle, int $limit, float $timeout): bool
	{
		$stream  = Utils::streamFor($handle);
		$options = $this->getRequestOptions($timeout);

		// One byte more than allowed is enough to tell that the response is too large.
		$options[RequestOptions::SINK] = new DroppingStream($stream, $limit + 1);

		// All hops of a redirect share the sink: start over with every response.
		$options[RequestOptions::ON_HEADERS] = static function () use ($handle) {
			ftruncate($handle, 0);
			rewind($handle);
		};

		try
		{
			$response = $this->container->httpFactory->makeClient(cache: false)->get($url, $options);

			if ($response->getStatusCode() !== 200)
			{
				throw new RuntimeException(
					'Unexpected HTTP status ' . $response->getStatusCode(), $response->getStatusCode()
				);
			}
		}
		catch (\Throwable $e)
		{
			if (fstat($handle)['size'] <= $limit)
			{
				throw $e;
			}
		}
		finally
		{
			// Otherwise destroying the stream would close the caller's file.
			$stream->detach();
		}

		return fstat($handle)['size'] <= $limit;
	}

	/**
	 * Downloads the two signed documents, starting with the root-signed key list.
	 *
	 * @return array{time: int, keys: ?string, keysSignature: ?string, json: ?string, signature: ?string}
	 */
	private function fetchUpdateFiles(): array
	{
		$files = [
			'keys'          => [$this->anchor->keysUrl, self::MAX_KEYS_SIZE],
			'keysSignature' => [self::signatureUrl($this->anchor->keysUrl), self::MAX_SIGNATURE_SIZE],
			'json'          => [$this->anchor->url, self::MAX_METADATA_SIZE],
			'signature'     => [self::signatureUrl($this->anchor->url), self::MAX_SIGNATURE_SIZE],
		];
		$entry = ['time' => $this->now()] + array_fill_keys(array_keys($files), null);

		foreach ($files as $name => [$url, $limit])
		{
			$handle = fopen('php://temp', 'w+b');

			try
			{
				if (!$this->transfer($url, $handle, $limit, 5.0))
				{
					$this->warn('Cannot load the update information (' . $name . '): the response is too large');

					break;
				}

				rewind($handle);
				$entry[$name] = stream_get_contents($handle);
			}
			catch (\Throwable $e)
			{
				$this->warn('Cannot load the update information (' . $name . ')', $e);

				break;
			}
			finally
			{
				fclose($handle);
			}
		}

		return $entry;
	}

	/**
	 * Verifies the update information. Nothing of an earlier verification is reused.
	 */
	private function evaluate(array $entry): UpdateInformation
	{
		$info                     = new UpdateInformation();
		$info->lastCheckTimestamp = $entry['time'];

		try
		{
			if (!is_string($entry['keys']) || !is_string($entry['keysSignature']))
			{
				throw new VerificationException(UpdateError::Unreachable);
			}

			$roots   = $this->anchor->rootKeys;
			$keyList = KeyList::verify($entry['keys'], $entry['keysSignature'], $roots);
			$before  = $this->readKeyCounters();
			$keyList->assertNotSuperseded($before, $roots);
			$keyList->assertTimes($this->now());
			$this->storeKeyCounter($keyList->rootId, $keyList->version, $before[$keyList->rootId] ?? null);

			$after = $this->readKeyCounters();

			if (($after[$keyList->rootId] ?? 0) < $keyList->version)
			{
				throw new VerificationException(UpdateError::Storage);
			}

			$keyList->assertNotSuperseded($after, $roots);

			if (!is_string($entry['json']) || !is_string($entry['signature']))
			{
				throw new VerificationException(UpdateError::Unreachable);
			}

			Signature::assertValid($entry['json'], $entry['signature'], $keyList->keys);
			$metadata   = Metadata::parse($entry['json']);
			$lastIssued = $this->readLastIssued();
			$metadata->assertCurrent($this->now(), $lastIssued);
			$metadata->assertChannels();
			$this->storeIssued($metadata->issued, $lastIssued);

			$stored = $this->readLastIssued();

			if ($stored === null || $stored < $metadata->issued)
			{
				throw new VerificationException(UpdateError::Storage);
			}

			if ($stored > $metadata->issued)
			{
				throw new VerificationException(UpdateError::Rollback);
			}

			[$info->latest, $info->error] = $metadata->offerFor(
				$this->currentVersion, $this->channel(), PHP_VERSION, $this->databaseVersion(...)
			);
			$info->hasUpdate = $info->error === null && $info->latest !== null
			                   && version_compare($this->currentVersion, $info->latest->version, 'lt');
		}
		catch (VerificationException $e)
		{
			$info->error = $e->error;

			if ($e->error === UpdateError::Storage)
			{
				$this->warn('Cannot read or write the self-update state', $e->getPrevious() ?? $e);
			}
		}

		return $info;
	}

	/**
	 * Logs why the update information is unavailable.
	 *
	 * Only the class of the exception and the HTTP status are logged: messages can repeat the address, including its
	 * query, or what the server sent. A failure to log is ignored, this is called where nothing may throw.
	 */
	private function warn(string $message, ?\Throwable $e = null): void
	{
		if ($e !== null)
		{
			$status  = match (true)
			{
				$e instanceof ResponseException => $e->getResponse()->getStatusCode(),
				// Thrown by transfer() itself. Other codes, e.g. of the database, are not a status.
				$e::class === RuntimeException::class && $e->getCode() >= 100 && $e->getCode() < 600 => $e->getCode(),
				default => 0,
			};
			$message .= ': ' . $e::class . ($status > 0 ? ', HTTP ' . $status : '');
		}

		try
		{
			$this->container->loggerFactory->get('selfupdate')->warning($message);
		}
		catch (\Throwable)
		{
		}
	}

	private static function signatureUrl(string $url): string
	{
		[$path, $query] = array_pad(explode('?', $url, 2), 2, null);

		return $path . '.minisig' . ($query === null ? '' : '?' . $query);
	}

	private static function isCacheEntry(mixed $entry): bool
	{
		if (!is_array($entry) || !is_int($entry['time'] ?? null))
		{
			return false;
		}

		foreach (['keys', 'keysSignature', 'json', 'signature'] as $name)
		{
			if (!array_key_exists($name, $entry) || ($entry[$name] !== null && !is_string($entry[$name])))
			{
				return false;
			}
		}

		return true;
	}

	protected function readKeyCounters(): array
	{
		$db   = $this->container->db;
		$keys = [];

		foreach (array_keys($this->anchor->rootKeys) as $id)
		{
			$keys[self::KEYS_KEY_PREFIX . bin2hex((string) $id)] = (string) $id;
		}

		try
		{
			$query = $db->getQuery(true)
				->select([$db->quoteName('key'), $db->quoteName('value')])
				->from($db->quoteName('#__akeeba_common'))
				->where($db->quoteName('key') . ' IN (' . implode(', ', array_map($db->quote(...), array_keys($keys))) . ')');
			$rows = $db->setQuery($query)->loadAssocList();
		}
		catch (\Throwable $e)
		{
			throw new VerificationException(UpdateError::Storage, $e);
		}

		$counters = [];

		foreach ($rows as $row)
		{
			$value = $row['value'];

			if (!is_string($value) || preg_match('/^\d{10}$/D', $value) !== 1
			    || (int) $value < 1 || (int) $value > KeyList::MAX_VERSION)
			{
				$this->warn('Unreadable self-update state: ' . $row['key']);
				throw new VerificationException(UpdateError::Storage);
			}

			$counters[$keys[$row['key']]] = (int) $value;
		}

		return $counters;
	}

	protected function storeKeyCounter(string $rootId, int $version, ?int $previous): void
	{
		if ($previous !== $version)
		{
			$this->storeMaximum(self::KEYS_KEY_PREFIX . bin2hex($rootId), sprintf('%010d', $version));
		}
	}

	protected function databaseVersion(): DatabaseVersion
	{
		try
		{
			$version = $this->container->db->setQuery('SELECT VERSION()')->loadResult();
		}
		catch (\Throwable $e)
		{
			throw new VerificationException(UpdateError::Storage, $e);
		}

		return DatabaseVersion::parse($version) ?? throw new VerificationException(UpdateError::Storage);
	}

	/** The configured channel; NULL when none, or nothing usable, is set. */
	protected function channel(): ?string
	{
		$channel = $this->container->appConfig->get('update_channel', '');

		return in_array($channel, ['off', 'stable', 'beta'], true) ? $channel : null;
	}

	protected function readLastIssued(): ?string
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->quoteName('value'))
			->from($db->quoteName('#__akeeba_common'))
			->where($db->quoteName('key') . ' = ' . $db->quote(self::ISSUED_KEY));

		try
		{
			$value = $db->setQuery($query)->loadResult();
		}
		catch (\Throwable $e)
		{
			throw new VerificationException(UpdateError::Storage, $e);
		}

		if ($value !== null && Metadata::timestamp($value) === null)
		{
			$this->warn('Unreadable self-update state: ' . self::ISSUED_KEY);
			throw new VerificationException(UpdateError::Storage);
		}

		return $value;
	}

	/**
	 * Remembers the newest `issued` time, in a single statement which can only move it forward.
	 */
	protected function storeIssued(string $issued, ?string $lastIssued): void
	{
		if ($issued !== $lastIssued)
		{
			$this->storeMaximum(self::ISSUED_KEY, $issued);
		}
	}

	protected function storeMaximum(string $key, string $value): void
	{
		$db     = $this->container->db;
		$column = $db->quoteName('value');
		$quoted = $db->quote($value);
		$query  = 'INSERT INTO ' . $db->quoteName('#__akeeba_common') . ' (' . $db->quoteName('key') . ', ' . $column
		          . ') VALUES (' . $db->quote($key) . ', ' . $quoted . ')'
		          . ' ON DUPLICATE KEY UPDATE ' . $column . ' = GREATEST(' . $column . ', ' . $quoted . ')';

		try
		{
			$db->setQuery($query)->execute();
		}
		catch (\Throwable $e)
		{
			throw new VerificationException(UpdateError::Storage, $e);
		}
	}

	/**
	 * Get the update information
	 *
	 * Never throws: a problem is reported in the returned object.
	 *
	 * @param   bool  $force  Set to true to bypass the update cache.
	 *
	 * @return  UpdateInformation
	 */
	public function getUpdateInformation(bool $force = false): UpdateInformation
	{
		$info = new UpdateInformation();

		if (!$this->isEnabled())
		{
			// Nothing configured, or switched off: no cache, no network request.
			$info->notConfigured = true;
			$info->disabled      = $this->channel() === 'off';

			return $info;
		}

		if (!Metadata::isSupportedVersion($this->currentVersion))
		{
			$info->error = UpdateError::UnsupportedVersion;

			return $info;
		}

		if (!$this->hasSodium())
		{
			$info->error = UpdateError::SodiumMissing;

			return $info;
		}

		try
		{
			$pool  = $this->container->cacheFactory->pool('system');
			$item  = $pool->getItem($this->cacheKey());
			$entry = !$force && $item->isHit() ? $item->get() : null;

			if (self::isCacheEntry($entry))
			{
				$info = $this->evaluate($entry);

				if ($info->error === null || $this->now() - $entry['time'] < self::ERROR_LIFETIME)
				{
					return $info;
				}
			}

			$entry = $this->fetchUpdateFiles();
			$pool->save($item->set($entry)->expiresAfter(self::CACHE_LIFETIME));

			return $this->evaluate($entry);
		}
		catch (\Throwable $e)
		{
			$this->warn('Cannot read or write the self-update state', $e);

			$info        = new UpdateInformation();
			$info->error = UpdateError::Storage;

			return $info;
		}
	}

	public function getLatestVersion(bool $force = false): ?VersionInformation
	{
		return $this->getUpdateInformation($force)->latest;
	}

	public function hasUpdate(bool $force = false): bool
	{
		return $this->getUpdateInformation($force)->hasUpdate;
	}

	/**
	 * Download the package of the available update.
	 *
	 * The update information is reloaded first. A refused or failed download leaves no package behind.
	 *
	 * @return  string  The path of the verified package.
	 * @throws  UnverifiablePackageException  The release or the file cannot be verified.
	 * @throws  DownloadFailedException       The transfer failed, or there is nowhere to store the package.
	 * @throws  RuntimeException              There is nothing to download.
	 */
	public function download(): string
	{
		$info = $this->getUpdateInformation(true);

		if ($info->notConfigured)
		{
			throw new RuntimeException(
				$info->disabled ? 'Update checks are switched off' : 'Self-update is not configured'
			);
		}

		$targetLocation = $this->getPackagePath();

		if ($info->error === UpdateError::Unreachable)
		{
			throw new DownloadFailedException('The update information could not be downloaded.');
		}

		if ($info->error !== null)
		{
			@unlink($targetLocation);

			throw new UnverifiablePackageException('Self-update is not possible: ' . $info->error->value);
		}

		$latest = $info->latest;

		if (!$info->hasUpdate || $latest === null)
		{
			throw new RuntimeException('There is no available update');
		}

		if (!self::isHttpsUrl($latest->downloadUrl) || !self::isSha256($latest->sha256) || $latest->size === null)
		{
			@unlink($targetLocation);

			throw new UnverifiablePackageException(
				'The release does not provide an HTTPS download URL, a size and a SHA-256 checksum.'
			);
		}

		// Reuse an existing package only if it matches the checksum; otherwise it is a leftover: discard it.
		if (is_file($targetLocation))
		{
			if ($this->fileMatchesRelease($targetLocation, $latest))
			{
				return $targetLocation;
			}

			@unlink($targetLocation);
		}

		$handle = @fopen($targetLocation, 'w+b');

		if ($handle === false)
		{
			throw new DownloadFailedException('The update package could not be written to the temporary directory.');
		}

		try
		{
			$complete = $this->transfer($latest->downloadUrl, $handle, $latest->size, 180.0);
			fclose($handle);
		}
		catch (\Throwable $e)
		{
			// Never leave a partial package behind.
			fclose($handle);
			@unlink($targetLocation);

			// Transport messages quote the URL and the server's response; do not show them to the user.
			throw new DownloadFailedException('The update package could not be downloaded.', 0, $e);
		}

		if (!$complete || !$this->fileMatchesRelease($targetLocation, $latest))
		{
			@unlink($targetLocation);

			throw new UnverifiablePackageException(
				'The downloaded update package does not match the size and checksum published for this release.'
			);
		}

		return $targetLocation;
	}

	/**
	 * Make sure that the file is the package of the available update, hashing it anew.
	 *
	 * Call this immediately before installing. It reloads the update information and trusts no earlier check. A file
	 * which does not match is deleted; it is kept when there is nothing to compare it with.
	 *
	 * @param   string  $path  The package file.
	 *
	 * @return  void
	 * @throws  UnverifiablePackageException  The file must not be installed.
	 */
	public function assertPackageVerified(string $path): void
	{
		$info   = $this->getUpdateInformation(true);
		$latest = $info->hasUpdate ? $info->latest : null;

		if (!self::isSha256($latest?->sha256))
		{
			throw new UnverifiablePackageException(
				'There is no available update with a SHA-256 checksum to verify the package against.'
				. ($info->error === null ? '' : ' (' . $info->error->value . ')')
			);
		}

		if (!$this->fileMatchesRelease($path, $latest))
		{
			@unlink($path);

			throw new UnverifiablePackageException(
				'The update package does not match the checksum published for this release.'
			);
		}

		$this->verifiedRelease = $latest;
	}

	/**
	 * Does the given file match the SHA-256 checksum published for the latest version?
	 *
	 * Returns FALSE when no checksum is known, so an unverifiable file is never treated as genuine.
	 *
	 * @param   string  $path  The package file.
	 *
	 * @return  bool
	 * @since   2.5.0
	 */
	public function packageMatchesLatest(string $path): bool
	{
		return $this->fileMatchesRelease($path, $this->getLatestVersion());
	}

	/**
	 * Compare a file with the checksum (and size, when known) of a release.
	 */
	private function fileMatchesRelease(string $path, ?VersionInformation $release): bool
	{
		$expected = $release?->sha256;

		clearstatcache(true, $path);

		if (!self::isSha256($expected) || !is_file($path) || !is_readable($path))
		{
			return false;
		}

		if ($release->size !== null && @filesize($path) !== $release->size)
		{
			return false;
		}

		$actual = @hash_file('sha256', $path);

		return is_string($actual) && hash_equals(strtolower($expected), $actual);
	}

	/**
	 * Where the update package is stored: only the application's own temporary directory. A shared system temporary
	 * directory would let other local users swap the file.
	 *
	 * @throws  DownloadFailedException  The directory is not writable.
	 */
	private function getPackagePath(): string
	{
		if (!defined('APATH_TMP') || !is_dir(APATH_TMP) || !is_writable(APATH_TMP))
		{
			throw new DownloadFailedException('The temporary directory is not writable.');
		}

		return APATH_TMP . '/update.zip';
	}

	/**
	 * Resolve the absolute filesystem path of the staged update package, if any.
	 *
	 * @return  string|null
	 * @since   1.4.0
	 */
	public function resolveUpdatePackagePath(): ?string
	{
		try
		{
			$candidate = $this->getPackagePath();
		}
		catch (DownloadFailedException)
		{
			return null;
		}

		return is_file($candidate) ? $candidate : null;
	}

	/**
	 * Perform the full install step on a staged update package: extract, invalidate OPcache,
	 * and clear compiled Blade templates.
	 *
	 * If `$sourceFile` is NULL, the staged package path is resolved via
	 * {@see resolveUpdatePackagePath()}. A {@see RuntimeException} is thrown when no package
	 * has been staged.
	 *
	 * @param   string|null  $sourceFile  Optional explicit package path.
	 *
	 * @return  string|null  The installed version.
	 * @throws  RuntimeException  No staged package, or extraction failed.
	 * @since   1.4.0
	 */
	public function performInstall(?string $sourceFile = null): ?string
	{
		$sourceFile = $sourceFile ?? $this->resolveUpdatePackagePath();

		if (empty($sourceFile) || !is_file($sourceFile))
		{
			throw new RuntimeException('No update package has been downloaded.');
		}

		// extract() verifies the package first
		$result = $this->extract($sourceFile);

		if ($result === false)
		{
			throw new RuntimeException('The update package could not be extracted.');
		}

		$this->invalidatePHPFiles($sourceFile);
		$this->clearCompiledTemplates();

		return $this->verifiedRelease?->version;
	}

	/**
	 * Extracts an update package
	 *
	 * The package is verified first, see assertPackageVerified(). No caller can skip this.
	 *
	 * @param   string|null  $sourceFile  The update package. Default: <temp_folder>/update.zip
	 * @param   string       $targetPath  The path to extract the update to. Default: APATH_ROOT
	 *
	 * @return  bool
	 * @since   1.0.0
	 */
	public function extract(?string $sourceFile = null, string $targetPath = APATH_ROOT): bool
	{
		if (empty($sourceFile))
		{
			$sourceFile = $this->getPackagePath();
		}

		// Before anything is deleted or written: only the package of the available update may be installed.
		$this->assertPackageVerified($sourceFile);

		// Set obscenely large limits to prevent timeout or memory exhaustion from breaking the update
		if (function_exists('ini_set'))
		{
			ini_set('max_execution_time', 3600);
			ini_set('memory_limit', '1024M');
		}

		$zip = new ZipArchive();

		// Only TRUE will do: after any error, including ER_INCONS, nothing may be deleted.
		if (($status = $zip->open($sourceFile, ZipArchive::RDONLY)) !== true)
		{
			throw new RuntimeException(
				$this->getLanguage()->sprintf('PANOPTICON_SELFUPDATE_ERR_PREFLIGHT_ARCHIVE', (int) $status)
			);
		}

		// The last point at which a failure leaves the installation untouched.
		$previousPhpTimes = $this->assertExtractable($zip, $targetPath);

		/**
		 * Before extracting, delete the third party dependency and critical folders and files (if they exist).
		 */
		$this->deleteFiles(self::DEPS_FILES);
		$this->deleteFolders(self::DEPS_FOLDERS);

		/**
		 * Extract the ZIP file.
		 */
		$result = $zip->extractTo($targetPath);

		$zip->close();

		if ($result)
		{
			$this->advanceInstalledPhpTimes($previousPhpTimes);
		}

		return $result;
	}

	/**
	 * Refuses an extraction which would fail half-way, after the dependency folders have been deleted: something which
	 * must be replaced or deleted is not writable, or there is not enough free space.
	 *
	 * @return  array<string, int>  Modification times of PHP files being replaced.
	 * @throws  RuntimeException
	 * @since   __DEPLOY_VERSION__
	 */
	private function assertExtractable(ZipArchive $zip, string $targetPath): array
	{
		$target           = rtrim($targetPath, '/\\');
		$base             = rtrim($this->container->basePath, '/\\');
		$targetRoot       = realpath($targetPath);
		$previousPhpTimes = [];

		foreach (self::DEPS_FOLDERS as $folder)
		{
			$this->assertDeletable($base . '/' . $folder);
		}

		// Do not count on the space freed by deleting; some spare room for file system overhead.
		$required = 10 * 1024 * 1024;

		for ($i = 0; $i < $zip->numFiles; $i++)
		{
			$entry     = $zip->statIndex($i);
			$name      = $entry['name'];
			$required += $entry['size'];

			if ($targetRoot !== false && str_ends_with($name, '.php'))
			{
				$installed = $targetRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $name);

				// Only record ordinary files at the exact installed path, without following a symlink.
				if (realpath($installed) === $installed && is_file($installed) && ($mtime = filemtime($installed)) !== false)
				{
					$previousPhpTimes[$installed] = $mtime;
				}
			}

			// Existing dependency folders are deleted before extracting; assertDeletable() has checked them.
			if ($target === $base
			    && array_filter(
				    self::DEPS_FOLDERS,
				    fn($folder) => str_starts_with($name, $folder . '/') && is_dir($base . '/' . $folder)
			    ))
			{
				continue;
			}

			$path  = $target . '/' . rtrim($name, '/');
			$isDir = str_ends_with($name, '/');

			if (file_exists($path))
			{
				if (is_dir($path) !== $isDir || (!$isDir && !$this->isPathWritable($path)))
				{
					$this->refuseNotWritable($path);
				}

				continue;
			}

			// The closest existing parent is where the missing folders and the file will be created.
			do
			{
				$path = dirname($path);
			} while (!file_exists($path) && $path !== dirname($path));

			if (!is_dir($path) || !$this->isPathWritable($path))
			{
				$this->refuseNotWritable($path);
			}
		}

		$folder = $target;

		while (!is_dir($folder) && $folder !== dirname($folder))
		{
			$folder = dirname($folder);
		}

		$free = $this->getFreeSpace($folder);

		// FALSE means unknown (the function may be disabled), not full.
		if ($free !== false && $free < $required)
		{
			throw new RuntimeException(
				$this->getLanguage()->sprintf(
					'PANOPTICON_SELFUPDATE_ERR_PREFLIGHT_NO_SPACE',
					(int) ceil($required / 1048576), (int) floor($free / 1048576)
				)
			);
		}

		return $previousPhpTimes;
	}

	/**
	 * A worker in another PHP SAPI cannot be invalidated with opcache_invalidate(). Give overwritten PHP files
	 * increasing timestamps, even when consecutive releases use the same deterministic archive timestamp.
	 *
	 * @param array<string, int> $previousPhpTimes
	 */
	private function advanceInstalledPhpTimes(array $previousPhpTimes): void
	{
		foreach ($previousPhpTimes as $path => $previousTime)
		{
			clearstatcache(true, $path);

			if (realpath($path) !== $path || !is_file($path) || filemtime($path) > $previousTime)
			{
				continue;
			}

			// Use touch without an explicit time where possible. Writable files need not be owned by this process.
			$touched = $previousTime < time() ? @touch($path) : @touch($path, $previousTime + 1);
			clearstatcache(true, $path);

			if (!$touched || filemtime($path) <= $previousTime)
			{
				throw new RuntimeException('Unable to refresh the modification time of an updated PHP file: ' . $path);
			}
		}
	}

	private function assertDeletable(string $folder): void
	{
		if (!is_dir($folder))
		{
			return;
		}

		if (!$this->isPathWritable(dirname($folder)) || !$this->isPathWritable($folder))
		{
			$this->refuseNotWritable($folder);
		}

		try
		{
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS),
				RecursiveIteratorIterator::SELF_FIRST
			);

			foreach ($iterator as $item)
			{
				if ($item->isDir() && !$item->isLink() && !$this->isPathWritable($item->getPathname()))
				{
					$this->refuseNotWritable($item->getPathname());
				}
			}
		}
		catch (UnexpectedValueException)
		{
			// A folder which cannot be read cannot be emptied either.
			$this->refuseNotWritable($folder);
		}
	}

	private function refuseNotWritable(string $path): never
	{
		throw new RuntimeException(
			$this->getLanguage()->sprintf('PANOPTICON_SELFUPDATE_ERR_PREFLIGHT_NOT_WRITABLE', $path)
		);
	}

	protected function isPathWritable(string $path): bool
	{
		return is_writable($path);
	}

	protected function getFreeSpace(string $folder): float|false
	{
		return function_exists('disk_free_space') ? @disk_free_space($folder) : false;
	}

	/**
	 * Invalidate OPcache for the .php files installed by extracting an update ZIP file.
	 *
	 * @param   string  $zipFilePath  The absolute filesystem path to the ZIP file.
	 * @param   string  $targetPath   The absolute filesystem path of the extraction root.
	 *
	 * @return  void
	 * @since   1.3.0
	 */
	public function invalidatePHPFiles(string $zipFilePath, string $targetPath = APATH_ROOT): void
	{
		if (!function_exists('opcache_invalidate'))
		{
			return;
		}

		$zip = new ZipArchive();
		$zip->open($zipFilePath, ZipArchive::RDONLY);

		$targetPath = rtrim($targetPath, '/\\');

		for ($i = 0; $i < $zip->numFiles; $i++)
		{
			$fileName = $zip->getNameIndex($i);

			if (!str_ends_with($fileName, '.php'))
			{
				continue;
			}

			opcache_invalidate($targetPath . '/' . ltrim($fileName, '/\\'), true);
		}

		$zip->close();

		unset($zip);
	}

	/**
	 * Clear the precompiled Blade templates after installing an update
	 *
	 * @return  void
	 * @since   1.3.0
	 */
	public function clearCompiledTemplates(): void
	{
		$this->container->fileSystem->rmdir(APATH_TMP . '/compiled_templates');
	}

	/**
	 * Executes after an update package has been extracted
	 *
	 * @return  void
	 * @since   1.0.0
	 */
	public function postUpdate()
	{
		/** @var Container $container */
		$container = $this->getContainer();

		/** @var Setup $model */
		$model = $this->getContainer()->mvcFactory->makeTempModel('Setup');
		// Check the installed default tasks
		$model->checkDefaultTasks();
		// Make sure the DB tables are installed correctly
		$model->installDatabase();
		// Replace Joomla!™ with Joomla!® in email templates
		$this->replaceJoomlaRegMarkInEmailTemplates();

		// Remove old files and folders
		$this->deleteFiles(self::REMOVE_FILES);
		$this->deleteFolders(self::REMOVE_FOLDERS);

		// Remove obsolete cache pools
		$container->cacheFactory->pool('php_versions')->clear();
		$container->cacheFactory->pool('self_update')->clear();

		// Finally, force–reload the update information. It never throws, an unreachable feed is reported in the result.
		$this->getUpdateInformation(true);
	}

	/**
	 * Clear the updates cache
	 *
	 * @return  void
	 * @throws  InvalidArgumentException
	 * @since   1.0.3
	 */
	public function bustCache()
	{
		/** @var CacheInterface $cachePool */
		$cachePool = $this->container->cacheFactory->pool('system');
		$cachePool->delete($this->cacheKey());
	}

	/**
	 * Delete files from the specified array
	 *
	 * @param   string[]  $files  An array of file paths to delete, relative to the installation's root
	 *
	 * @return  void
	 * @since   1.1.0
	 */
	private function deleteFiles(array $files): void
	{
		foreach ($files as $file)
		{
			$file = $this->container->basePath . '/' . $file;

			if (!file_exists($file))
			{
				continue;
			}

			$this->container->fileSystem->delete($file);
		}
	}

	/**
	 * Delete folders from the specified array
	 *
	 * @param   string[]  $folders  An array of folder paths to delete, relative to the installation's root
	 *
	 * @return  void
	 * @since   1.1.0
	 */
	private function deleteFolders(array $folders): void
	{
		foreach ($folders as $folder)
		{
			$folder = $this->container->basePath . '/' . $folder;

			if (!file_exists($folder) || !is_dir($folder))
			{
				continue;
			}

			$this->container->fileSystem->rmdir($folder);
		}
	}

	private function replaceJoomlaRegMarkInEmailTemplates()
	{
		$db = $this->getContainer()->db;

		$replacements = [
			'Joomla!™'       => 'Joomla!®',
			'Joomla!&trade;' => 'Joomla!&reg;',
		];

		foreach ($replacements as $from => $to)
		{
			$query = $db->getQuery(true)
				->update($db->quoteName('#__mailtemplates'))
				->set(
					[
						$db->quoteName('subject') . ' = REPLACE(' . $db->quoteName('subject') . ', ' . $db->quote($from)
						. ', '
						. $db->quote($to) . ')',
						$db->quoteName('html') . ' = REPLACE(' . $db->quoteName('html') . ', ' . $db->quote($from)
						. ', '
						. $db->quote($to) . ')',
						$db->quoteName('plaintext') . ' = REPLACE(' . $db->quoteName('plaintext') . ', ' . $db->quote(
							$from
						) . ', '
						. $db->quote($to) . ')',
					]
				)
				->where(
					[
						$db->quoteName('subject') . ' LIKE ' . $db->quote('%' . $from . '%'),
						$db->quoteName('html') . ' LIKE ' . $db->quote('%' . $from . '%'),
						$db->quoteName('plaintext') . ' LIKE ' . $db->quote('%' . $from . '%'),
					], 'OR'
				);

			try
			{
				$db->setQuery($query)->execute();
			}
			catch (Exception)
			{
				// Swallow it.
			}
		}
	}

}