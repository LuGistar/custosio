<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Model;

defined('AKEEBA') || die;

use Awf\Mvc\Model;

/**
 * About Page Model
 *
 * @since  1.0.0
 */
class About extends Model
{
	/**
	 * Contributors of Akeeba Panopticon, the project this fork is based on: authors and co-authors in its Git history up
	 * to version 2.6.0 (commit bfd551be), without automated accounts. A fixed list, so that the About page asks nobody.
	 */
	public const UPSTREAM_CONTRIBUTORS = [
		'Nicholas K. Dionysopoulos',
		'Brian Teeman',
		'Gerd Seyfarth',
		'Johan Peters',
		'Alain Rihs',
		'Fabio Zignale',
		'Anders Johansson',
		'Martin511',
		'Richard Dvořák',
		'Mehmet Taş',
		'Philippe Frich',
		'Alejandro',
		'Carlos (carcam)',
		'Davide Tampellini',
		'Martina Scholz',
		'barredespace',
		'conseilgouz',
		'n3t',
		'Christian Heel',
		'Eduardo Anaya Lopez',
		'Lionel Nicolai',
		'Luca Racchetti',
		'Niclas P',
		'Vio Cassel',
		'Wim de Ruijter',
		'komir',
	];

	/**
	 * Get the information from the npm package-lock.json file.
	 *
	 * Reads the contents of the package-lock.json file and returns it as an associative array.
	 *
	 * @return  array  The contents of the package-lock.json file as an associative array.
	 * @since   1.0.6
	 */
	public function getNPMInformation(): array
	{
		$filePath = $this->container->basePath . '/vendor/composer/package-lock.json';

		if (!is_readable($filePath) || !is_file($filePath))
		{
			return [];
		}

		$contents = @file_get_contents($filePath);

		if (!$contents)
		{
			return [];
		}

		$return = json_decode($contents, true);

		if (!is_array($return))
		{
			return [];
		}

		return $return;
	}

	/**
	 * Get the list of Composer dependencies.
	 *
	 * Retrieves all the installed dependencies using Composer's InstalledVersions class and returns an array of version numbers.
	 *
	 * @return  array  An array of dependency version numbers.
	 * @since   1.0.6
	 */
	public function getDependencies(): array
	{
		$dependencies = [];

		foreach (\Composer\InstalledVersions::getAllRawData() as $item)
		{
			$dependencies = array_merge($dependencies, $item['versions']);
		}

		ksort($dependencies);

		return $dependencies;
	}
}