<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\Library\SelfUpdate;

use League\CommonMark\GithubFlavoredMarkdownConverter;

defined('AKEEBA') || die;

class VersionInformation
{
	/** `stable` or `beta` */
	public ?string $channel = null;

	public ?string $version = null;

	/** The minimum PHP version of this release */
	public ?string $phpMin = null;

	public ?string $upgradeFrom = null;

	/** @var array{mysql: string, mariadb: string}|null */
	public ?array $dbMin = null;

	public ?string $infoUrl = null;

	public ?string $downloadUrl = null;

	public ?string $releaseNotes = null;

	/** SHA-256 checksum of the update package, lower-case hex */
	public ?string $sha256 = null;

	/** Size of the update package in bytes */
	public ?int $size = null;

	public function getReleaseNotes(): ?string
	{
		if (empty($this->releaseNotes))
		{
			return null;
		}

		$converter = new GithubFlavoredMarkdownConverter([
			'html_input'         => 'strip',
			'allow_unsafe_links' => false,
		]);

		return $converter->convert($this->releaseNotes);
	}
}