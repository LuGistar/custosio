<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Library\DBUtils;

defined('AKEEBA') || die;

/**
 * A stream which takes only the first ten bytes, like a disk which fills up in the middle of a write.
 */
class ShortWriteStream
{
	public $context;

	private int $left = 10;

	public function stream_open(string $path, string $mode): bool
	{
		return true;
	}

	public function stream_write(string $data): int
	{
		$taken      = min($this->left, strlen($data));
		$this->left -= $taken;

		return $taken;
	}

	public function stream_close(): void
	{
	}
}
