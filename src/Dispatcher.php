<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon;

use Akeeba\Panopticon\Library\Editor\ACE;
use Akeeba\Panopticon\Library\Editor\TinyMCE;
use Awf\Dispatcher\Dispatcher as AWFDispatcher;
use Awf\Inflector\Inflector;
use Awf\Input\Filter;
use Awf\Uri\Uri;
use Awf\Utils\Template;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

defined('AKEEBA') || die;

class Dispatcher extends AWFDispatcher
{
	/** Pages which no longer exist, but whose addresses may still be bookmarked or requested by cached scripts. */
	private const REMOVED_VIEWS = ['usagestats'];

	/** Request values of the lists which are single values; anything else is ignored. */
	private const SINGLE_VALUES = [
		'search', 'filter_order', 'filter_order_Dir', 'enabled', 'cmsFamily', 'coreUpdates', 'extUpdates', 'phpFamily',
		'site_id', 'language', 'type', 'savestate', 'from_date', 'to_date',
	];

	public function __construct($container = null)
	{
		parent::__construct($container);

		if (empty(Uri::getInstance()->getVar('view')))
		{
			Uri::getInstance()->setVar('view', $this->view);
		}
	}


	public function dispatch()
	{
		if (in_array(strtolower($this->input->getCmd('view', '')), self::REMOVED_VIEWS, true))
		{
			throw new NotFoundHttpException('Page not found');
		}

		// The API and MCP read and validate their input themselves
		if (!in_array(strtolower($this->input->getCmd('view', '')), ['api', 'mcp'], true))
		{
			$this->normaliseInput();
		}

		try
		{
			parent::dispatch();
		}
		catch (\Exception $e)
		{
			// The page is not offered in the requested format
			if ($e instanceof \RuntimeException && str_starts_with($e->getMessage(), 'View not found'))
			{
				throw new NotFoundHttpException('Page not found', $e);
			}

			// Access Denied: redirect to the login page
			if ($e->getCode() === 403 && !$this->container->userManager->getUser()->getId())
			{
				$returnUrl = base64_encode(Uri::getInstance()->toString());
				$redirectUrl = $this->container->router->route(
					sprintf('index.php?view=login&return=%s', $returnUrl)
				);

				$this->container->application->redirect($redirectUrl);

				// Just for static analysis. Not really necessary; the statement above halts execution and redirects.
				return;
			}

			throw $e;
		}
	}


	/**
	 * Drop request values of the wrong type, before anything reads them or remembers them in the session.
	 */
	private function normaliseInput(): void
	{
		foreach (self::SINGLE_VALUES as $key)
		{
			$value = $this->input->get($key, null, 'raw');

			if ($value !== null && !is_scalar($value))
			{
				$this->input->set($key, null);
			}
		}

		foreach (['limit', 'limitstart'] as $key)
		{
			$value = $this->input->get($key, null, 'raw');

			if ($value !== null && (!is_scalar($value) || !preg_match('/^\d{0,9}$/', (string) $value)))
			{
				$this->input->set($key, null);
			}
		}

		$format = $this->input->get('format', null, 'raw');

		if ($format !== null && !in_array($format, ['', 'html', 'json', 'raw'], true))
		{
			$this->input->set('format', null);
		}

		// The group filter is a list of group IDs
		$groups = $this->input->get('group', null, 'raw');

		if ($groups !== null && $groups !== [])
		{
			$valid = array_values(array_filter(
				(array) $groups, fn($x) => is_scalar($x) && ctype_digit((string) $x)
			));

			// An empty list still clears the filter
			$this->input->set('group', $valid);
		}

		$this->normaliseLayout();
	}

	/**
	 * Drop a requested layout which the page does not have.
	 *
	 * AWF prints the exception for a missing layout, with its stack trace, as the content of the page.
	 */
	private function normaliseLayout(): void
	{
		$layout = $this->input->get('layout', null, 'raw');
		$view   = $this->input->getCmd('view', $this->defaultView) ?: $this->defaultView;

		// The setup pages also use layouts which have no file of their own, and fall back to the default one
		if ($layout === null || strtolower($view) === 'setup')
		{
			return;
		}

		if (is_string($layout) && preg_match('/^[a-z0-9_]+$/i', $layout))
		{
			foreach ($this->layoutFolders($view) as $folder)
			{
				if (is_file($folder . '/' . $layout . '.blade.php') || is_file($folder . '/' . $layout . '.php'))
				{
					return;
				}
			}
		}

		$this->input->set('layout', null);
	}

	/**
	 * The folders AWF looks in for the layouts of a page: its own, the theme's overrides and the plugins' ones.
	 *
	 * @return  string[]
	 */
	private function layoutFolders(string $view): array
	{
		$theme   = $this->container->templatePath . '/' . $this->container->application->getTemplate() . '/html/';
		$folders = [];

		foreach ([$view, Inflector::pluralize($view)] as $name)
		{
			$name      = ucfirst(strtolower($name));
			$folders[] = $this->container->basePath . '/ViewTemplates/' . $name;
			$folders[] = $theme . $name;
			$folders[] = $theme . ucfirst($this->container->application->getName()) . '/' . $name;
			$folders[] = $this->container->templatePath . '/html/' . $name;
			$folders[] = $this->container->templatePath . '/system/html/' . $name;
		}

		// Plugins get the view's name as AWF spells it
		$extra = $this->container->eventDispatcher->trigger(
			'onGetViewTemplatePaths', [ucfirst(strtolower(Inflector::pluralize($view)))]
		);

		return array_merge($folders, ...array_values(array_filter($extra, 'is_array')));
	}

	public function onBeforeDispatch(): bool
	{
		$results = $this->getContainer()->eventDispatcher->trigger('onBeforeDispatch');

		if (in_array(false, $results, true))
		{
			return false;
		}

		$this->loadCommonCSS();
		$this->loadCommonJavaScript();

		return true;
	}

	public function onAfterDispatch()
	{
		$results = $this->getContainer()->eventDispatcher->trigger('onAfterDispatch');

		if (in_array(false, $results, true))
		{
			return false;
		}

		return true;
	}


	private function loadCommonJavaScript(): void
	{
		$app = $this->getContainer()->application;

		Template::addJs('media://js/bootstrap.bundle.min.js', $app, defer: true);
		Template::addJs('media://js/system.min.js', $app, defer: false);
		Template::addJs('media://js/ajax.min.js', $app, defer: true);
	}

	private function loadCommonCSS(): void
	{
		$themeFile = $this->container->appConfig->get('theme', 'theme') ?: 'theme';
		$themeFile = (new Filter())->clean($themeFile, 'path');
		$themeFile .= '.min.css';

		if (!@file_exists(Template::parsePath('media://css/' . $themeFile, true, $this->getContainer()->application)))
		{
			$themeFile = 'theme.min.css';
		}

		$app = $this->getContainer()->application;

		Template::addCss('media://css/' . $themeFile, $app);
		Template::addCss('media://css/fontawesome.min.css', $app);

		// Prepare the editors
		ACE::setContainer($this->getContainer());
		TinyMCE::setContainer($this->getContainer());
	}
}