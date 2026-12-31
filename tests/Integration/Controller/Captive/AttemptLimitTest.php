<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Captive;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Captive;
use Akeeba\Panopticon\Controller\Login;
use Akeeba\Panopticon\Controller\Mfamethods;
use Akeeba\Panopticon\Controller\Passkeys;
use Akeeba\Panopticon\Library\MultiFactorAuth\AttemptLimiter;
use Akeeba\Panopticon\Library\MultiFactorAuth\Plugin\TOTP;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\User\User;
use OTPHP\TOTP as OtpTotp;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Failed second factor attempts are limited per account, not per session.
 */
class AttemptLimitTest extends AbstractControllerIntegrationTestCase
{
	private const TOTP_SECRET = 'JBSWY3DPEHPK3PXP';

	private User $user;

	private int $recordId;

	private ?TOTP $totpPlugin = null;

	private mixed $originalMaxTries;

	protected function setUp(): void
	{
		parent::setUp();

		$this->user             = $this->createUser();
		$this->recordId         = $this->addRecord('totp', ['totp_secret' => self::TOTP_SECRET]);
		$this->originalMaxTries = $this->container->appConfig->get('mfa_max_tries', 3);
		// The per-session limit must not get in the way; every attempt below stands for a new login anyway.
		$this->container->appConfig->set('mfa_max_tries', 1000);
		$this->totpPlugin = new TOTP($this->container->eventDispatcher, $this->container, $this->container->language);
		$this->loginAs((int) $this->user->getId());
		$this->container->segment->set('panopticon.mfa_checked', 0);
	}

	protected function tearDown(): void
	{
		$this->container->eventDispatcher->detach($this->totpPlugin);
		$this->container->appConfig->set('mfa_max_tries', $this->originalMaxTries);

		foreach (['panopticon.mfa_checked', 'panopticon.mfa.tries', 'user_id'] as $key)
		{
			$this->container->segment->remove($key);
		}

		parent::tearDown();
	}

	private function addRecord(string $method, array $options): int
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->insert($db->qn('#__mfa'))
			->columns([$db->qn('user_id'), $db->qn('title'), $db->qn('method'), $db->qn('options'), $db->qn('created_on')])
			->values(
				implode(
					',', array_map(
						$db->q(...),
						[$this->user->getId(), 'Test', $method, json_encode($options), '2020-01-01 00:00:00']
					)
				)
			);
		$db->setQuery($query)->execute();

		return (int) $db->insertid();
	}

	/** One attempt in a session of its own; returns whether the second factor was accepted. */
	private function attempt(string $code, ?int $recordId = null): bool
	{
		$this->loginAs((int) $this->user->getId());
		$this->container->segment->set('panopticon.mfa_checked', 0);
		$this->container->segment->set('panopticon.mfa.tries', 0);

		$this->dispatch(
			Captive::class, 'validate', ['view' => 'captive', 'record_id' => $recordId ?? $this->recordId, 'code' => $code]
		);

		return (bool) $this->container->segment->get('panopticon.mfa_checked', 0);
	}

	private function validCode(): string
	{
		return OtpTotp::createFromSecret(self::TOTP_SECRET)->now();
	}

	private function wrongCode(): string
	{
		return $this->validCode() === '000000' ? '111111' : '000000';
	}

	private function forgetUsedTotpSteps(): void
	{
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)->delete($db->qn('#__akeeba_common'))
				->where($db->qn('key') . ' LIKE ' . $db->q('mfa.totp.' . $this->user->getId() . '.%'))
		)->execute();
	}

	private function fail10Times(): void
	{
		for ($i = 0; $i < AttemptLimiter::MAX_ATTEMPTS; $i++)
		{
			$this->assertFalse($this->attempt($this->wrongCode()));
		}
	}

	public function testAfterTenFailuresTheCorrectCodeIsRefused(): void
	{
		$this->fail10Times();

		$this->assertFalse($this->attempt($this->validCode()));
	}

	public function testNineFailuresStillAllowTheCorrectCodeWhichResetsTheCount(): void
	{
		for ($i = 0; $i < AttemptLimiter::MAX_ATTEMPTS - 1; $i++)
		{
			$this->attempt($this->wrongCode());
		}

		$this->assertTrue($this->attempt($this->validCode()));
		// A code is only good once; stand in for the wait until the next one.
		$this->forgetUsedTotpSteps();

		for ($i = 0; $i < AttemptLimiter::MAX_ATTEMPTS - 1; $i++)
		{
			$this->attempt($this->wrongCode());
		}

		$this->assertTrue($this->attempt($this->validCode()));
	}

	public function testTheLockEndsWithTheWindow(): void
	{
		$this->fail10Times();

		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->update($db->qn('#__akeeba_common'))
				->set($db->qn('value') . ' = ' . $db->q((time() - AttemptLimiter::WINDOW - 1) . ':10'))
				->where($db->qn('key') . ' = ' . $db->q('mfa.attempts.' . $this->user->getId()))
		)->execute();

		$this->assertTrue($this->attempt($this->validCode()));
	}

	public function testALockedAccountDoesNotUseUpBackupCodes(): void
	{
		$codes    = ['11111111', '22222222', '33333333', '44444444', '55555555', '66666666', '77777777', '88888888'];
		$backupId = $this->addRecord('backupcodes', $codes);
		$this->fail10Times();

		$this->assertFalse($this->attempt('11111111', $backupId));

		$db      = $this->container->db;
		$options = $db->setQuery(
			$db->getQuery(true)->select($db->qn('options'))->from($db->qn('#__mfa'))
				->where($db->qn('id') . ' = ' . $backupId)
		)->loadResult();

		$this->assertSame($codes, json_decode($options, true));
	}

	public static function protectedTasks(): array
	{
		return [
			'show a method'    => [Mfamethods::class, 'edit', 'mfamethods'],
			'add a method'     => [Mfamethods::class, 'add', 'mfamethods'],
			'passkey options'  => [Passkeys::class, 'initCreate', 'passkeys'],
			'new passkey'      => [Passkeys::class, 'create', 'passkeys'],
			'rename a passkey' => [Passkeys::class, 'saveLabel', 'passkeys'],
			'delete a passkey' => [Passkeys::class, 'delete', 'passkeys'],
		];
	}

	#[DataProvider('protectedTasks')]
	public function testAccountCredentialsAreOutOfReachBeforeTheSecondFactor(
		string $controller, string $task, string $view
	): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionCode(403);

		$this->dispatch(
			$controller, $task,
			['view' => $view, 'user_id' => $this->user->getId(), 'id' => $this->recordId, 'method' => 'totp']
		);
	}

	public function testANewPasswordLoginNeedsTheSecondFactorAgain(): void
	{
		$this->container->segment->set('panopticon.mfa_checked', 1);
		$other = $this->createUser(['password' => 'Qw8!zk4#Vn2@pL7$rTx9']);
		$this->loginAs(0);

		$this->dispatch(
			Login::class, 'login',
			['view' => 'login', 'username' => $other->getUsername(), 'password' => 'Qw8!zk4#Vn2@pL7$rTx9']
		);

		$this->assertSame((int) $other->getId(), (int) $this->container->segment->get('user_id', 0));
		$this->assertEmpty($this->container->segment->get('panopticon.mfa_checked'));
	}
}
