<?php

declare(strict_types=1);

namespace App\Command;

use App\Portability\CollectionArchive;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:archive', description: 'Export to stdout or import from stdin')]
final class ArchiveCommand extends Command
{
    public function __construct(private CollectionArchive $archive)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::REQUIRED, 'export or import');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
        match ($input->getArgument('operation')) {
            'export' => $this->archive->export(static fn (string $chunk) => $output->write($chunk, false, OutputInterface::OUTPUT_RAW)),
            'import' => $this->archive->restore(stream_get_contents($stream ?? STDIN)),
            default => throw new \InvalidArgumentException('Use export or import.'),
        };

        return Command::SUCCESS;
    }
}
