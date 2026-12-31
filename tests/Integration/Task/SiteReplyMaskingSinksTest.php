<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Task\AkeebaBackup;
use Akeeba\Panopticon\Task\JoomlaUpdate;
use Akeeba\Panopticon\Task\WordPressUpdate;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use ArrayObject;
use Awf\Registry\Registry;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;

/** What a site repeats of its own credentials does not reach the log or the error of a site action. */
class SiteReplyMaskingSinksTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;
	use StubHttpTrait;

	private const TOKEN = 'MRKTOKEN-c2l0ZXRva2VuZm9ydGVzdA';

	protected function tearDown(): void
	{
		$this->restoreHttp();

		parent::tearDown();
	}

	public static function chunkReplies(): array
	{
		return [
			'reply which is not the expected one' => [['note' => self::TOKEN]],
			'reply with an error text'            => [[
				'data' => ['attributes' => [
					'basename' => 'joomla.zip', 'url' => 'https://downloads.example.test/joomla.zip', 'size' => 100,
					'offset' => 0, 'chunk_index' => 0, 'done' => false, 'error' => 'Bad token ' . self::TOKEN,
				]],
			]],
		];
	}

	#[DataProvider('chunkReplies')]
	public function testTheLogOfAChunkedDownloadIsMasked(array $reply): void
	{
		$this->stubHttp(fn(RequestInterface $request) => new Response(200, [], json_encode($reply)));
		$site = $this->makeAccessSite(null, [], ['config' => ['apiKey' => self::TOKEN]]);
		$log  = $this->logger();

		$storage = new Registry();
		$storage->set('fsm.state', 'download');
		$storage->set('email_error', false);

		$task = new JoomlaUpdate($this->container);
		$task->setLogger($log);

		try
		{
			$task((object) ['site_id' => (int) $site->getId(), 'params' => new Registry()], $storage);
		}
		catch (\Exception)
		{
			// Only what was written matters here
		}

		$this->assertNotEmpty($log->entries->getArrayCopy());
		$this->assertStringNotContainsString('MRKTOKEN', implode("\n", $log->entries->getArrayCopy()));
	}

	public function testTheErrorOfAWordPressUpdateIsMasked(): void
	{
		$this->stubHttp(
			fn(RequestInterface $request) => new Response(
				200, [], json_encode(['code' => 500, 'message' => 'Rejected ' . self::TOKEN])
			)
		);
		$site = $this->makeAccessSite(null, [], ['cmsType' => 'wordpress', 'config' => ['apiKey' => self::TOKEN]]);
		$task = new WordPressUpdate($this->container);
		$task->setLogger($this->logger());

		$method = new \ReflectionMethod($task, 'runUpdate');

		try
		{
			$method->invoke($task, (object) ['site_id' => (int) $site->getId()], new Registry());
			$this->fail('Expected the update to fail');
		}
		catch (\RuntimeException $e)
		{
			// The same text is put into the failure email and the report
			$this->assertStringContainsString('Rejected', $e->getMessage());
			$this->assertStringNotContainsString('MRKTOKEN', $e->getMessage());
		}
	}

	public function testTheLogAndErrorOfABackupStepAreMasked(): void
	{
		$this->stubHttp(
			fn(RequestInterface $request) => new Response(
				200, [], json_encode(['status' => 500, 'data' => 'Rejected ' . self::TOKEN])
			)
		);
		$site = $this->makeBackupSite();
		$log  = $this->logger();

		try
		{
			$site->akeebaBackupStepBackup('id-1', $log);
			$this->fail('Expected the step to fail');
		}
		catch (\Throwable $e)
		{
			$this->assertStringContainsString('Rejected', $e->getMessage());
			$this->assertStringNotContainsString('MRKTOKEN', $e->getMessage());
		}

		$logged = implode("\n", $log->entries->getArrayCopy());

		$this->assertStringContainsString('Rejected', $logged);
		$this->assertStringNotContainsString('MRKTOKEN', $logged);
	}

	public function testTheLogOfASuccessfulBackupStepIsMasked(): void
	{
		$this->stubHttp(
			fn(RequestInterface $request) => new Response(
				200, [], json_encode([
					'status' => 200,
					'data'   => [
						'HasRun' => 1, 'Domain' => 'domain ' . self::TOKEN, 'Step' => 'step ' . self::TOKEN,
						'Substep' => 'substep ' . self::TOKEN, 'BackupID' => 'id-' . self::TOKEN,
						'Archive' => 'site-' . self::TOKEN . '.jpa', 'Progress' => 50,
					],
				])
			)
		);
		$site = $this->makeBackupSite();
		$log  = $this->logger();

		$task = new AkeebaBackup($this->container);
		$task->setLogger($log);

		$storage = new Registry();
		$storage->set('state', 'step');
		$storage->set('backupID', 'id-' . self::TOKEN);

		$task((object) ['site_id' => (int) $site->getId(), 'params' => new Registry()], $storage);

		$logged = implode("\n", $log->entries->getArrayCopy());

		$this->assertStringContainsString('substep', $logged);
		$this->assertStringNotContainsString('MRKTOKEN', $logged);
		// What is sent back to the site stays as it was received
		$this->assertSame('site-' . self::TOKEN . '.jpa', $storage->get('archive'));
	}

	private function makeBackupSite(): Site
	{
		return $this->makeAccessSite(null, [], [
			'cmsType'      => 'joomla',
			'config'       => ['apiKey' => 'another-token'],
			'akeebabackup' => [
				'info'     => ['api' => 2, 'secret' => self::TOKEN],
				'endpoint' => [
					'host' => 'https://example.test', 'endpoint' => 'index.php', 'verb' => 'GET', 'apiVersion' => 2,
					'component' => 'com_akeebabackup', 'format' => 'json', 'secret' => self::TOKEN,
				],
			],
		]);
	}

	public function testTheErrorOfSavingADownloadKeyIsMasked(): void
	{
		$this->stubHttp(
			fn(RequestInterface $request) => new Response(
				200, [], json_encode(['errors' => ['Rejected ' . self::TOKEN . ' and NEWDOWNLOADKEY']])
			)
		);
		$site = $this->makeAccessSite(null, [], [
			'config'     => ['apiKey' => self::TOKEN],
			'extensions' => ['list' => ['5' => ['downloadkey' => ['supported' => true, 'updatesites' => [1]]]]],
		]);

		try
		{
			$site->saveDownloadKey(5, 'NEWDOWNLOADKEY');
			$this->fail('Expected saving to fail');
		}
		catch (\RuntimeException $e)
		{
			$this->assertStringContainsString('Rejected', $e->getMessage());
			$this->assertStringNotContainsString('MRKTOKEN', $e->getMessage());
			$this->assertStringNotContainsString('NEWDOWNLOADKEY', $e->getMessage());
		}
	}

	private function logger(): AbstractLogger
	{
		return new class extends AbstractLogger {
			public ArrayObject $entries;

			public function __construct()
			{
				$this->entries = new ArrayObject();
			}

			public function log($level, string|\Stringable $message, array $context = []): void
			{
				$this->entries[] = $level . ' ' . $message . ' ' . json_encode($context);
			}
		};
	}
}
