<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Task\Trait;

defined('AKEEBA') || die;

trait RunOutcomeTrait
{
	/** @var string[] */
	private array $runFailures = [];

	public function resetRunOutcome(): void
	{
		$this->runFailures = [];
	}

	public function getRunFailures(): array
	{
		return $this->runFailures;
	}

	private function recordRunFailure(string $message): void
	{
		$this->runFailures[] = $message;
	}
}
