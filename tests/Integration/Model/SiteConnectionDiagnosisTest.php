<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\SiteConnection\APIAccessRefused;
use Akeeba\Panopticon\Exception\SiteConnection\APIApplicationIsBroken;
use Akeeba\Panopticon\Exception\SiteConnection\APIEndpointNotFound;
use Akeeba\Panopticon\Exception\SiteConnection\APIInvalidCredentials;
use Akeeba\Panopticon\Exception\SiteConnection\FrontendPasswordProtection;
use Akeeba\Panopticon\Exception\SiteConnection\WebServicesInstallerNotEnabled;
use Akeeba\Panopticon\Exception\SiteConnectionException;
use Akeeba\Panopticon\Model\Site;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Akeeba\Panopticon\Tests\Integration\StubHttpTrait;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/**
 * The diagnosis of a failed connection test, fed with the answers real Joomla 5.4 / 6.2 and Apache give.
 */
class SiteConnectionDiagnosisTest extends AbstractIntegrationTestCase
{
	use StubHttpTrait;

	private const TOKEN = 'c2hhMjU2OjQyOmFiY2RlZjAxMjM0NTY3ODk=';

	/** Joomla's answer both without a token and with a wrong one. */
	private const FORBIDDEN = [401, 'application/vnd.api+json; charset=utf-8', '{"errors":[{"title":"Forbidden"}]}'];

	/** Joomla's answer with the Web Services - Installer plugin disabled. */
	private const NO_ROUTE = [404, 'application/vnd.api+json; charset=utf-8', '{"errors":[{"title":"Resource not found","code":404}]}'];

	/** The web server's answer to a path which does not exist. */
	private const APACHE_404 = [404, 'text/html; charset=iso-8859-1', '<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01//EN"><html><head><title>404 Not Found</title></head><body><h1>Not Found</h1></body></html>'];

	private const APACHE_401 = [401, 'text/html; charset=iso-8859-1', '<!DOCTYPE HTML><html><head><title>401 Unauthorized</title></head><body><h1>Unauthorized</h1></body></html>'];

	protected function tearDown(): void
	{
		$this->restoreHttp();

		parent::tearDown();
	}

	public static function joomlaAnswers(): array
	{
		$challenge = [...self::APACHE_401, ['WWW-Authenticate' => 'Basic realm="Restricted"']];

		return [
			'wrong token'               => [self::FORBIDDEN, self::FORBIDDEN, APIInvalidCredentials::class],
			'wrong token, coded error'  => [
				self::FORBIDDEN, [401, 'application/json', '{"errors":[{"title":"Forbidden","code":401}]}'],
				APIInvalidCredentials::class,
			],
			'password, with challenge'  => [$challenge, $challenge, FrontendPasswordProtection::class],
			'401 HTML, no challenge'    => [self::FORBIDDEN, self::APACHE_401, APIAccessRefused::class],
			'401 HTML, both requests'   => [self::APACHE_401, self::APACHE_401, APIAccessRefused::class],
			'challenge, JSON:API body'  => [
				self::FORBIDDEN, [...self::FORBIDDEN, ['WWW-Authenticate' => 'Basic realm="Restricted"']],
				FrontendPasswordProtection::class,
			],
			'installer plugin disabled' => [self::NO_ROUTE, self::NO_ROUTE, WebServicesInstallerNotEnabled::class],
			'wrong path'                => [self::APACHE_404, self::APACHE_404, APIEndpointNotFound::class],
			'not a JSON:API document'   => [
				self::FORBIDDEN, [200, 'application/json', '{"hello":"world"}'], APIApplicationIsBroken::class,
			],
		];
	}

	#[DataProvider('joomlaAnswers')]
	public function testJoomlaDiagnosis(array $anonymous, array $authenticated, string $expected): void
	{
		$this->assertDiagnosis('joomla', 'https://diagnosis.example.test/api', $anonymous, $authenticated, $expected);
	}

	public function testJoomla3KeepsItsPluginHelpOnNotFound(): void
	{
		$this->assertDiagnosis(
			'joomla', 'https://diagnosis.example.test/index.php/panopticon_api', self::APACHE_404, self::APACHE_404,
			WebServicesInstallerNotEnabled::class
		);
	}

	public static function wordPressAnswers(): array
	{
		$media     = [200, 'application/json', '[]'];
		$rest      = [401, 'application/json', '{"code":"incorrect_password","message":"x","data":{"status":401}}'];
		$challenge = [...self::APACHE_401, ['WWW-Authenticate' => 'Basic realm="Restricted"']];

		return [
			'wrong token'              => [$media, $rest, APIInvalidCredentials::class],
			'password, with challenge' => [$challenge, $challenge, FrontendPasswordProtection::class],
			'401 HTML, no challenge'   => [$media, self::APACHE_401, APIAccessRefused::class],
			'401 HTML, both requests'  => [self::APACHE_401, self::APACHE_401, APIAccessRefused::class],
		];
	}

	#[DataProvider('wordPressAnswers')]
	public function testWordPressDiagnosis(array $anonymous, array $authenticated, string $expected): void
	{
		$this->assertDiagnosis(
			'wordpress', 'https://diagnosis.example.test/wp-json', $anonymous, $authenticated, $expected
		);
	}

	private function assertDiagnosis(
		string $cmsType, string $url, array $anonymous, array $authenticated, string $expected
	): void
	{
		$this->stubHttp(
			function (RequestInterface $request) use ($anonymous, $authenticated): Response {
				$isAuthenticated = $request->hasHeader('X-Joomla-Token') || $request->hasHeader('Authorization')
					|| $request->hasHeader('X-Panopticon-Token');
				[$status, $type, $body, $headers] = ($isAuthenticated ? $authenticated : $anonymous) + [3 => []];

				return new Response($status, ['Content-Type' => $type] + $headers, $body);
			}
		);

		/** @var Site $site */
		$site = $this->container->mvcFactory->makeTempModel('Site');
		$site->bind(['url' => $url, 'config' => json_encode(['cmsType' => $cmsType, 'config' => ['apiKey' => self::TOKEN]])]);

		try
		{
			$site->testConnection(false);
			$this->fail('The connection test must fail');
		}
		catch (SiteConnectionException $e)
		{
			$this->assertSame($expected, $e::class);
			$this->assertNotSame('', trim($e->getMessage()), 'The CLI prints the message; it must not be empty');
			$this->assertStringNotContainsString(self::TOKEN, $e->getMessage());
		}
	}
}
