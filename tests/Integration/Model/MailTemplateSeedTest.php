<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Awf\Database\Installer;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every e-mail type the application sends must get a template, both on installation and on upgrade.
 *
 * The test database is deliberately not called "panopticon", so a seed which hard-codes a database name shows up.
 */
class MailTemplateSeedTest extends AbstractIntegrationTestCase
{
	private const SENT_TYPES = [
		'action_summary', 'akeebabackup_fail', 'akeebabackup_success', 'core_checksums_found', 'domain_expiring',
		'extension_install_summary', 'extension_security_update_found', 'extension_update_found',
		'extensions_update_done', 'filescanner_failed', 'joomlaupdate_failed', 'joomlaupdate_found',
		'joomlaupdate_installed', 'joomlaupdate_will_install', 'plugin_update_found', 'plugins_update_done',
		'pwreset', 'registration_activate', 'registration_approved', 'registration_expired',
		'registration_notify_admin', 'registration_pending_admin', 'scheduled_update_summary', 'selfupdate_found',
		'site_down', 'site_up', 'ssl_tls_expiring', 'wordpressupdate_failed', 'wordpressupdate_found',
		'wordpressupdate_installed', 'wordpressupdate_will_install',
	];

	public static function typeProvider(): array
	{
		return array_combine(self::SENT_TYPES, array_map(fn(string $x) => [$x], self::SENT_TYPES));
	}

	private function rows(string $type): array
	{
		$db = $this->container->db;

		return $db->setQuery(
			$db->getQuery(true)->select('*')->from($db->qn('#__mailtemplates'))
				->where($db->qn('type') . ' = ' . $db->quote($type))
		)->loadObjectList() ?: [];
	}

	#[DataProvider('typeProvider')]
	public function testInstallationProvidesATemplate(string $type): void
	{
		$this->assertNotSame('panopticon', $this->container->appConfig->get('dbname'));

		$rows = $this->rows($type);

		$this->assertNotEmpty($rows);
		$this->assertNotEmpty(trim((string) $rows[0]->subject));
		$this->assertNotEmpty(trim((string) $rows[0]->html));
		$this->assertNotEmpty(trim((string) $rows[0]->plaintext));
	}

	/** Run only the mail template actions of the schema, the way an upgrade would. */
	private function upgradeTemplates(): void
	{
		$dom = new \DOMDocument();
		$dom->load(APATH_ROOT . '/src/schema/mysql.xml');

		foreach (iterator_to_array((new \DOMXPath($dom))->query('//action[not(@table="#__mailtemplates")]')) as $node)
		{
			$node->parentNode->removeChild($node);
		}

		$directory = sys_get_temp_dir() . '/panopticon-schema-' . bin2hex(random_bytes(4));
		mkdir($directory);
		$dom->save($directory . '/mysql.xml');

		try
		{
			$installer = new Installer($this->container);
			$installer->setXmlDirectory($directory);
			$installer->updateSchema();
		}
		finally
		{
			unlink($directory . '/mysql.xml');
			rmdir($directory);
		}
	}

	public function testUpgradeAddsMissingTemplatesOnce(): void
	{
		$db = $this->container->db;

		foreach (self::SENT_TYPES as $type)
		{
			$db->setQuery('DELETE FROM `#__mailtemplates` WHERE `type` = ' . $db->quote($type))->execute();
		}

		$this->upgradeTemplates();
		$this->upgradeTemplates();

		foreach (self::SENT_TYPES as $type)
		{
			$this->assertCount(1, $this->rows($type), $type);
		}
	}

	public function testNewTemplatesCarryTheProductName(): void
	{
		$db = $this->container->db;

		$db->setQuery('DELETE FROM `#__mailtemplates`')->execute();
		$this->upgradeTemplates();

		foreach (self::SENT_TYPES as $type)
		{
			foreach ($this->rows($type) as $row)
			{
				$this->assertStringNotContainsString('Panopticon', $row->subject . $row->html . $row->plaintext, $type);
			}
		}
	}

	public function testUpgradeNeverRenamesAStoredTemplate(): void
	{
		$db  = $this->container->db;
		$own = '<p>Akeeba Panopticon at [URL], see [LOG_URL]</p>';

		$db->setQuery('UPDATE `#__mailtemplates` SET `subject` = ' . $db->quote('Akeeba Panopticon')
			. ', `html` = ' . $db->quote($own) . ', `plaintext` = ' . $db->quote($own))->execute();

		$this->upgradeTemplates();

		foreach (self::SENT_TYPES as $type)
		{
			foreach ($this->rows($type) as $row)
			{
				$this->assertSame(['Akeeba Panopticon', $own, $own], [$row->subject, $row->html, $row->plaintext], $type);
			}
		}
	}

	public function testUpgradeKeepsAnExistingTemplate(): void
	{
		$db = $this->container->db;

		foreach (['pwreset', 'extension_update_found', 'wordpressupdate_will_install'] as $type)
		{
			$db->setQuery('DELETE FROM `#__mailtemplates` WHERE `type` = ' . $db->quote($type))->execute();
			$db->setQuery(
				'INSERT INTO `#__mailtemplates` (`type`, `language`, `subject`, `html`, `plaintext`) VALUES ('
				. $db->quote($type) . ", '*', 'Own subject', '<p>Own</p>', 'Own')"
			)->execute();
		}

		$this->upgradeTemplates();

		foreach (['pwreset', 'extension_update_found', 'wordpressupdate_will_install'] as $type)
		{
			$this->assertSame(['Own subject'], array_column($this->rows($type), 'subject'), $type);
		}
	}
}
