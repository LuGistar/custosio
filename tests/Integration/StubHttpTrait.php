<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Http\HttpFactory;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/** Replaces the container's HTTP factory with one which answers from a closure; nothing leaves the machine. */
trait StubHttpTrait
{
	private mixed $originalHttpFactory = null;

	/** @param  callable(RequestInterface): Response  $respond */
	private function stubHttp(callable $respond): void
	{
		$handler = fn(RequestInterface $request, array $options = []) => Create::promiseFor($respond($request));

		$this->originalHttpFactory ??= $this->container->httpFactory;
		unset($this->container['httpFactory']);
		$this->container['httpFactory'] = fn($c) => new class($c, $handler) extends HttpFactory {
			public function __construct($container, private $handler)
			{
				parent::__construct($container);
			}

			public function makeClient(
				?HandlerStack $stack = null,
				array $clientOptions = [],
				bool $cache = true,
				?int $cacheTTL = null,
				bool $singleton = true
			): Client
			{
				return new Client(['handler' => HandlerStack::create($this->handler)]);
			}
		};
	}

	private function restoreHttp(): void
	{
		if ($this->originalHttpFactory !== null)
		{
			unset($this->container['httpFactory']);
			$this->container['httpFactory'] = $this->originalHttpFactory;
			$this->originalHttpFactory      = null;
		}
	}
}
