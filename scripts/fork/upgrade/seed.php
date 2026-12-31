<?php
/**
 * Creates the existing data of the old installation through its own models. Users, groups, tokens, schedules and mail
 * templates are created by run.sh with the old version's CLI commands.
 *
 *   php seed.php <installation directory> <facts.json>
 */
use Akeeba\Panopticon\Factory;
use Akeeba\Panopticon\Library\Queue\QueueItem;
use Akeeba\Panopticon\Library\Queue\QueueTypeEnum;
use Akeeba\Panopticon\Model\Reports;

const AKEEBA = 1;
const AKEEBA_CLI = 1;

[, $root, $factsFile] = $argv;
require $root . '/defines.php';
require APATH_ROOT . '/version.php';
require APATH_ROOT . '/includes/bootstrap.php';
Factory::getApplication();

$facts     = json_decode(file_get_contents($factsFile), true);
$container = Factory::getContainer();
$manager   = $container->userManager;
$db        = $container->db;
$userId    = function (string $name) use ($db): int {
	return (int) $db->setQuery('SELECT id FROM #__users WHERE username = ' . $db->quote($name))->loadResult();
};
$groupId   = function (string $title) use ($db): int {
	return (int) $db->setQuery('SELECT id FROM #__groups WHERE title = ' . $db->quote($title))->loadResult();
};

foreach (['weak' => ['Viewers'], 'strong' => ['Managers'], 'mfa' => ['Viewers']] as $name => $groups)
{
	$user = $manager->getUserByUsername($name);
	$user->getParameters()->set('usergroups', array_map($groupId, $groups));
	$manager->saveUser($user);
}

// Sites. "none" has no stored core update setting at all, "empty" an empty one, "explicit" a chosen one.
$sites = [
	'none'     => ['name' => "Ünïcode 😀 \"quoted\" \\ 'single' site", 'url' => 'https://none.invalid/api', 'group' => 'Viewers', 'update' => null, 'enabled' => 1],
	'empty'    => ['name' => 'Empty update setting', 'url' => 'https://empty.invalid/api', 'group' => 'Managers', 'update' => '', 'enabled' => 1],
	'explicit' => ['name' => 'Explicit update setting', 'url' => 'https://explicit.invalid/api', 'group' => 'Managers', 'update' => 'none', 'enabled' => 0],
	'redirect' => ['name' => 'Redirecting site', 'url' => 'http://127.0.0.1:8081/redir/api', 'group' => 'Managers', 'update' => 'email', 'enabled' => 1],
];

foreach ($sites as $key => $site)
{
	$config = [
		'cmsType' => 'joomla',
		'config'  => ['apiKey' => base64_encode('token-of-' . $key), 'groups' => [$groupId($site['group'])]],
		'notes'   => "line one\nline two 'x' \\0 ünï",
	];

	if ($site['update'] !== null)
	{
		$config['config']['core_update'] = ['install' => $site['update']];
	}

	$model = $container->mvcFactory->makeTempModel('Sites');
	$model->bind([
		'name'       => $site['name'],
		'url'        => $site['url'],
		'enabled'    => $site['enabled'],
		'config'     => json_encode($config),
		'created_by' => $userId('admin'),
		'created_on' => $container->dateFactory()->toSql(),
	])->check()->save();
	$facts['sites'][$key] = ['id' => (int) $model->getId(), 'name' => $site['name']];
}

// MFA (TOTP); the model also creates the backup codes
$secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
$container->mvcFactory->makeTempModel('Mfa')->save([
	'user_id' => $userId('mfa'), 'title' => 'Phone', 'method' => 'totp', 'default' => 1,
	'options' => json_encode(['totp_secret' => $secret]),
]);
$facts['totp'] = $secret;

// Reports and a queued e-mail, processed by the "sendmail" task
Reports::fromCoreUpdateFound($facts['sites']['none']['id'], '5.1.0', '5.2.0')->save();
Reports::fromExtensionUpdateFound($facts['sites']['empty']['id'], 'com_foo', 'Foo "ü"', '1.0', '1.1')->save();
$container->queueFactory->makeQueue(QueueTypeEnum::MAIL->name)->push(
	new QueueItem(
		(object) [
			'template'        => 'joomlaupdate_found',
			'email_variables' => ['SITE_NAME' => 'PNPTQUEUED', 'NEW_VERSION' => '5.2.0', 'OLD_VERSION' => '5.1.0'],
			'recipient_id'    => $userId('admin'),
		],
		QueueTypeEnum::MAIL->value,
		$facts['sites']['none']['id']
	),
	'now'
);

file_put_contents($factsFile, json_encode($facts, JSON_PRETTY_PRINT));
echo "seeded\n";
