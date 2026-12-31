<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\SiteConnection\APIApplicationIsBroken;
use Akeeba\Panopticon\Exception\SiteConnection\APIInvalidCredentials;
use Akeeba\Panopticon\Exception\SiteConnection\PanopticonConnectorNotEnabled;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/**
 * The connection test recognises the connector by its technical identifiers, not by what it is called.
 *
 * Joomla: a route of the connector has to answer. WordPress: the identifiers of the plugin list.
 */
class ConnectorDetectionTest extends AbstractIntegrationTestCase
{
	use StubHttpTrait;

	private const TOKEN = 'c2hhMjU2OjQyOmFiY2RlZjAxMjM0NTY3ODk=';

	private const OLD_NAME = 'Akeeba Panopticon Connector';

	private const NEW_NAME = 'Custosio Connect';

	protected function tearDown(): void
	{
		$this->restoreHttp();

		parent::tearDown();
	}

	public static function joomlaSites(): array
	{
		$enabled = [200, '{"data":[]}'];
		// Joomla answers so for a missing route (plugin disabled or not installed) and for a disabled component
		$missing = [404, '{"errors":[{"title":"Resource not found","code":404}]}'];

		return [
			'old display name'                        => [self::OLD_NAME, $enabled, null],
			'new display name'                        => [self::NEW_NAME, $enabled, null],
			'disabled or not installed, old name'     => [self::OLD_NAME, $missing, PanopticonConnectorNotEnabled::class],
			'disabled or not installed, new name'     => [self::NEW_NAME, $missing, PanopticonConnectorNotEnabled::class],
			// The old check looked at the names of all extensions and reported success here
			'not installed, nothing carries the name' => ['Joomla! Core', $missing, PanopticonConnectorNotEnabled::class],
			'an unrelated extension has the name'     => [
				'Panopticon Lookalike Module', $missing, PanopticonConnectorNotEnabled::class,
			],
			'not a Super User'                        => [
				self::OLD_NAME, [403, '{"errors":[{"title":"Forbidden"}]}'], APIInvalidCredentials::class,
			],
			'the connector fails'                     => [self::OLD_NAME, [500, ''], APIApplicationIsBroken::class],
			'not the connector answering'             => [self::OLD_NAME, [200, '{}'], APIApplicationIsBroken::class],
		];
	}

	#[DataProvider('joomlaSites')]
	public function testJoomla(string $name, array $connector, ?string $expected): void
	{
		$requested = [];
		$this->stubJoomla($name, 1, $connector, $requested);

		$this->assertOutcome('joomla', 'https://connector.example.test/api', $expected);
		$this->assertContains('/api/index.php/v1/panopticon/updatesites', $requested);
	}

	public static function connectorAnswers(): array
	{
		$withKey = '{"data":[{"attributes":{"extra_query":"dlid=SECRETKEY"}}]}';

		return [
			'successful answer is not kept'    => [200, $withKey, null],
			'error answer stays for diagnosis' => [500, 'Fatal error', 'Fatal error'],
		];
	}

	#[DataProvider('connectorAnswers')]
	public function testConnectorAnswerInSession(int $status, string $body, ?string $kept): void
	{
		$requested = [];
		$this->stubJoomla(self::NEW_NAME, 1, [$status, $body], $requested);

		try
		{
			$this->assertOutcome('joomla', 'https://connector.example.test/api', null);
		}
		catch (APIApplicationIsBroken)
		{
			$this->assertSame(500, $status);
		}

		$this->assertSame($kept, $this->container->segment->get('testconnection.body'));
	}

	public static function joomla3Sites(): array
	{
		return [
			'new display name'                      => [self::NEW_NAME, 1],
			'an unrelated disabled extension named' => ['Panopticon Lookalike Module', 0],
		];
	}

	/** The Joomla 3 connector is the API which answers: nothing but its answer says that it is enabled. */
	#[DataProvider('joomla3Sites')]
	public function testJoomla3(string $name, int $status): void
	{
		$requested = [];
		$this->stubJoomla($name, $status, [404, ''], $requested);

		$this->assertOutcome('joomla', 'https://connector.example.test/index.php/panopticon_api', null);
		$this->assertNotContains('/index.php/panopticon_api/index.php/v1/panopticon/updatesites', $requested);
	}

	private function stubJoomla(string $name, int $status, array $connector, array &$requested): void
	{
		$this->stubHttp(
			function (RequestInterface $request) use ($name, $status, $connector, &$requested): Response {
				$path = $request->getUri()->getPath();

				if (!$request->hasHeader('X-Joomla-Token'))
				{
					return new Response(401, [], '{"errors":[{"title":"Forbidden"}]}');
				}

				$requested[] = $path;

				if (str_ends_with($path, '/v1/panopticon/updatesites'))
				{
					return new Response($connector[0], [], $connector[1]);
				}

				return new Response(
					200, [], json_encode(
						['data' => [['attributes' => ['name' => $name, 'type' => 'component', 'status' => $status]]]]
					)
				);
			}
		);
	}

	public static function wordPressSites(): array
	{
		$plugin = static fn(string $name, string $status = 'active', string $id = 'panopticon/panopticon', string $domain = 'panopticon') => [
			'plugin' => $id, 'textdomain' => $domain, 'name' => $name, 'status' => $status,
		];
		$other  = $plugin('Panopticon Lookalike', 'active', 'lookalike/lookalike', 'lookalike');

		return [
			'old display name'             => [[$plugin(self::OLD_NAME . ' for WordPress')], null],
			'new display name'             => [[$plugin(self::NEW_NAME)], null],
			'installed in another folder'  => [[$plugin(self::NEW_NAME, 'active', 'connector-1.2.2/panopticon')], null],
			'deactivated, old name'        => [
				[$plugin(self::OLD_NAME . ' for WordPress', 'inactive')], PanopticonConnectorNotEnabled::class,
			],
			'deactivated, new name'        => [[$plugin(self::NEW_NAME, 'inactive')], PanopticonConnectorNotEnabled::class],
			'not installed'                => [[$plugin('Akismet', 'active', 'akismet/akismet', 'akismet')], PanopticonConnectorNotEnabled::class],
			'only an unrelated Panopticon' => [[$other], PanopticonConnectorNotEnabled::class],
		];
	}

	#[DataProvider('wordPressSites')]
	public function testWordPress(array $plugins, ?string $expected): void
	{
		$this->stubHttp(
			function (RequestInterface $request) use ($plugins): Response {
				return new Response(
					200, [], str_ends_with($request->getUri()->getPath(), '/wp/v2/plugins') ? json_encode($plugins) : '[]'
				);
			}
		);

		$this->assertOutcome('wordpress', 'https://connector.example.test/wp-json', $expected);
	}

	private function assertOutcome(string $cmsType, string $url, ?string $expected): void
	{
		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->bind(['url' => $url, 'config' => json_encode(['cmsType' => $cmsType, 'config' => ['apiKey' => self::TOKEN]])]);

		if ($expected !== null)
		{
			$this->expectException($expected);
		}

		$warnings = $site->testConnection(false);

		$this->assertSame([], $warnings);
	}
}
