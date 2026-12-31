<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Architecture;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

require_once __DIR__ . '/TemplateOutputScanner.php';

/**
 * Templates must not write unescaped values into HTML attributes or scripts, or unescaped arguments into translations.
 *
 * If this test fails, escape the value (`{{{ }}}` in a double-quoted attribute, `$this->escape()` for the arguments of
 * `@sprintf`). Only add an ALLOWED entry when the value cannot possibly carry markup, and say why.
 */
class OutputEscapingTest extends AbstractUnitTestCase
{
	/** file => expression => why it is safe. Stale entries fail the test. */
	private const ALLOWED = [
		'ViewTemplates/Mfamethods/form.blade.php' => [
			'$cancelURL' => 'escaped where it is assigned at the top of the template',
		],
		'templates/default/index.php' => [
			'json_encode($this->getScriptOptions(), $isDebug ? JSON_PRETTY_PRINT : 0) ?: \'{}\''
				=> 'json_encode() escapes slashes by default, the script element cannot be closed',
			'$importMap'
				=> 'JSON document built from the media paths of the application',
			'$content'
				=> 'inline script declarations added by the application',
			'($params[\'attribs\'] ?? null) ? \' \' . \\Awf\\Utils\\ArrayHelper::toString($params[\'attribs\']) : \'\''
				=> 'attribute markup declared by the code registering the stylesheet',
			'($params[\'media\']) ? " media=\\"{$params[\'media\']}\\"" : \'\''
				=> 'media query declared by the code registering the stylesheet',
		],
		'templates/system/error/exception.html.php' => [
			'$index + 2'
				=> 'integer arithmetic',
		],
		'templates/system/error/exception_full.html.php' => [
			'$this->include(\'assets/js/exception.js\')'
				=> 'static asset of the error page',
			'$this->charset'
				=> 'character set configured by the error renderer',
		],
		'ViewTemplates/Setup/cron.php' => [
			'$this->getLanguage()->text($ctaLangString)'
				=> 'a language key set by the template including this one, not by the request or stored data',
		],
		'ViewTemplates/Sites/troubleshoot_update.blade.php' => [
			'$headKey, (int) $finding->httpCode'
				=> 'language key from the constant table of the template',
		],
		'ViewTemplates/Sysconfig/default_email.blade.php' => [
			'\'PANOPTICON_SYSCONFIG_LBL_EMAILTEST_WILL_SEND_TO\', sprintf(\'<span class="text-body-tertiary">%s</span>\', $this->escape($user->getEmail()))'
				=> 'intentional markup around an escaped value',
		],
	];

	/** Translations which are escaped on output; a character reference in them would show up as text. */
	public function testEscapedOptionLabelsHaveNoCharacterReferences(): void
	{
		$offending = [];

		foreach (glob(dirname(__DIR__, 3) . '/languages/*.ini') as $file)
		{
			foreach (preg_grep('/^PANOPTICON_MAILTEMPLATES_OPT_TYPE_.*&#?\w+;/', file($file)) as $line)
			{
				$offending[] = basename($file) . ': ' . strtok($line, '=');
			}
		}

		$this->assertSame([], $offending);
	}

	/** @return  array<string, string>  Relative path => source of every HTML template. */
	private static function templates(): array
	{
		$root  = dirname(__DIR__, 3);
		$found = [];

		foreach (['ViewTemplates', 'templates', 'src/Plugin'] as $directory)
		{
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS)
			);

			foreach ($iterator as $file)
			{
				$relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));

				// Plain text e-mail bodies are not HTML; only plugin view templates are templates.
				if (!str_ends_with($relative, '.php') || str_ends_with($relative, '.text.blade.php')
					|| (str_starts_with($relative, 'src/') && !str_contains($relative, '/ViewTemplates/')))
				{
					continue;
				}

				$found[$relative] = file_get_contents($file->getPathname());
			}
		}

		ksort($found);

		return $found;
	}

	public function testTheScanFindsTheTemplates(): void
	{
		$templates = self::templates();

		$this->assertGreaterThan(150, count($templates));
		$this->assertArrayHasKey('src/Plugin/Uptime/ViewTemplates/edit.blade.php', $templates);
		$this->assertArrayHasKey('ViewTemplates/Sites/form_update.blade.php', $templates);
	}

	public function testNoUnsafeOutput(): void
	{
		$offenders = [];
		$used      = [];

		foreach (self::templates() as $file => $source)
		{
			foreach (TemplateOutputScanner::violations($source) as $violation)
			{
				if (isset(self::ALLOWED[$file][$violation['expr']]))
				{
					$used[$file][$violation['expr']] = true;
					continue;
				}

				$offenders[] = sprintf(
					'%s:%d [%s] %s', $file, $violation['line'], $violation['context'], $violation['expr']
				);
			}
		}

		$this->assertSame([], $offenders, "Unescaped output:\n  " . implode("\n  ", $offenders));

		foreach (self::ALLOWED as $file => $expressions)
		{
			foreach ($expressions as $expression => $reason)
			{
				$this->assertTrue(isset($used[$file][$expression]), "Stale ALLOWED entry: $file: $expression");
			}
		}
	}

	public static function injectedViolations(): array
	{
		return [
			'raw attribute'                 => ['<input value="{{ $x }}">'],
			'multi-line attribute'          => ["<input type=\"text\"\n  value=\"{{\n  \$config->get('a', '')\n }}\"\n>"],
			'attribute after a directive'   => ['<input @if ($a->b > 1) disabled @endif value="{{ $x }}">'],
			'unquoted attribute'            => ['<div data-a={{ $x }}></div>'],
			'short echo'                    => ['<a href="<?= $url ?>">a</a>'],
			'PHP echo'                      => ['<a href="<?php echo $url; ?>">a</a>'],
			'escaped in single quotes'      => ["<a title='{{{ \$x }}}'>a</a>"],
			'short ternary'                 => ['<div data-a="{{ $x ?: \'\' }}"></div>'],
			'unquoted escaped value'        => ['<input value={{{ $x }}}>'],
			'language key built from data'  => ["<p>@lang('PREFIX_' . \$item->type)</p>"],
			'raw key in an echo'            => ["<p>{{ \$this->getLanguage()->text('PREFIX_' . \$type) }}</p>"],
			'translation argument ($lang)'  => ["<p><?= \$lang->sprintf('KEY', \$ip) ?></p>"],
			'raw in script'                 => ['<script>var a = "{{ $x }}";</script>'],
			'translation argument'          => ["<p>@sprintf('KEY', \$item->name)</p>"],
			'translation argument (method)' => ["<p>{{ \$this->getLanguage()->sprintf('KEY', \$item->name) }}</p>"],
			'select id'                     => ["{{ \$this->container->html->select->genericList(data: [], name: 'a', idTag: 'a_' . \$key) }}"],
			'route with a string'           => ["<a href=\"@route(sprintf('index.php?file=%s', urlencode(\$f)))\">a</a>"],
		];
	}

	#[DataProvider('injectedViolations')]
	public function testTheScannerDetectsInjectedViolations(string $template): void
	{
		$this->assertCount(1, TemplateOutputScanner::violations($template));
	}

	public static function safeOutputs(): array
	{
		return [
			['<input value="{{{ $x }}}">'],
			['<input {{ $x ? \'checked\' : \'\' }} value="{{ (int) $x }}">'],
			['<p>{{ $helperHtml }}</p>'],
			['<label title="@lang(\'KEY\')">@sprintf(\'KEY\', $this->escape($item->name))</label>'],
			["<a href=\"@route(sprintf('index.php?id=%d&%s=1', \$id, \$token))\">a</a>"],
		];
	}

	#[DataProvider('safeOutputs')]
	public function testTheScannerAcceptsSafeOutput(string $template): void
	{
		$this->assertSame([], TemplateOutputScanner::violations($template));
	}
}
