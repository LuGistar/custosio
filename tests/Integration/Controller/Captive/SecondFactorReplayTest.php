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
use Akeeba\Panopticon\Library\MultiFactorAuth\Plugin\TOTP;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use ArrayObject;
use Awf\Input\Input;
use Awf\User\User;
use OTPHP\TOTP as OtpTotp;
use Psr\Log\AbstractLogger;

/**
 * A second factor is good for one login only, and a wrong one is written to the login log.
 */
class SecondFactorReplayTest extends AbstractControllerIntegrationTestCase
{
	private const TOTP_SECRET = 'JBSWY3DPEHPK3PXP';

	private User $user;

	private ?TOTP $totpPlugin = null;

	private mixed $originalLoggerFactory;

	private ArrayObject $logged;

	protected function setUp(): void
	{
		parent::setUp();

		$this->user       = $this->createUser();
		$this->totpPlugin = new TOTP($this->container->eventDispatcher, $this->container, $this->container->language);
		$this->logged     = new ArrayObject();

		$this->originalLoggerFactory = $this->container->loggerFactory;
		$logged                      = $this->logged;

		unset($this->container['loggerFactory']);
		$this->container['loggerFactory'] = new class ($logged) {
			public function __construct(private ArrayObject $logged) {}

			public function get(string $name): object
			{
				return new class ($this->logged, $name) extends AbstractLogger {
					public function __construct(private ArrayObject $logged, private string $channel) {}

					public function log($level, \Stringable|string $message, array $context = []): void
					{
						$this->logged[] = [$this->channel, $level, (string) $message, $context];
					}
				};
			}
		};

		$this->loginAs((int) $this->user->getId());
	}

	protected function tearDown(): void
	{
		$this->container->eventDispatcher->detach($this->totpPlugin);

		unset($this->container['loggerFactory']);
		$this->container['loggerFactory'] = $this->originalLoggerFactory;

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
	private function attempt(int $recordId, string $code): bool
	{
		$this->loginAs((int) $this->user->getId());
		$this->container->segment->set('panopticon.mfa_checked', 0);
		$this->container->segment->set('panopticon.mfa.tries', 0);

		$this->dispatch(Captive::class, 'validate', ['view' => 'captive', 'record_id' => $recordId, 'code' => $code]);

		return (bool) $this->container->segment->get('panopticon.mfa_checked', 0);
	}

	private function totp(): OtpTotp
	{
		return OtpTotp::createFromSecret(self::TOTP_SECRET);
	}

	public function testAUsedTotpCodeIsRefusedInAnotherSession(): void
	{
		$recordId = $this->addRecord('totp', ['totp_secret' => self::TOTP_SECRET]);
		$code     = $this->totp()->now();

		$this->assertTrue($this->attempt($recordId, $code), 'An existing setup keeps working');
		$this->assertFalse($this->attempt($recordId, $code), 'The same code must not work twice');
	}

	public function testTheCodeEnteredDuringSetupCanNotBeUsedToLogIn(): void
	{
		$record          = $this->container->mvcFactory->makeTempModel('Mfa');
		$record->method  = 'totp';
		$record->user_id = $this->user->getId();
		$code            = $this->totp()->now();

		$options = $this->totpPlugin->onMfaSaveSetup(
			$record, new Input(['secret' => self::TOTP_SECRET, 'code' => $code])
		);
		$recordId = $this->addRecord('totp', $options);

		$this->assertFalse($this->attempt($recordId, $code));
	}

	public function testABackupCodeIsGoodForOneLoginOnly(): void
	{
		$recordId = $this->addRecord('backupcodes', ['11111111', '22222222', '33333333']);

		$this->assertTrue($this->attempt($recordId, '11111111'));
		$this->assertFalse($this->attempt($recordId, '11111111'));
		$this->assertTrue($this->attempt($recordId, '22222222'));
	}

	/**
	 * With a double click the browser sends the form twice; the first request has already used up the code.
	 */
	public function testSendingTheFormTwiceKeepsTheUserLoggedIn(): void
	{
		$recordId = $this->addRecord('totp', ['totp_secret' => self::TOTP_SECRET]);
		$code     = $this->totp()->now();
		$original = $this->container->appConfig->get('mfa_max_tries', 3);
		$this->container->appConfig->set('mfa_max_tries', 1);

		try
		{
			$this->assertTrue($this->attempt($recordId, $code));

			$this->dispatch(Captive::class, 'validate', ['view' => 'captive', 'record_id' => $recordId, 'code' => $code]);
		}
		finally
		{
			$this->container->appConfig->set('mfa_max_tries', $original);
		}

		$this->assertSame((int) $this->user->getId(), (int) $this->container->userManager->getUser()->getId());
		$this->assertTrue((bool) $this->container->segment->get('panopticon.mfa_checked', 0));
		$this->assertSame(0, (int) $this->container->segment->get('panopticon.mfa.tries', 0));
		$this->assertSame([], $this->logged->getArrayCopy());
	}

	public function testAWrongTotpCodeIsLoggedWithoutCodeOrSecret(): void
	{
		$recordId = $this->addRecord('totp', ['totp_secret' => self::TOTP_SECRET]);
		$code     = $this->totp()->now() === '135790' ? '246801' : '135790';

		$this->assertFalse($this->attempt($recordId, $code));
		$this->assertFailureLogged('totp', [$code, self::TOTP_SECRET]);
	}

	public function testAWrongBackupCodeIsLoggedWithoutAnyCode(): void
	{
		$recordId = $this->addRecord('backupcodes', ['11111111', '22222222']);

		$this->assertFalse($this->attempt($recordId, '99999999'));
		$this->assertFailureLogged('backupcodes', ['99999999', '11111111', '22222222']);
	}

	private function assertFailureLogged(string $method, array $secrets): void
	{
		$entries = array_values(
			array_filter($this->logged->getArrayCopy(), fn(array $x) => $x[2] === 'Failed second factor')
		);

		$this->assertCount(1, $entries);
		$this->assertSame(['login', 'error'], [$entries[0][0], $entries[0][1]]);
		$this->assertSame(['username' => $this->user->getUsername(), 'method' => $method], $entries[0][3]);

		$everything = var_export($this->logged->getArrayCopy(), true);

		foreach ($secrets as $secret)
		{
			$this->assertStringNotContainsString($secret, $everything);
		}
	}
}
