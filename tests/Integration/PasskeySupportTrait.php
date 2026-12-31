<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration;

defined('AKEEBA') || die;

/**
 * Passkeys need gmp or bcmath, which the machine running the tests may not have. With this, only the configuration
 * option decides whether they are enabled.
 */
trait PasskeySupportTrait
{
	private ?object $originalMvcFactory = null;

	private function assumePasskeySupport(): void
	{
		$this->originalMvcFactory = $factory = $this->container->mvcFactory;
		$stub                     = new class($factory, $this->container->appConfig) {
			public function __construct(private object $factory, private object $config) {}

			public function __call(string $name, array $arguments): mixed
			{
				return $this->factory->$name(...$arguments);
			}

			public function makeTempModel(string $name, ...$arguments): object
			{
				if (strtolower($name) !== 'passkeys')
				{
					return $this->factory->makeTempModel($name, ...$arguments);
				}

				return new class($this->config) {
					public function __construct(private object $config) {}

					public function isEnabled(): bool
					{
						return (bool) $this->config->get('passkey_login', true);
					}
				};
			}
		};

		unset($this->container['mvcFactory']);
		$this->container['mvcFactory'] = fn() => $stub;
	}

	private function restorePasskeySupport(): void
	{
		if ($this->originalMvcFactory === null)
		{
			return;
		}

		$factory = $this->originalMvcFactory;
		unset($this->container['mvcFactory']);
		$this->container['mvcFactory'] = fn() => $factory;
		$this->originalMvcFactory      = null;
	}
}
