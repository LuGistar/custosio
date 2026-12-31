<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

/** @var \Akeeba\Panopticon\View\Main\Html $this */

defined('AKEEBA') || die;

if (!$this->showSiteUrlWarning)
{
	return;
}

?>
<div class="alert alert-warning" role="alert">
    <span class="fa fa-fw fa-triangle-exclamation" aria-hidden="true"></span>
    @lang('PANOPTICON_MAIN_LBL_NO_SITE_URL')
</div>
