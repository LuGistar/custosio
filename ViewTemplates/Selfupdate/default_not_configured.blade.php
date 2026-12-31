<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

defined('AKEEBA') || die;

/** @var \Akeeba\Panopticon\View\Selfupdate\Html $this */
?>
<div class="mt-3 mb-5 mx-2 py-4 px-2 bg-secondary border-secondary rounded-3 text-center text-white"
     id="selfupdate-not-configured">
    <div class="display-1">
        <span class="fa fa-circle-info" aria-hidden="true"></span>
    </div>
    <h3 class="display-3">
        @lang($this->updateInformation->disabled ? 'PANOPTICON_SELFUPDATE_LBL_DISABLED_HEAD' : 'PANOPTICON_SELFUPDATE_LBL_NOT_CONFIGURED_HEAD')
    </h3>
</div>

<p class="text-center fs-5">
    @lang($this->updateInformation->disabled ? 'PANOPTICON_SELFUPDATE_LBL_DISABLED_BODY' : 'PANOPTICON_SELFUPDATE_LBL_NOT_CONFIGURED_BODY')
</p>
<p class="text-center fs-5">
    @lang('PANOPTICON_APP_TITLE') {{{ AKEEBA_PANOPTICON_VERSION }}}
</p>

<div class="mt-5 mb-3 d-flex flex-row justify-content-center">
    <a class="btn btn-sm btn-outline-warning" role="button"
       href="@route(sprintf('index.php?view=selfupdate&task=postinstall&%s=1', $this->getContainer()->session->getCsrfToken()->getValue()))">
        <span class="fa fa-fw fa-code" aria-hidden="true"></span>
        @lang('PANOPTICON_SELFUPDATE_BTN_RUN_POSTUPGRADE')
    </a>
</div>
