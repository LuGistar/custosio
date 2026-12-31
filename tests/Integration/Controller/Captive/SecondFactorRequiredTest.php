<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Captive;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Controller\Mfamethods;
use Akeeba\Panopticon\Controller\Passkeys;
use Akeeba\Panopticon\Controller\Policies;
use Akeeba\Panopticon\Controller\Userconsent;
use Akeeba\Panopticon\Library\MultiFactorAuth\Plugin\TOTP;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * The controllers themselves refuse to act for a session which only knows the password.
 */
class SecondFactorRequiredTest extends AbstractControllerIntegrationTestCase
{
	private User $user;

	private int $recordId;

	private ?TOTP $totpPlugin = null;

	private object $originalApplication;

	protected function setUp(): void
	{
		parent::setUp();

		// The data export ends the request; in the tests that must not end PHPUnit.
		$this->originalApplication = $this->container->application;
		$application               = new class($this->container) extends Application {
			public function close($code = 0)
			{
				throw new RuntimeException('CLOSED', 200);
			}
		};
		unset($this->container['application']);
		$this->container['application'] = fn() => $application;

		$this->totpPlugin = new TOTP($this->container->eventDispatcher, $this->container, $this->container->language);
		$this->user       = $this->createUser(['parameters' => ['acl.panopticon.super' => 1]]);
		$db               = $this->container->db;
		$query            = $db->getQuery(true)
			->insert($db->qn('#__mfa'))
			->columns([$db->qn('user_id'), $db->qn('title'), $db->qn('method'), $db->qn('options'), $db->qn('created_on')])
			->values(
				implode(
					',', array_map(
						$db->q(...),
						[$this->user->getId(), 'Test', 'totp', '{"totp_secret":"JBSWY3DPEHPK3PXP"}', '2020-01-01 00:00:00']
					)
				)
			);
		$db->setQuery($query)->execute();
		$this->recordId = (int) $db->insertid();

		$this->loginAs((int) $this->user->getId());
		$this->container->segment->set('panopticon.mfa_checked', 0);
	}

	protected function tearDown(): void
	{
		$this->container->eventDispatcher->detach($this->totpPlugin);
		$this->container->segment->remove('panopticon.mfa_checked');
		$original = $this->originalApplication;
		unset($this->container['application']);
		$this->container['application'] = fn() => $original;

		parent::tearDown();
	}

	public static function tasks(): array
	{
		return [
			'data export'            => [Userconsent::class, 'export', 'userconsent'],
			'account deletion'       => [Userconsent::class, 'deleteaccount', 'userconsent'],
			'consent'                => [Userconsent::class, 'agree', 'userconsent'],
			'show method (display)'  => [Mfamethods::class, 'display', 'mfamethods'],
			'show method (main)'     => [Mfamethods::class, 'main', 'mfamethods'],
			'add method'             => [Mfamethods::class, 'add', 'mfamethods'],
			'passkey page'           => [Passkeys::class, 'display', 'passkeys'],
			'policy editor'          => [Policies::class, 'edit', 'policies'],
			'save policy'            => [Policies::class, 'save', 'policies'],
		];
	}

	#[DataProvider('tasks')]
	public function testRefused(string $controller, string $task, string $view): void
	{
		$level = ob_get_level();
		ob_start();

		try
		{
			$this->dispatch(
				$controller, $task, [
					'view'    => $view,
					'id'      => $this->recordId,
					// A method which is not registered yet.
					'method'  => 'passkeys',
					'user_id' => $this->user->getId(),
				]
			);
			$refused = null;
		}
		catch (RuntimeException $e)
		{
			$refused = (int) $e->getCode();
		}
		finally
		{
			while (ob_get_level() > $level)
			{
				ob_end_clean();
			}
		}

		$this->assertSame(403, $refused);
	}

	public function testAMethodCanOnlyBeAddedAfterTheSecondFactor(): void
	{
		// The account has another method, so adding this one is possible in principle.
		$this->container->db->setQuery(
			'UPDATE #__mfa SET method = ' . $this->container->db->quote('backupcodes') . ' WHERE id = ' . $this->recordId
		)->execute();
		$input = ['view' => 'mfamethods', 'method' => 'totp', 'user_id' => $this->user->getId()];

		try
		{
			ob_start();
			$this->dispatch(Mfamethods::class, 'add', $input);
			$refused = null;
		}
		catch (RuntimeException $e)
		{
			$refused = (int) $e->getCode();
		}
		finally
		{
			ob_end_clean();
		}

		$this->assertSame(403, $refused);
	}
}
