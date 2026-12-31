<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Mailer;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Model\Mailtemplates;
use Awf\Container\ContainerAwareInterface;
use Awf\Container\ContainerAwareTrait;
use Awf\Mailer\Mailer as AWFMailer;
use Awf\Uri\Uri;

class Mailer extends AWFMailer implements ContainerAwareInterface
{
	use ContainerAwareTrait;

	/**
	 * Allowed image file extensions to inline in sent emails
	 *
	 * @var   array
	 */
	private static $allowedImageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'svg'];

	/**
	 * Template variables holding HTML built by Panopticon itself, inserted into the HTML body as they are.
	 *
	 * Whatever builds these values is responsible for escaping the data in them. Every other variable is text.
	 */
	private const RAW_HTML_VARIABLES = ['RENDERED_HTML', 'NAMESERVERS_HTML'];

	public function __construct($container = null)
	{
		$this->setContainer($container ?? Factory::getContainer());

		$config = $this->getContainer()->appConfig;

		// Prevent the core mailer from throwing PHP deprecated notices
		$config->set('mail.smtpauth', !$config->get('smtpauth') ? null : 1);
		$config->set('mail.smtpuser', $config->get('smtpuser'));
		$config->set('mail.smtppass', $config->get('smtppass'));
		$config->set('mail.smtphost', $config->get('smtphost', 'localhost'));
		$config->set('mail.smtpsecure', $config->get('smtpsecure', 'none'));
		$config->set('mail.smtpport', $config->get('smtpport', 25));
		$config->set('mail.mailfrom', $config->get('mailfrom'));
		$config->set('mail.fromname', $config->get('fromname', 'Custosio'));
		$config->set('mail.mailer', $config->get('mailer'));

		parent::__construct($this->getContainer());

		unset($config['mail.smtpauth']);
		unset($config['mail.smtpuser']);
		unset($config['mail.smtppass']);
		unset($config['mail.smtphost']);
		unset($config['mail.smtpsecure']);
		unset($config['mail.smtpport']);
		unset($config['mail.mailfrom']);
		unset($config['mail.fromname']);
		unset($config['mail.mailer']);

		$smtpauth   = !$config->get('smtpauth') ? null : 1;
		$smtpuser   = $config->get('smtpuser');
		$smtppass   = $config->get('smtppass');
		$smtphost   = $config->get('smtphost', 'localhost');
		$smtpsecure = $config->get('smtpsecure', 'none');
		$smtpport   = $config->get('smtpport', 25);
		$mailfrom   = $config->get('mailfrom');
		$fromname   = $config->get('fromname', 'Custosio');
		$mailer     = $config->get('mailer');

		$this->SetFrom($mailfrom, $fromname);

		switch ($mailer)
		{
			case 'smtp':
				$this->useSMTP($smtpauth, $smtphost, $smtpuser, $smtppass, $smtpsecure, $smtpport);
				break;

			case 'sendmail':
				$this->IsSendmail();
				break;

			default:
				$this->IsMail();
				break;
		}

		$this->clearReplyTos();
		$this->addReplyTo($config->get('mailfrom'), $config->get('fromname', 'Custosio'));
		$this->XMailer = 'Custosio ' . (defined('AKEEBA_PANOPTICON_VERSION') ? constant('AKEEBA_PANOPTICON_VERSION') : 'dev');
	}

	/**
	 * Attach and inline the referenced images in the email message
	 *
	 * @param   string  $templateText
	 * @param   self    $mailer
	 *
	 * @return  string
	 */
	private static function inlineImages(string $templateText, self $mailer): string
	{
		// RegEx patterns to detect images
		$patterns = [
			// srcset="**URL**" e.g. source tags
			'/srcset=\"?([^"]*)\"?/i',
			// src="**URL**" e.g. img tags
			'/src=\"?([^"]*)\"?/i',
			// url(**URL**) nad url("**URL**") i.e. inside CSS
			'/url\(\"?([^"\(\)]*)\"?\)/i',
		];

		// Cache of images so we don't inline them multiple times
		$foundImages = [];
		// Running counter of images, used to create the attachment IDs in the message
		$imageIndex = 0;

		// Run a RegEx search & replace for each pattern
		foreach ($patterns as $pattern)
		{
			// $matches[0]: the entire string matched by RegEx; $matches[1]: just the path / URL
			$templateText = preg_replace_callback($pattern, function (array $matches) use ($mailer, &$foundImages, &$imageIndex): string {
				// Abort if it's not a file type we can inline
				if (!self::isInlineableFileExtension($matches[1]))
				{
					return $matches[0];
				}

				// Try to get the local absolute filesystem path of the referenced media file
				$localPath = self::getLocalAbsolutePath(self::normalizeURL($matches[1]));

				// Abort if this was not a relative / absolute URL pointing to our own site
				if (empty($localPath))
				{
					return $matches[0];
				}

				// Abort if the referenced file does not exist
				if (!@file_exists($localPath) || !@is_file($localPath))
				{
					return $matches[0];
				}

				// Make sure the inlined image is cached; prevent inlining the same file multiple times
				if (!array_key_exists($localPath, $foundImages))
				{
					$imageIndex++;
					$mailer->AddEmbeddedImage($localPath, 'img' . $imageIndex, basename($localPath));
					$foundImages[$localPath] = $imageIndex;
				}

				return str_replace($matches[1], $toReplace = 'cid:img' . $foundImages[$localPath], $matches[0]);
			}, $templateText);
		}

		// Return the processed email content
		return $templateText;
	}

	/**
	 * Does this file / URL have an allowed image extension for inlining?
	 *
	 * @param   string  $fileOrUri
	 *
	 * @return  bool
	 */
	private static function isInlineableFileExtension(string $fileOrUri): bool
	{
		$dot = strrpos($fileOrUri, '.');

		if ($dot === false)
		{
			return false;
		}

		$extension = substr($fileOrUri, $dot + 1);

		return in_array(strtolower($extension), self::$allowedImageExtensions);
	}

	/**
	 * Return the path to the local file referenced by the URL, provided it's internal.
	 *
	 * @param   string  $url
	 *
	 * @return  string|null  The local file path. NULL if the URL is not an image file inside this installation.
	 */
	private static function getLocalAbsolutePath($url)
	{
		$base = rtrim(Uri::base(false, Factory::getContainer()), '/');

		if (!str_starts_with($url, $base))
		{
			return null;
		}

		$root = realpath(Factory::getContainer()->basePath);
		// realpath() resolves "..", and symbolic links
		$path = realpath(Factory::getContainer()->basePath . '/' . ltrim(substr($url, strlen($base) + 1), '/'));

		if (
			$root === false || $path === false
			|| !str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
			|| !self::isInlineableFileExtension($path)
		)
		{
			return null;
		}

		return $path;
	}

	/**
	 * Normalizes an image relative or absolute URL as an absolute URL
	 *
	 * @param   string  $fileOrUri
	 *
	 * @return  string
	 */
	private static function normalizeURL($fileOrUri)
	{
		// Empty file / URIs are returned as-is (obvious screw up)
		if (empty($fileOrUri))
		{
			return $fileOrUri;
		}

		// Remove leading / trailing slashes
		$fileOrUri = trim($fileOrUri, '/');

		// HTTPS URLs are returned as-is
		if (str_starts_with($fileOrUri, 'https://'))
		{
			return $fileOrUri;
		}

		// HTTP URLs are returned upgraded to HTTPS
		if (str_starts_with($fileOrUri, 'http://'))
		{
			return 'https://' . substr($fileOrUri, 7);
		}

		// Normalize URLs with a partial schema as HTTPS
		if (str_starts_with($fileOrUri, '://'))
		{
			return 'https://' . substr($fileOrUri, 3);
		}

		// This is a file. We assume it's relative to the site's root
		return rtrim(Uri::base(false, Factory::getContainer()), '/') . '/' . $fileOrUri;
	}

	public function Send()
	{
		$config = $this->container->appConfig;

		if ($config->get('mail_online', false))
		{
			if (($this->Mailer == 'mail') && !function_exists('mail'))
			{
				throw new \RuntimeException(sprintf('%s::Send mail not enabled.', $this::class));
			}

			@$result = parent::Send();

			if (!$result)
			{
				throw new \RuntimeException(sprintf('%s::Send failed: "%s".', $this::class, $this->ErrorInfo));
			}

			return $result;
		}
		else
		{
			$this->container->application->enqueueMessage(
				$this->getContainer()->language->text('AWF_MAIL_FUNCTION_OFFLINE')
			);

			return false;
		}
	}

	/**
	 * Build the placeholder maps for the plain text (subject and text body) and the HTML body of an email.
	 *
	 * Variables whose name ends in URL must be web addresses; anything else is removed. In the HTML body all values are
	 * escaped, except for the ones listed in RAW_HTML_VARIABLES.
	 *
	 * @param   array  $replacements  Variable name => value
	 *
	 * @return  array{0: array<string, string>, 1: array<string, string>}  The text and the HTML map
	 */
	private static function prepareReplacements(array $replacements): array
	{
		$text = [];
		$html = [];

		foreach ($replacements as $name => $value)
		{
			$name  = strtoupper((string) $name);
			$value = is_scalar($value) || $value instanceof \Stringable ? (string) $value : '';

			if (str_ends_with($name, 'URL') && !preg_match('#^https?://[^\x00-\x20\x7F]*$#iD', $value))
			{
				$value = '';
			}

			$text['[' . $name . ']'] = $value;
			$html['[' . $name . ']'] = in_array($name, self::RAW_HTML_VARIABLES, true)
				? $value
				: htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		}

		return [$text, $html];
	}

	public function initialiseWithTemplate(string $type, string $language = 'en-GB', array $replacements = []): void
	{
		/** @var Mailtemplates $model */
		$model = $this->container->mvcFactory->makeModel('Mailtemplates');
		$model->where('type', values: strtolower($type));
		$model->where('language', 'in', [$language, '*']);
		$templates = $model->get(true);

		if ($templates->count() === 0)
		{
			return;
		}

		// Try to find an exact language match
		/** @var ?Mailtemplates $template */
		$template = $templates->reduce(
			fn(?Mailtemplates $carry, Mailtemplates $item): ?Mailtemplates =>
				$carry ?? ($item->language === $language ? $item : null)
		);

		// Fall back to the "All languages" match
		$template ??= $templates->reduce(
			fn(?Mailtemplates $carry, Mailtemplates $item): ?Mailtemplates =>
				$carry ?? ($item->language === '*' ? $item : null)
		);

		// Fall back to en-GB
		$template ??= $templates->reduce(
			fn(?Mailtemplates $carry, Mailtemplates $item): ?Mailtemplates =>
				$carry ?? ($item->language === 'en-GB' ? $item : null)
		);

		// A template without content must not turn into an empty HTML document which looks like a message.
		if (empty($template)
		    || (trim((string) $template->html) === '' && trim((string) $template->plaintext) === ''))
		{
			return;
		}

		$replacements = array_merge([
			'URL' => rtrim(Uri::base(false, $this->getContainer()), '/'),
		], $replacements);
		[$textValues, $htmlValues] = self::prepareReplacements($replacements);

		$inlineImages = $this->container->appConfig->get('mail_inline_images', false);

		// strtr() replaces in a single pass: placeholders inside a value are not expanded
		$subject = preg_replace('/[\x00-\x1F\x7F]+/', ' ', strtr((string) $template->subject, $textValues));
		$html    = (string) $template->html;

		if ($inlineImages)
		{
			// Only the template's own images are embedded, so inline them before the variables go in
			$html = self::inlineImages(strtr($html, ['[URL]' => $htmlValues['[URL]']]), $this);
			unset($htmlValues['[URL]']);
		}

		$html = strtr($html, $htmlValues);

		$plaintext  = strtr((string) $template->plaintext, $textValues);
		$css        = $template->getCommonCSS();
		$subjectAlt = htmlentities($subject);
		// This prevents SpamAssassin from killing our emails…
		$html = <<<HTML
<html>
<head>
<title>$subjectAlt</title>
<style>$css</style>
</head>
<body>$html</body>
</html>
HTML;

		$this->isHTML(true);
		$this->setSubject($subject);
		$this->setBody($html);
		$this->AltBody = $plaintext;
	}

}
