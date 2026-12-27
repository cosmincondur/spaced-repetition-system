<?php

declare(strict_types=1);

namespace App\Hosted\Billing;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:billing:work', description: 'Process Stripe events and reconcile managed subscriptions')]
final class BillingWorkerCommand extends Command
{
    public function __construct(private readonly BillingInbox $inbox, private readonly BillingConfig $config)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum events per run', '20')
            ->addOption('reconcile', null, InputOption::VALUE_NONE, 'Refresh all mapped customers from Stripe')
            ->addOption('replay', null, InputOption::VALUE_REQUIRED, 'Reset the retry count for an unprocessed event');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->config->enabled()) {
            $output->writeln('Managed billing is closed.');

            return Command::FAILURE;
        }
        $this->config->check();
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if (false === $limit) {
            $output->writeln('Choose an event limit from 1 to 100.');

            return Command::INVALID;
        }
        $event = $input->getOption('replay');
        if (null !== $event && !$this->inbox->replay($event)) {
            $output->writeln('No matching unprocessed event was found.');

            return Command::FAILURE;
        }
        $processed = 0;
        while ($processed < $limit && $this->inbox->processOne()) {
            ++$processed;
        }
        $failures = $input->getOption('reconcile') ? $this->inbox->reconcile() : 0;
        $purged = $this->inbox->purgeProcessed();
        $output->writeln(sprintf('Attempted %d events. Removed %d processed records. Reconciliation failures: %d.', $processed, $purged, $failures));

        return $failures > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
