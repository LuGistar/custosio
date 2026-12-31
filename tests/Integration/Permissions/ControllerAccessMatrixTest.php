<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Permissions;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\AccessDenied;
use Akeeba\Panopticon\Library\Permissions\SiteRole;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Event\Observer;
use Awf\Inflector\Inflector;
use Awf\Input\Input;
use Awf\Mvc\Controller;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The access check of a controller must be about the task which runs, however the task is requested.
 *
 * The controllers, their tasks and their access rules are read from the code: a new controller or task is covered
 * without changing this test. The controllers really execute; an observer stops them right before the task's own code.
 */
class ControllerAccessMatrixTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	/** These authenticate each request with an API token, reply to the client and end the script. */
	private const TOKEN_CONTROLLERS = ['Api', 'Mcp'];

	private ?object $observer = null;

	private ?string $requestMethod = null;

	private mixed $mfaChecked = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->requestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
		$this->mfaChecked    = $this->container->segment->get('panopticon.mfa_checked', null);
		$this->container->segment->set('panopticon.mfa_checked', true);

		$dispatcher     = $this->container->eventDispatcher;
		$this->observer = new class($dispatcher) extends Observer {
			public ?string $task = null;

			public bool $stop = true;

			public function onControllerBeforeExecute($controller, $task): bool
			{
				$this->task = $task;

				return !$this->stop;
			}
		};
	}

	protected function tearDown(): void
	{
		$this->container->eventDispatcher->detach($this->observer);
		$this->container->segment->set('panopticon.mfa_checked', $this->mfaChecked);

		if ($this->requestMethod === null)
		{
			unset($_SERVER['REQUEST_METHOD']);
		}
		else
		{
			$_SERVER['REQUEST_METHOD'] = $this->requestMethod;
		}

		parent::tearDown();
		$this->purgeCommittedAccessFixtures();
	}

	public static function controllerProvider(): array
	{
		$ret = [];

		foreach (glob(APATH_ROOT . '/src/Controller/*.php') as $file)
		{
			$name = basename($file, '.php');

			if (!in_array($name, self::TOKEN_CONTROLLERS, true))
			{
				$ret[$name] = [$name];
			}
		}

		return $ret;
	}

	/**
	 * Request a task the way the dispatcher does.
	 *
	 * @return  array{granted: bool, task: string|null}  Was access granted, and to which task (if it was reached)?
	 */
	private function request(string $view, string $task, string $method = 'GET', array $input = []): array
	{
		$_SERVER['REQUEST_METHOD'] = $method;
		$this->observer->task      = null;

		$originalInput = $this->container->input;
		$newInput      = new Input(array_merge(['view' => $view, 'task' => $task, 'token' => $this->csrfToken()], $input));

		unset($this->container['input']);
		$this->container['input'] = fn() => $newInput;

		try
		{
			$result = $this->container->mvcFactory->makeController($view)->execute($task);

			return [
				'granted' => $this->observer->task !== null || $result !== false,
				'task'    => $this->observer->task,
			];
		}
		catch (AccessDenied)
		{
			return ['granted' => false, 'task' => null];
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $originalInput;
		}
	}

	/** @return  string[]  The view names which lead to the controller */
	private function viewNames(string $name): array
	{
		$class = 'Akeeba\\Panopticon\\Controller\\' . $name;
		$names = array_unique(
			[strtolower($name), Inflector::pluralize(strtolower($name)), Inflector::singularize(strtolower($name))]
		);

		return array_values(
			array_filter(
				$names,
				function (string $view) use ($class) {
					try
					{
						return $this->container->mvcFactory->makeController($view) instanceof $class;
					}
					catch (\RuntimeException)
					{
						return false;
					}
				}
			)
		);
	}

	private function controller(string $name): Controller
	{
		$class = 'Akeeba\\Panopticon\\Controller\\' . $name;

		return new $class($this->container);
	}

	/** @return  array<string, array<string, string[]>>  The access rules, view => task => privileges */
	private static function rules(): array
	{
		return (new \ReflectionClass(\Akeeba\Panopticon\Controller\Sites::class))
			->getProperty('aclChecks')->getDefaultValue();
	}

	/** @return  array<string, int>  Kind of user => user ID, and under `site` a site the viewer and manager can access */
	private function fixtures(): array
	{
		$viewers  = $this->makeGroup(SiteRole::VIEWER);
		$managers = $this->makeGroup(SiteRole::MANAGER);
		$users    = [
			'guest'     => 0,
			'none'      => (int) $this->makeAccessUser('plain')->getId(),
			'viewer'    => (int) $this->makeAccessUser('plain', [$viewers])->getId(),
			'manager'   => (int) $this->makeAccessUser('plain', [$managers])->getId(),
			'selfserve' => (int) $this->makeAccessUser('selfserve')->getId(),
			'super'     => (int) $this->makeAccessUser('super')->getId(),
		];

		return [$users, (int) $this->makeAccessSite(null, [$viewers, $managers])->getId()];
	}

	/**
	 * However a task is requested, it is available only to those who can request it by its plain name.
	 */
	#[DataProvider('controllerProvider')]
	public function testNoRequestReachesMoreThanThePlainTask(string $name): void
	{
		[$users, $siteId] = $this->fixtures();

		$known  = $this->controller($name)->getTasks();
		$views  = $this->viewNames($name);
		$plural = $views[0];
		$tasks  = array_unique(array_merge($known, ['default', 'main', 'browse', 'read', 'edit', 'save', 'delete', 'x', '', '__default']));
		$forms  = $tasks;

		foreach ($tasks as $task)
		{
			array_push(
				$forms, strtoupper($task), 'about.' . $task, 'LOGIN.' . $task, $plural . '.' . $task, $task . '.x',
				'.' . $task, 'a.b.' . $task, $task . '-'
			);
		}

		foreach (array_keys(self::rules()) as $view)
		{
			array_push($forms, $view . '.x', $view . '.default', $view . '.');
		}

		$problems = [];
		$count    = 0;

		foreach ($users as $kind => $userId)
		{
			$this->accessLoginAs($userId);
			$plain = [];

			foreach ([[], ['id' => $siteId, 'site_id' => $siteId]] as $k => $input)
			{
				foreach ($views as $view)
				{
					foreach (['GET', 'POST', 'DELETE'] as $method)
					{
						foreach (array_unique($forms) as $form)
						{
							$count++;
							$result = $this->request($view, $form, $method, $input);

							if (!$result['granted'])
							{
								continue;
							}

							// What runs: the named task, or the default page when the controller does not know the name
							$runs = $result['task'] ?? strtolower($form);
							$runs = in_array($runs, $known, true) ? $runs : 'default';

							$plain[$k][$runs] ??= $this->request($plural, $runs, 'GET', $input)['granted'];

							if (!$plain[$k][$runs])
							{
								$problems[] = sprintf(
									'%s: %s view=%s task=%s id=%d runs %s', $kind, $method, $view, $form, $input['id'] ?? 0, $runs
								);
							}
						}
					}
				}
			}
		}

		$this->assertGreaterThan(500, $count);
		$this->assertSame([], array_slice($problems, 0, 25), count($problems) . ' requests reach a task they should not');
	}

	/**
	 * A page for Superusers only is not available to anybody else, however it is requested.
	 */
	#[DataProvider('controllerProvider')]
	public function testSuperuserPagesAreForSuperusers(string $name): void
	{
		$rules = null;

		foreach ($this->viewNames($name) as $view)
		{
			$rules ??= self::rules()[$view] ?? null;
		}

		if (($rules['default'] ?? $rules['*'] ?? null) !== ['super'])
		{
			$this->expectNotToPerformAssertions();

			return;
		}

		[$users,] = $this->fixtures();
		$forms    = ['default', 'x', '', 'DEFAULT'];

		foreach (array_keys(self::rules()) as $view)
		{
			array_push($forms, $view . '.x', $view . '.default', ucfirst($view) . '.browse');
		}

		foreach ($users as $kind => $userId)
		{
			$this->accessLoginAs($userId);

			// Superusers: the list. The singular name is a form, which e.g. scheduled tasks do not have.
			$views = $this->viewNames($name);

			foreach ($kind === 'super' ? array_slice($views, 0, 1) : $views as $view)
			{
				foreach (['GET', 'POST'] as $method)
				{
					foreach ($kind === 'super' ? ['default'] : $forms as $form)
					{
						$this->assertSame(
							$kind === 'super', $this->request($view, $form, $method)['granted'],
							sprintf('%s: %s view=%s task=%s', $kind, $method, $view, $form)
						);
					}
				}
			}
		}
	}

	/**
	 * Superusers keep every task the access rules give them, under each name of the view.
	 */
	#[DataProvider('controllerProvider')]
	public function testSuperusersKeepTheirTasks(string $name): void
	{
		$views = $this->viewNames($name);
		$rules = null;

		foreach ($views as $view)
		{
			$rules ??= self::rules()[$view] ?? null;
		}

		$this->assertNotNull($rules, 'No access rules for ' . $name);

		[$users, $siteId] = $this->fixtures();
		$this->accessLoginAs($users['super']);

		foreach (array_merge($this->controller($name)->getTasks(), ['default']) as $task)
		{
			$rule = $rules[$task] ?? $rules['*'] ?? ['ø'];

			if (array_intersect($rule, ['ø', '~']) || ($name === 'Setup' && $task !== 'cron'))
			{
				continue;
			}

			// The default page of a singular name is a form; testAddressesUsedByTheApplicationWork() covers those in use
			foreach ($task === 'default' ? array_slice($views, 0, 1) : $views as $view)
			{
				foreach ([$task, strtoupper($task)] as $form)
				{
					// `id` is the site in some controllers, and one of the site's scheduled tasks in others
					$this->assertTrue(
						$this->request($view, $form, 'GET', ['id' => $siteId, 'site_id' => $siteId])['granted']
						|| $this->request($view, $form, 'GET', ['site_id' => $siteId])['granted'],
						sprintf('view=%s task=%s', $view, $form)
					);
				}
			}
		}

		$this->addToAssertionCount(1);
	}

	/**
	 * Every address the application itself builds still works for somebody.
	 */
	public function testAddressesUsedByTheApplicationWork(): void
	{
		[$users, $siteId] = $this->fixtures();
		$pairs = [];

		foreach (['src', 'ViewTemplates', 'media/js'] as $folder)
		{
			$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(APATH_ROOT . '/' . $folder));

			foreach ($files as $file)
			{
				if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'js'], true))
				{
					continue;
				}

				preg_match_all(
					'/[?&]view=([a-z]+)(?:&(?:amp;)?task=([a-z.]+))?/i', file_get_contents($file->getPathname()), $matches,
					PREG_SET_ORDER
				);

				foreach ($matches as $match)
				{
					$pairs[$match[1] . ' ' . ($match[2] ?? 'default')] = [$match[1], $match[2] ?? 'default'];
				}
			}
		}

		$this->assertGreaterThan(80, count($pairs));

		foreach ($pairs as $key => [$view, $task])
		{
			// Setup only runs before the installation; `scantasks` has no controller
			if (in_array(ucfirst($view), self::TOKEN_CONTROLLERS, true) || in_array($view, ['setup', 'scantasks'], true))
			{
				continue;
			}

			$granted = false;

			foreach (['super', 'guest'] as $kind)
			{
				$this->accessLoginAs($users[$kind]);

				foreach ([['id' => $siteId], []] as $input)
				{
					$input['site_id'] = $siteId;
					$granted          = $granted || $this->request($view, $task, 'GET', $input)['granted'];
				}
			}

			$this->assertTrue($granted, $key);
		}
	}

	/**
	 * The Core Updates page lists sites; it does not change them.
	 */
	public function testCoreUpdatesPageDoesNotSaveSites(): void
	{
		[$users, $siteId] = $this->fixtures();
		$this->observer->stop = false;
		$before               = $this->siteRow($siteId);

		foreach (['none', 'viewer', 'selfserve'] as $kind)
		{
			foreach (['coreupdates', 'coreupdate'] as $view)
			{
				$this->accessLoginAs($users[$kind]);
				$this->request(
					$view, 'default', 'POST',
					['id' => $siteId, 'name' => 'Changed', 'url' => 'https://changed.example.test', 'enabled' => 0]
				);

				$this->assertSame($before, $this->siteRow($siteId), $kind . ' ' . $view);
			}
		}
	}

	private function siteRow(int $siteId): array
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select('*')->from($db->quoteName('#__sites'))->where($db->quoteName('id') . ' = ' . $siteId);

		return $db->setQuery($query)->loadAssoc();
	}
}
