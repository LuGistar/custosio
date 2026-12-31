<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Library\SelfUpdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\SelfUpdate\DatabaseVersion;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DatabaseVersionTest extends AbstractUnitTestCase
{
	public static function databaseVersions(): array
	{
		return [
			'MySQL build' => ['8.0.36-0ubuntu0.22.04.1', 'mysql', '8.0.36'],
			'MariaDB build' => ['10.11.6-MariaDB-1', 'mariadb', '10.11.6'],
			'MariaDB compatibility prefix' => ['5.5.5-10.11.6-MariaDB-log', 'mariadb', '10.11.6'],
			'MariaDB case' => ['10.11.6-mariadb', 'mariadb', '10.11.6'],
			'incomplete MariaDB' => ['5.5.5-10.11-MariaDB-log', null, null],
			'unknown' => ['unknown', null, null],
			'null' => [null, null, null],
		];
	}

	#[DataProvider('databaseVersions')]
	public function testParsesDatabaseVersion(mixed $value, ?string $type, ?string $version): void
	{
		$parsed = DatabaseVersion::parse($value);

		if ($type === null)
		{
			$this->assertNull($parsed);

			return;
		}

		$this->assertSame($type, $parsed?->type);
		$this->assertSame($version, $parsed?->version);
	}
}
