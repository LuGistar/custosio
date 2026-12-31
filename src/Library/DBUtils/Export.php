<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\DBUtils;


use Akeeba\Panopticon\Factory;
use Awf\Database\Driver;
use Psr\Log\LoggerInterface;
use function React\Promise\all;

defined('AKEEBA') || die;

/**
 * Database Export for Akeeba Panopticon.
 *
 * Creates a SQL file with the contents of the base tables of the installation.
 *
 * @since 1.0.3
 */
class Export implements \JsonSerializable
{
	use FiniteStateTrait;
	use KnownTablesTrait;

	/**
	 * Finite state machine states
	 *
	 * @var    array
	 * @since  1.0.3
	 */
	protected const FSM_STATES = [
		'init',
		'preamble',
		'backup',
		'epilogue',
		'compress',
		'cleanup',
		'finish',
	];

	/**
	 * Maximum size of an individual INSERT command, in bytes
	 *
	 * @var    int
	 * @since  1.0.3
	 */
	private const MAX_PACKET = 524288;

	/**
	 * The stack of tables left to back up
	 *
	 * @var   array
	 * @since 1.0.3
	 */
	private array $tableStack = [];

	/**
	 * The current table being backed up.
	 *
	 * @var   string|null
	 * @since 1.0.3
	 */
	private ?string $currentTable = null;

	/**
	 * Batch size for the current table
	 *
	 * @var   int|null
	 * @since 1.0.3
	 */
	private ?int $batchSize = null;

	/**
	 * The id of the last exported row of the current table; 0 before its first row.
	 *
	 * @var   int|null
	 * @since 1.0.3
	 */
	private ?int $currentOffset = null;

	/**
	 * Should I compress the backup with Gzip?
	 *
	 * If NULL (default) it will use the global option. Otherwise, what the boolean value says.
	 *
	 * @var   bool|null
	 * @since 1.0.3
	 */
	private ?bool $compress = null;

	/**
	 * The file resource we are writing output into.
	 *
	 * @var   false|resource
	 * @since 1.0.3
	 */
	private $fp;

	/**
	 * Bytes written to the unfinished file; a resumed backup continues from here
	 *
	 * @var   int
	 */
	private int $fileSize = 0;

	/**
	 * PSR-3 logger object
	 *
	 * @var   LoggerInterface|null
	 * @since 1.0.3
	 */
	private ?LoggerInterface $logger = null;

	/**
	 * Public constructor.
	 *
	 * @param   string  $outputFilename  The file where we are going to be writing our output
	 *
	 * @since   1.0.3
	 */
	public function __construct(
		private string $outputFilename,
		private ?Driver $db = null
	)
	{
		$containingPath = dirname($this->outputFilename);

		if (!is_dir($containingPath))
		{
			mkdir($containingPath, 0755, true);
		}

		$this->db ??= Factory::getContainer()->db;
	}

	/**
	 * Create an instance from a JSON–serialised string representation.
	 *
	 * @param   string       $json  The JSON–serialised string representing an instance.
	 * @param   Driver|null  $db    The database object. NULL to use the application default.
	 *
	 * @return  static
	 * @throws \JsonException
	 * @since   1.0.3
	 */
	public static function fromJson(string $json, ?Driver $db = null): static
	{
		$o = json_decode($json, flags: JSON_THROW_ON_ERROR);

		$instance = new static($o->outputFilename, $db);

		$instance->fsmState      = $o->fsmState ?? null;
		$instance->tableStack    = (array) ($o->tableStack ?? []);
		$instance->currentTable  = $o->currentTable ?? null;
		$instance->currentOffset = $o->currentOffset ?? null;
		$instance->batchSize     = $o->batchSize ?? null;
		$instance->compress      = $o->compress ?? null;
		$instance->fileSize      = $o->fileSize ?? 0;

		if (in_array($instance->fsmState, ['preamble', 'backup', 'epilogue']))
		{
			$instance->reopen();
		}

		return $instance;
	}

	/**
	 * Returns an object which can be serialised with json_encode().
	 *
	 * @return  mixed
	 * @since   1.0.3
	 */
	public function jsonSerialize(): mixed
	{
		return (object) [
			'outputFilename' => $this->outputFilename,
			'fsmState'       => $this->fsmState,
			'tableStack'     => $this->tableStack,
			'currentTable'   => $this->currentTable,
			'currentOffset'  => $this->currentOffset,
			'batchSize'      => $this->batchSize,
			'compress'       => $this->compress,
			'fileSize'       => $this->fileSize,
		];
	}

	/**
	 * Execute a step of the backup process.
	 *
	 * @return  bool  True if we have more work to do
	 * @since   1.0.3
	 */
	public function execute(): bool
	{
		try
		{
			return $this->step();
		}
		catch (\Throwable $e)
		{
			$this->discard();

			throw $e;
		}
	}

	/**
	 * Performs the work of the current state.
	 *
	 * @return  bool  True if we have more work to do
	 */
	private function step(): bool
	{
		switch ($this->getCurrentState())
		{
			case 'init':
				$this->logger?->info(sprintf('Database export: starting backup to %s', $this->outputFilename));
				$this->initialise();
				break;

			case 'preamble':
				$this->logger?->info('Database export: writing preamble');
				$this->preamble();
				break;

			case 'backup':
				$this->logger?->info('Database export: stepping through the backup');
				$this->stepBackup();
				break;

			case 'epilogue':
				$this->logger?->info('Database export: writing epilogue');
				$this->epilogue();
				break;

			case 'compress':
				$this->logger?->info('Database export: compressing output');
				$this->compress();
				break;

			case 'cleanup':
				$this->cleanUp();
				break;

			case 'finish':
			default:
				$this->logger?->info('Database export: just finished');
				if (is_resource($this->fp))
				{
					@fclose($this->fp);

					$this->fp = null;
				}

				return false;
				break;
		}

		return true;
	}

	/**
	 * Set the PSR-3 logger object
	 *
	 * @param   LoggerInterface|null  $logger  The PSR-3 logger object
	 *
	 * @return  void
	 * @since   1.0.3
	 */
	public function setLogger(?LoggerInterface $logger): void
	{
		$this->logger = $logger;
	}

	/**
	 * Will I compress the backup with Gzip?
	 *
	 * @return  bool|null  NULL means use global setting.
	 * @since   1.0.3
	 */
	public function getCompress(): ?bool
	{
		return $this->compress;
	}

	/**
	 * Set the flag which controls compressing the backup with Gzip.
	 *
	 * @param   bool|null  $compress  NULL to use the global setting.
	 *
	 * @return  void
	 */
	public function setCompress(?bool $compress): void
	{
		$this->compress = $compress;
	}

	/**
	 * Initialise the backup process
	 *
	 * @return  void
	 * @since   1.0.3
	 */
	private function initialise(): void
	{
		$this->tableStack    = static::$backupTables;
		$this->currentTable  = null;
		$this->currentOffset = null;

		$this->open('wb');
		$this->fileSize = 0;

		$version  = defined('AKEEBA_PANOPTICON_VERSION') ? AKEEBA_PANOPTICON_VERSION : '0.0.0-dev';
		$dateTime = date('Y-m-d H:i:s T');
		$header   = <<< MySQL
-- Akeeba Panopticon $version
--
-- Base tables backup taken on $dateTime


MySQL;
		$this->append($header);

		$this->advanceState();
	}

	/**
	 * Writes the backup preamble.
	 *
	 * The preamble performs the following operations:
	 *
	 * - Lock exported tables for writing
	 * - Disable foreign key checks
	 * - Truncate the tables
	 *
	 * @return  void
	 * @since   1.0.3
	 */
	private function preamble(): void
	{
		// Database clients which default to another character set cannot load the data otherwise
		$preamble = "SET NAMES utf8mb4;\n\n";

		$tables = array_map(
			fn($x) => sprintf('%s WRITE', $this->db->quoteName($this->db->replacePrefix($x))),
			array_keys(self::$backupTables)
		);

		$preamble .= "-- Locking tables for writing\n";
		$preamble .= 'LOCK TABLES ' . implode(',', $tables) . ';';
		$preamble .= "\n\n";

		$preamble .= "-- Disabling foreign key checks for efficiency\n";
		$preamble .= 'SET FOREIGN_KEY_CHECKS=0;';
		$preamble .= "\n\n";

		$preamble .= "-- Truncating tables before inserting new values\n";
		foreach (array_keys(self::$backupTables) as $tableName)
		{
			$preamble .= sprintf("TRUNCATE TABLE %s;\n", $this->db->quoteName($this->db->replacePrefix($tableName)));
		}
		$preamble .= "\n\n";

		$this->append($preamble);

		$this->advanceState();
	}

	/**
	 * Step through the tables backup, processing exactly one table batch.
	 *
	 * @return  void
	 * @since   1.0.0
	 */
	private function stepBackup(): void
	{
		// Try to go to the next table. If there are no tables left, we're done.
		if (empty($this->currentTable))
		{
			$this->logger?->debug('Getting next table to back up');

			if (empty($this->tableStack))
			{
				$this->logger?->debug('No more tables to back up');
				$this->advanceState();

				return;
			}

			$tables     = array_keys($this->tableStack);
			$batchSizes = array_values($this->tableStack);

			$this->currentTable  = array_shift($tables);
			$this->batchSize     = array_shift($batchSizes);
			$this->tableStack    = array_combine($tables, $batchSizes);
			$this->currentOffset = 0;

			$this->logger?->debug(
				sprintf('Next table: %s -- batch size: %d rows', $this->currentTable, $this->batchSize)
			);

			$tableReal = $this->db->replacePrefix($this->currentTable);
			$miniPreamble = <<< MYSQL

-- Contents of the $tableReal table

MYSQL;
			$this->append($miniPreamble);

		}

		$this->logger?->debug(
			sprintf('Backing up rows after id %d, up to %d rows', $this->currentOffset, $this->batchSize)
		);

		// Not by offset: rows deleted between two steps would shift it past rows which still exist
		$query = $this->db->getQuery(true)
			->select('*')
			->from($this->db->quoteName($this->currentTable))
			->where($this->db->quoteName('id') . ' > ' . (int) $this->currentOffset)
			->order($this->db->quoteName('id') . ' ASC')
			->setLimit($this->batchSize);

		$rows      = 0;
		// Never kept beyond this step: the stored state must not hold any rows
		$statement = null;

		foreach ($this->db->setQuery($query)->getIterator() as $row)
		{
			$rows++;
			// The driver quotes NULL as the string 'NULL', which the server rejects for dates and numbers
			$values = array_map(fn($x) => $x === null ? 'NULL' : $this->db->quote($x), (array) $row);
			$line   = sprintf("\t(%s)", implode(',', $values));

			if ($statement !== null && strlen($statement) + strlen($line) > self::MAX_PACKET)
			{
				$this->append($statement . ";\n");
				$statement = null;
			}

			$statement = $statement === null
				? sprintf("INSERT INTO %s VALUES \n", $this->db->quoteName($this->db->replacePrefix($this->currentTable))) . $line
				: $statement . ",\n" . $line;

			$this->currentOffset = (int) $row->id;
		}

		if ($statement !== null)
		{
			$this->append($statement . ";\n");
			$this->logger?->debug(sprintf('Backed up %d rows.', $rows));

			return;
		}

		// No row at all; the table was empty.
		if ($this->currentOffset === 0)
		{
			$this->logger?->debug('The table was empty.');

			$miniPreamble = <<< MYSQL
-- (empty table)

MYSQL;
			$this->append($miniPreamble);
		}
		else
		{
			$this->logger?->debug('No more rows found; end of table backup.');
		}

		// We have reached the end of the table.
		$this->currentTable = null;
	}

	/**
	 * Writes the backup epilogue.
	 *
	 * The epilogue performs the following operations:
	 *
	 * - Re-enable foreign key checks
	 * - Unlock the tables
	 *
	 * @return  void
	 * @since   1.0.3
	 */
	private function epilogue(): void
	{
		$epilogue = "\n\n";

		$epilogue .= "-- Re-enabling foreign key checks\n";
		$epilogue .= 'SET FOREIGN_KEY_CHECKS=1;';
		$epilogue .= "\n\n";

		$epilogue .= "-- Unlocking tables for writing\n";
		$epilogue .= 'UNLOCK TABLES;';
		$epilogue .= "\n\n";

		$this->append($epilogue);

		$this->advanceState();
	}

	/**
	 * Compress the backup file
	 *
	 * @return  void
	 * @since   1.0.0
	 */
	private function compress(): void
	{
		$this->publish();

		// Has the user disabled Gzip-compressing backups?
		$shouldCompress = $this->compress ??
			Factory::getContainer()->appConfig->get('dbbackup_compress', true);

		if (!$shouldCompress)
		{
			$this->logger?->info('Compressing backups is disabled; skipping over');
			$this->advanceState();

			return;
		}

		// Try to compress the file, unless an earlier run already did
		if (is_file($this->outputFilename) && !$this->compressNative())
		{
			$this->compressPurePHP();
		}

		// Now, let's get out of here.
		$this->advanceState();
	}

	/**
	 * Automatically prune the oldest automatic database backup files
	 *
	 * @return  void
	 * @since   1.0.3
	 */
	private function cleanUp(): void
	{
		$path = APATH_CACHE . '/db_backups';

		$this->pruneUnfinished($path);

		if (!is_dir($path) || !is_readable($path))
		{
			$this->logger?->notice(
				sprintf(
					'The database backup output folder %s does not exist or is not readable',
					$path
				)
			);

			$this->advanceState();

			return;
		}

		$allFiles = [];
		$di = new \DirectoryIterator($path);

		/** @var \DirectoryIterator $item */
		foreach ($di as $item)
		{
			if ($item->isDot() || !$item->isFile() || !in_array($item->getExtension(), ['sql', 'gz']))
			{
				continue;
			}

			if (str_ends_with($item->getBasename(), '.gz') && !str_ends_with($item->getBasename(), '.sql.gz'))
			{
				continue;
			}

			$allFiles[$item->getBasename()] = $item->getCTime();
		}

		$maxFiles = Factory::getContainer()->appConfig->get('dbbackup_maxfiles', 15);

		$this->logger?->debug(sprintf('Found %d database backup file(s)', count($allFiles)));

		if ($maxFiles < 1 || count($allFiles) < $maxFiles)
		{
			$this->logger?->debug(sprintf('No need to delete files (I am told to keep %d file(s))', $maxFiles));

			$this->advanceState();

			return;
		}

		asort($allFiles);

		$allFiles = array_slice($allFiles, 0, -$maxFiles);

		$this->logger?->debug(sprintf('I will delete %d old database backup file(s)', count($allFiles)));

		foreach ($allFiles as $fileName => $dummy)
		{
			$filePath = $path . '/' . $fileName;

			$this->logger?->debug(sprintf('Deleting old database backup file %s', $filePath));

			@unlink($filePath);
		}

		$this->advanceState();
	}

	/**
	 * Removes unfinished backups which were abandoned, e.g. by a closed browser tab or a killed process.
	 */
	private function pruneUnfinished(string $path): void
	{
		foreach (glob($path . '/backup-*.part') ?: [] as $file)
		{
			// Only names this application gives; a running backup has written within the last day
			if (
				preg_match('/^backup-\d{4}-\d{2}-\d{2}-\d{6}\.sql(\.gz)?\.part$/', basename($file))
				&& is_file($file)
				&& filemtime($file) < time() - 86400
			)
			{
				$this->logger?->debug(sprintf('Deleting abandoned database backup file %s', $file));

				@unlink($file);
			}
		}
	}

	/**
	 * Compress the SQL backup file with the native gzip command
	 *
	 * @return  bool
	 * @since   1.0.3
	 */
	private function compressNative(): bool
	{
		// Native Gzip is only support on UNIX–like systems (BSD, macOS, Solaris, Linux)
		if (in_array(strtolower(PHP_OS_FAMILY), ['windows', 'unknown']))
		{
			$this->logger?->debug('Cannot use native gzip executable: not a UNIX system');

			return false;
		}

		// We need to be able to run native commands
		if (!function_exists('exec'))
		{
			$this->logger?->debug('Cannot use native gzip executable: exec() is not available');

			return false;
		}

		// Does the Gzip command exist?
		exec('gzip -h 2>/dev/null', $out, $resultCode);

		if ($resultCode !== 0)
		{
			$this->logger?->debug('Cannot use native gzip executable: the gzip executable is not available');

			return false;
		}

		// Compress the file
		$this->logger?->debug('Compressing backup with native gzip executable');

		$target = $this->outputFilename . '.gz';

		// The shell keeps the permissions of an existing file
		@touch($target . '.part');
		$this->protect($target . '.part');

		exec(
			sprintf(
				'gzip -9 -c -- %s 2>/dev/null > %s',
				escapeshellarg($this->outputFilename),
				escapeshellarg($target . '.part')
			),
			$out,
			$resultCode
		);

		// Did we fail?
		if ($resultCode !== 0)
		{
			$this->logger?->notice('Compressing backup with native gzip executable failed');

			return false;
		}

		$this->rename($target . '.part', $target);
		@unlink($this->outputFilename);

		// All right! This was a success. Woo-hoo!
		return true;
	}

	/**
	 * Compress the SQL backup file with PHP's zlib extension
	 *
	 * This is not anywhere near as fast as the native utility because of the file management overhead in PHP, but it's
	 * good enough to work on Windows and subpar hosting in most cases.
	 *
	 * @return  void
	 * @since   1.0.3
	 */
	private function compressPurePHP(): void
	{
		if (!function_exists('deflate_init'))
		{
			$this->logger?->warning(
				'Compressing backup with PHP zlib is not possible: the extension is not enabled, or its functions are disabled'
			);

			return;
		}

		$this->logger?->debug('Compressing backup with PHP zlib');

		// Not gzopen(): it does not report data which it fails to write while closing the file
		$target  = $this->outputFilename . '.gz';
		$source  = @fopen($this->outputFilename, 'rb');
		$gzfp    = @fopen($target . '.part', 'wb');
		$context = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 9]);
		$this->protect($target . '.part');

		if ($source === false || $gzfp === false || $context === false)
		{
			throw new \RuntimeException(sprintf('Cannot write %s', $target));
		}

		do
		{
			$chunk = fread($source, 1048576);

			if ($chunk === false)
			{
				throw new \RuntimeException(sprintf('Cannot read %s', $this->outputFilename));
			}

			$data = deflate_add($context, $chunk, feof($source) ? ZLIB_FINISH : ZLIB_NO_FLUSH);

			if ($data === false)
			{
				throw new \RuntimeException(sprintf('Cannot compress %s', $this->outputFilename));
			}

			$this->write($gzfp, $data);
		}
		while (!feof($source));

		fclose($source);

		if (!fclose($gzfp))
		{
			throw new \RuntimeException(sprintf('Cannot write %s', $target));
		}

		$this->rename($target . '.part', $target);

		$this->logger?->debug('Finished compressing backup; deleting uncompressed file');

		@unlink($this->outputFilename);
	}

	/**
	 * The file being written. It only gets its real name once the backup is complete.
	 */
	private function partFilename(): string
	{
		// A pipe or device given as the output cannot be renamed
		return file_exists($this->outputFilename) && !is_file($this->outputFilename)
			? $this->outputFilename
			: $this->outputFilename . '.part';
	}

	private function open(string $mode): void
	{
		$this->fp = @fopen($this->partFilename(), $mode);

		if ($this->fp === false)
		{
			throw new \RuntimeException(sprintf('Cannot open %s for writing.', $this->outputFilename));
		}

		$this->protect($this->partFilename());
	}

	/**
	 * The backup holds password hashes and API keys, so only its owner may read it.
	 */
	private function protect(string $file): void
	{
		// Never a device given as the output
		if (is_file($file))
		{
			@chmod($file, 0600);
		}
	}

	/**
	 * Continues the unfinished file, dropping whatever was written after the state was stored.
	 */
	private function reopen(): void
	{
		$file = $this->partFilename();

		clearstatcache(true, $file);

		if (!is_file($file) || filesize($file) < $this->fileSize)
		{
			$this->discard();

			throw new \RuntimeException(sprintf('The unfinished backup %s is missing or incomplete.', $file));
		}

		$this->open('cb');

		if (!ftruncate($this->fp, $this->fileSize) || fseek($this->fp, $this->fileSize) !== 0)
		{
			$this->discard();

			throw new \RuntimeException(sprintf('Cannot continue writing %s', $file));
		}
	}

	private function append(string $data): void
	{
		$this->write($this->fp, $data);

		$this->fileSize += strlen($data);
	}

	private function write($handle, string $data): void
	{
		if (!is_resource($handle) || @fwrite($handle, $data) !== strlen($data))
		{
			throw new \RuntimeException(
				sprintf('Cannot write to the database backup %s; is the disk full?', $this->outputFilename)
			);
		}
	}

	private function rename(string $from, string $to): void
	{
		if (!@rename($from, $to))
		{
			throw new \RuntimeException(sprintf('Cannot rename %s to %s', $from, $to));
		}
	}

	private function close(): void
	{
		if (is_resource($this->fp) && !fclose($this->fp))
		{
			throw new \RuntimeException(sprintf('Cannot write to the database backup %s', $this->outputFilename));
		}

		$this->fp = null;
	}

	/**
	 * Gives the complete SQL file its real name.
	 */
	private function publish(): void
	{
		$this->close();

		$file = $this->partFilename();

		if ($file !== $this->outputFilename && is_file($file))
		{
			clearstatcache(true, $file);

			if (filesize($file) < $this->fileSize)
			{
				throw new \RuntimeException(sprintf('The unfinished backup %s is incomplete.', $file));
			}

			$this->rename($file, $this->outputFilename);
		}
		elseif (!file_exists($this->outputFilename) && !is_file($this->outputFilename . '.gz'))
		{
			throw new \RuntimeException(sprintf('The unfinished backup %s is missing.', $file));
		}
	}

	/**
	 * Removes unfinished files after a failure. A complete SQL file is kept.
	 */
	private function discard(): void
	{
		if (is_resource($this->fp))
		{
			@fclose($this->fp);
		}

		$this->fp = null;

		@unlink($this->outputFilename . '.part');
		@unlink($this->outputFilename . '.gz.part');
	}
}