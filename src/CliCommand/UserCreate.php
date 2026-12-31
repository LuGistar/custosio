<?php
/**
 * @package   panopticon
 * @copyright Copyright (c)2023-2026 Nicholas K. Dionysopoulos / Akeeba Ltd
 * @license   https://www.gnu.org/licenses/agpl-3.0.txt GNU Affero General Public License, version 3 or later
 */

namespace Akeeba\Panopticon\CliCommand;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Application\UserAuthenticationPassword;
use Akeeba\Panopticon\Application\UserPrivileges;
use Akeeba\Panopticon\CliCommand\Attribute\ConfigAssertion;
use Akeeba\Panopticon\CliCommand\Trait\PasswordStrengthTrait;
use Akeeba\Panopticon\Factory;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
	name: 'user:create',
	description: 'Creates or overwrites a Super User',
	hidden: false,
)]
#[ConfigAssertion(true)]
class UserCreate extends AbstractCommand
{
	use PasswordStrengthTrait;

	protected function interact(InputInterface $input, OutputInterface $output)
	{
		$username = $input->getOption('username');

		if (empty($username))
		{
			$username = $this->ioStyle->ask(
				'Please enter the username',
				null,
				function ($value) {
					if (empty($value) || preg_match('#^[a-zA-Z0-9_\-.\$!@\#%^&*()\[\]{}:;\"\',/<>?|\\\\]{1,255}$#i', $value) <= 0)
					{
						throw new RuntimeException('The username must be 1 to 255 characters long and consist of a-z, A-Z, 0-9 and the characters !@#$%^&*()_+[]{};:\'"\\|,<.>/?');
					}

					return $value;
				}
			);

			$input->setOption('username', $username);
		}

		$password = $input->getOption('password');

		if (empty($password))
		{
			$pass1 = $this->ioStyle->askHidden(
				'Please enter the password (12+ characters)',
				fn(?string $value): string => $this->validatePromptedPassword($value)
			);

			// Just using the validator is enough to guarantee that the passwords match
			$pass2 = $this->ioStyle->askHidden(
				'Please repeat the password',
				function ($value) use ($pass1) {
					if ($value !== $pass1)
					{
						throw new RuntimeException('The passwords must match');
					}

					return $value;
				}
			);

			$input->setOption('password', $pass1);
		}

		$email = $input->getOption('email');

		if (empty($email))
		{
			$email = $this->ioStyle->ask(
				'Please enter the email address',
				null,
				function ($value) {
					if (empty($value))
					{
						throw new RuntimeException('The email address cannot be empty.');
					}

					if (!filter_var($value, FILTER_VALIDATE_EMAIL))
					{
						throw new RuntimeException('Invalid email address.');
					}

					return $value;
				}
			);

			$input->setOption('email', $email);
		}
	}


	protected function execute(InputInterface $input, OutputInterface $output): int
	{
		$username  = $input->getOption('username');
		$password  = $input->getOption('password');
		$email     = $input->getOption('email');
		$name      = $input->getOption('name') ?? $username;
		$overwrite = (bool) $input->getOption('overwrite') ?? false;

		$container = Factory::getContainer();
		$manager   = $container->userManager;

		$manager->registerPrivilegePlugin('panopticon', UserPrivileges::class);
		$manager->registerAuthenticationPlugin('password', UserAuthenticationPassword::class);

		// Used by the Docker entrypoint: a restart of an existing installation must not need the admin password.
		if ($input->getOption('if-no-superuser') && $this->hasSuperUser())
		{
			$this->ioStyle->info('A Super User already exists. No user was created or modified.');

			return Command::SUCCESS;
		}

		if (empty($username) || empty($email))
		{
			$this->ioStyle->error('The username and email address cannot be empty.');

			return Command::FAILURE;
		}

		$user = $manager->getUserByUsername($username);

		if (!empty($user) && !$overwrite)
		{
			$this->ioStyle->error(
				sprintf('User %s already exists.', $username)
			);

			return Command::FAILURE;
		}
		elseif (!empty($user))
		{
			$this->ioStyle->warning(
				sprintf('Modifying existing user %s.', $username)
			);
		}
		else
		{
			$this->ioStyle->info(
				sprintf('Creating new user %s.', $username)
			);
		}

		$passwordError = $this->getPasswordStrengthError((string) $password);

		if ($passwordError !== null)
		{
			$this->ioStyle->error(
				[
					sprintf('Could not set the password of user %s.', $username),
					$passwordError,
				]
			);

			return Command::FAILURE;
		}

		$user = $user ?: $manager->getUser(0);

		$data = [
			'username' => $username,
			'name'     => $name,
			'email'    => $email,
		];

		$user->bind($data);

		try
		{
			$user->setPassword($password);
		}
		catch (\Exception $e)
		{
			$this->ioStyle->error(
				[
					sprintf('Could not set the password of user %s.', $username),
					$e->getMessage(),
				]
			);

			return Command::FAILURE;
		}

		$user->setPrivilege('panopticon.super', true);

		try
		{
			$manager->saveUser($user);
		}
		catch (\Exception $e)
		{
			$this->ioStyle->error(
				[
					sprintf('Could not save user %s.', $username),
					$e->getMessage(),
				]
			);

			return Command::FAILURE;
		}

		$this->ioStyle->success(
			sprintf('Successfully saved user %s.', $username)
		);

		return Command::SUCCESS;
	}

	protected function configure()
	{
		$this
			->addOption('username', null, InputOption::VALUE_REQUIRED, 'Username')
			->addOption('password', null, InputOption::VALUE_REQUIRED, 'Password')
			->addOption('email', null, InputOption::VALUE_REQUIRED, 'Email address')
			->addOption('name', null, InputOption::VALUE_OPTIONAL, 'Full name')
			->addOption('overwrite', null, InputOption::VALUE_NEGATABLE, 'Overwrite an existing user?', false)
			->addOption('if-no-superuser', null, InputOption::VALUE_NONE, 'Do nothing if a Super User already exists');
	}

	/**
	 * Database errors are deliberately not caught: they must not be mistaken for "there is no Super User".
	 */
	private function hasSuperUser(): bool
	{
		$container = Factory::getContainer();
		$db        = $container->db;
		$query     = $db->getQuery(true);
		$query->select('COUNT(*)')
			->from($db->quoteName('#__users'))
			->where($container->accessPolicy->superuserCondition());

		return (int) $db->setQuery($query)->loadResult() > 0;
	}
}