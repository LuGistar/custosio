<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use Awf\Application\ApplicationServiceProvider;
use Awf\Uri\Uri;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/** A site which repeats our request back to us does not make the Connection Doctor show its credentials. */
class SiteConnectionDoctorSecretsTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;
	use StubHttpTrait;

	private const TOKEN = 'MRKTOKEN/c2l0ZQ+Zm9yLXRlc3Q=';

	private const URL_PASSWORD = 'MRKURLPW_x2Gh7k';

	private array $savedServer = [];

	private array $savedGet = [];

	private mixed $savedMvcConfig = [];

	private mixed $savedMode = null;

	protected function setUp(): void
	{
		parent::setUp();

		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}

		$this->savedMvcConfig          = $this->container['mvc_config'] ?? [];
		$this->container['mvc_config'] = [];
		$this->savedServer             = $_SERVER;
		$this->savedGet                = $_GET;
		$this->savedMode               = $this->container->appConfig->get('connection_doctor_access', 'manager');
		$this->container->appConfig->set('connection_doctor_access', 'manager');
	}

	protected function tearDown(): void
	{
		$this->restoreHttp();
		$this->container->appConfig->set('connection_doctor_access', $this->savedMode);
		$this->container['mvc_config'] = $this->savedMvcConfig;
		$_SERVER = $this->savedServer;
		$_GET    = $this->savedGet;
		Uri::reset();

		parent::tearDown();
	}

	public static function cases(): array
	{
		$cases = [];

		foreach (['super', 'manager'] as $actor)
		{
			foreach ([403, 500] as $status)
			{
				foreach (['token', 'password'] as $authentication)
				{
					$cases["$actor, HTTP $status, $authentication"] = [$actor, $status, $authentication];
				}
			}
		}

		return $cases;
	}

	#[DataProvider('cases')]
	public function testReflectedCredentialsAreMasked(string $actor, int $status, string $authentication): void
	{
		$credentials = $authentication === 'token'
			? ['apiKey' => self::TOKEN]
			: ['username' => 'apiuser', 'password' => 'MRKAPIPW_9Qx7vK2m'];
		$basic       = base64_encode('labbasic:' . self::URL_PASSWORD);

		// What the client really sends, plus what cURL would add for the address with credentials
		$this->stubHttp(function (RequestInterface $request) use ($status, $basic): Response {
			$headers = array_map(fn(array $values) => implode(', ', $values), $request->getHeaders());
			$seen    = [
				'note'    => 'harmless-diagnostic-text',
				'headers' => $headers,
				'url'     => 'Authorization: Basic ' . $basic,
				'userpw'  => 'labbasic:' . self::URL_PASSWORD . ' / ' . self::URL_PASSWORD,
				'plain'   => ($headers['X-Joomla-Token'] ?? '') . ' MRKAPIPW_9Qx7vK2m',
			];

			return new Response(
				$status,
				[
					'X-Echo'        => $headers['Authorization'] ?? 'Basic ' . $basic,
					'Authorization' => 'Basic ' . $basic,
				],
				json_encode($seen) . "\n" . print_r($headers, true)
			);
		});

		$groupId = $this->makeGroup(SiteRole::MANAGER);
		$user    = $actor === 'super'
			? $this->makeAccessUser('super')
			: $this->makeAccessUser('plain', [$groupId]);
		$site    = $this->makeAccessSite(
			null, [$groupId], ['config' => $credentials],
			'https://labbasic:' . self::URL_PASSWORD . '@doctor.example.test/api'
		);
		$this->loginAs((int) $user->getId());

		$html = $this->renderDoctor((int) $site->getId());
		$text = html_entity_decode($html, ENT_QUOTES);

		$this->assertStringContainsString('harmless-diagnostic-text', $text, 'The answer of the site is still shown');

		$secrets = [self::URL_PASSWORD, $basic];

		if ($authentication === 'token')
		{
			array_push($secrets, self::TOKEN, str_replace('/', '\\/', self::TOKEN), 'MRKTOKEN');
		}
		else
		{
			array_push($secrets, 'MRKAPIPW_9Qx7vK2m', base64_encode('apiuser:MRKAPIPW_9Qx7vK2m'));
		}

		foreach ($secrets as $secret)
		{
			$this->assertStringNotContainsString($secret, $text);
		}
	}

	/** The answer to the Akeeba Backup check is stored with the site; the stored copy is masked too. */
	public function testTheStoredAkeebaBackupAnswerIsMasked(): void
	{
		$this->stubHttp(
			fn(RequestInterface $request): Response => new Response(
				500, [], json_encode(['errors' => [['title' => $request->getHeaderLine('Authorization')]]])
			)
		);
		$this->loginAs((int) $this->makeAccessUser('super')->getId());
		$site = $this->makeAccessSite(null, [], ['config' => ['apiKey' => self::TOKEN]]);

		$site->testAkeebaBackupConnection(false);

		$stored = json_encode($site->getConfig()->get('akeebabackup.lastRefreshResponse'), JSON_UNESCAPED_SLASHES);

		$this->assertStringContainsString('Bearer ***', $stored);
		$this->assertStringNotContainsString('MRKTOKEN', $stored);
	}

	/** What the site says about a failure goes into messages and logs. */
	public function testAnErrorOfTheAkeebaBackupCheckIsMasked(): void
	{
		$this->stubHttp(
			fn(RequestInterface $request): Response => new Response(
				500, [], json_encode(['errors' => [['code' => 500, 'title' => $request->getHeaderLine('Authorization')]]])
			)
		);
		$this->loginAs((int) $this->makeAccessUser('super')->getId());
		$site = $this->makeAccessSite(null, [], ['config' => ['apiKey' => self::TOKEN]]);

		try
		{
			$site->testAkeebaBackupConnection(false, true);
			$this->fail('Expected the error of the site');
		}
		catch (\RuntimeException $e)
		{
			$this->assertSame('Bearer ***', $e->getMessage());
		}

		$context = $site->redactData((object) ['body' => (object) ['data' => (object) ['Error' => self::TOKEN]]]);

		$this->assertSame('{"body":{"data":{"Error":"***"}}}', json_encode($context));
	}

	/** A reply is judged after masking, so masking must not break it even when a secret looks like part of it. */
	public function testMaskingADecodedReplyKeepsItsStructure(): void
	{
		$this->loginAs((int) $this->makeAccessUser('super')->getId());
		$site  = $this->makeAccessSite(null, [], ['config' => ['apiKey' => 'status']]);
		$reply = json_decode('{"status":1,"messages":[{"type":"info","message":"X-Joomla-Token: abcdefgh\\" status"}]}');

		$masked = $site->redactValues($reply);

		$this->assertSame(1, $masked->status);
		$this->assertSame('info', $masked->messages[0]->type);
		$this->assertStringNotContainsString('abcdefgh', $masked->messages[0]->message);
		$this->assertStringNotContainsString('status', $masked->messages[0]->message);
	}

	private function renderDoctor(int $id): string
	{
		$query = ['view' => 'sites', 'task' => 'connectionDoctor', 'id' => $id];

		$_GET                   = $query;
		$_SERVER['HTTP_HOST']   = 'panopticon.test';
		$_SERVER['PHP_SELF']    = '/index.php';
		$_SERVER['REQUEST_URI'] = '/index.php?' . http_build_query($query);
		Uri::reset();

		ob_start();

		try
		{
			$this->dispatch(Sites::class, 'connectionDoctor', $query);
		}
		finally
		{
			$html = (string) ob_get_clean();
		}

		return $html;
	}
}
