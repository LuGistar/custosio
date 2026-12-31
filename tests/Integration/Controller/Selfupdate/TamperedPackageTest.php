<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Selfupdate;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Tests\Integration\SelfupdateHarnessTrait;
use GuzzleHttp\Psr7\Response;

/**
 * Web interface: a package changed between the download and the install step is not extracted.
 */
class TamperedPackageTest extends AbstractSelfupdateTestCase
{
	use SelfupdateHarnessTrait;

	protected function setUp(): void
	{
		parent::setUp();

		$this->setUpSelfupdate();
	}

	protected function tearDown(): void
	{
		$this->tearDownSelfupdate();

		parent::tearDown();
	}

	public function testHandedOverFileChangedAfterTheDownloadIsNotInstalled(): void
	{
		$package = $this->zipBytes();
		$this->configureFeed();
		$this->queueFeed(hash('sha256', $package));
		$this->mock->append(new Response(200, [], $package));

		$model = $this->selfupdateModel();
		$this->container->segment->setFlash('selfupdate.localfile', $model->download());
		$this->requeueFeed();
		file_put_contents($this->staged, $this->zipBytes('tampered'));

		$redirect = $this->pendingRedirect($this->runSelfupdate('install', [], $model));

		$this->assertStringNotContainsString('task=postinstall', (string) $redirect['url']);
		$this->assertSame('error', $redirect['type']);
		$this->assertStringContainsString('checksum', (string) $redirect['message']);
		$this->assertNothingExtracted();
	}
}
