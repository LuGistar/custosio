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
use Akeeba\Panopticon\Controller\Mfamethods;
use Akeeba\Panopticon\Library\MultiFactorAuth\Helper;
use Akeeba\Panopticon\Library\MultiFactorAuth\Plugin\PassKeys;
use Akeeba\Panopticon\Library\MultiFactorAuth\Plugin\TOTP;
use Akeeba\Panopticon\Library\WebAuthn\Helper\Credentials;
use Akeeba\Panopticon\Library\WebAuthn\Repository\MFA;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\Library\Passkey\SoftwareAuthenticator;
use ArrayObject;
use Awf\Uri\Uri;
use Awf\User\User;
use OTPHP\TOTP as OtpTotp;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\AbstractLogger;
use RuntimeException;

/**
 * Passkeys as a second factor, through the controllers: setting up, logging in and deleting.
 *
 * Earlier versions stored a second copy of every passkey in a record of the method "webauthn". Such installations are
 * reproduced with addLeftoverRecord().
 */
class PasskeySecondFactorTest extends AbstractControllerIntegrationTestCase
{
	private const HOST = 'panel.example.test';

	private const ORIGIN = 'https://panel.example.test';

	private const TOTP_SECRET = 'JBSWY3DPEHPK3PXP';

	private User $user;

	private array $plugins = [];

	private array $originalServer;

	private mixed $originalLiveSite;

	private mixed $originalLoggerFactory;

	private ArrayObject $logged;

	protected function setUp(): void
	{
		parent::setUp();

		$this->originalServer   = $_SERVER;
		$this->originalLiveSite = $this->container->appConfig->get('live_site', '');
		$this->container->appConfig->set('live_site', self::ORIGIN);
		$_SERVER['HTTP_HOST']   = self::HOST;
		$_SERVER['HTTPS']       = 'on';
		$_SERVER['REQUEST_URI'] = '/index.php';
		$_SERVER['SCRIPT_NAME'] = '/index.php';
		$_SERVER['PHP_SELF']    = '/index.php';
		Uri::reset();

		$this->logged                = new ArrayObject();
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

		$dispatcher    = $this->container->eventDispatcher;
		$this->plugins = [
			new PassKeys($dispatcher, $this->container, $this->container->language),
			new TOTP($dispatcher, $this->container, $this->container->language),
		];
		$this->user    = $this->createUser();
		$this->loginAs((int) $this->user->getId());
		$this->container->segment->set('panopticon.mfa_checked', 1);
	}

	protected function tearDown(): void
	{
		foreach ($this->plugins as $plugin)
		{
			$this->container->eventDispatcher->detach($plugin);
		}

		unset($this->container['loggerFactory']);
		$this->container['loggerFactory'] = $this->originalLoggerFactory;

		$_SERVER = $this->originalServer;
		$this->container->appConfig->set('live_site', $this->originalLiveSite);
		Uri::reset();

		foreach (['panopticon.mfa_checked', 'panopticon.mfa.tries', 'user_id'] as $key)
		{
			$this->container->segment->remove($key);
		}

		parent::tearDown();
	}

	private function credentials(): Credentials
	{
		return new Credentials(
			new MFA((int) $this->user->getId()), $this->container->logger, $this->container,
			$this->container->language
		);
	}

	private function challenge(string $key): string
	{
		return unserialize(base64_decode((string) $this->container->segment->get($key)))->challenge;
	}

	/** Set up a passkey like the set-up page does; returns the ID of the new record. */
	private function register(SoftwareAuthenticator $authenticator): int
	{
		$this->loginAs((int) $this->user->getId());
		$this->container->segment->set('panopticon.mfa_checked', 1);
		$this->credentials()->createPublicKey($this->container->userManager->getUser());

		$before = array_keys($this->records('passkeys'));

		$this->dispatch(
			Mfamethods::class, 'save', [
				'view'    => 'mfamethods',
				'user_id' => (int) $this->user->getId(),
				'id'      => 0,
				'method'  => 'passkeys',
				'title'   => 'Key',
				'code'    => $authenticator->register(
					self::HOST, $this->challenge('mfa_webauthn.publicKeyCredentialCreationOptions'), self::ORIGIN
				),
			]
		);

		$added = array_values(array_diff(array_keys($this->records('passkeys')), $before));
		$this->assertCount(1, $added);

		// The page the user lands on afterwards creates the backup codes.
		$codes = $this->container->mvcFactory->makeTempModel('Backupcodes');

		if (empty($codes->getBackupCodes($this->container->userManager->getUser())))
		{
			$codes->regenerateBackupCodes($this->container->userManager->getUser());
		}

		return $added[0];
	}

	/** One attempt in a session of its own; returns whether the second factor was accepted. */
	private function attempt(int $recordId, mixed $code): bool
	{
		$this->loginAs((int) $this->user->getId());
		$this->container->segment->set('panopticon.mfa_checked', 0);
		$this->container->segment->set('panopticon.mfa.tries', 0);

		try
		{
			$this->dispatch(
				Captive::class, 'validate',
				['view' => 'captive', 'record_id' => $recordId] + ($code === null ? [] : ['code' => $code])
			);
		}
		catch (RuntimeException $e)
		{
			// The record is not one the second factor page offers
			$this->assertSame($this->container->language->text('PANOPTICON_MFA_ERR_INVALID_METHOD'), $e->getMessage());
		}

		return (bool) $this->container->segment->get('panopticon.mfa_checked', 0);
	}

	private function signWith(SoftwareAuthenticator $authenticator): string
	{
		$this->loginAs((int) $this->user->getId());
		$this->assertNotSame('false', $this->credentials()->createChallenge((int) $this->user->getId()));

		return $authenticator->login(
			self::HOST, $this->challenge('mfa_webauthn.publicKeyCredentialRequestOptions'), self::ORIGIN,
			(string) $this->user->getId()
		);
	}

	private function delete(int $recordId): void
	{
		$this->loginAs((int) $this->user->getId());
		$this->container->segment->set('panopticon.mfa_checked', 1);
		$this->dispatch(
			Mfamethods::class, 'delete',
			['view' => 'mfamethods', 'user_id' => (int) $this->user->getId(), 'id' => $recordId]
		);
	}

	/** @return array<int, object>  The user's records, by ID */
	private function records(?string $method = null): array
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)->select('*')->from($db->qn('#__mfa'))
			->where($db->qn('user_id') . ' = ' . (int) $this->user->getId());

		if ($method !== null)
		{
			$query->where($db->qn('method') . ' = ' . $db->q($method));
		}

		return $db->setQuery($query)->loadObjectList('id') ?: [];
	}

	private function methods(): array
	{
		$methods = array_map(fn(object $x) => $x->method, array_values($this->records()));
		sort($methods);

		return $methods;
	}

	/** What the old set-up left behind: the same credential again, as the default record. */
	private function addLeftoverRecord(int $passkeyRecordId): int
	{
		$source = json_decode($this->records()[$passkeyRecordId]->options, true)['pubkeysource'];
		$db     = $this->container->db;
		$db->setQuery(
			'INSERT INTO ' . $db->qn('#__mfa') . ' (' . implode(
				',', $db->qn(['user_id', 'title', 'method', 'default', 'options', 'created_on'])
			) . ') VALUES (' . (int) $this->user->getId() . ", 'WebAuthn auto-save', 'webauthn', 1, "
			. $db->q(json_encode(['pubkeysource' => $source])) . ", '2020-01-01 00:00:00')"
		)->execute();

		return (int) $db->insertid();
	}

	private function storedCounter(int $recordId): int
	{
		$options = json_decode($this->records()[$recordId]->options, true);

		return json_decode($options['pubkeysource'], true)['counter'];
	}

	public static function installations(): array
	{
		return ['new data' => [false], 'data of an earlier version' => [true]];
	}

	public function testSettingUpAPasskeyStoresOneRecordOfIt(): void
	{
		$this->register(new SoftwareAuthenticator());

		$this->assertSame(['backupcodes', 'passkeys'], $this->methods());
	}

	#[DataProvider('installations')]
	public function testADeletedPasskeyIsRefused(bool $leftovers): void
	{
		$first  = new SoftwareAuthenticator();
		$second = new SoftwareAuthenticator();
		$firstId  = $this->register($first);
		$secondId = $this->register($second);

		if ($leftovers)
		{
			$this->addLeftoverRecord($firstId);
			$this->addLeftoverRecord($secondId);
		}

		$this->assertTrue($this->attempt($secondId, $this->signWith($first)), 'Any of the passkeys works');

		$this->delete($firstId);

		$this->assertFalse($this->attempt($secondId, $this->signWith($first)));
		$this->assertTrue($this->attempt($secondId, $this->signWith($second)));
	}

	public function testAPasskeyDeletedBeforeTheUpdateIsRefused(): void
	{
		$gone = new SoftwareAuthenticator();
		$kept = new SoftwareAuthenticator();
		$goneId   = $this->register($gone);
		$leftover = $this->addLeftoverRecord($goneId);
		$db       = $this->container->db;
		// What deleting did then: the visible record went, the copy stayed.
		$db->setQuery('DELETE FROM ' . $db->qn('#__mfa') . ' WHERE ' . $db->qn('id') . ' = ' . $goneId)->execute();

		$this->assertSame('false', $this->credentials()->createChallenge((int) $this->user->getId()));

		$keptId = $this->register($kept);

		$this->assertFalse($this->attempt($keptId, $this->signWith($gone)));
		$this->assertFalse($this->attempt($leftover, $this->signWith($kept)));
		$this->assertTrue($this->attempt($keptId, $this->signWith($kept)));
		$this->assertArrayHasKey($leftover, $this->records(), 'Logging in removes nothing');
	}

	public function testDeletingOneOfTwoMethodsWithoutBackupCodesKeepsTheOther(): void
	{
		$ids = [];

		foreach (['A', 'B'] as $title)
		{
			$record = $this->container->mvcFactory->makeTempModel('Mfa');
			$record->save(
				[
					'user_id' => $this->user->getId(), 'title' => $title, 'method' => 'totp', 'default' => 0,
					'options' => json_encode(['totp_secret' => self::TOTP_SECRET]),
				]
			);
			$ids[] = (int) $record->getId();
		}

		$this->delete($ids[0]);

		$this->assertSame([$ids[1]], array_keys($this->records()));
	}

	/**
	 * The second factor page opens with the default method; backup codes are only for when nothing else works.
	 */
	#[DataProvider('installations')]
	public function testDeletingTheDefaultPasskeyMakesTheOtherOneTheDefault(bool $leftovers): void
	{
		$firstId  = $this->register(new SoftwareAuthenticator());
		$secondId = $this->register(new SoftwareAuthenticator());

		if ($leftovers)
		{
			$this->addLeftoverRecord($firstId);
			$this->addLeftoverRecord($secondId);
		}

		$db = $this->container->db;
		$db->setQuery(
			'UPDATE ' . $db->qn('#__mfa') . ' SET ' . $db->qn('default') . ' = IF(' . $db->qn('id') . ' = ' . $firstId
			. ', 1, 0) WHERE ' . $db->qn('user_id') . ' = ' . (int) $this->user->getId()
		)->execute();

		$this->delete($firstId);

		$defaults = array_filter($this->records(), fn(object $x) => (bool) $x->default);

		$this->assertSame([$secondId], array_keys($defaults));
	}

	#[DataProvider('installations')]
	public function testDeletingTheOnlyPasskeyLeavesNoUsableKey(bool $leftovers): void
	{
		$key      = new SoftwareAuthenticator();
		$recordId = $this->register($key);
		$leftover = $leftovers ? $this->addLeftoverRecord($recordId) : 0;
		// Signed while the key was still there; the challenge stays in the session.
		$signed = $this->signWith($key);

		$this->delete($recordId);

		$this->assertSame([], $this->records(), 'As without leftovers, nothing remains with the last method');
		$this->assertSame([], Helper::getUserMfaRecords($this->container, (int) $this->user->getId()));
		$this->assertSame('false', $this->credentials()->createChallenge((int) $this->user->getId()));

		if ($leftovers)
		{
			$this->assertFalse($this->attempt($leftover, $signed));
		}
	}

	public function testDeletingTheOnlyPasskeyKeepsTheOtherMethodAndItsBackupCodes(): void
	{
		$key      = new SoftwareAuthenticator();
		$recordId = $this->register($key);
		$this->addLeftoverRecord($recordId);

		$totp = $this->container->mvcFactory->makeTempModel('Mfa');
		$totp->save(
			[
				'user_id' => $this->user->getId(), 'title' => 'App', 'method' => 'totp', 'default' => 0,
				'options' => json_encode(['totp_secret' => self::TOTP_SECRET]),
			]
		);

		$this->delete($recordId);

		$this->assertSame(['backupcodes', 'totp', 'webauthn'], $this->methods(), 'Nothing else is removed');
		$this->assertSame('false', $this->credentials()->createChallenge((int) $this->user->getId()));
		$this->assertTrue($this->attempt((int) $totp->getId(), OtpTotp::createFromSecret(self::TOTP_SECRET)->now()));
	}

	#[DataProvider('installations')]
	public function testTheSignatureCounterIsKeptAndEnforced(bool $leftovers): void
	{
		$key      = new SoftwareAuthenticator();
		$recordId = $this->register($key);

		if ($leftovers)
		{
			$this->addLeftoverRecord($recordId);
		}

		$this->assertTrue($this->attempt($recordId, $this->signWith($key)));
		$this->assertTrue($this->attempt($recordId, $this->signWith($key)));
		$this->assertSame(2, $this->storedCounter($recordId));
		$this->assertNotNull($this->records()[$recordId]->last_used);

		// A copy of the key made before the last login is behind.
		$key->counter = 0;
		$this->assertFalse($this->attempt($recordId, $this->signWith($key)));
	}

	public static function unusableCodes(): array
	{
		return [
			'no code'          => [null],
			'empty code'       => [''],
			'a list'           => [['x']],
			'not a response'   => ['bm90IGpzb24='],
			'response, no key' => [base64_encode('{"id":1}')],
		];
	}

	#[DataProvider('unusableCodes')]
	public function testAnUnusableResponseIsRefusedAndLogged(mixed $code): void
	{
		$recordId = $this->register(new SoftwareAuthenticator());
		$this->loginAs((int) $this->user->getId());
		$this->credentials()->createChallenge((int) $this->user->getId());

		$this->assertFalse($this->attempt($recordId, $code));
		$this->assertRefusalLogged();
	}

	public function testAWrongSignatureIsRefusedAndLogged(): void
	{
		$key      = new SoftwareAuthenticator();
		$recordId = $this->register($key);
		$response = $this->signWith(new SoftwareAuthenticator($key->credentialId));

		$this->assertFalse($this->attempt($recordId, $response));
		$this->assertRefusalLogged();
		$this->assertStringNotContainsString($response, var_export($this->logged->getArrayCopy(), true));
	}

	private function assertRefusalLogged(): void
	{
		$entries = array_values(
			array_filter($this->logged->getArrayCopy(), fn(array $x) => $x[2] === 'Failed second factor')
		);

		$this->assertCount(1, $entries);
		$this->assertSame(['login', 'error'], [$entries[0][0], $entries[0][1]]);
		$this->assertSame(['username' => $this->user->getUsername(), 'method' => 'passkeys'], $entries[0][3]);
	}
}
