<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Controller\Users;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application;
use Akeeba\Panopticon\Controller\Userconsent;
use Akeeba\Panopticon\Tests\Integration\Controller\AbstractControllerIntegrationTestCase;
use Awf\Application\ApplicationServiceProvider;

/**
 * With user registration enabled every new account is sent to the consent page before anything else.
 */
class ConsentPageTest extends AbstractControllerIntegrationTestCase
{
	public function testTheConsentPageRenders(): void
	{
		if (!($this->container->application instanceof Application))
		{
			unset($this->container['application']);
			$this->container['application'] = new ApplicationServiceProvider();
		}

		$user = $this->createUser();
		$this->loginAs((int) $user->getId());

		ob_start();

		try
		{
			$this->dispatch(Userconsent::class, 'default', ['view' => 'userconsent']);
		}
		finally
		{
			$html = (string) ob_get_clean();
		}

		$this->assertStringContainsString('view=userconsent', $html);
		$this->assertStringContainsString('task=agree', $html);
	}
}
