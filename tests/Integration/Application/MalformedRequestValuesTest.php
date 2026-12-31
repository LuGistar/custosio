<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Application;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Dispatcher;
use Akeeba\Panopticon\Tests\Integration\AccessFixtures;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Event\Observer;
use Awf\Input\Input;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Request values of the wrong type or with impossible values do not break the pages.
 */
class MalformedRequestValuesTest extends AbstractControllerIntegrationTestCase
{
	use AccessFixtures;

	/** The task lists of a single site, which need its ID. */
	private const SITE_TASK_VIEWS = [
		'backuptasks', 'checksumtasks', 'scannertasks', 'updatesummarytasks', 'actionsummarytasks', 'overrides',
	];

	private int $siteId;

	protected function setUp(): void
	{
		parent::setUp();

		$me = (int) $this->makeAccessUser('super')->getId();
		$this->siteId = (int) $this->makeAccessSite(null)->getId();
		$this->loginAs($me);
	}

	protected function tearDown(): void
	{
		// Forget the remembered filters, so that one test cannot answer for another
		$segment  = $this->container->segment;
		$property = new \ReflectionProperty($segment, 'data');
		$data     = $property->getValue($segment);

		if ($data !== null)
		{
			$property->setValue(
				$segment,
				array_filter($data, fn($x) => !str_starts_with((string) $x, 'Panopticon.'), ARRAY_FILTER_USE_KEY)
			);
		}

		parent::tearDown();

		$this->purgeCommittedAccessFixtures();
	}

	public static function valueProvider(): array
	{
		$cases = [];

		foreach (['sites', 'main', 'coreupdates', 'extupdates', 'extensioninstall'] as $view)
		{
			$cases["$view: group is not a list"] = [$view, ['group' => '-1']];
			$cases["$view: search is a list"]    = [$view, ['search' => ['1']]];
		}

		foreach (['users', 'groups', 'tasks', 'apitokens', 'mailtemplates', 'log'] as $view)
		{
			$cases["$view: search is a list"] = [$view, ['search' => ['1']]];
		}

		return $cases + [
				'log: limitstart is text'      => ['log', ['limitstart' => "'x"]],
				'log: limitstart is a list'    => ['log', ['limitstart' => ['1']]],
				'log: limitstart is huge'      => ['log', ['limitstart' => '999999999999999999999']],
				'log: site is a list'          => ['log', ['site_id' => ['1']]],
				'tasks: site is a list'        => ['tasks', ['site_id' => ['1']]],
				'sites: state is a nested list' => ['sites', ['enabled' => ['a' => ['b' => '1']]]],
				'main: unknown layout'         => ['main', ['layout' => 'zzz']],
				'main: layout is a list'       => ['main', ['layout' => ['1']]],
				'sites: unknown layout'        => ['sites', ['task' => 'add', 'layout' => '-1']],
			];
	}

	#[DataProvider('valueProvider')]
	public function testThePageIsStillShown(string $view, array $values): void
	{
		$page = $this->request(['view' => $view] + $values);

		$this->assertNotSame('', trim($page));
		$this->assertStringNotContainsString('LayoutNotFoundException', $page);
		$this->assertStringNotContainsString(APATH_ROOT . '/vendor/akeeba', $page);
	}

	public static function formatProvider(): array
	{
		return [
			'unknown'  => ['x'],
			'a number' => ['-1'],
			'a list'   => [['1']],
		];
	}

	#[DataProvider('formatProvider')]
	public function testAFormatWhichDoesNotExistIsIgnored(mixed $format): void
	{
		$this->assertStringContainsString('adminForm', $this->request(['view' => 'users', 'format' => $format]));
	}

	public function testAFormatThePageDoesNotOfferIsNotFound(): void
	{
		$this->expectException(NotFoundHttpException::class);

		$this->request(['view' => 'users', 'format' => 'json']);
	}

	public function testAnEmptyGroupSelectionStillClearsTheFilter(): void
	{
		$input = new Input(['view' => 'sites', 'group' => ['']]);

		$original = $this->container->input;
		unset($this->container['input']);
		$this->container['input'] = fn() => $input;

		try
		{
			(new \ReflectionMethod(Dispatcher::class, 'normaliseInput'))->invoke(new Dispatcher($this->container));
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $original;
		}

		$this->assertSame([], $input->get('group', null, 'raw'));
	}

	/** The list filters of each page: the request value and a valid value for it. */
	public static function listStateProvider(): array
	{
		$pages = [
			'sites'              => ['name' => 'abc', 'url' => 'abc', 'group' => ['1'], 'limit' => '5'],
			'main'               => ['search' => 'abc', 'group' => ['1'], 'limit' => '5', 'filter_order' => 'name'],
			'coreupdates'        => ['name' => 'abc', 'search' => 'abc', 'group' => ['1']],
			'extupdates'         => ['search' => 'abc', 'extension_name' => 'abc'],
			'extensions'         => ['search' => 'abc', 'extension_name' => 'abc'],
			'extensioninstall'   => ['search' => 'abc', 'ext_name' => 'abc'],
			'users'              => ['search' => 'abc'],
			'groups'             => ['title' => 'abc'],
			'tasks'              => ['name' => 'abc', 'type' => 'abc'],
			'backuptasks'        => ['name' => 'abc'],
			'checksumtasks'      => ['name' => 'abc'],
			'scannertasks'       => ['name' => 'abc'],
			'updatesummarytasks' => ['name' => 'abc'],
			'actionsummarytasks' => ['enabled' => '1'],
			'apitokens'          => [
				'search'         => 'abc', 'created_after' => '2026-01-01', 'expires_before' => '2026-01-01',
				'last_used_before' => '2026-01-01',
			],
			'mailtemplates'      => ['subject' => 'abc'],
			'log'                => ['search' => 'abc', 'limit' => '5'],
			'reports'            => ['action' => ['core_update'], 'from_date' => '2026-01-01'],
		];

		$cases = [];

		foreach ($pages as $view => $filters)
		{
			foreach ($filters as $key => $valid)
			{
				$cases["$view: $key"] = [$view, $key, $valid];
			}
		}

		return $cases;
	}

	#[DataProvider('listStateProvider')]
	public function testAListFilterOfTheWrongKindDoesNotBreakTheList(string $view, string $key, mixed $valid): void
	{
		// An array where text belongs; a nested one where a list belongs
		$wrong = is_array($valid) ? [['1']] : ['1'];

		$this->assertPageIsShown($this->request(['view' => $view, $key => $wrong]));
		$this->assertPageIsShown($this->request(['view' => $view]));
	}

	#[DataProvider('listStateProvider')]
	public function testAWrongValueAlreadyInTheSessionDoesNotBreakTheList(string $view, string $key, mixed $valid): void
	{
		$this->request(['view' => $view, $key => $valid]);

		$slots = $this->sessionSlots($key);
		$this->assertNotEmpty($slots, 'The page does not remember this filter; the test would prove nothing');

		foreach ($slots as $slot)
		{
			$this->container->segment->{$slot} = is_array($valid) ? [['1']] : ['1'];
		}

		$this->assertPageIsShown($this->request(['view' => $view]));
	}

	#[DataProvider('listStateProvider')]
	public function testAWrongValueKeepsARememberedTextAndClearsARememberedSelection(
		string $view, string $key, mixed $valid
	): void
	{
		$this->request(['view' => $view, $key => $valid]);

		$slots = $this->sessionSlots($key);
		$this->assertNotEmpty($slots);

		// A request without the filter loses neither; one with a wrong value only loses a selection of several choices
		$this->request(['view' => $view]);
		$this->request(['view' => $view, $key => is_array($valid) ? [['1']] : ['1']]);

		// The reports page keeps only the actions it knows, which this one is
		foreach ($slots as $slot)
		{
			$expected = $valid;
			$actual   = $this->container->segment->{$slot};

			// A wrong list is an empty selection, which clears a list filter
			if (is_array($valid))
			{
				$this->assertSame([], $actual);
				continue;
			}

			$this->assertEquals($expected, $actual, $slot);
		}
	}

	#[DataProvider('listStateProvider')]
	public function testAValidListFilterIsRemembered(string $view, string $key, mixed $valid): void
	{
		$this->request(['view' => $view, $key => $valid]);
		$this->request(['view' => $view]);

		$slots = $this->sessionSlots($key);
		$this->assertNotEmpty($slots);

		foreach ($slots as $slot)
		{
			$this->assertEquals($valid, $this->container->segment->{$slot}, $slot);
		}
	}

	public function testARememberedSearchIsShownInTheForm(): void
	{
		$this->request(['view' => 'sites', 'name' => 'zzkeepme']);
		$this->request(['view' => 'sites', 'name' => ['1']]);

		$this->assertStringContainsString('value="zzkeepme"', $this->request(['view' => 'sites']));
	}

	public function testALogFileNameOfTheWrongKindIsIgnored(): void
	{
		$values = ['view' => 'log', 'task' => 'read', 'format' => 'raw', $this->csrfToken() => '1'];
		$name   = 'zz-' . bin2hex(random_bytes(4)) . '.log';
		file_put_contents(APATH_LOG . '/' . $name, "2026-01-01T00:00:00+00:00 | info | zzlogmarker | {}\n");

		try
		{
			$this->assertStringContainsString('zzlogmarker', $this->request($values + ['logfile' => $name]));

			// A list is ignored, like any wrong value for a remembered text: the file named before is still shown
			$this->assertStringContainsString(
				'zzlogmarker', $this->request($values + ['logfile' => ['another.log']])
			);
		}
		finally
		{
			unlink(APATH_LOG . '/' . $name);
		}
	}

	public function testReadingTheStateDoesNotChangeTheRequest(): void
	{
		$input    = new Input(['config' => ['a' => '1']]);
		$original = $this->container->input;
		unset($this->container['input']);
		$this->container['input'] = fn() => $input;

		try
		{
			$model = $this->container->mvcFactory->makeModel('Site');

			$this->assertNull($model->getState('config'));
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $original;
		}

		$this->assertSame(['a' => '1'], $input->get('config', null, 'raw'));
	}

	public function testValidRequestValuesAreLeftAsTheyAre(): void
	{
		$values = [
			'view'      => 'main', 'layout' => 'default', 'format' => 'raw', 'search' => 'abc', 'limit' => '20',
			'limitstart' => 40, 'enabled' => '0', 'site_id' => 3, 'group' => ['1', '2'],
		];

		$this->assertSame($values, $this->normalised($values));
	}

	public function testALayoutOfTheThemeIsKept(): void
	{
		$base   = sys_get_temp_dir() . '/themes-' . bin2hex(random_bytes(4));
		$folder = $base . '/' . $this->container->application->getTemplate() . '/html/Users';
		mkdir($folder, 0700, true);
		file_put_contents($folder . '/themeonly.blade.php', 'x');

		$original = $this->container->templatePath;
		unset($this->container['templatePath']);
		$this->container['templatePath'] = $base;

		try
		{
			$values = ['view' => 'users', 'layout' => 'themeonly'];

			$this->assertSame($values, $this->normalised($values));
		}
		finally
		{
			unset($this->container['templatePath']);
			$this->container['templatePath'] = $original;

			unlink($folder . '/themeonly.blade.php');
			rmdir($folder);
		}
	}

	/** A plugin which tells the view names apart by their spelling still has its layouts found. */
	public function testALayoutOfAPluginIsKept(): void
	{
		$folder = sys_get_temp_dir() . '/plugin-layouts-' . bin2hex(random_bytes(4));
		mkdir($folder, 0700, true);
		file_put_contents($folder . '/pluginonly.blade.php', 'x');

		$dispatcher = $this->container->eventDispatcher;
		$plugin     = new class($dispatcher) extends Observer {
			public string $folder = '';

			public function onGetViewTemplatePaths(string $view): array
			{
				return $view === 'Sites' ? [$this->folder] : [];
			}
		};
		$plugin->folder = $folder;

		try
		{
			$values = ['view' => 'site', 'layout' => 'pluginonly'];

			$this->assertSame($values, $this->normalised($values));
		}
		finally
		{
			$dispatcher->detach($plugin);
			unlink($folder . '/pluginonly.blade.php');
			rmdir($folder);
		}
	}

	/** The overrides list takes its paging from the site, so it has a case of its own. */
	public function testAWrongPagingValueDoesNotBreakTheOverridesList(): void
	{
		foreach (['limit', 'limitstart'] as $key)
		{
			$this->assertPageIsShown($this->request(['view' => 'overrides', $key => ['1']]));
		}
	}

	private function assertPageIsShown(string $page): void
	{
		$this->assertStringContainsString('<form', $page);
	}

	/** @return  string[]  The session keys which remember the given filter */
	private function sessionSlots(string $key): array
	{
		$segment = $this->container->segment;
		$data    = (new \ReflectionProperty($segment, 'data'))->getValue($segment) ?? [];

		return array_values(
			array_filter(array_keys($data), fn($slot) => preg_match('/^[^.]+\.[^.]+\.' . $key . '$/', $slot))
		);
	}

	private function normalised(array $values): array
	{
		$input    = new Input($values);
		$original = $this->container->input;
		unset($this->container['input']);
		$this->container['input'] = fn() => $input;

		try
		{
			(new \ReflectionMethod(Dispatcher::class, 'normaliseInput'))->invoke(new Dispatcher($this->container));
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $original;
		}

		return $input->getData();
	}

	private function request(array $values): string
	{
		if (in_array($values['view'], self::SITE_TASK_VIEWS, true))
		{
			$values += ['site_id' => $this->siteId];
		}

		$original = $this->container->input;
		$input    = new Input($values);

		unset($this->container['input']);
		$this->container['input'] = fn() => $input;

		$level = ob_get_level();
		ob_start();

		try
		{
			(new Dispatcher($this->container))->dispatch();

			return (string) ob_get_contents();
		}
		finally
		{
			while (ob_get_level() > $level)
			{
				ob_end_clean();
			}

			unset($this->container['input']);
			$this->container['input'] = fn() => $original;
		}
	}
}
