<?php

declare(strict_types=1);

namespace App\Hosted\Accounts;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:hosted:invite', description: 'Queue an email invitation for a hosted account')]
final readonly class InviteHostedAccountCommand
{
    public function __construct(private HostedAccounts $accounts)
    {
    }

    public function __invoke(#[Argument] string $email, SymfonyStyle $io): int
    {
        $address = HostedAccounts::email($email);
        if (null === $address) {
            $io->error('Enter a valid email address.');

            return Command::INVALID;
        }
        try {
            $this->accounts->invite($address);
        } catch (\DomainException $error) {
            $io->error($error->getMessage());

            return Command::INVALID;
        }
        $io->success('Invitation queued.');

        return Command::SUCCESS;
    }
}
