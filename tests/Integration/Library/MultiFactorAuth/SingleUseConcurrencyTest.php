<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\MultiFactorAuth;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\MultiFactorAuth\UsedTotpSteps;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;

/**
 * Logins which arrive at the same time: only one of them may use a one-time code.
 */
class SingleUseConcurrencyTest extends AbstractIntegrationTestCase
{
	private const WORKERS = 4;

	public function testATimeStepCanOnlyBeClaimedOnceAndOnlyForwards(): void
	{
		$register = new UsedTotpSteps($this->container);

		$this->assertTrue($register->claim(999001, 'AAAA', 100));
		$this->assertFalse($register->claim(999001, 'AAAA', 100));
		$this->assertFalse($register->claim(999001, 'AAAA', 99));
		$this->assertTrue($register->claim(999001, 'AAAA', 101));
		// Another user, or a new secret, starts over
		$this->assertTrue($register->claim(999002, 'AAAA', 100));
		$this->assertTrue($register->claim(999001, 'BBBB', 100));
	}

	public function testOnlyOneOfSimultaneousLoginsGetsTheTotpStep(): void
	{
		$db = $this->container->db;
		// The other processes must see (and wait for) what we do, so no surrounding transaction here.
		$db->transactionRollback();

		$userId = 999003;
		$where  = $db->qn('key') . ' LIKE ' . $db->q('mfa.totp.' . $userId . '.%');

		try
		{
			// Create the row, then hold it locked so that all the workers are in flight together.
			(new UsedTotpSteps($this->container))->claim($userId, 'JBSWY3DPEHPK3PXP', 1);

			$results = $this->race(
				'SELECT * FROM ' . $db->qn('#__akeeba_common') . ' WHERE ' . $where . ' FOR UPDATE',
				['totp', (string) $userId, '1000']
			);

			$this->assertSame(['accepted' => 1, 'refused' => self::WORKERS - 1], $results);
		}
		finally
		{
			$db->setQuery('DELETE FROM ' . $db->qn('#__akeeba_common') . ' WHERE ' . $where)->execute();
		}
	}

	public function testOnlyOneOfSimultaneousLoginsGetsTheBackupCode(): void
	{
		$db = $this->container->db;
		$db->transactionRollback();

		$user = $this->createUser();

		try
		{
			$db->setQuery(
				'INSERT INTO ' . $db->qn('#__mfa') . ' (' . implode(
					',', $db->qn(['user_id', 'title', 'method', 'options', 'created_on'])
				) . ') VALUES (' . (int) $user->getId() . ", 'Backup Codes', 'backupcodes', "
				. $db->q(json_encode(['11111111', '22222222'])) . ", '2020-01-01 00:00:00')"
			)->execute();

			$results = $this->race(
				'SELECT * FROM ' . $db->qn('#__mfa') . ' WHERE ' . $db->qn('user_id') . ' = ' . (int) $user->getId()
				. ' FOR UPDATE',
				['backupcode', (string) $user->getId(), '11111111']
			);

			$this->assertSame(['accepted' => 1, 'refused' => self::WORKERS - 1], $results);
		}
		finally
		{
			foreach (['#__mfa' => 'user_id', '#__users' => 'id'] as $table => $column)
			{
				$db->setQuery(
					'DELETE FROM ' . $db->qn($table) . ' WHERE ' . $db->qn($column) . ' = ' . (int) $user->getId()
				)->execute();
			}
		}
	}

	/** @return array{accepted: int, refused: int} */
	private function race(string $lockQuery, array $arguments): array
	{
		$db      = $this->container->db;
		$workers = [];
		$results = ['accepted' => 0, 'refused' => 0];

		$db->transactionStart();
		$db->setQuery($lockQuery)->execute();

		try
		{
			for ($i = 0; $i < self::WORKERS; $i++)
			{
				$process = proc_open(
					[PHP_BINARY, __DIR__ . '/claim-worker.php', ...$arguments],
					[1 => ['pipe', 'w'], 2 => ['redirect', 1]],
					$pipes
				);
				$this->assertIsResource($process);
				$workers[] = [$process, $pipes[1]];
			}

			foreach ($workers as [, $pipe])
			{
				$this->assertSame("ready\n", fgets($pipe));
			}

			// Give every worker the time to reach the locked row.
			sleep(2);
		}
		finally
		{
			$db->transactionCommit();
		}

		foreach ($workers as [$process, $pipe])
		{
			$output = trim(stream_get_contents($pipe));
			fclose($pipe);
			proc_close($process);

			$this->assertArrayHasKey($output, $results, $output);
			$results[$output]++;
		}

		return $results;
	}
}
