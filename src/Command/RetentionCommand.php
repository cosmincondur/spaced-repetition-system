<?php

declare(strict_types=1);

namespace App\Command;

use App\DeploymentMode;
use App\Hosted\Accounts\AccountSettings;
use App\Hosted\Billing\BillingService;
use App\Hosted\Retention\AccountRetirement;
use App\Hosted\Retention\RetentionNotices;
use App\Hosted\Retention\RetentionSettings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:hosted-retention', description: 'Report or process hosted account retirement and inactivity notices')]
final class RetentionCommand extends Command
{
    public function __construct(
        private readonly AccountRetirement $retirement,
        private readonly AccountSettings $accounts,
        private readonly RetentionSettings $settings,
        private readonly RetentionNotices $notices,
        private readonly BillingService $billing,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Process notices, account closures and removals');
        $this->addOption('reapply-removals', null, InputOption::VALUE_NONE, 'Reapply the imported removal registry to a restored database');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $apply = $input->getOption('apply');
        if (DeploymentMode::Hosted !== DeploymentMode::fromEnvironment() || ($apply && !$this->settings->enabled())) {
            $output->writeln('<error>Account retirement requires hosted mode and must be explicitly enabled before applying changes.</error>');

            return Command::INVALID;
        }
        if ($input->getOption('reapply-removals')) {
            $count = $this->retirement->reapplyRemovals($apply);
            $output->writeln(sprintf($apply ? 'Reapplied %d removals.' : '%d removals to reapply.', $count));

            return Command::SUCCESS;
        }
        $policyStart = $this->settings->startedAt();
        $result = $this->retirement->sweep($apply, $policyStart);
        $errors = 0;
        if ($apply) {
            foreach ($this->retirement->pendingBilling() as $account) {
                try {
                    $this->billing->setCancelAtPeriodEnd($account['account_id'], true);
                    $this->billing->synchronize($account['customer_id']);
                    $this->retirement->confirmBilling($account['account_id']);
                } catch (\Exception) {
                    ++$errors;
                }
            }
            $transport = $this->accounts->transport();
            $errors += $this->notices->deliver($transport->send(...), $policyStart);
        }

        $output->writeln(sprintf(
            '%s: %d notices, %d accounts to disable, %d accounts awaiting billing, %d accounts eligible for removal, %d retryable errors.',
            $apply ? 'Processed' : 'Report',
            $result['queued'], $result['disabled'], $result['awaiting_billing'], $result['removed'], $errors,
        ));

        return $errors ? Command::FAILURE : Command::SUCCESS;
    }
}
