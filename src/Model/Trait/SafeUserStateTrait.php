<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Model\Trait;

defined('AKEEBA') || die;

/**
 * Drops values of the wrong kind from the request and the session before a model uses or remembers them.
 *
 * Every state variable a model reads from them is a single value, except the few lists named here. Values set with
 * setState() do not pass through here.
 */
trait SafeUserStateTrait
{
	protected function getUserStateFromRequest($key, $request, $default = null, $type = 'none', $setUserState = true)
	{
		$segment = $this->container->segment;
		$slot    = $this->getHash() . $key;

		// A value remembered earlier
		$stored = $segment->{$slot};

		if ($stored !== null && $this->cleanUserState($key, $stored) !== $stored)
		{
			$segment->{$slot} = $this->cleanUserState($key, $stored);
		}

		// The value in this request
		$value = $this->input->get($request, null, 'raw');
		$clean = $value === null ? null : $this->cleanUserState($key, $value);

		if ($clean === $value)
		{
			return parent::getUserStateFromRequest($key, $request, $default, $type, $setUserState);
		}

		// Read the cleaned value, so that it cannot replace a good remembered one. The input may also serve a form
		// which is being saved, so it is put back afterwards.
		$this->input->set($request, $clean);

		try
		{
			return parent::getUserStateFromRequest($key, $request, $default, $type, $setUserState);
		}
		finally
		{
			$this->input->set($request, $value);
		}
	}

	/**
	 * Returns the value as it is when it is of the right kind, otherwise what is usable of it (possibly null).
	 */
	private function cleanUserState(string $key, mixed $value): mixed
	{
		return match ($key)
		{
			'group' => array_values(
				array_filter((array) $value, fn($x) => is_scalar($x) && ctype_digit((string) $x))
			),
			'action' => array_values(array_filter((array) $value, 'is_string')),
			'limit', 'limitstart' => is_scalar($value) && preg_match('/^\d{0,9}$/', (string) $value) ? $value : null,
			default => is_scalar($value) ? $value : null,
		};
	}
}
