<?php
declare(strict_types=1);
namespace OCA\Library\Command;

use OCA\Library\Service\StandaloneOpfRetirement;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument,InputInterface};
use Symfony\Component\Console\Output\OutputInterface;

final class RetireVerifiedOpf extends Command {
    public function __construct(private StandaloneOpfRetirement $retirement) { parent::__construct(); }

    protected function configure(): void {
        $this->setName('library:opf:retire-verified')
            ->setDescription('Move an external OPF to trash after verifying the affected book files and catalogue revisions')
            ->addArgument('owner',InputArgument::REQUIRED,'Shelf owner')
            ->addArgument('root',InputArgument::REQUIRED,'Embedded-only shelf ID')
            ->addArgument('path',InputArgument::REQUIRED,'Exact OPF path from the inventory')
            ->addArgument('token',InputArgument::REQUIRED,'Token from library:opf:inventory --freeze-verified');
    }

    protected function execute(InputInterface $input,OutputInterface $output): int {
        $receipt=$this->retirement->apply((string)$input->getArgument('owner'),(int)$input->getArgument('root'),
            (string)$input->getArgument('path'),(string)$input->getArgument('token'),true);
        $output->writeln(json_encode($receipt,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }
}
