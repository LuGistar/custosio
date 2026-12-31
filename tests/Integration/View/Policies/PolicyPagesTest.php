<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\View\Policies;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Controller\Policies;
use Akeeba\Panopticon\Controller\Userconsent;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Application\ApplicationServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The legal texts and the page on which they have to be accepted.
 */
class PolicyPagesTest extends AbstractControllerIntegrationTestCase
{
	private const TOS = '<h2>Our terms</h2><p>Be kind.</p><script>alert("tos")</script>';

	private const PRIVACY = '<p onclick="alert(1)">We keep your address.</p>';

	protected function setUp(): void
	{
		parent::setUp();

		unset($this->container['application']);
		$this->container['application'] = new ApplicationServiceProvider();
		// The dispatcher does this for web requests; the editor needs it.
		\Akeeba\Panopticon\Library\Editor\TinyMCE::setContainer($this->container);

		$this->container->db->setQuery(
			'DELETE FROM #__akeeba_common WHERE ' . $this->container->db->quoteName('key') . " LIKE 'tos.%' OR "
			. $this->container->db->quoteName('key') . " LIKE 'privacy.%'"
		)->execute();
	}

	private function writeTexts(): void
	{
		$model = $this->container->mvcFactory->makeTempModel('Policies');
		$model->setContent('tos', 'en-GB', self::TOS);
		$model->setContent('privacy', 'en-GB', self::PRIVACY);
	}

	private function page(string $controller, array $input): string
	{
		$level = ob_get_level();
		ob_start();

		try
		{
			$this->dispatch($controller, $input['task'] ?? 'default', $input);

			return (string) ob_get_contents();
		}
		finally
		{
			while (ob_get_level() > $level)
			{
				ob_end_clean();
			}
		}
	}

	private function lang(string $key): string
	{
		return $this->container->language->text($key);
	}

	public static function visitors(): array
	{
		return [
			'guest, terms'   => [false, 'tos', 'Be kind.'],
			'guest, privacy' => [false, 'privacy', 'We keep your address.'],
			'guest, no task' => [false, 'default', 'Be kind.'],
			'user, terms'    => [true, 'tos', 'Be kind.'],
			'user, privacy'  => [true, 'privacy', 'We keep your address.'],
		];
	}

	#[DataProvider('visitors')]
	public function testThePublicPagesShowTheCleanedText(bool $loggedIn, string $task, string $expected): void
	{
		$this->writeTexts();
		$this->loginAs($loggedIn ? (int) $this->createUser()->getId() : 0);

		$html = $this->page(Policies::class, ['view' => 'policies', 'task' => $task]);

		$this->assertStringContainsString($expected, $html);
		$this->assertStringNotContainsString('alert(', $html);
	}

	public static function publicTasks(): array
	{
		return ['terms' => ['tos'], 'privacy' => ['privacy']];
	}

	#[DataProvider('publicTasks')]
	public function testAMissingTextIsSaidSo(string $task): void
	{
		$this->loginAs(0);

		$html = $this->page(Policies::class, ['view' => 'policies', 'task' => $task]);

		$this->assertStringContainsString($this->lang('PANOPTICON_POLICIES_LBL_NO_CONTENT'), $html);
	}

	public function testASuperUserCanOpenTheEditor(): void
	{
		$this->writeTexts();
		$user = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$this->loginAs((int) $user->getId());
		$this->container->segment->set('panopticon.mfa_checked', 1);

		$html = $this->page(Policies::class, ['view' => 'policies', 'task' => 'edit', 'type' => 'tos']);

		$this->assertStringContainsString('<textarea', $html);
		$this->assertStringContainsString('Be kind.', $html);
		$this->container->segment->remove('panopticon.mfa_checked');
	}

	public function testTheConsentPageShowsTheTextsAndTheAccountOptions(): void
	{
		$this->writeTexts();
		$this->loginAs((int) $this->createUser()->getId());

		$html = $this->page(Userconsent::class, ['view' => 'userconsent']);

		$this->assertStringContainsString('Be kind.', $html);
		$this->assertStringContainsString('We keep your address.', $html);
		$this->assertStringNotContainsString('alert(', $html);
		$this->assertStringContainsString('task=export', $html);
		$this->assertStringContainsString('task=deleteaccount', $html);
	}

	public function testTheConsentPageWithoutTextsSaysSo(): void
	{
		$this->loginAs((int) $this->createUser()->getId());

		$html = $this->page(Userconsent::class, ['view' => 'userconsent']);

		$this->assertSame(2, substr_count($html, $this->lang('PANOPTICON_POLICIES_LBL_NO_CONTENT')));
	}

	public function testDecliningLogsOutAndSaysWhy(): void
	{
		$user = $this->createUser();
		$this->loginAs((int) $user->getId());
		$this->container->segment->set('user_id', $user->getId());

		$controller = $this->dispatch(
			Userconsent::class, 'decline', ['view' => 'userconsent', $this->csrfToken() => 1]
		);
		$read       = fn(string $name) => (new \ReflectionProperty(\Awf\Mvc\Controller::class, $name))
			->getValue($controller);

		$this->assertSame(0, (int) $this->container->segment->get('user_id', 0));
		$this->assertStringContainsString('view=login', (string) $read('redirect'));
		$this->assertSame($this->lang('PANOPTICON_USERCONSENT_MSG_DECLINED'), $read('message'));
	}

	public static function tasksWithoutAnEditor(): array
	{
		$cases = [];

		foreach ([false, true] as $loggedIn)
		{
			foreach (['', 'default', 'main', 'display', 'tos', 'privacy'] as $task)
			{
				$cases[($loggedIn ? 'user' : 'guest') . ', task "' . $task . '"'] = [$loggedIn, $task];
			}
		}

		return $cases;
	}

	#[DataProvider('tasksWithoutAnEditor')]
	public function testTheLayoutCanNotBeChosenByTheRequest(bool $loggedIn, string $task): void
	{
		$this->writeTexts();
		$this->loginAs($loggedIn ? (int) $this->createUser()->getId() : 0);

		try
		{
			$html = $this->page(Policies::class, ['view' => 'policies', 'task' => $task, 'layout' => 'edit']);
		}
		catch (\Akeeba\Panopticon\Exception\AccessDenied)
		{
			$html = '';
		}

		$this->assertStringNotContainsString('<textarea', $html);
	}
}
