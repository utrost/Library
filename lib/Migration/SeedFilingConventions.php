<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Migration\{IOutput, IRepairStep};

final class SeedFilingConventions implements IRepairStep {
    public function __construct(private IDBConnection $db, private IAppConfig $config) {}

    public function getName(): string {
        return 'Add starter filing conventions';
    }

    public function run(IOutput $output): void {
        if ($this->config->getValueBool('library', 'starter_filing_rules_v1', false)) {
            return;
        }
        $samples = [
            'Author initial - Author and title' => ['%author_last_initial%', '%author_given_family% - %title%[ (%year%)]'],
            'Author folders - Series and volume' => ['%author_sort%/[%series%]', '[%series_number% - ]%title%'],
            'Language and Dewey - Title' => ['%language%/%dewey%', '%title%'],
        ];
        foreach ($samples as $name => [$folder, $filename]) {
            if ($this->db->executeQuery('SELECT id FROM *PREFIX*library_filing_rules WHERE name=?', [$name])->fetchOne() !== false) {
                continue;
            }
            $definition = ['folder'=>$folder, 'filename'=>$filename, 'missing'=>'hold', 'fallback'=>'', 'preferences'=>[]];
            $this->db->executeStatement(
                'INSERT INTO *PREFIX*library_filing_rules (name, revision, definition) VALUES (?, ?, ?)',
                [$name, 1, json_encode($definition, JSON_THROW_ON_ERROR)]
            );
        }
        $this->config->setValueBool('library', 'starter_filing_rules_v1', true);
    }
}
