<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

defined('AKEEBA') || die;

/** @var \Akeeba\Panopticon\View\Selfupdate\Html $this */

?>

<div class="mt-3 mb-5 mx-2 py-4 px-2 bg-info border-info rounded-3 text-center text-white">
	<div class="display-1">
		<span class="fa fa-file-zipper" aria-hidden="true"></span>
	</div>
	<h3 class="display-3">
		@sprintf('PANOPTICON_SELFUPDATE_LBL_UPDATE_HEAD', $this->escape($this->latestversion->version))
	</h3>
</div>

<div class="mt-5 mb-5 card border-danger">
	<div class="card-header bg-danger text-white fs-3 fw-bold">
		@lang('PANOPTICON_SELFUPDATE_LBL_DOCKER_HEAD')
	</div>

	<div class="card-body">
		<p>
			@lang('PANOPTICON_SELFUPDATE_LBL_DOCKER_BODY')
		</p>
	</div>
</div>

<div class="card card-body border-info bg-body-tertiary mb-5">
	<h4 class="card-title">
		<span class="fa fa-info-circle pe-1 text-info" aria-hidden="true"></span>
		@lang('PANOPTICON_APP_TITLE_SHORT') {{{ $this->latestversion->version }}}
	</h4>
	<p>
		@if ($this->latestversion->infoUrl)
		<a href="{{{ $this->latestversion->infoUrl }}}" target="_blank">@lang('PANOPTICON_SELFUPDATE_LBL_INFORMATION')</a>
		<span class="fa fa-external-link text-muted small" aria-hidden="true"></span>
		&bullet;
		@endif
		<a href="#releaseNotes"
		   data-bs-toggle="collapse" data-bs-target="#releaseNotes" aria-expanded="false"
		   aria-controls="releaseNotes"
		>
			@lang('PANOPTICON_SELFUPDATE_LBL_RELEASE_NOTES')
		</a>
	</p>
	<div id="releaseNotes" class="m-2 px-3 py-2 bg-body border border-info rounded-3 collapse">
		{{ $this->latestversion->getReleaseNotes() }}
	</div>
</div>