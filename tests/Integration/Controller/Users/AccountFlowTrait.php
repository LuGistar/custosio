<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Users;

defined('AKEEBA') || die;

use ArrayObject;
use Awf\Uri\Uri;
use Psr\Log\AbstractLogger;

/**
 * Shared set-up for account flow tests: an in-memory mail queue, a recording logger, saved application options.
 */
trait AccountFlowTrait
{
	/** @var ArrayObject Items pushed to any queue, as [queue name, decoded data] */
	private ArrayObject $queued;

	/** @var ArrayObject Logged messages, as [level, message] */
	private ArrayObject $logged;

	private array $originalOptions = [];

	private mixed $originalQueueFactory;

	private mixed $originalLoggerFactory;

	private array $originalServer;

	private function setUpAccountFlow(array $options): void
	{
		$options += [
			'live_site'                           => 'https://panel.example.test/pp',
			'immediate_email'                     => false,
			'user_registration'                   => 'self',
			'user_registration_default_group'     => 0,
			'user_registration_allowed_domains'   => '',
			'user_registration_disallowed_domains' => '',
			'captcha_provider'                    => 'none',
			'password_hibp'                       => 0,
			'pwreset'                             => true,
		];

		foreach ($options as $key => $value)
		{
			$this->originalOptions[$key] = $this->container->appConfig->get($key);
			$this->container->appConfig->set($key, $value);
		}

		$this->originalServer        = $_SERVER;
		$this->originalQueueFactory  = $this->container->queueFactory;
		$this->originalLoggerFactory = $this->container->loggerFactory;
		$this->queued                = new ArrayObject();
		$this->logged                = new ArrayObject();

		unset($this->container['queueFactory']);
		$this->container['queueFactory'] = new class ($this->queued) {
			public function __construct(private ArrayObject $queued) {}

			public function makeQueue(string $type): object
			{
				return new class ($this->queued, $type) {
					public function __construct(private ArrayObject $queued, private string $type) {}

					public function push(object $item, mixed $time = null): void
					{
						$this->queued[] = [$this->type, json_decode($item->getData(), true)];
					}

					public function pop(): ?object
					{
						return null;
					}
				};
			}
		};

		$logged = $this->logged;

		unset($this->container['loggerFactory']);
		$this->container['loggerFactory'] = new class ($logged) {
			public function __construct(private ArrayObject $logged) {}

			public function get(string $name): object
			{
				return new class ($this->logged) extends AbstractLogger {
					public function __construct(private ArrayObject $logged) {}

					public function log($level, \Stringable|string $message, array $context = []): void
					{
						$this->logged[] = [$level, (string) $message];
					}
				};
			}
		};

		Uri::reset();
	}

	private function tearDownAccountFlow(): void
	{
		unset($this->container['queueFactory']);
		$this->container['queueFactory'] = $this->originalQueueFactory;
		unset($this->container['loggerFactory']);
		$this->container['loggerFactory'] = $this->originalLoggerFactory;

		foreach ($this->originalOptions as $key => $value)
		{
			$this->container->appConfig->set($key, $value ?? ($key === 'user_registration' ? 'disabled' : $value));
		}

		$_SERVER = $this->originalServer;
		Uri::reset();
	}

	/** The data of every queued e-mail, optionally only of one template. */
	private function mails(?string $template = null): array
	{
		$mails = [];

		foreach ($this->queued as [$type, $data])
		{
			if (strtolower($type) === 'mail' && ($template === null || ($data['template'] ?? null) === $template))
			{
				$mails[] = $data;
			}
		}

		return $mails;
	}

	/** All rows of #__users with the given username, as [id => decoded parameters]. */
	private function rowsFor(string $username): array
	{
		$db    = $this->container->db;
		$query = $db->getQuery(true)
			->select([$db->qn('id'), $db->qn('parameters')])
			->from($db->qn('#__users'))
			->where($db->qn('username') . ' = ' . $db->q($username));
		$rows  = [];

		foreach ($db->setQuery($query)->loadObjectList() ?: [] as $row)
		{
			$rows[(int) $row->id] = json_decode($row->parameters, true);
		}

		return $rows;
	}

	private function outcome(\Awf\Mvc\Controller $controller): array
	{
		$read = fn(string $name) => (new \ReflectionProperty(\Awf\Mvc\Controller::class, $name))->getValue($controller);

		return [$read('redirect'), $read('message'), $read('messageType')];
	}
}
