<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application\Configuration;
use Akeeba\Panopticon\Dispatcher;
use Akeeba\Panopticon\Model\Setup;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An installation which used the former usage statistics collection keeps working after the upgrade.
 */
class RemovedUsageStatisticsTest extends AbstractIntegrationTestCase
{
	public function testLeftOverTaskIsNotRunBeforeTheUpgradeRemovesIt(): void
	{
		$db = $this->container->db;
		$db->setQuery('DELETE FROM ' . $db->quoteName('#__tasks'))->execute();
		$this->insertTask('usagestats');

		$task   = $this->container->mvcFactory->makeTempModel('Task');
		$method = new \ReflectionMethod($task, 'getNextTask');

		$this->assertNull($method->invoke($task));

		$this->insertTask('logrotate');

		$this->assertSame('logrotate', $method->invoke($task)?->type);
	}

	public function testUpgradeRemovesTheTaskAndTheStoredValuesOnly(): void
	{
		$db = $this->container->db;
		$this->insertTask('usagestats');
		$this->insertTask('logrotate');

		foreach (['stats_siteid', 'stats_siteurl', 'stats_lastrun', 'stats_kept'] as $key)
		{
			$db->setQuery(
				'REPLACE INTO ' . $db->quoteName('#__akeeba_common') . ' VALUES (' . $db->quote($key) . ", '1')"
			)->execute();
		}

		Setup::runPostSchemaMigrations($this->container);
		Setup::runPostSchemaMigrations($this->container);

		$this->assertSame(0, $this->countTasks('usagestats'));
		$this->assertGreaterThan(0, $this->countTasks('logrotate'));
		$this->assertSame(
			['stats_kept'],
			$db->setQuery(
				'SELECT ' . $db->quoteName('key') . ' FROM ' . $db->quoteName('#__akeeba_common')
				. ' WHERE ' . $db->quoteName('key') . " LIKE 'stats%'"
			)->loadColumn()
		);
	}

	public function testTheFormerPageIsNotFound(): void
	{
		$input    = $this->container->input;
		$previous = $input->getCmd('view', '');
		$input->set('view', 'usagestats');

		try
		{
			(new Dispatcher($this->container))->dispatch();
			$this->fail('Expected "not found"');
		}
		catch (NotFoundHttpException $e)
		{
			$this->assertSame(404, $e->getStatusCode());
		}
		finally
		{
			$input->set('view', $previous);
		}
	}

	public function testALeftOverSettingIsHarmless(): void
	{
		$config = new Configuration($this->container);
		// As read from a .env file, the server environment, or config.php
		(new \ReflectionMethod($config, 'setFromEnvironment'))->invoke($config, 'stats_collection', 'true');

		$source = $config->toString('Php', ['class' => 'LeftOverConfig', 'closingtag' => false]);
		eval(substr($source, 5));
		$config->loadObject(new \LeftOverConfig());

		$this->assertArrayNotHasKey('stats_collection', $config->getDefaultConfiguration());
	}

	private function insertTask(string $type): void
	{
		$db = $this->container->db;
		$db->setQuery(
			'INSERT INTO ' . $db->quoteName('#__tasks')
			. ' (type, params, storage, cron_expression, enabled, last_exit_code, next_execution, priority) VALUES ('
			. $db->quote($type) . ", '{}', '{}', '* * * * *', 1, 0, '2000-01-01 00:00:00', 0)"
		)->execute();
	}

	private function countTasks(string $type): int
	{
		$db = $this->container->db;

		return (int) $db->setQuery(
			'SELECT COUNT(*) FROM ' . $db->quoteName('#__tasks') . ' WHERE type = ' . $db->quote($type)
		)->loadResult();
	}
}
