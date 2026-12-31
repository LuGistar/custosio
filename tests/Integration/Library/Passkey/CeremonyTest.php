<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Passkey;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\MultiFactorAuth\Plugin\PassKeys;
use Akeeba\Panopticon\Library\Passkey\Authentication;
use Akeeba\Panopticon\Library\Passkey\CredentialRepository;
use Akeeba\Panopticon\Library\WebAuthn\Helper\Credentials;
use Akeeba\Panopticon\Library\WebAuthn\Repository\MFA;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Input\Input;
use Awf\Uri\Uri;
use Awf\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Passkey registration and login against the validation code used in production, for both the passwordless login and
 * the second factor.
 */
class CeremonyTest extends AbstractControllerIntegrationTestCase
{
	private const HOST = 'panel.example.test';

	private const ORIGIN = 'https://panel.example.test';

	private User $user;

	private SoftwareAuthenticator $authenticator;

	private array $originalServer;

	private mixed $originalLiveSite;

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

		$this->user          = $this->createUser();
		$this->authenticator = new SoftwareAuthenticator();
		$this->loginAs((int) $this->user->getId());
	}

	protected function tearDown(): void
	{
		$_SERVER = $this->originalServer;
		$this->container->appConfig->set('live_site', $this->originalLiveSite);
		Uri::reset();

		foreach ([
			'passkey.publicKeyCredentialCreationOptions', 'passkey.publicKeyCredentialRequestOptions',
			'passkey.registration_user_id', 'mfa_webauthn.publicKeyCredentialCreationOptions',
			'mfa_webauthn.publicKeyCredentialRequestOptions', 'mfa_webauthn.registration_user_id',
			'mfa_webauthn.userHandle', 'mfa_webauthn.userId',
		] as $key)
		{
			$this->container->segment->remove($key);
		}

		parent::tearDown();
	}

	// region Passwordless login

	private function registerPasskey(?string $challenge = null, string $origin = self::ORIGIN): string
	{
		$helper  = new Authentication(new CredentialRepository());
		$options = $helper->getPubKeyCreationOptions($this->container->userManager->getUser(), true);

		$helper->validateAttestationResponse(
			$this->authenticator->register(self::HOST, $challenge ?? $options->challenge, $origin)
		);

		return $options->user->id;
	}

	private function loginWithPasskey(
		string $userHandle, ?SoftwareAuthenticator $signer = null, ?string $challenge = null,
		string $origin = self::ORIGIN
	): string
	{
		$helper  = new Authentication(new CredentialRepository());
		$options = $helper->getPubkeyRequestOptions();

		return $helper->validateAssertionResponse(
			($signer ?? $this->authenticator)->login(self::HOST, $challenge ?? $options->challenge, $origin, $userHandle)
		)->userHandle;
	}

	/** Same credential ID, different private key. */
	private function impostor(): SoftwareAuthenticator
	{
		return new SoftwareAuthenticator($this->authenticator->credentialId);
	}

	private function storedPasskeys(): int
	{
		return count((new CredentialRepository())->getAll((int) $this->user->getId()));
	}

	public function testPasskeyRegistrationAndLogin(): void
	{
		$userHandle = $this->registerPasskey();

		$this->assertSame(1, $this->storedPasskeys());
		$this->assertSame($userHandle, $this->loginWithPasskey($userHandle));
		$this->assertSame($userHandle, $this->loginWithPasskey($userHandle));
	}

	public static function forgedResponses(): array
	{
		return [
			'wrong challenge' => ['challenge', '/challenge/i'],
			'wrong origin'    => ['origin', '/origin|rpId|relying/i'],
		];
	}

	#[DataProvider('forgedResponses')]
	public function testPasskeyRegistrationRefuses(string $what, string $error): void
	{
		$this->expectExceptionMessageMatches($error);

		try
		{
			$this->registerPasskey(
				$what === 'challenge' ? random_bytes(32) : null,
				$what === 'origin' ? 'https://evil.example.test' : self::ORIGIN
			);
		}
		finally
		{
			$this->assertSame(0, $this->storedPasskeys());
		}
	}

	public static function forgedLogins(): array
	{
		return [
			'wrong signature' => ['signature', '/signature/i'],
			...self::forgedResponses(),
		];
	}

	#[DataProvider('forgedLogins')]
	public function testPasskeyLoginRefuses(string $what, string $error): void
	{
		$userHandle = $this->registerPasskey();

		$this->expectExceptionMessageMatches($error);

		$this->loginWithPasskey(
			$userHandle,
			$what === 'signature' ? $this->impostor() : null,
			$what === 'challenge' ? random_bytes(32) : null,
			$what === 'origin' ? 'https://evil.example.test' : self::ORIGIN
		);
	}

	// endregion

	// region Second factor

	private function credentials(): Credentials
	{
		return new Credentials(
			new MFA((int) $this->user->getId()), $this->container->logger, $this->container,
			$this->container->language
		);
	}

	private function sessionChallenge(string $key): string
	{
		return unserialize(base64_decode((string) $this->container->segment->get($key)))->challenge;
	}

	private function registerSecondFactor(?string $challenge = null, string $origin = self::ORIGIN): void
	{
		$credentials = $this->credentials();
		$credentials->createPublicKey($this->container->userManager->getUser());
		$challenge ??= $this->sessionChallenge('mfa_webauthn.publicKeyCredentialCreationOptions');

		// Set up and store it like the second factor plugin and its controller do
		$record          = $this->container->mvcFactory->makeTempModel('Mfa');
		$record->method  = 'passkeys';
		$record->user_id = $this->user->getId();
		$dispatcher      = $this->container->eventDispatcher;
		$plugin          = new PassKeys($dispatcher, $this->container, $this->container->language);

		try
		{
			$options = $plugin->onMfaSaveSetup(
				$record, new Input(['code' => $this->authenticator->register(self::HOST, $challenge, $origin)])
			);
		}
		finally
		{
			$dispatcher->detach($plugin);
		}

		$record->save(
			['user_id' => $this->user->getId(), 'title' => 'Key', 'method' => 'passkeys', 'options' => json_encode($options)]
		);
	}

	private function useSecondFactor(
		?SoftwareAuthenticator $signer = null, ?string $challenge = null, string $origin = self::ORIGIN
	): void
	{
		$credentials = $this->credentials();
		$json        = $credentials->createChallenge((int) $this->user->getId());
		$this->assertNotSame('false', $json);
		$this->assertInstanceOf(
			PublicKeyCredentialRequestOptions::class,
			unserialize(
				base64_decode((string) $this->container->segment->get('mfa_webauthn.publicKeyCredentialRequestOptions'))
			)
		);
		$challenge ??= $this->sessionChallenge('mfa_webauthn.publicKeyCredentialRequestOptions');

		$credentials->validateChallenge(
			($signer ?? $this->authenticator)->login(
				self::HOST, $challenge, $origin, (string) $this->user->getId()
			)
		);
	}

	private function storedSecondFactors(): int
	{
		return count(
			(new MFA((int) $this->user->getId()))->findAllForUserEntity(
				new \Webauthn\PublicKeyCredentialUserEntity('', (string) $this->user->getId(), '')
			)
		);
	}

	public function testSecondFactorRegistrationAndUse(): void
	{
		$this->registerSecondFactor();

		$this->assertSame(1, $this->storedSecondFactors());

		$this->useSecondFactor();
		$this->useSecondFactor();
	}

	#[DataProvider('forgedResponses')]
	public function testSecondFactorRegistrationRefuses(string $what, string $error): void
	{
		$this->expectExceptionMessageMatches($error);

		try
		{
			$this->registerSecondFactor(
				$what === 'challenge' ? random_bytes(32) : null,
				$what === 'origin' ? 'https://evil.example.test' : self::ORIGIN
			);
		}
		finally
		{
			$this->assertSame(0, $this->storedSecondFactors());
		}
	}

	#[DataProvider('forgedLogins')]
	public function testSecondFactorUseRefuses(string $what, string $error): void
	{
		$this->registerSecondFactor();

		$this->expectExceptionMessageMatches($error);

		$this->useSecondFactor(
			$what === 'signature' ? $this->impostor() : null,
			$what === 'challenge' ? random_bytes(32) : null,
			$what === 'origin' ? 'https://evil.example.test' : self::ORIGIN
		);
	}

	// endregion
}
