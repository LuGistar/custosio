<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\SiteInfo;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\SiteInfo\SiteSecretsFilter;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use Awf\Registry\Registry;
use PHPUnit\Framework\Attributes\DataProvider;

/** Text written by a site is masked before it is shown or logged. */
class ReflectedSecretsTest extends AbstractUnitTestCase
{
	private const URL = 'https://' . 'joe' . ':' . 'p%40ss%2Fword' . '@example.test/api';

	private function mask(string $text): string
	{
		return SiteSecretsFilter::response(
			$text, self::URL, new Registry(
				json_encode([
					'config'        => [
						'apiKey'                         => 'abc/def+ghi=',
						'username'                       => 'apiuser',
						'password'                       => 'pa"ss<word>',
						'diaxeiristis_onoma'             => 'admin',
						'diaxeiristis_sunthimatiko'      => 'folderpass',
					],
					'akeebabackup'  => ['info' => ['secret' => 'backupsecretword']],
				])
			)
		);
	}

	public static function secretForms(): array
	{
		return [
			'token'                  => ['abc/def+ghi='],
			'token without padding'  => ['abc/def+ghi'],
			'token in JSON'          => ['abc\\/def+ghi='],
			'token in an address'    => [rawurlencode('abc/def+ghi=')],
			'password in HTML'       => [htmlspecialchars('pa"ss<word>', ENT_QUOTES)],
			'password in JSON'       => [substr(json_encode('pa"ss<word>'), 1, -1)],
			'basic, API user'        => [base64_encode('apiuser:pa"ss<word>')],
			'basic, address'         => [base64_encode('joe:p@ss/word')],
			'basic, address, escape' => [str_replace('/', '\\/', base64_encode('joe:p@ss/word'))],
			'basic, folder'          => [base64_encode('admin:folderpass')],
			'address password'       => ['p%40ss%2Fword'],
			'decoded password'       => ['p@ss/word'],
			'backup secret'          => ['backupsecretword'],
		];
	}

	#[DataProvider('secretForms')]
	public function testKnownSecretIsMasked(string $form): void
	{
		$this->assertSame('before *** after', $this->mask('before ' . $form . ' after'));
	}

	public static function escapedForms(): array
	{
		return [
			'JSON unicode escapes' => ['abc\\u002fdef\\u002bghi\\u003d'],
			'decimal entities'     => ['abc&#47;def&#43;ghi&#61;'],
			'hex entities'         => ['abc&#x2F;def&#x2B;ghi&#x3D;'],
			'lower case percent'   => ['abc%2fdef%2bghi%3d'],
		];
	}

	#[DataProvider('escapedForms')]
	public function testEscapedSecretIsMasked(string $form): void
	{
		$this->assertSame('before *** after', $this->mask('before ' . $form . ' after'));
	}

	public function testTokenInPlaceOfTheUserNameIsMasked(): void
	{
		$masked = SiteSecretsFilter::response(
			'a onlytokenvalue b ' . base64_encode('onlytokenvalue:') . ' c',
			'https://onlytokenvalue@example.test/api', null
		);

		$this->assertSame('a *** b *** c', $masked);
	}

	public function testStackTraceArgumentsAreRemoved(): void
	{
		$this->assertSame(
			"#0 file.php(1): f('…', 2)", SiteSecretsFilter::trace("#0 file.php(1): f('s3cretpartia...', 2)")
		);
	}

	public static function unknownCredentials(): array
	{
		return [
			'bearer'         => ['Authorization: Bearer c2hhMjU2OjE6', 'Authorization: Bearer ***'],
			'token header'   => ['[X-Joomla-Token] => zzzzzzzzzz', '[X-Joomla-Token] => ***'],
			'secret in JSON' => ['{"secret":"q1w2e3","a":1}', '{"secret":"***","a":1}'],
			'address'        => ['see https://' . 'a' . ':' . 'b' . '@other.test/x', 'see https://other.test/x'],
		];
	}

	#[DataProvider('unknownCredentials')]
	public function testCredentialsWeDoNotKnowAreMasked(string $text, string $expected): void
	{
		$this->assertSame($expected, $this->mask($text));
	}

	public function testOrdinaryTextIsKept(): void
	{
		$text = '{"errors":[{"title":"Forbidden"}]} Basic authentication is required. Authorization: apiuser, admin.';

		$this->assertSame($text, $this->mask($text));
	}
}
