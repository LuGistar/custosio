<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\Mailer;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Mailer\Mailer;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Awf\Uri\Uri;
use DOMDocument;

/**
 * Email template variables are text unless they are known to be HTML or a web address.
 */
class MailerVariablesTest extends AbstractIntegrationTestCase
{
	private const HOSTILE = "<x9 onload=\"p\">'&amp; [RENDERED_HTML]\r\nBcc: z@example.test";

	private const RAW_HTML = '<p class="r9">ok &amp; fine</p>';

	private array $originalConfig = [];

	protected function tearDown(): void
	{
		foreach ($this->originalConfig as $key => $value)
		{
			$this->container->appConfig->set($key, $value);
		}

		if ($this->originalConfig)
		{
			Uri::reset();
		}

		parent::tearDown();
	}

	public function testWithoutAStoredSenderNameTheDefaultIsUsed(): void
	{
		$config = $this->container->appConfig;
		$this->originalConfig += ['fromname' => $config->get('fromname'), 'mailfrom' => $config->get('mailfrom')];
		$config->set('mailfrom', 'sender@example.test');
		$config->set('fromname', null);

		$this->assertSame('Custosio', (new Mailer($this->container))->FromName);
	}

	public function testNoShippedTemplateInsertsMarkupFromVariables(): void
	{
		$db        = $this->container->db;
		$templates = $db->setQuery(
			$db->getQuery(true)
				->select('*')
				->from($db->quoteName('#__mailtemplates'))
				->where($db->quoteName('language') . ' = ' . $db->quote('*'))
		)->loadObjectList();

		$this->assertGreaterThan(20, count($templates));

		foreach ($templates as $template)
		{
			$source = $template->subject . $template->html . $template->plaintext;
			preg_match_all('/\[([A-Z][A-Z0-9_]+)\]/', $source, $matches);
			$variables = [];

			foreach (array_unique($matches[1]) as $name)
			{
				$variables[$name] = match (true)
				{
					$name === 'RENDERED_HTML', $name === 'NAMESERVERS_HTML' => self::RAW_HTML,
					str_ends_with($name, 'URL') => 'javascript:alert(1)//<x9>',
					default => self::HOSTILE,
				};
			}

			$mailer = $this->render($template->type, $variables);
			$label  = $template->type;

			$this->assertStringNotContainsString('<x9', $mailer->Body, $label);
			$this->assertStringNotContainsString('javascript:', $mailer->Body . $mailer->AltBody, $label);
			$this->assertDoesNotMatchRegularExpression('/[\r\n]/', $mailer->Subject, $label);

			foreach ($variables as $name => $value)
			{
				if (str_contains($template->plaintext, '[' . $name . ']') && !str_ends_with($name, 'URL'))
				{
					$this->assertStringContainsString($value, $mailer->AltBody, $label . ' ' . $name);
				}

				if ($value === self::RAW_HTML && str_contains($template->html, '[' . $name . ']'))
				{
					$this->assertStringContainsString($value, $mailer->Body, $label . ' ' . $name);
				}
			}
		}
	}

	public function testCustomTemplate(): void
	{
		$this->createTemplate(
			'Subject [SITE_NAME] [UNKNOWN_ONE]',
			'<p>[UNKNOWN_ONE]</p><p>[SITE_NAME]</p><a href="[SITE_URL]">s</a><b>[NAMESERVERS_HTML]</b>',
			'[UNKNOWN_ONE] | [SITE_NAME] | [SITE_URL] | [COUNT] | [NOTHING]'
		);

		$mailer = $this->render(
			'pnptc_test', [
				'unknown_one'      => '<i>A & B</i>',
				'SITE_NAME'        => "X [SITE_URL]\nY",
				'SITE_URL'         => 'JavaScript:alert(1)',
				'NAMESERVERS_HTML' => '<ul><li>ns</li></ul>',
				'COUNT'            => 0,
				'NOTHING'          => null,
			]
		);

		$this->assertStringContainsString('<p>&lt;i&gt;A &amp; B&lt;/i&gt;</p>', $mailer->Body);
		$this->assertStringContainsString("<p>X [SITE_URL]\nY</p>", $mailer->Body);
		$this->assertStringContainsString('<a href="">s</a><b><ul><li>ns</li></ul></b>', $mailer->Body);
		$this->assertSame("<i>A & B</i> | X [SITE_URL]\nY |  | 0 | ", $mailer->AltBody);
		$this->assertSame('Subject X [SITE_URL] Y <i>A & B</i>', $mailer->Subject);
	}

	public function testWebAddressesSurviveUnchanged(): void
	{
		$urls = [
			'ACTIVATION_URL' => 'https://panel.example.test/index.php?view=users&task=activate&id=5&token=ab%20c',
			'LOG_URL'        => 'http://panel.example.test/?view=log&task=read&logfile=a.log',
		];

		$this->createTemplate(
			's', '<a href="[ACTIVATION_URL]">[ACTIVATION_URL]</a><a href=\'[LOG_URL]\'>l</a>',
			'[ACTIVATION_URL] [LOG_URL]'
		);

		$mailer = $this->render('pnptc_test', $urls);

		$document = new DOMDocument();
		@$document->loadHTML($mailer->Body);
		$links = $document->getElementsByTagName('a');

		$this->assertSame($urls['ACTIVATION_URL'], $links->item(0)->getAttribute('href'));
		$this->assertSame($urls['LOG_URL'], $links->item(1)->getAttribute('href'));
		$this->assertSame(implode(' ', $urls), $mailer->AltBody);
	}

	public function testInlinedImagesComeFromTheTemplateOnly(): void
	{
		$this->useInlineImages();

		$this->createTemplate('s', '<img src="[URL]/media/images/logo_bw_64.png"><p>[SITE_NAME]</p><p>[MESSAGE]</p>', 't');

		$mailer = $this->render(
			'pnptc_test', [
				'SITE_NAME' => 'url(media/images/logo_colour.svg)',
				'MESSAGE'   => 'src=https://panel.example.test/media/images/logo_bw.svg',
			]
		);

		// Only the image the template itself refers to; text from variables stays text
		$this->assertSame(['logo_bw_64.png'], array_column($mailer->getAttachments(), 2));
		$this->assertStringContainsString('src="cid:img1"', $mailer->Body);
		$this->assertStringContainsString('<p>url(media/images/logo_colour.svg)</p>', $mailer->Body);
		$this->assertStringContainsString('src=https://panel.example.test/media/images/logo_bw.svg</p>', $mailer->Body);
	}

	public function testInlinedImagesStayInsideTheInstallation(): void
	{
		$this->useInlineImages();

		$outside = sys_get_temp_dir() . '/pnptc_outside_' . bin2hex(random_bytes(4)) . '.png';
		$link    = APATH_ROOT . '/media/pnptc_link_' . bin2hex(random_bytes(4)) . '.png';
		file_put_contents($outside, 'x');
		$this->assertTrue(symlink($outside, $link));

		try
		{
			// Enough "../" to reach the root of the file system from any installation folder
			$traversal = str_repeat('../', 12) . ltrim($outside, '/');
			$this->createTemplate(
				's',
				'<img src="[URL]/' . $traversal . '"><img src="[URL]/media/' . basename($link) . '">'
				. '<div style="background: url(' . $traversal . ')"></div>',
				't'
			);

			$this->assertSame([], $this->render('pnptc_test', [])->getAttachments());
		}
		finally
		{
			@unlink($link);
			@unlink($outside);
		}
	}

	private function useInlineImages(): void
	{
		$config = $this->container->appConfig;

		$this->originalConfig = [
			'mail_inline_images' => $config->get('mail_inline_images', false),
			'live_site'          => $config->get('live_site', ''),
		];

		$config->set('mail_inline_images', true);
		$config->set('live_site', 'https://panel.example.test');
		Uri::reset();
	}

	private function createTemplate(string $subject, string $html, string $plaintext): void
	{
		$db = $this->container->db;
		$db->setQuery(
			$db->getQuery(true)
				->insert($db->quoteName('#__mailtemplates'))
				->columns($db->quoteName(['type', 'language', 'subject', 'html', 'plaintext']))
				->values(implode(',', array_map([$db, 'quote'], ['pnptc_test', '*', $subject, $html, $plaintext])))
		)->execute();
	}

	private function render(string $type, array $variables): Mailer
	{
		$mailer = clone $this->container->mailer;
		$mailer->initialiseWithTemplate($type, 'en-GB', $variables);

		return $mailer;
	}
}
