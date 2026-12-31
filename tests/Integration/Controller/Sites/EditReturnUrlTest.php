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
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Input\Input;

/**
 * When a user may not edit a site, Sites::onBeforeEdit() answers 403. It used to redirect to the target given in the
 * base64 encoded `returnurl` request parameter; it now redirects nowhere, whatever that parameter says.
 */
class EditReturnUrlTest extends AbstractControllerIntegrationTestCase
{
	private mixed $originalApplication = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->originalApplication = $this->container->application;
	}

	protected function tearDown(): void
	{
		unset($this->container['application']);
		$original                        = $this->originalApplication;
		$this->container['application'] = fn() => $original;

		parent::tearDown();
	}

	private function installRedirectStub(): void
	{
		// Application::redirect() calls exit(), so capture the target instead.
		$original = $this->originalApplication;
		$stub     = new class($original) {
			public function __construct(private object $inner)
			{
			}

			public function redirect(string $url, string $msg = '', string $type = 'info'): void
			{
				throw new \RuntimeException('REDIRECT:' . $url);
			}

			public function __call(string $name, array $arguments): mixed
			{
				return $this->inner->$name(...$arguments);
			}
		};

		unset($this->container['application']);
		$this->container['application'] = $stub;
	}

	private function assertRefusedWithoutRedirect(string $returnUrl): void
	{
		$site = $this->createSite();
		$this->loginAs((int) $this->createUser()->getId());

		$this->installRedirectStub();

		$originalInput = $this->container->input;
		$newInput      = new Input(
			['view' => 'site', 'task' => 'edit', 'id' => (int) $site->getId(), 'returnurl' => base64_encode($returnUrl)]
		);

		unset($this->container['input']);
		$this->container['input'] = fn() => $newInput;

		try
		{
			$controller = new Sites($this->container);
			$method     = new \ReflectionMethod($controller, 'onBeforeEdit');
			$method->setAccessible(true);
			$method->invoke($controller);
		}
		catch (\Akeeba\Panopticon\Exception\AccessDenied $e)
		{
			$this->assertSame(403, $e->getCode());

			return;
		}
		finally
		{
			unset($this->container['input']);
			$this->container['input'] = fn() => $originalInput;
		}

		$this->fail('Expected a refusal');
	}

	public static function returnUrls(): array
	{
		return [
			'external'     => ['https://evil.example/phish'],
			'lookalike'    => ['//evil.example/phish'],
			// AWF's Uri::isInternal() accepts this, browsers treat it as https://evil.example/phish
			'triple slash' => ['https:///evil.example/phish'],
			'tab'          => ["http\t://evil.example/phish"],
			'internal'     => ['index.php?view=tasks'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('returnUrls')]
	public function testRefusalIsAForbiddenAnswerAndNotARedirect(string $returnUrl): void
	{
		$this->assertRefusedWithoutRedirect($returnUrl);
	}
}
