<?php
/**
 * Migration: "For Approval" stage — after procurement quotes supplier(s)+
 * price(s) the request goes to the System Admin, who picks the approved
 * supplier per line item, before it returns to the requestor to print,
 * sign and approve.
 *
 * - purchase_requests.status gains 'for_approval'
 * - purchase_request_suppliers.is_approved flags the chosen quote (1 per item)
 * - Backfill: submitted rows WITH quotes -> for_approval (they must pass the
 *   new admin stage); submitted rows WITHOUT quotes -> pending (never properly
 *   quoted — procurement quotes them again). in_process (legacy) untouched.
 *
 * Run: php sql/pending/add_pr_for_approval_and_quote_flags.php
 */
require_once __DIR__ . '/../../core/BaseModel.php';

use App\Core\BaseModel;

$pdo = BaseModel::getConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "=== for_approval + quote approval flags ===\n";

// 1. status enum gains 'for_approval'
$stmt = $pdo->prepare(
    "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_requests' AND COLUMN_NAME = 'status'"
);
$stmt->execute();
$colType = (string) $stmt->fetchColumn();
if ($colType !== '' && strpos($colType, 'for_approval') === false) {
    $pdo->exec("ALTER TABLE `purchase_requests`
        MODIFY `status` ENUM('pending','for_approval','submitted','approved','in_process') NOT NULL DEFAULT 'pending'");
    echo "   Altered: status ENUM now includes for_approval\n";
} elseif ($colType === '') {
    echo "   SKIP: purchase_requests.status column not found\n";
} else {
    echo "   Already includes for_approval\n";
}

// 2. quote approval flag
$stmt = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'purchase_request_suppliers' AND COLUMN_NAME = 'is_approved'"
);
$stmt->execute();
if ((int) $stmt->fetchColumn() === 0) {
    $pdo->exec("ALTER TABLE `purchase_request_suppliers`
        ADD COLUMN `is_approved` TINYINT(1) NOT NULL DEFAULT 0 AFTER `price`");
    echo "   Added: purchase_request_suppliers.is_approved\n";
} else {
    echo "   Already exists: is_approved\n";
}

// 3a. submitted WITH quotes -> for_approval
$n = (int) $pdo->exec(
    "UPDATE purchase_requests pr
     SET status = 'for_approval'
     WHERE status = 'submitted'
       AND EXISTS (SELECT 1 FROM purchase_request_suppliers s WHERE s.pr_id = pr.pr_id)"
);
echo "   submitted -> for_approval (has quotes): {$n} row(s)\n";

// 3b. submitted WITHOUT quotes -> back to pending for re-quoting
$n = (int) $pdo->exec(
    "UPDATE purchase_requests pr
     SET status = 'pending'
     WHERE status = 'submitted'
       AND NOT EXISTS (SELECT 1 FROM purchase_request_suppliers s WHERE s.pr_id = pr.pr_id)"
);
echo "   submitted -> pending (no quotes): {$n} row(s)\n";

$record = $pdo->prepare('INSERT INTO schema_migrations (migration_key) VALUES (?)
    ON DUPLICATE KEY UPDATE applied_at = CURRENT_TIMESTAMP');
$record->execute(['pr-for-approval-v1']);

echo "=== Migration complete ===\n";
