<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Architecture;

defined('AKEEBA') || die;

/**
 * Finds template output which is not safe for the HTML context it is written into.
 *
 * AWF Blade: `{{ }}` and `<?= ?>` are raw, `{{{ }}}` escapes with ENT_COMPAT (single quotes are NOT escaped).
 */
final class TemplateOutputScanner
{
	/**
	 * @return  list<array{line: int, context: string, expr: string}>  Unsafe outputs, in source order.
	 */
	public static function violations(string $source): array
	{
		$found = [];

		foreach (self::outputs($source) as [$offset, $context, $kind, $expression])
		{
			if (!self::isSafe($context, $kind, $expression))
			{
				$found[] = [
					'line'    => substr_count($source, "\n", 0, $offset) + 1,
					'context' => $context,
					'expr'    => self::squash($expression),
				];
			}
		}

		return $found;
	}

	/**
	 * Walks the template, tracking the HTML context, and returns every output.
	 *
	 * Contexts: text, tag, attr-dq, attr-sq, script, style.
	 *
	 * @return  list<array{0: int, 1: string, 2: string, 3: string}>  Offset, context, kind, expression.
	 */
	private static function outputs(string $s): array
	{
		$out     = [];
		$length  = strlen($s);
		$context = 'text';
		$tagName = '';

		for ($i = 0; $i < $length; $i++)
		{
			// Blade comments
			if (substr($s, $i, 4) === '{{--')
			{
				$end = strpos($s, '--}}', $i + 4);
				$i   = $end === false ? $length : $end + 3;
				continue;
			}

			// Escaped literal braces
			if (substr($s, $i, 3) === '@{{')
			{
				$i += 2;
				continue;
			}

			if (substr($s, $i, 3) === '{{{' && ($end = strpos($s, '}}}', $i + 3)) !== false)
			{
				$out[] = [$i, $context, 'escaped', substr($s, $i + 3, $end - $i - 3)];
				$i     = $end + 2;
				continue;
			}

			if (substr($s, $i, 2) === '{{' && ($end = strpos($s, '}}', $i + 2)) !== false)
			{
				$out[] = [$i, $context, 'raw', substr($s, $i + 2, $end - $i - 2)];
				$i     = $end + 1;
				continue;
			}

			if (substr($s, $i, 2) === '<?')
			{
				$end   = strpos($s, '?>', $i + 2);
				$end   = $end === false ? $length : $end;
				$block = substr($s, $i, $end - $i);

				if (str_starts_with($block, '<?='))
				{
					$out[] = [$i, $context, 'raw', substr($block, 3)];
				}
				else
				{
					foreach (self::echoStatements($block) as [$offset, $expression])
					{
						$out[] = [$i + $offset, $context, 'raw', $expression];
					}
				}

				$i = $end + 1;
				continue;
			}

			if ($s[$i] === '@' && ($i === 0 || !preg_match('/\w/', $s[$i - 1]))
				&& preg_match('/\G@(\w+)[ \t]*/', $s, $m, 0, $i))
			{
				$after     = $i + strlen($m[0]);
				$arguments = '';

				if ($after < $length && $s[$after] === '(')
				{
					$arguments = self::balanced($s, $after);
					$after     += strlen($arguments);
				}

				if (in_array($m[1], ['lang', 'sprintf', 'plural', 'route'], true))
				{
					$out[] = [$i, $context, $m[1], substr($arguments, 1, -1)];
				}

				$i = $after - 1;
				continue;
			}

			$c = $s[$i];

			switch ($context)
			{
				case 'text':
					if (substr($s, $i, 4) === '<!--')
					{
						$end = strpos($s, '-->', $i + 4);
						// Blade still runs inside HTML comments, therefore only skip comments without any Blade.
						if ($end !== false && !preg_match('/\{\{|<\?/', substr($s, $i, $end - $i)))
						{
							$i = $end + 2;
						}
					}
					elseif ($c === '<' && preg_match('/\G<(\/?[a-zA-Z][\w-]*|!)/', $s, $m, 0, $i))
					{
						$context = 'tag';
						$tagName = strtolower($m[1]);
						$i       += strlen($m[0]) - 1;
					}

					break;

				case 'tag':
					if ($c === '"')
					{
						$context = 'attr-dq';
					}
					elseif ($c === "'")
					{
						$context = 'attr-sq';
					}
					elseif ($c === '>')
					{
						$context = in_array($tagName, ['script', 'style'], true) ? $tagName : 'text';
					}

					break;

				case 'attr-dq':
					if ($c === '"')
					{
						$context = 'tag';
					}

					break;

				case 'attr-sq':
					if ($c === "'")
					{
						$context = 'tag';
					}

					break;

				default:
					if (strncasecmp(substr($s, $i, strlen($context) + 2), '</' . $context, strlen($context) + 2) === 0)
					{
						$tagName = '/' . $context;
						$context = 'tag';
					}

					break;
			}
		}

		return $out;
	}

	/**
	 * @return  list<array{0: int, 1: string}>  Offset and expression of every `echo` in a PHP block.
	 */
	private static function echoStatements(string $block): array
	{
		$found      = [];
		$offset     = 0;
		$expression = null;
		$start      = 0;
		$depth      = 0;

		foreach (\PhpToken::tokenize($block) as $token)
		{
			if ($expression === null)
			{
				if ($token->is([T_ECHO, T_PRINT]))
				{
					$expression = '';
					$start      = $offset;
				}
			}
			elseif ($depth === 0 && $token->text === ';')
			{
				$found[]    = [$start, $expression];
				$expression = null;
			}
			else
			{
				$depth      += in_array($token->text, ['(', '[', '{'], true) ? 1 : 0;
				$depth      -= in_array($token->text, [')', ']', '}'], true) ? 1 : 0;
				$expression .= $token->text;
			}

			$offset += strlen($token->text);
		}

		if ($expression !== null)
		{
			$found[] = [$start, $expression];
		}

		return $found;
	}

	/** The parenthesised expression starting at $start, parentheses included; strings are skipped over. */
	private static function balanced(string $s, int $start): string
	{
		$depth = 0;
		$quote = null;

		for ($i = $start, $length = strlen($s); $i < $length; $i++)
		{
			$c = $s[$i];

			if ($quote !== null)
			{
				$i     += $c === '\\' ? 1 : 0;
				$quote = $c === $quote ? null : $quote;
			}
			elseif ($c === '"' || $c === "'")
			{
				$quote = $c;
			}
			elseif ($c === '(')
			{
				$depth++;
			}
			elseif ($c === ')' && --$depth === 0)
			{
				return substr($s, $start, $i - $start + 1);
			}
		}

		return substr($s, $start);
	}

	/** Splits a PHP argument list (or, with another separator, an expression) at the top level. */
	private static function split(string $code, string $separator = ','): array
	{
		$parts = [''];
		$depth = 0;

		foreach (\PhpToken::tokenize('<?php ' . $code) as $index => $token)
		{
			if ($index === 0)
			{
				continue;
			}

			$depth += in_array($token->text, ['(', '[', '{'], true) ? 1 : 0;
			$depth -= in_array($token->text, [')', ']', '}'], true) ? 1 : 0;

			if ($depth === 0 && $token->text === $separator)
			{
				$parts[] = '';
				continue;
			}

			$parts[count($parts) - 1] .= $token->text;
		}

		return array_values(array_filter(array_map('trim', $parts), fn(string $p) => $p !== ''));
	}

	private static function squash(string $expression): string
	{
		return rtrim(trim(preg_replace('/\s+/', ' ', $expression)), '; ');
	}

	private static function isSafe(string $context, string $kind, string $expression): bool
	{
		$e = self::squash($expression);

		if ($kind === 'escaped')
		{
			// ENT_COMPAT leaves single quotes alone, and an unquoted attribute ends at the first space
			return $context !== 'attr-sq' && $context !== 'script' && $context !== 'tag';
		}

		if ($kind === 'lang')
		{
			return $context !== 'script' && self::isLiteralKey(self::split($e)[0] ?? '');
		}

		if ($kind === 'sprintf' || $kind === 'plural')
		{
			$arguments = self::split($e);

			return $context !== 'script' && self::isLiteralKey($arguments[0] ?? '') && self::safeFormatArguments($arguments);
		}

		if ($kind === 'route')
		{
			return self::safeRoute($e);
		}

		// Raw PHP expressions
		if (preg_match('/^(?:\$lang|\$text|\$[\w>()-]*->(?:getLanguage\(\)|language))->(text|sprintf|plural)\((.*)\)$/s', $e, $call))
		{
			$arguments = self::split($call[2]);

			return self::isLiteralKey($arguments[0] ?? '')
				&& ($call[1] === 'text' || self::safeFormatArguments($arguments));
		}

		if (preg_match('/->genericList\s*\(/', $e))
		{
			// The select helper does not escape the name and the id it is given
			preg_match_all('/\b(?:name|idTag):\s*([^,]+?)\s*(?:,|\)$)/', $e, $m);

			foreach ($m[1] as $value)
			{
				if (str_contains($value, '$') && !preg_match('/\$this->escape\(|\(int\)/', $value))
				{
					return false;
				}
			}
		}

		// Outside attributes and scripts, raw output of helper HTML is legitimate
		if ($context === 'text' || $context === 'style')
		{
			return true;
		}

		if ($context === 'script')
		{
			return self::isScriptValue($e);
		}

		return self::isAttributeValue($e, $context);
	}

	/**
	 * A missing translation is written out as the (upper cased) key: it must not be built from data.
	 */
	private static function isLiteralKey(string $key): bool
	{
		foreach (self::split($key, '.') as $part)
		{
			// A literal, or a choice between literals
			if (!self::isLiteral($part) && !preg_match('/^\(?[^?:]+\? \'\w*\' : \'\w*\'\)?$/', $part))
			{
				return false;
			}
		}

		return true;
	}

	/** A string written by the developer of the template, or a number. */
	private static function isLiteral(string $e): bool
	{
		return (bool) preg_match('/^(?:\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"$\\\\]|\\\\.)*"|-?\d+|true|false|null)$/s', $e);
	}

	/** Values produced by the application which cannot carry markup. */
	private static function isGenerated(string $e): bool
	{
		return (bool) preg_match(
			'/^(?:base64_encode\(.*\)|date\(\'\w+\'\)|PHP_VERSION|AKEEBA_PANOPTICON_\w+|\$this->formatDate\(.*\)'
			. '|\$this->getContainer\(\)->html->basic->date\(.*\)'
			. '|\(new DateTimeZone\(.*\)\)->format\(\'\w+\'\)'
			. '|(?:\$text|\$lang|\$this->getLanguage\(\)|\$this->language)->text\(\'\w+\'\))$/s',
			$e
		);
	}

	private static function isNumber(string $e): bool
	{
		// A cast, unless something is concatenated to it
		return (str_starts_with($e, '(int)') && count(self::split($e, '.')) === 1)
			|| preg_match('/^(?:intval|count)\(.*\)$/s', $e);
	}

	private static function isAttributeValue(string $e, string $context): bool
	{
		if (self::isLiteral($e) || self::isNumber($e) || self::isGenerated($e))
		{
			return true;
		}

		if (str_starts_with($e, '(') && self::balanced($e, 0) === $e)
		{
			return self::isAttributeValue(trim(substr($e, 1, -1)), $context);
		}

		// Ternaries whose every branch is safe
		$parts = self::split($e, '?');

		if (count($parts) > 1)
		{
			$condition = array_shift($parts);

			foreach ($parts as $pair)
			{
				// `a ?: b` writes the condition itself
				if (str_starts_with($pair, ':') && !self::isAttributeValue($condition, $context))
				{
					return false;
				}

				foreach (self::split($pair, ':') as $branch)
				{
					if (!self::isAttributeValue($branch, $context))
					{
						return false;
					}
				}
			}

			return true;
		}

		if (preg_match('/^\$this->showOn\(\'[^$]*\'\)$/', $e))
		{
			return true;
		}

		if (preg_match('/^(?:\$router|\$[\w>()-]*->router)->route\((.*)\)$/s', $e, $m))
		{
			return self::safeRoute($m[1]);
		}

		if (preg_match('/^(?:htmlspecialchars|htmlentities)\(.*\)$/s', $e))
		{
			return $context === 'attr-dq' || str_contains($e, 'ENT_QUOTES');
		}

		return $context === 'attr-dq' && preg_match('/^\$this->escape\(.*\)$/s', $e);
	}

	private static function isScriptValue(string $e): bool
	{
		return self::isNumber($e)
			|| (preg_match('/^json_encode\(.*JSON_HEX_TAG.*\)$/s', $e) === 1);
	}

	/** Are all arguments following the language key safe to write into HTML? */
	private static function safeFormatArguments(array $arguments): bool
	{
		foreach (array_slice($arguments, 1) as $argument)
		{
			$safe = self::isAttributeValue($argument, 'attr-dq')
				|| preg_match('/^(?:\$\w+->id|\$this->item->id)$/', $argument);

			if (!$safe)
			{
				return false;
			}
		}

		return true;
	}

	/**
	 * The router URL-decodes the query string it builds: only values which cannot contain markup may go into it.
	 */
	private static function safeRoute(string $arguments): bool
	{
		$values = [];

		if (preg_match('/^sprintf\((.*)\)$/s', trim($arguments), $m))
		{
			$parts = self::split($m[1]);
			preg_match_all('/%(?:\d+\$)?[0-9]*([sd])/', $parts[0], $formats);

			foreach (array_slice($parts, 1) as $index => $value)
			{
				if (($formats[1][$index] ?? 's') === 's')
				{
					$values[] = $value;
				}
			}
		}
		else
		{
			$values = self::split($arguments, '.');
		}

		foreach ($values as $value)
		{
			$safe = self::isLiteral($value) || self::isNumber($value)
				|| preg_match(
					'/^(?:\$token|\$returnUrl|\$this->returnUrl|base64_encode\(.*\)|.*->getCsrfToken\(\)->getValue\(\)'
					. '|(?:\$this->)?\$?\w+->(?:id|getId\(\)))$/s',
					$value
				);

			if (!$safe)
			{
				return false;
			}
		}

		return true;
	}
}
