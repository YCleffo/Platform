<?php

declare(strict_types=1);

namespace App\Chat\Console;

use App\Api\Shared\Uuid;
use App\Chat\Application\DeletedMessageCleanup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'chat:deleted-texts', description: 'Count remaining copies of messages deleted for everyone.')]
final class DeletedTextsCommand extends Command
{
    public function __construct(private readonly DeletedMessageCleanup $cleanup)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('organization', null, InputOption::VALUE_REQUIRED, 'Organization UUID');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum messages to clean (1–1000)', '100');
        $this->addOption('execute', null, InputOption::VALUE_NONE, 'Clean eligible copies after explicit approval');
        $this->addOption('confirm', null, InputOption::VALUE_REQUIRED, 'Repeat the organization UUID to confirm cleanup');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $org = $input->getOption('organization');
        $limit = $input->getOption('limit');
        $execute = $input->getOption('execute') === true;
        if (!is_string($org) || !Uuid::isValid($org) || !is_string($limit)
            || preg_match('/\A[1-9][0-9]{0,3}\z/', $limit) !== 1 || (int) $limit > 1000
            || $input->getOption('confirm') !== ($execute ? $org : null)) {
            $output->writeln('Check organization, limit and execution confirmation.');
            return Command::INVALID;
        }
        try {
            $counts = $this->cleanup->run($org, (int) $limit, $execute);
        } catch (\Throwable) {
            $output->writeln('Inspection interrupted. Recount before retrying.');
            return Command::FAILURE;
        }
        foreach ($counts as $key => $count) {
            $output->writeln($key . ': ' . $count);
        }
        return Command::SUCCESS;
    }
}
