<?php
/**
 * Migration: reformat existing PRF numbers PR-YYYY-NNNN -> PRF-YYYY-NNN
 * (display correction: the requestor's form number carries the PRF prefix
 * and a 3-digit sequence, e.g. PR-2026-0007 -> PRF-2026-007).
 * New numbers are generated as PRF-YYYY-### by nextPrNumber().
 *
 * Run: php sql/pending/reformat_prf_numbers.php
 */
require_once __DIR__ . '/../../core/BaseModel.php';

use App\Core\BaseModel;

$pdo = BaseModel::getConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "=== reformat PRF numbers ===\n";

$changed = $pdo->exec(
    "UPDATE purchase_requests
     SET pr_number = CONCAT(
         'PRF-',
         SUBSTRING(pr_number, 4, 4),                      -- YYYY
         '-',
         LPAD(SUBSTRING(pr_number, 9) + 0, 3, '0')        -- sequence -> 3 digits (>=1000 kept as-is)
     )
     WHERE pr_number REGEXP '^PR-[0-9]{4}-[0-9]+$'
       AND pr_number NOT LIKE 'PRF-%'"
);
echo "   Reformatted: " . (int) $changed . " row(s)\n";

$record = $pdo->prepare('INSERT INTO schema_migrations (migration_key) VALUES (?)
    ON DUPLICATE KEY UPDATE applied_at = CURRENT_TIMESTAMP');
$record->execute(['prf-number-format-v1']);

echo "=== Migration complete ===\n";
