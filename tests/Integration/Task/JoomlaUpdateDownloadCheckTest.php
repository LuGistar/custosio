<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Task\Status;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\JoomlaUpdate;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use ArrayObject;
use Awf\Registry\Registry;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;
use RuntimeException;

/**
 * What the core update task does with the `check` the connector reports for a downloaded package.
 */
class JoomlaUpdateDownloadCheckTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;
	use StubHttpTrait;

	private const UNVERIFIED = 'was not verified against checksums';

	private Site $site;

	private ArrayObject $log;

	/** @var string[] Method and API path of every request the task made */
	private array $requests = [];

	/** @var array Attributes of the chunked download response, on top of the defaults */
	private array $chunk = [];

	/** @var array Attributes of the single part download response, on top of the defaults */
	private array $single = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->site     = $this->makeAccessSite(null);
		$this->log      = new ArrayObject();
		$this->requests = [];

		$this->stubHttp(function (RequestInterface $request): Response {
			$path             = preg_replace('#^.*/v1/panopticon/#', '', $request->getUri()->getPath());
			$this->requests[] = $request->getMethod() . ' ' . $path;

			$attributes = match ($path)
			{
				'core/update/download/chunked' => $this->chunk + [
						'basename' => 'joomla.zip', 'url' => 'https://downloads.example.test/joomla.zip',
						'size' => 100, 'offset' => 100, 'chunk_index' => 1, 'done' => true, 'error' => null,
					],
				'core/update/download' => $this->single + ['basename' => 'joomla.zip'],
				default => [],
			};

			return new Response(200, [], json_encode(['data' => ['type' => 'x', 'attributes' => $attributes]]));
		});
	}

	protected function tearDown(): void
	{
		$this->restoreHttp();

		parent::tearDown();
	}

	/** One run of the task, exactly as the task runner calls it. */
	private function step(Registry $storage): int
	{
		$logger = new class($this->log) extends AbstractLogger {
			public function __construct(private readonly ArrayObject $log) {}

			public function log($level, string|\Stringable $message, array $context = []): void
			{
				$this->log[] = $level . ' ' . $message;
			}
		};

		$task = new JoomlaUpdate($this->container);
		$task->setLogger($logger);

		return $task((object) ['site_id' => (int) $this->site->getId(), 'params' => new Registry()], $storage);
	}

	private function downloadStorage(): Registry
	{
		$storage = new Registry();
		$storage->set('fsm.state', 'download');
		$storage->set('email_error', false);

		return $storage;
	}

	private function logged(): string
	{
		return implode("\n", $this->log->getArrayCopy());
	}

	private function failedReports(): int
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select($db->qn('context'))
			->from($db->qn('#__reports'))
			->where($db->qn('site_id') . ' = ' . (int) $this->site->getId());

		return count(
			array_filter(
				$db->setQuery($query)->loadColumn() ?: [],
				fn($context) => (json_decode($context, true)['success'] ?? null) === false
			)
		);
	}

	public static function acceptedChunkResults(): array
	{
		return [
			'check true'                      => [['check' => true], false],
			'check null'                      => [['check' => null], true],
			'no check (connector up to 1.2.2)' => [[], true],
		];
	}

	#[DataProvider('acceptedChunkResults')]
	public function testChunkedDownloadContinuesWithTheUpdate(array $chunk, bool $unverified): void
	{
		$this->chunk = $chunk;
		$storage     = $this->downloadStorage();

		$this->assertSame(Status::WILL_RESUME->value, $this->step($storage));
		$this->assertSame('beforeEvents', $storage->get('fsm.state'));
		$this->assertSame('chunk', $storage->get('update.mode'));
		$this->assertNotContains('POST core/update/download', $this->requests);

		if ($unverified)
		{
			$this->assertStringContainsString(self::UNVERIFIED, $this->logged());
			// The Update Doctor must not read the note as a checksum failure
			$this->assertDoesNotMatchRegularExpression('/invalid checksum/i', $this->logged());
		}
		else
		{
			$this->assertStringNotContainsString(self::UNVERIFIED, $this->logged());
		}
	}

	public function testRejectedChunkedDownloadIsDownloadedAgainInOnePart(): void
	{
		$this->chunk  = ['check' => false];
		$this->single = ['check' => true];
		$storage      = $this->downloadStorage();

		$this->assertSame(Status::WILL_RESUME->value, $this->step($storage));
		$this->assertSame('download', $storage->get('fsm.state'), 'A rejected package must not move the update on');
		$this->assertSame('single', $storage->get('update.mode'));

		$this->assertSame(Status::WILL_RESUME->value, $this->step($storage));
		$this->assertSame('beforeEvents', $storage->get('fsm.state'));
		$this->assertContains('POST core/update/download', $this->requests);
		$this->assertTrue($storage->get('update.check'));
	}

	public static function refusedSingleResults(): array
	{
		return [
			'check false'       => [['check' => false]],
			'check null'        => [['check' => null]],
			'no check'          => [[]],
			'check not boolean' => [['check' => 'false']],
		];
	}

	#[DataProvider('refusedSingleResults')]
	public function testSinglePartDownloadStopsTheUpdate(array $single): void
	{
		$this->chunk  = ['check' => false];
		$this->single = $single;
		$storage      = $this->downloadStorage();
		$message      = $this->container->language->text('PANOPTICON_TASK_JOOMLAUPDATE_ERR_INVALID_CHECKSUM');

		$this->step($storage);

		try
		{
			$this->step($storage);
			$this->fail('The task must stop on a package which was not accepted');
		}
		catch (RuntimeException $e)
		{
			$this->assertSame($message, $e->getMessage());
		}

		$this->assertSame('download', $storage->get('fsm.state'));
		$this->assertNull($storage->get('update.check'));
		$this->assertStringContainsString('critical ' . $message, $this->logged());
		$this->assertSame(1, $this->failedReports());
		$this->assertSame(
			[
				'GET core/update', 'POST core/update/download/chunked',
				'GET core/update', 'POST core/update/download',
			],
			$this->requests,
			'Nothing may follow the refused download, in particular no activation of the extraction script'
		);
	}
}
