<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Application;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use Awf\Router\Rule;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every address under `api` belongs to the API, also the ones which are not an endpoint.
 */
class ApiRoutesTest extends AbstractUnitTestCase
{
	private array $server;

	protected function setUp(): void
	{
		parent::setUp();

		$this->server = $_SERVER;
	}

	protected function tearDown(): void
	{
		$_SERVER = $this->server;

		parent::tearDown();
	}

	private function parse(string $method, string $path): ?array
	{
		$_SERVER['REQUEST_METHOD'] = $method;

		$router = new class {
			/** @var Rule[] */
			public array $rules = [];

			public function addRule(Rule $rule): void
			{
				$this->rules[] = $rule;
			}
		};

		require APATH_ROOT . '/src/routes.php';

		foreach ($router->rules as $rule)
		{
			if (($vars = $rule->parse($path)) !== null)
			{
				return $vars;
			}
		}

		return null;
	}

	public static function unknownProvider(): array
	{
		return array_map(
			fn(string $path) => [$path],
			[
				'api', 'api/', 'api/nonexistent', 'api/v1/site/abc', "api/v1/site/1'", 'api/v1/site/-1',
				'api/v1/site/1.5', 'api/v1/task/abc', 'index.php/api/v1/nothing',
			]
		);
	}

	#[DataProvider('unknownProvider')]
	public function testUnknownAddressesGoToTheApiWithoutAHandler(string $path): void
	{
		$this->assertSame(['view' => 'api', 'handler' => ''], $this->parse('GET', $path));
	}

	public function testKnownAddressesAndOthersAreUnchanged(): void
	{
		$this->assertSame(
			['view' => 'api', 'id' => 5, 'handler' => 'V1\\Site\\Get'], $this->parse('GET', 'api/v1/site/5')
		);
		$this->assertSame(['view' => 'api', 'handler' => 'V1\\Site\\Add'], $this->parse('PUT', 'index.php/api/v1/site'));
		$this->assertSame(['view' => 'mcp'], $this->parse('POST', 'mcp'));
		$this->assertNull($this->parse('GET', 'apiary'));
		$this->assertNull($this->parse('GET', 'index.php'));
	}
}
