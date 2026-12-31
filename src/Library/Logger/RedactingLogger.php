<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\Logger;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Model\Site;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * Masks a site's credentials in what a library logs about talking to that site.
 *
 * @since  __DEPLOY_VERSION__
 */
class RedactingLogger extends AbstractLogger
{
	public function __construct(private readonly LoggerInterface $logger, private readonly Site $site) {}

	/**
	 * @inheritDoc
	 */
	public function log($level, string|\Stringable $message, array $context = []): void
	{
		$this->logger->log($level, $this->site->redactSecrets((string) $message), $this->site->redactData($context));
	}
}
