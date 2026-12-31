<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

defined('AKEEBA') || die;

/**
 * @var \Akeeba\Panopticon\View\Sysconfig\Html $this
 */

$config = $this->container->appConfig;

/** @var \Akeeba\Panopticon\Model\Selfupdate $selfUpdate */
$selfUpdate     = $this->container->mvcFactory->makeTempModel('Selfupdate');
$defaultChannel = $selfUpdate->isPrerelease() ? 'BETA' : 'STABLE';
$language       = $this->getLanguage();

?>
<div class="card">
    <h3 class="card-header h4">@lang('PANOPTICON_SYSCONFIG_LBL_SUBHEAD_SELFUPDATE')</h3>
    <div class="card-body">
        {{--update_channel--}}
        <div class="row mb-3">
            <label for="update_channel" class="col-sm-3 col-form-label">
                @lang('PANOPTICON_SYSCONFIG_LBL_FIELD_UPDATE_CHANNEL')
            </label>
            <div class="col-sm-9">
                {{ $this->container->html->select->genericList(
                    data: [
                        '' => $language->sprintf('PANOPTICON_SYSCONFIG_OPT_UPDATE_CHANNEL_DEFAULT', $language->text('PANOPTICON_SELFUPDATE_CHANNEL_' . $defaultChannel)),
                        'off' => $language->text('PANOPTICON_SELFUPDATE_CHANNEL_OFF'),
                        'stable' => $language->text('PANOPTICON_SELFUPDATE_CHANNEL_STABLE'),
                        'beta' => $language->text('PANOPTICON_SELFUPDATE_CHANNEL_BETA'),
                    ],
                    name: 'options[update_channel]',
                    attribs: [
                        'class' => 'form-select',
                    ],
                    selected: $config->get('update_channel', ''),
                    idTag: 'update_channel'
                ) }}
                <div class="form-text">
                    @lang('PANOPTICON_SYSCONFIG_LBL_FIELD_UPDATE_CHANNEL_HELP')
                </div>
            </div>
        </div>

    </div>
</div>
