<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

defined('AKEEBA') || die;

/** @var \Akeeba\Panopticon\View\Selfupdate\Html $this */
?>

@if ($this->tasksPaused)
    @include('Selfupdate/default_paused')
@endif

{{-- The error view already explains it when it is the reported error --}}
@if ($this->sodiumMissing && $this->updateInformation->error?->value !== 'sodium_missing')
    <div class="alert alert-warning" id="selfupdate-sodium">
        @lang('PANOPTICON_SELFUPDATE_ERR_NO_SODIUM')
    </div>
@endif

@if ($this->updateInformation->notConfigured)
    @include('Selfupdate/default_not_configured')
@elseif ($this->updateInformation->error !== null)
    @include('Selfupdate/default_error')
@elseif (!$this->hasUpdate)
    @include('Selfupdate/default_noupdate')
@elseif(defined('APATH_IN_DOCKER') && APATH_IN_DOCKER)
    @include('Selfupdate/default_docker')
@else
    @include('Selfupdate/default_update')
@endif

<p class="text-center text-body-secondary mt-3" id="selfupdate-channel">
    @sprintf('PANOPTICON_SELFUPDATE_LBL_CHANNEL', $this->escape($this->getLanguage()->text('PANOPTICON_SELFUPDATE_CHANNEL_' . strtoupper($this->effectiveChannel))))
</p>