<?php
/**
 * A custom user_code plugin with its own site configuration field. It declares the field (onSiteConfigKeys, new since
 * the fork) only when the marker file "declare" exists, so both states can be tested.
 */

namespace Akeeba\Panopticon\Plugin\Pnptnote;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Plugin\PanopticonPlugin;

class Plugin extends PanopticonPlugin
{
	protected string $name = 'pnptnote';

	public function onSiteConfigKeys(): array
	{
		return is_file(__DIR__ . '/declare') ? ['pnpt.note' => 'string'] : [];
	}
}
