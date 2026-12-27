<?php

declare(strict_types=1);

namespace App\Console;

use App\Core\Auth\Application\BootstrapSuperadmin;
use App\Core\Auth\Application\PasswordPolicy;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Question\Question;

#[AsCommand(
    name: 'core:bootstrap-superadmin',
    description: 'Creates the first active Core super administrator.',
)]
final class BootstrapSuperadminCommand extends Command
{
    public function __construct(private readonly BootstrapSuperadmin $bootstrap)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Verified primary email address')
            ->addOption('given-name', null, InputOption::VALUE_REQUIRED, 'Person given name')
            ->addOption('family-name', null, InputOption::VALUE_REQUIRED, 'Person family name')
            ->addOption('locale', null, InputOption::VALUE_REQUIRED, 'BCP 47 locale', 'ru-RU')
            ->addOption('timezone', null, InputOption::VALUE_REQUIRED, 'IANA timezone', 'UTC');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $email = $this->requiredOption($input, 'email');
        $givenName = $this->requiredOption($input, 'given-name');
        $familyName = $this->requiredOption($input, 'family-name');
        if ($email === null || $givenName === null || $familyName === null) {
            $output->writeln('<error>Options --email, --given-name and --family-name are required.</error>');
            return Command::INVALID;
        }

        $password = getenv('CORE_BOOTSTRAP_PASSWORD');
        if (!is_string($password) || $password === '') {
            if (!$input->isInteractive()) {
                $output->writeln('<error>CORE_BOOTSTRAP_PASSWORD is required in non-interactive mode.</error>');
                return Command::INVALID;
            }
            $question = (new Question('Password: '))->setHidden(true)->setHiddenFallback(false);
            $helper = $this->getHelper('question');
            if (!$helper instanceof QuestionHelper) {
                throw new \RuntimeException('Console question helper is unavailable.');
            }
            $answer = $helper->ask($input, $output, $question);
            $password = is_string($answer) ? $answer : '';
        }

        try {
            $accountId = $this->bootstrap->execute(
                $email,
                $givenName,
                $familyName,
                $this->requiredOption($input, 'locale') ?? 'ru-RU',
                $this->requiredOption($input, 'timezone') ?? 'UTC',
                $password,
            );
        } catch (\LengthException) {
            $output->writeln(sprintf(
                '<error>Password must contain between %d and %d characters.</error>',
                PasswordPolicy::MIN_LENGTH,
                PasswordPolicy::MAX_LENGTH,
            ));
            return Command::INVALID;
        } catch (\InvalidArgumentException) {
            $output->writeln('<error>Email, locale, or timezone is invalid.</error>');
            return Command::INVALID;
        } catch (\DomainException $exception) {
            $output->writeln('<error>' . $exception->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $output->writeln(sprintf('<info>Super administrator created: %s</info>', $accountId));
        return Command::SUCCESS;
    }

    private function requiredOption(InputInterface $input, string $name): ?string
    {
        $value = $input->getOption($name);
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
