<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Unit\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Model\About;
use Akeeba\Panopticon\Tests\AbstractUnitTestCase;

/** The About page keeps naming the contributors of the original project, without asking it at run time. */
class AboutTest extends AbstractUnitTestCase
{
	public function testUpstreamContributorsAreListedWithoutAskingTheOriginalProject(): void
	{
		$this->assertContains('Nicholas K. Dionysopoulos', About::UPSTREAM_CONTRIBUTORS);
		$this->assertContains('Brian Teeman', About::UPSTREAM_CONTRIBUTORS);
		$this->assertSame(About::UPSTREAM_CONTRIBUTORS, array_unique(About::UPSTREAM_CONTRIBUTORS));

		$source = file_get_contents((new \ReflectionClass(About::class))->getFileName());

		$this->assertStringNotContainsString('api.github.com', $source);
		$this->assertStringNotContainsString('httpFactory', $source);
	}
}
