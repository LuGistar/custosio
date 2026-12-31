<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Architecture;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use Awf\Mvc\Controller;
use ReflectionClass;

/**
 * Every web controller must call aclCheck() with the task it was given, before anything runs.
 *
 * A controller which does not is open to every logged-in user. Add an exception only for a controller which has to be
 * reachable without the access rules and decides by itself who may do what; say how.
 */
class ControllerAccessCheckTest extends AbstractUnitTestCase
{
	private const EXCEPTIONS = [
		'Api'               => 'every request needs an API token; each handler checks the permissions of its user',
		'Mcp'               => 'every request needs an API token; each tool checks the permissions of its user',
		'Cron'              => 'needs the secret web CRON key',
		'Login'             => 'has to be reachable by guests',
		'Passkeys'          => 'logging in is for guests; everything else needs a user who passed the second factor',
		'Pushsubscriptions' => 'each task needs a logged-in user and only concerns their own subscriptions',
	];

	/** @return  array<string, ReflectionClass> */
	private static function controllers(): array
	{
		$found = [];

		foreach (glob(dirname(__DIR__, 3) . '/src/Controller/*.php') as $file)
		{
			$name       = basename($file, '.php');
			$reflection = new ReflectionClass('Akeeba\\Panopticon\\Controller\\' . $name);

			if ($reflection->isSubclassOf(Controller::class))
			{
				$found[$name] = $reflection;
			}
		}

		return $found;
	}

	public function testEveryControllerChecksTheAccessFirst(): void
	{
		$controllers = self::controllers();
		$offenders   = [];

		$this->assertGreaterThan(30, count($controllers));

		foreach ($controllers as $name => $reflection)
		{
			if (isset(self::EXCEPTIONS[$name]))
			{
				continue;
			}

			$execute = $reflection->getMethod('execute');
			$lines   = file($execute->getFileName());
			$code    = implode('', array_slice($lines, $execute->getStartLine() - 1, $execute->getEndLine() - $execute->getStartLine() + 1));
			$check   = strpos($code, '$this->aclCheck($task);');
			$run     = strpos($code, 'parent::execute(');

			if ($execute->getDeclaringClass()->getName() !== $reflection->getName()
			    || $check === false || $run === false || $check > $run)
			{
				$offenders[] = $name;
			}
		}

		$this->assertSame([], $offenders);
	}

	public function testTheExceptionsExist(): void
	{
		$this->assertSame([], array_diff(array_keys(self::EXCEPTIONS), array_keys(self::controllers())));
	}
}
