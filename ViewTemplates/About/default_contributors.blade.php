<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

defined('AKEEBA') || die;

/** @var \Akeeba\Panopticon\View\About\Html $this */

?>

<h4 class="mt-3">@lang('PANOPTICON_ABOUT_LBL_CONTRIBUTORS')</h4>

<ul class="list-inline">
    @foreach(\Akeeba\Panopticon\Model\About::UPSTREAM_CONTRIBUTORS as $contributor)
    <li class="list-inline-item badge text-bg-secondary mb-2">{{{ $contributor }}}</li>
    @endforeach
</ul>

<p>
    @sprintf('PANOPTICON_ABOUT_LBL_VISIT_GITHUB', 'https://github.com/getpanopticon/panopticon/graphs/contributors')
</p>
