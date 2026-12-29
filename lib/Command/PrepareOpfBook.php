<?php
declare(strict_types=1);
namespace OCA\Library\Command;

use OCA\Library\Service\StandaloneOpfRetirement;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument,InputInterface};
use Symfony\Component\Console\Output\OutputInterface;

final class PrepareOpfBook extends Command {
    public function __construct(private StandaloneOpfRetirement $retirement) { parent::__construct(); }

    protected function configure(): void {
        $this->setName('library:opf:prepare-book')
            ->setDescription('Prepare a review of independently edited catalogue fields in one neighbouring publication')
            ->addArgument('owner',InputArgument::REQUIRED,'Shelf owner')
            ->addArgument('root',InputArgument::REQUIRED,'Embedded-only shelf ID')
            ->addArgument('path',InputArgument::REQUIRED,'Exact OPF path from the inventory')
            ->addArgument('item',InputArgument::REQUIRED,'Catalogue book ID from the inventory')
            ->addArgument('token',InputArgument::REQUIRED,'Token from library:opf:inventory --freeze-repairs');
    }

    protected function execute(InputInterface $input,OutputInterface $output): int {
        $run=$this->retirement->prepareBook((string)$input->getArgument('owner'),(int)$input->getArgument('root'),
            (string)$input->getArgument('path'),(int)$input->getArgument('item'),(string)$input->getArgument('token'));
        $output->writeln(json_encode(['run'=>$run],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }
}
