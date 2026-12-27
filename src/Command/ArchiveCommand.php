<?php

declare(strict_types=1);

namespace App\Command;

use App\DeploymentMode;
use App\Portability\CollectionArchive;
use App\Security\CollectionScope;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:archive', description: 'Export to stdout or import from stdin')]
final class ArchiveCommand extends Command
{
    public function __construct(private CollectionArchive $archive, private CollectionScope $scope)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::REQUIRED, 'export or import');
        $this->addOption('account', null, InputOption::VALUE_REQUIRED, 'Account UUID (required in hosted mode)');
        $this->addOption('without-images', null, InputOption::VALUE_NONE, 'Import an archive without its images');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $account = $input->getOption('account');
        if (null === $account && DeploymentMode::Hosted === DeploymentMode::fromEnvironment()) {
            throw new \InvalidArgumentException('Supply --account in hosted mode.');
        }
        $accountId = $this->scope->resolve($account) ?? throw new \DomainException('Collection account not found.');
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
        match ($input->getArgument('operation')) {
            'export' => $this->archive->export(static fn (string $chunk) => $output->write($chunk, false, OutputInterface::OUTPUT_RAW), $accountId),
            'import' => $this->scope->run($accountId, fn () => $this->archive->restore(stream_get_contents($stream ?? STDIN), $input->getOption('without-images'))),
            default => throw new \InvalidArgumentException('Use export or import.'),
        };

        return Command::SUCCESS;
    }
}
