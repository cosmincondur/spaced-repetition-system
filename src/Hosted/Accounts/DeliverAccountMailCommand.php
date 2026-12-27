<?php

declare(strict_types=1);

namespace App\Hosted\Accounts;

use App\DeploymentMode;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Mailer\Mailer;

#[AsCommand(name: 'app:hosted-mail:deliver', description: 'Deliver queued hosted account email and retry temporary failures')]
final readonly class DeliverAccountMailCommand
{
    public function __construct(private AccountSettings $settings, private AccountMail $mail)
    {
    }

    public function __invoke(): int
    {
        if (DeploymentMode::Hosted !== DeploymentMode::fromEnvironment()) {
            return Command::INVALID;
        }
        $this->mail->removeExpired();
        if ('closed' === $this->settings->registration() && !$this->settings->recovery()) {
            return Command::SUCCESS;
        }
        $mailer = new Mailer($this->settings->transport());
        for ($count = 0; $count < 25 && $this->mail->deliverNext($mailer); ++$count) {
        }

        return Command::SUCCESS;
    }
}
