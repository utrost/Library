<?php
declare(strict_types=1);

namespace OCA\Library\Command;

use OCA\Library\Service\RootService;
use OCP\Files\{File,Folder,IRootFolder,NotFoundException,NotPermittedException,StorageNotAvailableException};
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputArgument,InputInterface,InputOption};
use Symfony\Component\Console\Output\OutputInterface;

final class InventoryOpfs extends Command {
    public function __construct(private RootService $roots, private IRootFolder $files) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('library:opf:inventory')
            ->setDescription('List external OPFs and neighbouring publications on enabled shelves as JSON lines')
            ->addArgument('owner', InputArgument::REQUIRED, 'Shelf owner')
            ->addOption('freeze-repairs',null,InputOption::VALUE_NONE,'Include per-book comparison tokens for independently edited catalogue fields')
            ->addOption('freeze-verified',null,InputOption::VALUE_NONE,'Include a revision-bound token for verified paired or shared OPFs')
            ->addOption('compare-books',null,InputOption::VALUE_NONE,'Compare neighbouring books with their own catalogue and embedded metadata')
            ->addOption('freeze-standalone',null,InputOption::VALUE_NONE,'Include a revision-bound retirement token for standalone OPFs')
            ->addOption('root', null, InputOption::VALUE_REQUIRED, 'Limit the inventory to this shelf ID');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $uid = (string)$input->getArgument('owner');
        $selected = $input->getOption('root');
        $roots = $this->roots->listRoots($uid);
        $boundaries = array_fill_keys(array_column($roots,'path'),true);
        $incomplete = false;
        $found = false;
        $freeze=(bool)$input->getOption('freeze-standalone');
        $freezeVerified=(bool)$input->getOption('freeze-verified');
        $freezeRepairs=(bool)$input->getOption('freeze-repairs');
        $compare=$freezeRepairs || $freezeVerified || (bool)$input->getOption('compare-books');
        $emit = static function (array $record,?File $source=null) use ($output,$freeze,$compare,$freezeVerified,$freezeRepairs,$uid,&$incomplete): void {
            if ($freeze && $source && $record['kind']==='standalone') {
                try { $record+=\OCA\Library\Service\StandaloneOpfRetirement::freeze($uid,$record['root'],$record['path'],$source); }
                catch (\DomainException|\LengthException $error) { $record['reason']=$error->getMessage();$incomplete=true; }
            }
            if ($compare && $source && in_array($record['kind'],['paired','shared'],true)) {
                try { $record['comparison']=\OCP\Server::get(\OCA\Library\Service\CompanionOpfEvidence::class)
                    ->review($uid,$record['root'],$source,$record['candidates']);
                    if ($freezeRepairs) $record['repairs']=\OCP\Server::get(\OCA\Library\Service\StandaloneOpfRetirement::class)->repairOptions($uid,$record['root'],$record['path']);
                    if ($freezeVerified && $record['comparison']['status']==='verified') {
                        $snapshot=\OCP\Server::get(\OCA\Library\Service\StandaloneOpfRetirement::class)->freezeCompanions($uid,$record['root'],$record['path'],$source);
                        $record['token']=$snapshot['token'];
                    }
                }
                catch (\DomainException|\LengthException|NotFoundException|NotPermittedException|StorageNotAvailableException $error) {
                    $record['reason']=$error instanceof \DomainException || $error instanceof \LengthException ? $error->getMessage() : 'source_unavailable';
                    $incomplete=true;
                }
            }
            if ($record['kind']==='unavailable' || $record['kind']==='discovery_required') $incomplete = true;
            $output->writeln(json_encode($record,JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),OutputInterface::OUTPUT_RAW);
        };
        foreach ($roots as $root) {
            if (!$root['enabled'] || ($selected!==null && (string)$root['id']!==$selected)) continue;
            $found = true;
            $home = $this->files->getUserFolder($uid);
            $pending = [$root['path']];
            while ($pending) {
                $path = array_pop($pending);
                $context = ['root'=>(int)$root['id'],'path'=>$path];
                try {
                    $folder = $home->get(ltrim($path,'/'));
                    if (!$folder instanceof Folder || !$folder->isReadable() || $folder->getMountPoint()->getMountType()==='shared') {
                        $emit($context+['kind'=>'unavailable']);
                        continue;
                    }
                    $this->inventoryFolder($folder,$context,$boundaries,$pending,$emit);
                } catch (NotFoundException|NotPermittedException|StorageNotAvailableException $error) {
                    $emit($context+['kind'=>'unavailable']);
                }
            }
        }
        if (!$found && $selected!==null) throw new \InvalidArgumentException('Enabled shelf not found for owner');
        return $incomplete ? Command::FAILURE : Command::SUCCESS;
    }

    private function inventoryFolder(Folder $folder,array $context,array $boundaries,array &$pending,callable $emit): void {
        $children = $folder->getDirectoryListing();
        $visible = [];
        $publications = [];
        $opfs = [];
        foreach ($children as $node) {
            $name = $node->getName();
            $visible[$name] = true;
            $path = rtrim($context['path'],'/').'/'.$name;
            if ($node instanceof Folder) {
                if (!isset($boundaries[$path])) $pending[] = $path;
                continue;
            }
            if (!$node instanceof File) continue;
            $ext = strtolower(pathinfo($name,PATHINFO_EXTENSION));
            if ($ext==='opf') $opfs[] = $node;
            elseif (in_array($ext,['epub','pdf','cbz','cbr','rar','cb7'],true)) $publications[] = $name;
        }

        // A warm Files cache can omit a new book or even an entire subfolder on an external mount.
        $storage = $folder->getStorage();
        $handle = $storage->opendir($folder->getInternalPath());
        if (!is_resource($handle)) {
            $emit($context+['kind'=>'unavailable']);
            return;
        }
        $complete = true;
        try {
            while (($name=readdir($handle))!==false) {
                if ($name==='.' || $name==='..' || isset($visible[$name])) continue;
                $emit($context+['kind'=>'discovery_required']);
                $complete = false;
                break;
            }
        } finally { closedir($handle); }
        sort($publications,SORT_STRING);
        foreach ($opfs as $opf) {
            $name = $opf->getName();
            $path = rtrim($context['path'],'/').'/'.$name;
            $record = ['root'=>$context['root'],'path'=>$path,'fileId'=>$opf->getId(),'etag'=>$opf->getEtag(),
                'size'=>$opf->getSize(),'mtime'=>$opf->getMTime()];
            if (!$opf->isReadable() || $opf->getMountPoint()->getMountType()==='shared' || !$opf->getStorage()->file_exists($opf->getInternalPath())) {
                $emit($record+['kind'=>'unavailable']);
                continue;
            }
            $stem = pathinfo($name,PATHINFO_FILENAME);
            $neighbours = strcasecmp($name,'metadata.opf')===0 ? $publications :
                array_values(array_filter($publications,static fn(string $book): bool=>strcasecmp(pathinfo($book,PATHINFO_FILENAME),$stem)===0));
            $kind = match (true) {
                !$complete=>'discovery_required', count($neighbours)>1=>'shared', count($neighbours)===1=>'paired', default=>'standalone',
            };
            $emit($record+['kind'=>$kind,'candidates'=>$neighbours],$opf);
        }
    }
}
