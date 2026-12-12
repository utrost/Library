<?php
declare(strict_types=1);
namespace OCA\Library\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\{IOutput, SimpleMigrationStep};

final class Version000500Date20261211120000 extends SimpleMigrationStep {
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
        $schema = $schemaClosure();
        $items = $schema->getTable('library_items');
        foreach (['printed_issue'=>64, 'issue_search_key'=>64, 'cover_date_end'=>10, 'cover_date_label'=>128] as $name=>$length) {
            if (!$items->hasColumn($name)) $items->addColumn($name,'string',['length'=>$length,'notnull'=>false]);
        }
        if (!$items->hasIndex('lib_mag_issue_key')) $items->addIndex(['user_id','issue_search_key'],'lib_mag_issue_key');
        return $schema;
    }
}
