<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Exception\SiteConnection;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Exception\SiteConnectionException;
use GuzzleHttp\Exception\GuzzleException;

/**
 * A request which identifies us was redirected away from the address it was sent to, therefore it was not followed.
 *
 * The URL of the site has to be changed to the final one.
 */
class RedirectedToAnotherAddress extends SiteConnectionException implements GuzzleException
{

}
