<?php
/** Queues one e-mail to the admin, so that task:run sends it. php mail.php <dir> <facts.json> [site name] */
use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Library\Queue\QueueItem;
use Akeeba\Panopticon\Library\Queue\QueueTypeEnum;

const AKEEBA = 1;
const AKEEBA_CLI = 1;

[, $root, $factsFile] = $argv;
$marker             = $argv[3] ?? 'PNPTFROM';
require $root . '/defines.php';
require APATH_ROOT . '/version.php';
require APATH_ROOT . '/includes/bootstrap.php';
Factory::getApplication();

$facts     = json_decode(file_get_contents($factsFile), true);
$container = Factory::getContainer();
$db        = $container->db;
$admin     = (int) $db->setQuery('SELECT id FROM #__users WHERE username = ' . $db->quote('admin'))->loadResult();
$container->queueFactory->makeQueue(QueueTypeEnum::MAIL->name)->push(
	new QueueItem(
		(object) [
			'template'        => 'joomlaupdate_found',
			'email_variables' => ['SITE_NAME' => $marker, 'NEW_VERSION' => '5.2.0', 'OLD_VERSION' => '5.1.0'],
			'recipient_id'    => $admin,
		],
		QueueTypeEnum::MAIL->value,
		$facts['sites']['none']['id']
	),
	'now'
);
