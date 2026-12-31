<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Api\V1\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\V1\Site\Add;
use Akeeba\Panopticon\Controller\Api\V1\Site\Get;
use Akeeba\Panopticon\Controller\Api\V1\Site\GetList;
use Akeeba\Panopticon\Controller\Api\V1\Site\Modify;
use Akeeba\Panopticon\Controller\Api\V1\Site\Status;
use Akeeba\Panopticon\Library\Mcp\Tool\GetSite;
use Akeeba\Panopticon\Tests\Integration\Api\AbstractApiIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\ConnectorTokenFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/** The connector token in API and MCP responses, and what an API request may do with the stored one. */
class ConnectorTokenTest extends AbstractApiIntegrationTestCase
{
	use ConnectorTokenFixtures;

	protected function setUp(): void
	{
		parent::setUp();

		$this->stubConnector();
		$this->injectTokenScopes(null);
	}

	protected function tearDown(): void
	{
		$this->restoreHttp();

		parent::tearDown();
		$this->purgeCommittedAccessFixtures();
	}

	public static function everyone(): array
	{
		return [
			'super'           => ['super'],
			'manager'         => ['manager'],
			'selfserve owner' => ['selfserve-owner'],
			'viewer'          => ['viewer'],
		];
	}

	#[DataProvider('everyone')]
	public function testReadingASite(string $kind): void
	{
		$id       = $this->makeTokenSite($kind);
		$response = $this->invokeHandler(Get::class, ['id' => $id]);

		$this->assertSame(200, $response['status']);
		$this->assertShown($kind, $response['raw']);

		if ($kind !== 'viewer')
		{
			$this->assertStringContainsString('ADMIN-DIR-PASSWORD', $response['raw']);
			$this->assertStringContainsString('DOWNLOAD-KEY', $response['raw']);
			$this->assertStringContainsString('BACKUP-SECRET', $response['raw']);
		}

		// Reading does not alter what is stored
		$this->assertSame(self::TOKEN, $this->storedToken($id));
	}

	#[DataProvider('everyone')]
	public function testListStatusAndMcpNeverShowTheToken(string $kind): void
	{
		$id = $this->makeTokenSite($kind);

		$output = $this->invokeHandler(GetList::class)['raw']
		          . $this->invokeHandler(Status::class, ['id' => $id])['raw']
		          . json_encode((new GetSite($this->container))($id));

		$this->assertStringNotContainsString(rtrim(self::TOKEN, '='), $output);
	}

	#[DataProvider('everyone')]
	public function testModifyingASite(string $kind): void
	{
		$id = $this->makeTokenSite($kind);
		$this->setJsonRequestBody(['name' => 'Renamed']);

		$response = $this->invokeHandler(Modify::class, ['id' => $id]);

		$this->assertSame($kind === 'viewer' ? 403 : 200, $response['status']);
		$this->assertShown($kind, $response['raw']);
		$this->assertSame(self::TOKEN, $this->storedToken($id));
	}

	#[DataProvider('everyone')]
	public function testTheUserDataExportHoldsNoToken(string $kind): void
	{
		$this->makeTokenSite($kind);
		$userId = (int) $this->container->userManager->getUser()->getId();

		$xml = $this->container->mvcFactory->makeTempModel('Users')->exportUserDataXml($userId);

		$this->assertStringNotContainsString(rtrim(self::TOKEN, '='), $xml);
	}

	public static function emptyTokens(): array
	{
		$cases = [];

		foreach (['super', 'manager', 'selfserve-owner'] as $kind)
		{
			$cases["$kind, flat"]   = [$kind, ['config.apiKey' => '']];
			$cases["$kind, nested"] = [$kind, ['config' => ['apiKey' => '  ']]];
		}

		return $cases;
	}

	#[DataProvider('emptyTokens')]
	public function testAnEmptyTokenKeepsTheStoredOne(string $kind, array $config): void
	{
		$id = $this->makeTokenSite($kind);
		$this->setJsonRequestBody(['config' => $config]);

		$this->assertSame(200, $this->invokeHandler(Modify::class, ['id' => $id])['status']);
		$this->assertSame(self::TOKEN, $this->storedToken($id));
	}

	#[DataProvider('nonSuperUsers')]
	public function testTheStoredTokenDoesNotMoveToANewAddress(string $kind): void
	{
		$id     = $this->makeTokenSite($kind);
		$before = $this->storedSite($id);

		foreach ([[], ['config' => ['config.apiKey' => '']]] as $extra)
		{
			$this->setJsonRequestBody(['url' => 'https://elsewhere.example.test/api'] + $extra);
			$response = $this->invokeHandler(Modify::class, ['id' => $id]);

			$this->assertSame(422, $response['status'], $response['raw']);
			$this->assertStringNotContainsString(rtrim(self::TOKEN, '='), $response['raw']);
		}

		$this->assertEquals($before, $this->storedSite($id));
		$this->assertSame([], $this->requestedHosts);
	}

	#[DataProvider('nonSuperUsers')]
	public function testANewAddressWithANewTokenIsAccepted(string $kind): void
	{
		$id = $this->makeTokenSite($kind);
		$this->setJsonRequestBody(
			['url' => 'https://moved.example.test/api', 'config' => ['config.apiKey' => self::NEW_TOKEN]]
		);

		$response = $this->invokeHandler(Modify::class, ['id' => $id]);

		$this->assertSame(200, $response['status'], $response['raw']);
		$this->assertSame(self::NEW_TOKEN, $this->storedToken($id));
		$this->assertStringNotContainsString(rtrim(self::NEW_TOKEN, '='), $response['raw']);
	}

	#[DataProvider('nonSuperUsers')]
	public function testSendingBackTheStoredAddressNeedsNoToken(string $kind): void
	{
		$id = $this->makeTokenSite($kind);
		$this->setJsonRequestBody(['url' => 'https://' . $this->siteHost . '/api']);

		$this->assertSame(200, $this->invokeHandler(Modify::class, ['id' => $id])['status']);
	}

	public function testTheSuperUserMayMoveTheSiteAndKeepTheToken(): void
	{
		$id = $this->makeTokenSite('super');
		$this->setJsonRequestBody(['url' => 'https://moved.example.test/api']);

		$this->assertSame(200, $this->invokeHandler(Modify::class, ['id' => $id])['status']);
		$this->assertSame(self::TOKEN, $this->storedToken($id));
	}

	public static function adders(): array
	{
		return ['super' => ['super', true], 'selfserve owner' => ['selfserve-owner', false]];
	}

	#[DataProvider('adders')]
	public function testAddingASite(string $kind, bool $shown): void
	{
		$this->makeTokenSite($kind);
		$this->setJsonRequestBody(
			[
				'name' => 'Added ' . bin2hex(random_bytes(4)), 'url' => 'https://added.example.test/api',
				'config' => ['config.apiKey' => self::NEW_TOKEN],
			]
		);

		$response = $this->invokeHandler(Add::class);

		$this->assertSame(201, $response['status'], $response['raw']);
		$this->assertSame($shown, str_contains($response['raw'], rtrim(self::NEW_TOKEN, '=')));
		$this->assertSame(self::NEW_TOKEN, $this->storedToken((int) $response['body']['data']['id']));
	}

	private function assertShown(string $kind, string $raw): void
	{
		$this->assertSame($kind === 'super', str_contains($raw, rtrim(self::TOKEN, '=')), $raw);
	}
}
