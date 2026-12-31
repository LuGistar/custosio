<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

/**
 * One competing login of SingleUseConcurrencyTest, in a process (and database connection) of its own.
 *
 * Usage: php claim-worker.php totp|backupcode <userId> <time step|backup code>
 */

declare(strict_types=1);

define('AKEEBA', 1);
define('AKEEBA_PANOPTICON_TEST', 1);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');

require __DIR__ . '/../../../../defines.php';
require APATH_ROOT . '/vendor/autoload.php';
require APATH_ROOT . '/version.php';

[, $type, $userId, $value] = $argv;

$container = \Akeeba\Panopticon\Factory::getContainer();
$container->appConfig->loadConfiguration();
\Akeeba\Panopticon\Application\BootstrapUtilities::setUpUserManager();
$container->db->connect();

echo "ready\n";

if ($type === 'totp')
{
	$register = new \Akeeba\Panopticon\Library\MultiFactorAuth\UsedTotpSteps($container);
	$accepted = $register->claim((int) $userId, 'JBSWY3DPEHPK3PXP', (int) $value);
}
else
{
	$accepted = $container->mvcFactory->makeTempModel('Backupcodes')
		->isBackupCode($value, $container->userManager->getUser((int) $userId));
}

echo $accepted ? "accepted\n" : "refused\n";
