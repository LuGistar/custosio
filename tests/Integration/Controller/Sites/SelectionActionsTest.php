<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Sites;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Sites;
use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The toolbar actions of the sites list send the selected sites in `cid` only.
 */
class SelectionActionsTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	private int $mine;

	private int $alsoMine;

	private int $theirs;

	private int $superUser;

	private int $manager;

	protected function setUp(): void
	{
		parent::setUp();

		$group           = $this->makeGroup(SiteRole::MANAGER);
		$this->superUser = (int) $this->makeAccessUser('super')->getId();
		$this->manager   = (int) $this->makeAccessUser('plain', [$group])->getId();
		$this->mine      = (int) $this->makeAccessSite(null, [$group])->getId();
		$this->alsoMine  = (int) $this->makeAccessSite(null, [$group])->getId();
		$this->theirs    = (int) $this->makeAccessSite(null)->getId();
	}

	protected function tearDown(): void
	{
		parent::tearDown();

		$this->purgeCommittedAccessFixtures();
	}

	public function testSuperUserCanRemoveTheSelection(): void
	{
		$this->loginAs($this->superUser);

		$this->run_('remove', ['cid' => [(string) $this->mine, (string) $this->theirs]]);

		$this->assertRowCount('#__sites', $this->mine, 0);
		$this->assertRowCount('#__sites', $this->theirs, 0);
		$this->assertRowCount('#__sites', $this->alsoMine, 1);
	}

	public function testManagerCanRemoveTheSelection(): void
	{
		$this->loginAs($this->manager);

		$this->run_('remove', ['cid' => [(string) $this->mine, (string) $this->alsoMine]]);

		$this->assertRowCount('#__sites', $this->mine, 0);
		$this->assertRowCount('#__sites', $this->alsoMine, 0);
		$this->assertRowCount('#__sites', $this->theirs, 1);
	}

	#[DataProvider('userProvider')]
	public function testSelectionCanBeUnpublishedAndPublished(string $who): void
	{
		$this->loginAs($who === 'super' ? $this->superUser : $this->manager);
		$cid = [(string) $this->mine, (string) $this->alsoMine];

		$this->run_('unpublish', ['cid' => $cid]);
		$this->assertSame([0, 0, 1], $this->enabledStates());

		$this->run_('publish', ['cid' => $cid]);
		$this->assertSame([1, 1, 1], $this->enabledStates());
	}

	public static function userProvider(): array
	{
		return ['Superuser' => ['super'], 'Manager' => ['manager']];
	}

	#[DataProvider('refusedSelectionProvider')]
	public function testOneSiteOutOfReachRefusesTheWholeSelection(\Closure $selection): void
	{
		$this->loginAs($this->manager);

		foreach (['remove', 'unpublish'] as $task)
		{
			try
			{
				$this->run_($task, ['cid' => $selection($this->mine, $this->theirs)]);
				$this->fail("Access must be denied: $task");
			}
			catch (AccessDenied)
			{
				$this->addToAssertionCount(1);
			}
		}

		$this->assertRowCount('#__sites', $this->mine, 1);
		$this->assertRowCount('#__sites', $this->theirs, 1);
		$this->assertSame([1, 1, 1], $this->enabledStates());
	}

	public static function refusedSelectionProvider(): array
	{
		return [
			'mine first'   => [fn(int $mine, int $theirs) => [(string) $mine, (string) $theirs]],
			'mine last'    => [fn(int $mine, int $theirs) => [(string) $theirs, (string) $mine]],
			'not a number' => [fn(int $mine, int $theirs) => [(string) $mine, $theirs . 'x']],
			'nested'       => [fn(int $mine, int $theirs) => [(string) $mine, [(string) $theirs]]],
		];
	}

	/**
	 * A blank entry names no site. It must not make the model act on the site it remembers from an earlier request.
	 */
	public function testBlankEntriesDoNotReachTheRememberedSite(): void
	{
		$this->loginAs($this->manager);

		$key      = $this->container->mvcFactory->makeTempModel('Sites')->getHash() . 'id';
		$previous = $this->container->segment->get($key);
		$this->container->segment->set($key, $this->theirs);

		try
		{
			$this->run_('remove', ['cid' => [(string) $this->mine, '0', '']]);
		}
		finally
		{
			$this->container->segment->set($key, $previous);
		}

		$this->assertRowCount('#__sites', $this->mine, 0);
		$this->assertRowCount('#__sites', $this->theirs, 1);
	}

	public function testNothingSelectedIsRefused(): void
	{
		$this->loginAs($this->manager);

		foreach ([[], ['cid' => []], ['cid' => ['0']]] as $input)
		{
			try
			{
				$this->run_('remove', $input);
				$this->fail('Access must be denied');
			}
			catch (AccessDenied)
			{
				$this->addToAssertionCount(1);
			}
		}

		$this->assertRowCount('#__sites', $this->mine, 1);
	}

	private function run_(string $task, array $input): void
	{
		ob_start();

		try
		{
			$this->dispatch(Sites::class, $task, $input + ['view' => 'sites']);
		}
		finally
		{
			ob_end_clean();
		}
	}

	private function enabledStates(): array
	{
		$db = $this->container->db;

		return array_map(
			fn(int $id) => (int) $db->setQuery(
				'SELECT ' . $db->quoteName('enabled') . ' FROM ' . $db->quoteName('#__sites') . ' WHERE id = ' . $id
			)->loadResult(),
			[$this->mine, $this->alsoMine, $this->theirs]
		);
	}
}
