<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\CliCommand;

defined('AKEEBA') || die;

use Akeeba\Panopticon\CliCommand\SiteAdd;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Who owns a site added on the command line.
 */
class SiteAddOwnerTest extends AbstractIntegrationTestCase
{
	use StubHttpTrait;

	private const MARKER = 'site-add-owner';

	/** @var array<string, int> */
	private array $users = [];

	private int $requests = 0;

	protected function setUp(): void
	{
		parent::setUp();

		$super = ['acl.panopticon.super' => 1];

		foreach (['blocked' => $super + ['block' => true], 'first' => $super, 'second' => $super, 'plain' => []] as $key => $parameters)
		{
			$this->users[$key] = (int) $this->createUser(['parameters' => $parameters])->getId();
		}

		$this->stubHttp(
			function (RequestInterface $request): Response {
				$this->requests++;

				if (str_ends_with($request->getUri()->getPath(), '/v1/panopticon/updatesites'))
				{
					return new Response(200, [], '{"data":[]}');
				}

				if (str_ends_with($request->getUri()->getPath(), '/v1/extensions'))
				{
					return $request->hasHeader('X-Joomla-Token')
						? new Response(200, [], '{"data":[{"attributes":{"name":"Panopticon","type":"component","status":1,"enabled":1}}]}')
						: new Response(401, [], '{"errors":[{"title":"Forbidden"}]}');
				}

				return new Response(500, [], 'boom');
			}
		);
	}

	protected function tearDown(): void
	{
		$this->restoreHttp();

		$db = $this->container->db;

		$db->setQuery('DELETE FROM ' . $db->quoteName('#__sites') . ' WHERE url LIKE ' . $db->quote('%' . self::MARKER . '%'))->execute();
		$db->setQuery('DELETE FROM ' . $db->quoteName('#__users') . ' WHERE id IN (' . implode(',', $this->users) . ')')->execute();

		parent::tearDown();
	}

	public function testTheDefaultOwnerIsTheOldestActiveSuperUser(): void
	{
		$this->assertSame($this->users['first'], $this->addSite());
	}

	public function testTheOwnerCanBeChosen(): void
	{
		$this->assertSame($this->users['plain'], $this->addSite(['--owner' => (string) $this->users['plain']]));
	}

	public static function invalidOwners(): array
	{
		return ['unknown' => ['999999'], 'not a number' => ['admin'], 'zero' => ['0'], 'blocked' => [null]];
	}

	#[DataProvider('invalidOwners')]
	public function testAnUnusableOwnerIsRefusedBeforeTheSiteIsContacted(?string $owner): void
	{
		try
		{
			$this->addSite(['--owner' => $owner ?? (string) $this->users['blocked']]);
			$this->fail('Expected the owner to be refused');
		}
		catch (RuntimeException $e)
		{
			$this->assertStringContainsString('no active user', $e->getMessage());
		}

		$this->assertSame(0, $this->requests);
	}

	private function addSite(array $options = []): int
	{
		$command     = new SiteAdd();
		$application = new Application();
		$application->add($command);

		(new CommandTester($command))->execute(
			$options + [
				'url'     => 'https://' . self::MARKER . '.example.test/api',
				'--name'  => 'Owned',
				'--token' => 'dG9rZW4=',
			]
		);

		$db = $this->container->db;

		return (int) $db->setQuery(
			'SELECT created_by FROM ' . $db->quoteName('#__sites') . ' WHERE url LIKE ' . $db->quote('%' . self::MARKER . '%')
		)->loadResult();
	}
}
