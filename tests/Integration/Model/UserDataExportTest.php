<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Model\Users;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The personal data export lists the sites a user owns. Credentials in a site address belong only in the export of
 * someone who manages that site.
 */
class UserDataExportTest extends AbstractIntegrationTestCase
{
	use AccessFixtures;

	private const LOGIN = 'export-login-marker';

	private const SECRET = 'export-secret-marker';

	protected function tearDown(): void
	{
		parent::tearDown();

		$this->purgeCommittedAccessFixtures();
	}

	public static function exports(): array
	{
		return [
			'owner who is not Self-serve'        => ['plain', null, false, false],
			'owner who may only view the site'   => ['plain', SiteRole::VIEWER, false, false],
			'owner, exported by a Super User'    => ['plain', null, true, false],
			'Self-serve owner'                   => ['selfserve', null, false, true],
			'owner in a Manager group of it'     => ['plain', SiteRole::MANAGER, false, true],
			'Super User who owns the site'       => ['super', null, false, true],
		];
	}

	#[DataProvider('exports')]
	public function testSiteCredentialsInTheExport(string $kind, ?SiteRole $role, bool $asSuper, bool $kept): void
	{
		$groups  = $role === null ? [] : [$this->makeGroup($role)];
		$user    = $this->makeAccessUser($kind, $groups);
		$address = 'https://' . self::LOGIN . ':' . self::SECRET . '@export.example.test/api';
		$site    = $this->makeAccessSite((int) $user->getId(), $groups, [], $address);
		$db      = $this->container->db;

		// A name which is itself an address with credentials
		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__sites'))
				->set($db->quoteName('name') . ' = ' . $db->quote($address))
				->where($db->quoteName('id') . ' = ' . (int) $site->getId())
		)->execute();

		$actor = $asSuper ? $this->makeAccessUser('super') : $user;
		$this->accessLoginAs((int) $actor->getId());

		/** @var Users $model */
		$model = $this->container->mvcFactory->makeTempModel('Users');
		$xml   = $model->exportUserDataXml((int) $user->getId());
		$node  = (new \SimpleXMLElement($xml))->sites->site;

		$expected = $kept ? $address : 'https://export.example.test/api';

		$this->assertSame($expected, (string) $node->url);
		$this->assertSame($expected, (string) $node->name);

		if (!$kept)
		{
			$this->assertStringNotContainsString(self::LOGIN, $xml);
			$this->assertStringNotContainsString(self::SECRET, $xml);
		}

		$stored = $db->setQuery(
			$db->getQuery(true)
				->select([$db->quoteName('url'), $db->quoteName('name')])
				->from($db->quoteName('#__sites'))
				->where($db->quoteName('id') . ' = ' . (int) $site->getId())
		)->loadAssoc();

		$this->assertSame(['url' => $address, 'name' => $address], $stored);
	}

	/** %a: the address with credentials, %b: the same without scheme, %c: only the credentials, %p: the password */
	public static function names(): array
	{
		return [
			'text before the address'          => ['Shop %a', 'Shop https://export.example.test/api'],
			'address in parentheses'           => ['Shop (%a) live', 'Shop (https://export.example.test/api) live'],
			'address without a scheme'         => ['%b', 'export.example.test/api'],
			'text and address without scheme'  => ['Shop (%b)', 'Shop (export.example.test/api)'],
			'credentials alone'                => ['Shop %c', 'Shop '],
			'password alone'                   => ['Shop %p', 'Shop '],
			'login and password apart'         => ['Shop login / %p', 'Shop login / '],
			'ordinary name'                    => ['Shop: Berlin 10:30', 'Shop: Berlin 10:30'],
			'other host, other credentials'    => ['Old other-login:other-marker@old.example.test', 'Old old.example.test'],
			'other address with a scheme'      => ['Old: ftp://other-login@old.example.test.', 'Old: ftp://old.example.test.'],
		];
	}

	#[DataProvider('names')]
	public function testSiteNameOfAnUnmanagedSiteHasNoCredentials(string $template, string $expected): void
	{
		$user    = $this->makeAccessUser('plain');
		$address = $this->address(self::LOGIN, self::SECRET);
		$name    = strtr($template, [
			'%a' => $address,
			'%b' => substr($address, strlen('https://')),
			'%c' => self::LOGIN . ':' . self::SECRET,
			'%p' => self::SECRET,
		]);

		$this->makeNamedSite((int) $user->getId(), [], $name, $address);
		$this->accessLoginAs((int) $user->getId());

		$xml = $this->export((int) $user->getId());

		$this->assertSame($expected, (string) (new \SimpleXMLElement($xml))->sites->site->name);

		foreach ([self::LOGIN, self::SECRET, 'other-login', 'other-marker'] as $hidden)
		{
			$this->assertStringNotContainsString($hidden, $xml);
		}
	}

	public static function unusualAddresses(): array
	{
		return [
			'encoded password, decoded in the name' => [
				'export%40secret%21marker', 'Shop export@secret!marker', 'Shop ',
			],
			'encoded password, encoded in the name' => [
				'export%40secret%21marker', 'Shop export%40secret%21marker', 'Shop ',
			],
			'empty credentials'                     => [null, 'Shop @ Berlin', 'Shop @ Berlin'],
		];
	}

	#[DataProvider('unusualAddresses')]
	public function testSiteNameWithUnusualCredentialsInTheAddress(
		?string $password, string $name, string $expected
	): void
	{
		$user    = $this->makeAccessUser('plain');
		$address = $password === null
			? 'https://@export.example.test/api'
			: $this->address(self::LOGIN, $password);
		$id      = $this->makeNamedSite((int) $user->getId(), [], $name, 'https://export.example.test/api');
		$db      = $this->container->db;

		// Stored directly: saving through the model may rewrite such an address
		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__sites'))
				->set($db->quoteName('url') . ' = ' . $db->quote($address))
				->where($db->quoteName('id') . ' = ' . $id)
		)->execute();
		$this->accessLoginAs((int) $user->getId());

		$xml = $this->export((int) $user->getId());

		$this->assertSame($expected, (string) (new \SimpleXMLElement($xml))->sites->site->name);
	}

	public function testManagingAnotherSiteDoesNotKeepTheCredentials(): void
	{
		$group   = $this->makeGroup(SiteRole::MANAGER);
		$user    = $this->makeAccessUser('plain', [$group]);
		$address = $this->address(self::LOGIN, self::SECRET);

		// The user manages a site of somebody else, but not the one they own
		$this->makeAccessSite(null, [$group]);
		$this->makeNamedSite((int) $user->getId(), [], 'Own ' . $address, $address);
		$this->accessLoginAs((int) $user->getId());

		$xml = $this->export((int) $user->getId());

		$this->assertStringNotContainsString(self::LOGIN, $xml);
		$this->assertStringNotContainsString(self::SECRET, $xml);
	}

	public function testExportWithManagedAndUnmanagedSites(): void
	{
		$group   = $this->makeGroup(SiteRole::MANAGER);
		$user    = $this->makeAccessUser('plain', [$group]);
		$managed = $this->address('managed-login', 'managed-marker');
		$other   = $this->address(self::LOGIN, self::SECRET);

		$managedId = $this->makeNamedSite((int) $user->getId(), [$group], 'Kept ' . $managed, $managed);
		$otherId   = $this->makeNamedSite((int) $user->getId(), [], 'Stripped ' . $other, $other);
		$this->accessLoginAs((int) $user->getId());

		$xml   = $this->export((int) $user->getId());
		$sites = [];

		foreach ((new \SimpleXMLElement($xml))->sites->site as $node)
		{
			$sites[(int) $node->id] = [(string) $node->name, (string) $node->url];
		}

		$this->assertCount(2, $sites);
		$this->assertSame(['Kept ' . $managed, $managed], $sites[$managedId]);
		$this->assertSame(
			['Stripped https://export.example.test/api', 'https://export.example.test/api'],
			$sites[$otherId]
		);
		$this->assertStringNotContainsString(self::LOGIN, $xml);
		$this->assertStringNotContainsString(self::SECRET, $xml);
	}

	private function address(string $login, string $password): string
	{
		return 'https://' . $login . ':' . $password . '@export.example.test/api';
	}

	private function makeNamedSite(int $ownerId, array $groups, string $name, string $address): int
	{
		$id = (int) $this->makeAccessSite($ownerId, $groups, [], $address)->getId();
		$db = $this->container->db;

		$db->setQuery(
			$db->getQuery(true)
				->update($db->quoteName('#__sites'))
				->set($db->quoteName('name') . ' = ' . $db->quote($name))
				->where($db->quoteName('id') . ' = ' . $id)
		)->execute();

		return $id;
	}

	private function export(int $userId): string
	{
		/** @var Users $model */
		$model = $this->container->mvcFactory->makeTempModel('Users');

		return $model->exportUserDataXml($userId);
	}
}
