<?php
/** Puts the connected site (added with "site:add") into the Managers group. php assign.php <dir> <facts.json> */
use Akeeba\Panopticon\Factory;

const AKEEBA = 1;
const AKEEBA_CLI = 1;

[, $root, $factsFile] = $argv;
require $root . '/defines.php';
require APATH_ROOT . '/version.php';
require APATH_ROOT . '/includes/bootstrap.php';
Factory::getApplication();

$facts = json_decode(file_get_contents($factsFile), true);
$db    = Factory::getContainer()->db;
$group = (int) $db->setQuery('SELECT id FROM #__groups WHERE title = ' . $db->quote('Managers'))->loadResult();
$model = Factory::getContainer()->mvcFactory->makeTempModel('Sites')->findOrFail($facts['sites']['connected']['id']);
$config = $model->getConfig();
$config->set('config.groups', [$group]);
$model->setFieldValue('config', $config->toString('JSON'));
$model->save();
