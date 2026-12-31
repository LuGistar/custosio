<?php
/**
 * Database side of the upgrade test (standalone, plain mysqli as root inside the lab).
 *
 *   db.php data <db>              JSON snapshot of every row of every table, keyed by primary key
 *   db.php schema <db>            JSON description of the schema, from information_schema
 *   db.php diff <a.json> <b.json> [upgraded]
 *                                 one line per difference; exit 1 if there is a difference
 *   db.php sql <db> <statement>   run one statement, print the rows
 */
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
[, $mode, $a] = $argv;

if ($mode === 'diff')
{
	$old = json_decode(file_get_contents($a), true);
	$new = json_decode(file_get_contents($argv[3]), true);

	// selfupdate:cleanup rewrites the trademark sign in mail templates, as after every update of 2.6.0
	foreach (($argv[4] ?? '') === 'upgraded' ? $old['mailtemplates'] ?? [] : [] as $key => $row)
	{
		foreach (['subject', 'html', 'plaintext'] as $col)
		{
			if (isset($row[$col]))
			{
				$old['mailtemplates'][$key][$col] = str_replace(['Joomla!™', 'Joomla!&trade;'], ['Joomla!®', 'Joomla!&reg;'], $row[$col]);
			}
		}
	}

	$diff = [];

	foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $table)
	{
		if (!isset($old[$table], $new[$table]))
		{
			$diff[] = sprintf('%s table only in %s', $table, isset($old[$table]) ? 'first' : 'second');
			continue;
		}

		foreach (array_unique([...array_keys($old[$table]), ...array_keys($new[$table])]) as $key)
		{
			$x = $old[$table][$key] ?? null;
			$y = $new[$table][$key] ?? null;

			if ($x === $y)
			{
				continue;
			}

			$short = fn($row) => substr(json_encode($row, JSON_UNESCAPED_UNICODE), 0, 160);

			if ($x === null || $y === null)
			{
				$diff[] = sprintf('%s %s %s %s', $table, $x === null ? 'added' : 'removed', $key, $short($x ?? $y));
				continue;
			}

			foreach (array_unique([...array_keys($x), ...array_keys($y)]) as $col)
			{
				if (($x[$col] ?? null) !== ($y[$col] ?? null))
				{
					$diff[] = sprintf('%s changed %s %s: %s -> %s', $table, $key, $col, $short($x[$col] ?? null), $short($y[$col] ?? null));
				}
			}
		}
	}

	echo $diff ? implode("\n", $diff) . "\n" : '';
	exit($diff ? 1 : 0);
}

$db = new mysqli(getenv('PNPT_DBHOST') ?: 'db', 'root', 'installtest', $a);
$db->set_charset('utf8mb4');
$rows = fn(string $sql) => $db->query($sql)->fetch_all(MYSQLI_ASSOC);
$out  = [];

if ($mode === 'sql')
{
	$result = $db->query($argv[3]);

	if ($result instanceof mysqli_result)
	{
		foreach ($result->fetch_all(MYSQLI_NUM) as $row)
		{
			echo implode("\t", $row), "\n";
		}
	}

	exit(0);
}

if ($mode === 'schema')
{
	$where = sprintf("WHERE TABLE_SCHEMA = '%s'", $db->real_escape_string($a));
	$queries = [
		'tables'      => "SELECT CONCAT(TABLE_NAME) k, ENGINE, TABLE_COLLATION FROM information_schema.TABLES $where",
		'columns'     => "SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) k, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, COLLATION_NAME FROM information_schema.COLUMNS $where",
		'indexes'     => "SELECT CONCAT(TABLE_NAME, '.', INDEX_NAME, '.', SEQ_IN_INDEX) k, COLUMN_NAME, NON_UNIQUE, SUB_PART, INDEX_TYPE FROM information_schema.STATISTICS $where",
		'foreignkeys' => "SELECT CONCAT(TABLE_NAME, '.', CONSTRAINT_NAME) k, REFERENCED_TABLE_NAME, UPDATE_RULE, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = '" . $db->real_escape_string($a) . "'",
	];

	foreach ($queries as $name => $sql)
	{
		$out[$name] = [];

		foreach ($rows($sql) as $row)
		{
			$key = array_shift($row);
			$out[$name][$key] = $row;
		}

		ksort($out[$name]);
	}
}
else
{
	foreach ($rows('SHOW TABLES') as $t)
	{
		$table   = reset($t);
		$primary = array_column($rows("SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'"), 'Column_name');
		$short   = preg_replace('/^pnptc_/', '', $table);
		$out[$short] = [];

		foreach ($rows("SELECT * FROM `$table`") as $row)
		{
			$key = $primary ? implode('/', array_map(fn($c) => $row[$c], $primary)) : md5(serialize($row));
			$out[$short][(string) $key] = $row;
		}

		ksort($out[$short]);
	}

	ksort($out);
}

echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
