<?php
declare(strict_types=1);
namespace OCA\Library\Command;

use OCA\Library\Service\ManagedShelfSync;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument,InputInterface,InputOption};
use Symfony\Component\Console\Output\OutputInterface;

final class MigrateOpfShelf extends Command {
    public function __construct(private ManagedShelfSync $sync) { parent::__construct(); }

    protected function configure(): void {
        $this->setName('library:opf:migrate-shelf')
            ->setDescription('Use embedded book metadata while preserving existing shelf write permissions')
            ->addArgument('owner',InputArgument::REQUIRED,'Shelf owner')
            ->addArgument('root',InputArgument::REQUIRED,'Shelf ID')
            ->addOption('apply',null,InputOption::VALUE_NONE,'Apply the displayed migration');
    }

    protected function execute(InputInterface $input,OutputInterface $output): int {
        $result=$this->sync->migrateEmbedded((string)$input->getArgument('owner'),(int)$input->getArgument('root'),(bool)$input->getOption('apply'));
        $output->writeln(json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
        return isset($result['blocked']) ? Command::FAILURE : Command::SUCCESS;
    }
}
