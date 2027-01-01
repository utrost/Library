<?php
declare(strict_types=1);

namespace OCA\Library\Migration;

use Closure;
use OCA\Library\Metadata\UnicodeText;
use OCA\Library\Service\ShelfFieldMerge;
use OCP\IDBConnection;
use OCP\Migration\{IOutput, SimpleMigrationStep};

/** Re-read parked shelf comparisons whose outcome can change under Unicode NFC. */
final class Version000607Date20270101221000 extends SimpleMigrationStep {
    public function __construct(private IDBConnection $db) {}

    public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
        $after = 0;
        $parked = "status='attention' AND attention_group IN ('decision','blocked') AND due_at=-1";
        do {
            $rows = $this->db->executeQuery("SELECT item_id,epoch,generation,evidence FROM *PREFIX*library_shelf_sync
                WHERE item_id>? AND $parked ORDER BY item_id LIMIT 128", [$after])->fetchAllAssociative();
            foreach ($rows as $row) {
                $after = (int)$row['item_id'];
                $evidence = json_decode($row['evidence'] ?? '{}', true);
                if (isset($evidence['intent']) || !empty($evidence['error'])) continue;
                foreach ($evidence['issues'] ?? [] as $field => $issue) {
                    if (isset($evidence['decisions'][$field]) || !in_array($field, ShelfFieldMerge::FIELDS, true)
                        || !$this->needsRecheck($field, $issue)) continue;
                    $this->db->executeStatement("UPDATE *PREFIX*library_shelf_sync SET due_at=1
                        WHERE item_id=? AND epoch=? AND generation=? AND evidence=? AND $parked",
                        [$after, $row['epoch'], $row['generation'], $row['evidence']]);
                    break;
                }
            }
        } while (count($rows) === 128);
    }

    private function needsRecheck(string $field, array $issue): bool {
        $state = $issue['state'] ?? '';
        if (!is_array($issue['file'] ?? null) || !is_array($issue['catalogue'] ?? null)) return false;
        if (in_array($state, ['initial','conflict'], true)) {
            return $issue['file'] !== $issue['catalogue']
                && ShelfFieldMerge::sameValues($field, $issue['file'], $issue['catalogue']);
        }
        // Re-read original representations and credit identities using the worker's regular checks.
        if (!in_array($state, ['sidecar_disagrees','source_values_disagree','pdf_sources_disagree',
            'unrepresentable_field','credit_identity_changed'], true)) return false;
        foreach (['catalogue','file','embedded','sidecar','info','xmp'] as $source) {
            foreach ($issue[$source] ?? [] as $value) {
                if (is_string($value) && UnicodeText::nfc($value) !== $value) return true;
            }
        }
        return false;
    }
}
