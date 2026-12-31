<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Exception\SiteConnection;

defined('AKEEBA') || die;

/**
 * The address answered "not found", but not the way a Joomla API application does.
 */
class APIEndpointNotFound extends \Akeeba\Panopticon\Exception\SiteConnectionException
{

}
