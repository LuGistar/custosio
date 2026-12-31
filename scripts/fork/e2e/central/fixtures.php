<?php
/*
 * Lab content, written into the shared volume.
 *   fixtures.php plugin VERSION...        build the test plugin packages
 *   fixtures.php feed VERSION             publish VERSION in the test plugin's update feed
 *   fixtures.php sums FULL_ZIP VERSION    checksum list of a Joomla package, as described in docs/fork/23_CHECKSUMS.md
 */
PHP_SAPI === 'cli' || exit(1);
$www     = '/srv/www';
$element = 'pnpte2e';
$base    = "https://feeds.lab/$element";
$dir     = "$www/feeds.lab/$element";
@mkdir($dir, 0755, true);

switch ($argv[1])
{
	case 'plugin':
		foreach (array_slice($argv, 2) as $version)
		{
			$zip = new ZipArchive();
			$zip->open("$dir/$element-$version.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE);
			$zip->addFromString("$element.xml", '<?xml version="1.0"?><extension type="plugin" group="system" method="upgrade">'
				. "<name>plg_system_$element</name><version>$version</version>"
				. "<files><filename plugin=\"$element\">$element.php</filename></files>"
				. "<updateservers><server type=\"extension\">$base/update.xml</server></updateservers></extension>");
			$zip->addFromString("$element.php", "<?php defined('_JEXEC') || die;");
			$zip->close();
		}
		break;

	case 'feed':
		$version = $argv[2];
		file_put_contents("$dir/update.xml", "<?xml version=\"1.0\"?><updates><update><name>$element</name>"
			. "<element>$element</element><type>plugin</type><folder>system</folder><client>site</client>"
			. "<version>$version</version><downloads><downloadurl type=\"full\" format=\"zip\">$base/$element-$version.zip"
			. '</downloadurl></downloads><tags><tag>stable</tag></tags><targetplatform name="joomla" version="[456]\..*"/>'
			. '</update></updates>');
		break;

	case 'sums':
		$zip = new ZipArchive();
		$zip->open($argv[2]) === true || exit(1);
		$list = [];

		for ($i = 0; $i < $zip->numFiles; $i++)
		{
			$path = $zip->getNameIndex($i);

			if (str_ends_with($path, '/') || preg_match('#^(installation/|images/|administrator/logs/)|^robots\.txt\.dist$#', $path))
			{
				continue;
			}

			$list[$path] = hash('sha256', preg_replace('#[\n\r\t\s\v]+#ms', ' ', $zip->getFromIndex($i)));
		}

		@mkdir("$www/sums.lab/joomla/{$argv[3]}", 0755, true);
		file_put_contents("$www/sums.lab/joomla/{$argv[3]}/sha256_squash.json.gz", gzencode(json_encode((object) $list), 9));
		echo count($list), " files listed\n";
		break;
}
