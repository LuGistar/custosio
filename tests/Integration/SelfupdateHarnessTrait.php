<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use Akeeba\Panopticon\Library\Http\HttpFactory;
use Akeeba\Panopticon\Library\SelfUpdate\TrustAnchor;
use Akeeba\Panopticon\Model\Selfupdate;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use ZipArchive;

/**
 * Harness for self-update tests which use the REAL model with a mocked HTTP transport.
 *
 * Extracting a package deletes the dependency folders below the base path and writes into APATH_ROOT. The base path
 * is therefore pointed at a temporary folder with a sentinel `vendor` folder, and test packages only contain a single,
 * uniquely named marker file.
 */
trait SelfupdateHarnessTrait
{
	protected MockHandler $mock;

	/** Requests sent through the mocked HTTP transport */
	protected \ArrayObject $history;

	protected string $staged;

	protected string $sandbox;

	protected string $marker;

	private ?string $stagedBackup = null;

	private mixed $originalHttpFactory = null;

	private mixed $originalBasePath = null;

	/** minisign key id and Ed25519 key pair, generated anew for every test */
	private array $keyIds;
	private array $keyPairs;

	/** Size of the last package built by zipBytes(), announced by the next queueFeed() */
	private int $packageSize = 100;

	/** @var array{string, string} The last queued update.json and its signature */
	private array $lastFeed = ['', ''];

	protected function setUpSelfupdate(): void
	{
		$this->staged = APATH_TMP . '/update.zip';

		if (is_file($this->staged))
		{
			$this->stagedBackup = $this->staged . '.test-backup';
			rename($this->staged, $this->stagedBackup);
		}

		$this->marker  = 'su-test-marker-' . bin2hex(random_bytes(6)) . '.txt';
		$this->sandbox = sys_get_temp_dir() . '/su-test-' . bin2hex(random_bytes(6));
		mkdir($this->sandbox . '/vendor', 0777, true);
		mkdir($this->sandbox . '/target', 0777, true);
		file_put_contents($this->sandbox . '/vendor/sentinel', 'keep');

		foreach (['main', 'reserve', 'release', 'replacement'] as $name)
		{
			$this->keyIds[$name] = random_bytes(8);
			$this->keyPairs[$name] = sodium_crypto_sign_keypair();
		}

		$this->container['selfupdateInstalledVersion'] = '3.0.0';

		$this->mock    = new MockHandler([]);
		$this->history = new \ArrayObject();
		$mock          = $this->mock;
		$history       = $this->history;

		$this->originalHttpFactory = $this->container->raw('httpFactory');
		unset($this->container['httpFactory']);
		$this->container['httpFactory'] = fn($c) => new class($c, $mock, $history) extends HttpFactory {
			public function __construct(Container $container, private MockHandler $mock, private \ArrayObject $history)
			{
				parent::__construct($container);
			}

			public function makeClient(
				?HandlerStack $stack = null, array $clientOptions = [], bool $cache = true, ?int $cacheTTL = null,
				bool $singleton = true
			): Client {
				$stack = HandlerStack::create($this->mock);
				$history = $this->history;
				$stack->push(Middleware::history($history));

				return new Client(['handler' => $stack]);
			}
		};

		$this->originalBasePath = $this->container->basePath;
		unset($this->container['basePath']);
		$this->container['basePath'] = $this->sandbox;

		$this->container->cacheFactory->pool('system')->clear();
	}

	protected function tearDownSelfupdate(): void
	{
		unset(
			$this->container['primaryUpdateUrl'], $this->container['updateKeysUrl'],
			$this->container['updateRootKeys'],
			$this->container['selfupdateInstalledVersion']
		);

		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->delete($db->quoteName('#__akeeba_common'))
				->where('(' . $db->quoteName('key') . ' = ' . $db->quote('selfupdate.issued')
				        . ' OR ' . $db->quoteName('key') . ' LIKE ' . $db->quote('selfupdate.keys.%') . ')')
		)->execute();

		unset($this->container['httpFactory']);
		$this->container['httpFactory'] = $this->originalHttpFactory;

		unset($this->container['basePath']);
		$this->container['basePath'] = $this->originalBasePath;

		$this->container->cacheFactory->pool('system')->clear();

		@unlink(APATH_ROOT . '/' . $this->marker);
		@unlink($this->staged);

		if ($this->stagedBackup !== null)
		{
			rename($this->stagedBackup, $this->staged);
			$this->stagedBackup = null;
		}

		@unlink($this->sandbox . '/target/' . $this->marker);
		@unlink($this->sandbox . '/vendor/sentinel');
		@rmdir($this->sandbox . '/vendor');
		@rmdir($this->sandbox . '/target');
		@unlink($this->sandbox . '/package.zip');
		@rmdir($this->sandbox);
	}

	/**
	 * The bytes of a ZIP archive containing only the marker file.
	 */
	protected function zipBytes(string $content = 'genuine'): string
	{
		$path = $this->sandbox . '/package.zip';
		$zip  = new ZipArchive();
		$zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
		$zip->addFromString($this->marker, $content);
		$zip->close();

		$bytes             = file_get_contents($path);
		$this->packageSize = strlen($bytes);

		return $bytes;
	}

	/**
	 * The second line of the minisign `.pub` file of this test's key.
	 */
	protected function publicKey(string $key = 'release'): string
	{
		return base64_encode('Ed' . $this->keyIds[$key] . sodium_crypto_sign_publickey($this->keyPairs[$key]));
	}

	/**
	 * A `.minisig` file for the data, as minisign writes it.
	 */
	protected function sign(string $data, string $key = 'release'): string
	{
		$secretKey = sodium_crypto_sign_secretkey($this->keyPairs[$key]);
		$signature = sodium_crypto_sign_detached(sodium_crypto_generichash($data, '', 64), $secretKey);
		$comment   = 'TEST KEY';

		return "untrusted comment: test\n" . base64_encode('ED' . $this->keyIds[$key] . $signature)
		       . "\ntrusted comment: " . $comment . "\n"
		       . base64_encode(sodium_crypto_sign_detached($signature . $comment, $secretKey)) . "\n";
	}

	/**
	 * A release entry of update.json. Its channel follows from the version.
	 */
	protected function release(string $version = '99.0.0', array $changes = []): array
	{
		return array_merge(
			[
				'channel'  => str_contains($version, '-') ? 'beta' : 'stable',
				'version'  => $version,
				'download' => 'https://updates.example.invalid/p.zip',
				'sha256'   => str_repeat('a', 64),
				'size'     => $this->packageSize,
				'php_min'  => '8.3.0',
				'notes'    => 'Notes',
			], $changes
		);
	}

	/**
	 * The text of update.json, issued a minute ago and valid for 90 days.
	 */
	protected function feedJson(array $releases, array $changes = []): string
	{
		return json_encode(
			array_merge(
				[
					'schema'   => 1,
					'product'  => 'panopticon-community-central',
					'issued'   => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
					'expires'  => gmdate('Y-m-d\TH:i:s\Z', time() + 90 * 86400),
					'releases' => $releases,
				], $changes
			)
		);
	}

	/**
	 * Queue all four signed update responses.
	 */
	protected function queueSigned(string $json, ?string $signature = null): void
	{
		$this->lastFeed = [$json, $signature ?? $this->sign($json)];
		$this->requeueFeed();
	}

	/**
	 * Queue the same update information again, for a reload.
	 */
	protected function requeueFeed(): void
	{
		$this->queueKeys();

		foreach ($this->lastFeed as $body)
		{
			$this->mock->append(new Response(200, [], $body));
		}
	}

	/**
	 * Queue signed update information with a single release.
	 */
	protected function queueFeed(
		?string $sha256, string $version = '99.0.0', ?string $download = 'https://updates.example.invalid/p.zip'
	): void
	{
		$this->queueSigned(
			$this->feedJson([$this->release($version, ['sha256' => $sha256, 'download' => $download])])
		);
	}

	protected function rootId(string $key = 'main'): string
	{
		return $this->keyIds[$key];
	}

	protected function keysJson(array $changes = []): string
	{
		return json_encode(array_replace([
			'schema'  => 1,
			'product' => 'panopticon-community-keys',
			'version' => 3,
			'issued'  => gmdate('Y-m-d\TH:i:s\Z', time() - 60),
			'expires' => gmdate('Y-m-d\TH:i:s\Z', time() + 365 * 86400),
			'keys'    => [$this->publicKey()],
		], $changes), JSON_THROW_ON_ERROR);
	}

	protected function queueKeys(?string $json = null, string $root = 'main'): void
	{
		$json ??= $this->keysJson();
		$this->mock->append(new Response(200, [], $json), new Response(200, [], $this->sign($json, $root)));
	}

	protected function configureFeed(string $url = 'https://updates.example.invalid/update.json'): void
	{
		$this->container->primaryUpdateUrl = $url;
		$this->container->updateKeysUrl    = 'https://updates.example.invalid/keys.json';
		$this->container->updateRootKeys   = [$this->publicKey('main'), $this->publicKey('reserve')];
	}

	/** An anchor with placeholder keys: self-update is not configured, whatever keys the program ships with. */
	protected function configureNoFeed(): void
	{
		$this->container->primaryUpdateUrl = TrustAnchor::URL;
		$this->container->updateKeysUrl    = TrustAnchor::KEYS_URL;
		$this->container->updateRootKeys   = ['PLACEHOLDER-ROOT-KEY-MAIN', 'PLACEHOLDER-ROOT-KEY-RESERVE'];
	}

	protected function selfupdateModel(): Selfupdate
	{
		return new Selfupdate($this->container);
	}

	/**
	 * A real model in which only the listed methods are replaced.
	 *
	 * AWF derives a model's name from its class name, so the mock cannot run the constructor. It receives the state of
	 * a real instance instead.
	 */
	protected function partialSelfupdateModel(array $methods): Selfupdate
	{
		$real  = $this->selfupdateModel();
		$model = $this->getMockBuilder(Selfupdate::class)
			->disableOriginalConstructor()
			->onlyMethods($methods)
			->getMock();

		for ($class = new \ReflectionClass(Selfupdate::class); $class; $class = $class->getParentClass())
		{
			foreach ($class->getProperties() as $property)
			{
				if (!$property->isStatic() && $property->isInitialized($real))
				{
					$property->setValue($model, $property->getValue($real));
				}
			}
		}

		return $model;
	}

	protected function assertNothingExtracted(): void
	{
		$this->assertFileDoesNotExist(APATH_ROOT . '/' . $this->marker, 'The package must not be extracted');
		$this->assertFileExists($this->sandbox . '/vendor/sentinel', 'Dependencies must not be removed');
	}
}
