<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\SiteRole;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/** A site with a connector token, and users with various levels of access to it. */
trait ConnectorTokenFixtures
{
	use AccessFixtures;
	use StubHttpTrait;

	private const TOKEN = 'c3RvcmVkLWNvbm5lY3Rvci10b2tlbg==';

	private const NEW_TOKEN = 'bmV3LWNvbm5lY3Rvci10b2tlbg==';

	/** @var string[] Hosts of the requests which would have left the machine */
	private array $requestedHosts = [];

	private string $siteHost = '';

	public static function nonSuperUsers(): array
	{
		return ['manager' => ['manager'], 'selfserve owner' => ['selfserve-owner']];
	}

	private function makeTokenSite(string $kind): int
	{
		$groups  = [];
		$members = [];

		if (in_array($kind, ['manager', 'viewer'], true))
		{
			$groups[] = $members[] = $this->makeGroup($kind === 'manager' ? SiteRole::MANAGER : SiteRole::VIEWER);
		}

		$user = $this->makeAccessUser(
			match ($kind)
			{
				'super' => 'super',
				'selfserve-owner' => 'selfserve',
				default => 'plain',
			}, $members
		);

		$this->siteHost = 'token-' . bin2hex(random_bytes(4)) . '.example.test';

		$site = $this->makeAccessSite(
			$kind === 'selfserve-owner' ? (int) $user->getId() : null,
			$groups,
			[
				'config'       => ['apiKey' => self::TOKEN, 'diaxeiristis_sunthimatiko' => 'ADMIN-DIR-PASSWORD'],
				'core'         => ['php' => '8.3.1', 'lastErrorMessage' => 'old failure ' . self::TOKEN],
				'akeebabackup' => ['endpoint' => ['token' => self::TOKEN, 'secret' => 'BACKUP-SECRET']],
				'extensions'   => ['list' => ['42' => [
					'extension_id' => 42, 'name' => 'com_example', 'type' => 'component', 'element' => 'com_example',
					'folder' => '', 'client_id' => 1, 'version' => ['current' => '1.0.0'],
					'author' => 'Author', 'authorUrl' => '', 'authorEmail' => '',
					'downloadkey' => ['supported' => true, 'value' => 'DOWNLOAD-KEY'],
				]]],
			],
			'https://' . $this->siteHost . '/api'
		);

		$this->accessLoginAs((int) $user->getId());

		return (int) $site->getId();
	}

	private function stubConnector(): void
	{
		$this->requestedHosts = [];

		$this->stubHttp(
			function (RequestInterface $request): Response {
				$this->requestedHosts[] = $request->getUri()->getHost();

				if (!str_ends_with($request->getUri()->getPath(), '/v1/extensions'))
				{
					return new Response(200, [], '{"data":[]}');
				}

				return $request->hasHeader('X-Joomla-Token')
					? new Response(
						200, [], '{"data":[{"attributes":{"name":"Panopticon","type":"component","status":1,"enabled":1}}]}'
					)
					: new Response(401, [], '{"errors":[{"title":"Forbidden"}]}');
			}
		);
	}

	private function storedSite(int $id): object
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select([$db->quoteName('url'), $db->quoteName('config')])
			->from($db->quoteName('#__sites'))
			->where($db->quoteName('id') . ' = ' . $id);

		return $db->setQuery($query)->loadObject();
	}

	private function storedToken(int $id): string
	{
		return json_decode($this->storedSite($id)->config)->config->apiKey;
	}
}
