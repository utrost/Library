<?php
declare(strict_types=1);
namespace OCA\Library\Command;

use OCA\Library\Service\StandaloneOpfRetirement;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument,InputInterface};
use Symfony\Component\Console\Output\OutputInterface;

final class RetireStandaloneOpf extends Command {
    public function __construct(private StandaloneOpfRetirement $retirement) { parent::__construct(); }

    protected function configure(): void {
        $this->setName('library:opf:retire-standalone')
            ->setDescription('Move one verified standalone external OPF to Nextcloud trash and retire its catalogue entry')
            ->addArgument('owner',InputArgument::REQUIRED,'Shelf owner')
            ->addArgument('root',InputArgument::REQUIRED,'Enabled embedded-only shelf ID')
            ->addArgument('path',InputArgument::REQUIRED,'Exact path from the inventory')
            ->addArgument('token',InputArgument::REQUIRED,'Token from library:opf:inventory --freeze-standalone');
    }

    protected function execute(InputInterface $input,OutputInterface $output): int {
        $record=$this->retirement->apply((string)$input->getArgument('owner'),(int)$input->getArgument('root'),
            (string)$input->getArgument('path'),(string)$input->getArgument('token'));
        $output->writeln(json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }
}
