<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

declare(strict_types=1);

namespace Akeeba\Panopticon\Tests\Integration\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Model\Mailtemplates;
use Akeeba\Panopticon\Model\Users;
use Akeeba\Panopticon\Task\SendMail;
use Akeeba\Panopticon\Tests\AbstractIntegrationTestCase;
use ArrayObject;
use Awf\Registry\Registry;

/**
 * The expiry notice of a registration, and the mail types which can be edited.
 */
class AccountMailTypesTest extends AbstractIntegrationTestCase
{
	private array $originals = [];

	protected function tearDown(): void
	{
		foreach ($this->originals as $key => $value)
		{
			if ($key === 'queueFactory' || $key === 'mailer')
			{
				unset($this->container[$key]);
				$this->container[$key] = $value;
				continue;
			}

			$this->container->appConfig->set($key, $value);
		}

		parent::tearDown();
	}

	public function testEverySeededMailTypeCanBeEdited(): void
	{
		preg_match_all(
			'/Install mail template: ([a-z_]+)/', file_get_contents(APATH_ROOT . '/src/schema/mysql.xml'), $matches
		);
		$options = Mailtemplates::getMailTypeOptions();

		$this->assertContains('wordpressupdate_found', $matches[1]);

		foreach (array_unique($matches[1]) as $type)
		{
			$this->assertArrayHasKey($type, $options);
			$this->assertNotSame($options[$type], $this->container->language->text($options[$type]), $type);
		}
	}

	public function testTheExpiryNoticeReachesTheRemovedAccount(): void
	{
		$user = $this->createUser(
			[
				'parameters' => [
					'block'                => true, 'registration.created' => time() - 100 * 86400,
					'registration.type'    => 'self',
				],
			]
		);

		$items = new ArrayObject();
		$sent  = new ArrayObject();
		$this->originals = [
			'queueFactory'    => $this->container->queueFactory,
			'mailer'          => $this->container->mailer,
			'immediate_email' => $this->container->appConfig->get('immediate_email'),
		];
		$this->container->appConfig->set('immediate_email', false);

		unset($this->container['queueFactory'], $this->container['mailer']);
		$this->container['queueFactory'] = new class ($items) {
			public function __construct(private ArrayObject $items) {}

			public function makeQueue(string $type): object
			{
				return new class ($this->items, $type) {
					public function __construct(private ArrayObject $items, private string $type) {}

					public function push(object $item, mixed $time = null): void
					{
						if (strtolower($this->type) === 'mail')
						{
							$this->items[] = $item;
						}
					}

					public function pop(): ?object
					{
						$all = $this->items->getArrayCopy();
						$item = array_shift($all);
						$this->items->exchangeArray($all);

						return $item;
					}
				};
			}
		};
		$this->container['mailer'] = new class ($sent) {
			public string $Body = 'x';

			public bool $SMTPKeepAlive = false;

			private array $to = [];

			public function __construct(private ArrayObject $sent) {}

			public function initialiseWithTemplate(string $type, string $language = 'en-GB', array $vars = []): void {}

			public function clearAllRecipients(): void { $this->to = []; }

			public function addRecipient(string $email, string $name = ''): void { $this->to[] = $email; }

			public function addBCC(string $email, string $name = ''): void { $this->to[] = $email; }

			public function Send(): bool
			{
				$this->sent[] = $this->to;

				return true;
			}

			public function smtpClose(): void {}
		};

		/** @var Users $model */
		$model = $this->container->mvcFactory->makeTempModel('Users');
		$this->assertSame(1, $model->cleanupStaleRegistrations());
		$this->assertNull($this->container->userManager->getUser($user->getId()));

		(new SendMail($this->container))((object) [], new Registry());

		$this->assertSame([[$user->getEmail()]], $sent->getArrayCopy());
	}
}
