<?php

declare(strict_types=1);

namespace App\Command;

use App\DeploymentMode;
use App\Entity\User;
use App\Security\TotpVault;
use Doctrine\ORM\EntityManagerInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'app:owner', description: 'Create the owner or rotate credentials from a private terminal')]
final class OwnerCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $em,
        private UserPasswordHasherInterface $hasher,
        private TotpAuthenticatorInterface $authenticator,
        private TotpVault $vault,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('reset-2fa', null, InputOption::VALUE_NONE, 'Replace authenticator and recovery codes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (DeploymentMode::SelfHosted !== DeploymentMode::fromEnvironment()) {
            $io->error('Owner provisioning is available only in self-hosted mode.');

            return Command::INVALID;
        }
        $user = $this->em->getRepository(User::class)->findOneBy(['isOwner' => true]);
        if (!$user && $this->em->getRepository(User::class)->count([]) > 0) {
            $io->error('Use a separate database for the self-hosted owner.');

            return Command::INVALID;
        }
        $enroll = !$user || $input->getOption('reset-2fa');
        if (!$user) {
            $email = strtolower(trim((string) $io->ask('Email')));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $io->error('Invalid email.');

                return Command::INVALID;
            }
            $user = new User(Uuid::v7()->toRfc4122(), $email);
        }
        $password = (string) $io->askHidden('New password (14–72 bytes)');
        if (strlen($password) < 14 || strlen($password) > 72 || $password !== $io->askHidden('Confirm password')) {
            $io->error('Passwords must match and meet the length requirement.');

            return Command::INVALID;
        }
        $user->changePassword($this->hasher->hashPassword($user, $password));
        if ($enroll) {
            $secret = $this->authenticator->generateSecret();
            $codes = array_map(static fn () => bin2hex(random_bytes(12)), range(1, 8));
            $user->enroll($this->vault->encrypt($secret), $codes);
        }
        $this->em->persist($user);
        $this->em->flush();
        if ($enroll) {
            $io->writeln(['Authenticator setup key (TOTP, SHA1, 6 digits, 30 seconds)', $secret, 'Store these one-time recovery codes offline:', ...$codes]);
        }
        $io->success('Owner credentials updated.');

        return Command::SUCCESS;
    }
}
