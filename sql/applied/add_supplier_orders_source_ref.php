<?php
/**
 * Migration: supplier_orders.source_ref — stamps the originating document
 * reference of a Create-PO group (PRF number e.g. "PRF-2026-007", or an MRP
 * ref when created from an MRP source) so the Purchased Order transaction
 * table can display "MRP # or PR F #" as its Source. MRP-Processed rows
 * already carry mrp_ref; legacy manual-cart rows carry neither and are
 * excluded from that table.
 *
 * Run: php sql/pending/add_supplier_orders_source_ref.php
 */
require_once __DIR__ . '/../../core/BaseModel.php';

use App\Core\BaseModel;

$pdo = BaseModel::getConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "=== supplier_orders.source_ref ===\n";

$stmt = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'supplier_orders' AND COLUMN_NAME = 'source_ref'"
);
$stmt->execute();
if ((int) $stmt->fetchColumn() === 0) {
    $pdo->exec("ALTER TABLE `supplier_orders`
        ADD COLUMN `source_ref` VARCHAR(30) NULL DEFAULT NULL AFTER `po_ref`");
    echo "   Added: supplier_orders.source_ref\n";
} else {
    echo "   Already exists: source_ref\n";
}

$record = $pdo->prepare('INSERT INTO schema_migrations (migration_key) VALUES (?)
    ON DUPLICATE KEY UPDATE applied_at = CURRENT_TIMESTAMP');
$record->execute(['supplier-orders-source-ref-v1']);

echo "=== Migration complete ===\n";
