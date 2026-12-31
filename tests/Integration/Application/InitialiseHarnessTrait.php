<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Application;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Awf\Input\Input;
use Awf\Uri\Uri;
use RuntimeException;

/**
 * Runs Application::initialise() for a request, as the front controller would, and reports where it redirects to.
 */
trait InitialiseHarnessTrait
{
	/**
	 * @return  string|null  The redirection target, NULL when the request may go on
	 */
	private function initialiseRequest(array $input, string $method = 'GET'): ?string
	{
		$server    = $_SERVER;
		$oldInput  = $this->container->input;
		$oldApp    = $this->container->application;
		$query     = http_build_query($input);
		$newInput  = new Input($input);

		$_SERVER['HTTP_HOST']      = 'panel.example.test';
		$_SERVER['HTTPS']          = 'on';
		$_SERVER['SCRIPT_NAME']    = '/index.php';
		$_SERVER['PHP_SELF']       = '/index.php';
		$_SERVER['REQUEST_URI']    = '/index.php' . ($query === '' ? '' : '?' . $query);
		$_SERVER['QUERY_STRING']   = $query;
		$_SERVER['REQUEST_METHOD'] = $method;
		Uri::reset();

		unset($this->container['input']);
		$this->container['input'] = fn() => $newInput;

		$application = new class($this->container) extends Application {
			public function redirect($url, $msg = '', $msgType = 'info', $moved = false)
			{
				throw new RuntimeException('REDIRECT:' . $url);
			}
		};

		unset($this->container['application']);
		$this->container['application'] = fn() => $application;

		try
		{
			$application->initialise();

			return null;
		}
		catch (RuntimeException $e)
		{
			if (!str_starts_with($e->getMessage(), 'REDIRECT:'))
			{
				throw $e;
			}

			return substr($e->getMessage(), 9);
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $oldInput;
			unset($this->container['application']);
			$this->container['application'] = fn() => $oldApp;
			$_SERVER = $server;
			Uri::reset();
		}
	}
}
