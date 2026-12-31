<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Task\UptimeMonitor;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;

/**
 * Which sites the uptime monitor checks, for every form `uptime.enable` can be stored in.
 */
class UptimeMonitorSelectionTest extends AbstractControllerIntegrationTestCase
{
	public function testStoredValuesOfTheSwitch(): void
	{
		$cases = [
			'integer one'  => ['{"uptime":{"enable":1}}', true],
			'true'         => ['{"uptime":{"enable":true}}', true],
			'string one'   => ['{"uptime":{"enable":"1"}}', true],
			'integer zero' => ['{"uptime":{"enable":0}}', false],
			'false'        => ['{"uptime":{"enable":false}}', false],
			'string zero'  => ['{"uptime":{"enable":"0"}}', false],
			'reset'        => ['{"uptime":{"enable":null}}', true],
			'missing'      => ['{}', true],
		];

		$ids = array_map(fn($case) => (int) $this->createSite(['config' => $case[0]])->getId(), $cases);

		$method = new \ReflectionMethod(UptimeMonitor::class, 'buildSiteIDsForFetchInfoQuery');
		$query  = $method->invoke(new UptimeMonitor($this->container), array_values($ids));
		$found  = array_map('intval', $this->container->db->setQuery($query)->loadColumn());

		$this->assertSame(
			array_map(fn($case) => $case[1], $cases),
			array_map(fn($id) => in_array($id, $found, true), $ids)
		);
	}
}
