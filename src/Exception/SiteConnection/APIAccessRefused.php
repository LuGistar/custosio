<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Exception\SiteConnection;

defined('AKEEBA') || die;

/**
 * HTTP 401 without an authentication challenge and without an answer of the CMS: who refused, and why, is unknown.
 */
class APIAccessRefused extends \Akeeba\Panopticon\Exception\SiteConnectionException
{

}
