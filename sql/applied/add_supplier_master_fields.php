<?php
/**
 * Migration: legacy Supplier Master fields — recreate the 3-tab Supplier
 * Master (General / Accounts Payable / Purchasing) on the suppliers table,
 * plus the supplier_bank_accounts child list (AP tab).
 *
 * Run: php sql/pending/add_supplier_master_fields.php
 */
require_once __DIR__ . '/../../core/BaseModel.php';

use App\Core\BaseModel;

$pdo = BaseModel::getConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

echo "=== suppliers legacy master fields Migration ===\n";

$columns = [
    // General
    'short_name'            => 'VARCHAR(50) NULL',
    'city'                  => 'VARCHAR(100) NULL',
    'province'              => 'VARCHAR(100) NULL',
    'country'               => 'VARCHAR(100) NULL',
    'zip_code'              => 'VARCHAR(20) NULL',
    'fax'                   => 'VARCHAR(50) NULL',
    'hold_code'             => 'VARCHAR(50) NULL',
    'pay_tolerance_days'    => 'INT(11) NULL',
    'payee_type'            => 'VARCHAR(50) NULL',
    'vat_number'            => 'VARCHAR(50) NULL',
    'tax_id_number'         => 'VARCHAR(50) NULL',
    'branch_code'           => 'VARCHAR(30) NULL',
    'contact_position'      => 'VARCHAR(100) NULL',
    'business_style'        => 'VARCHAR(100) NULL',
    // Purchasing
    'currency'              => "VARCHAR(50) NOT NULL DEFAULT 'PHILIPPINE PESO'",
    'contractor_site'       => 'VARCHAR(100) NULL',
    'discount_1'            => 'DECIMAL(9,4) NOT NULL DEFAULT 0',
    'discount_2'            => 'DECIMAL(9,4) NOT NULL DEFAULT 0',
    'discount_3'            => 'DECIMAL(9,4) NOT NULL DEFAULT 0',
    'po_printing_export'    => 'TINYINT(1) NOT NULL DEFAULT 0',
    'export_path'           => 'VARCHAR(255) NULL',
    'ship_via'              => "VARCHAR(50) NOT NULL DEFAULT 'AIR'",
    'eob_point'             => 'VARCHAR(100) NULL',
    'tax_code'              => 'VARCHAR(50) NULL',
    'wtax_code'             => 'VARCHAR(50) NULL',
    'tax_inclusive'         => 'TINYINT(1) NOT NULL DEFAULT 0',
    'subcontractor'         => "ENUM('No','Yes') NOT NULL DEFAULT 'No'",
    'rating_flexibility'    => 'DECIMAL(5,2) NULL',
    'rating_technical'      => 'DECIMAL(5,2) NULL',
    // Accounts Payable (Amount Payable intentionally omitted — computed, no ledger)
    'supplier_type'         => 'VARCHAR(100) NULL',
    'attention_to'          => 'VARCHAR(100) NULL',
    'credit_term'           => 'VARCHAR(50) NULL',
    'alternate_payee'       => 'VARCHAR(100) NULL',
    'credit_limit'          => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
    'payment_mode'          => 'VARCHAR(50) NULL',
    'credit_expiry'         => 'DATE NULL',
    'payor_bank'            => 'VARCHAR(100) NULL',
    'delivery_method'       => 'VARCHAR(100) NULL',
];

$check = $pdo->prepare(
    'SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
);
$added = 0;
foreach ($columns as $name => $def) {
    $check->execute(['suppliers', $name]);
    if ((int) $check->fetchColumn() === 0) {
        $pdo->exec("ALTER TABLE `suppliers` ADD COLUMN `{$name}` {$def}");
        $added++;
    }
}
echo "   Columns added: {$added} (of " . count($columns) . ")\n";

// AP tab: bank account row list.
if (!function_exists('tableExists')) {
    function tableExists(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    }
}
if (!tableExists($pdo, 'supplier_bank_accounts')) {
    $pdo->exec("CREATE TABLE `supplier_bank_accounts` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `supplier_id` INT(11) NOT NULL,
        `bank_name` VARCHAR(150) NOT NULL,
        `account_number` VARCHAR(50) NOT NULL,
        `date_created` DATETIME DEFAULT current_timestamp(),
        `last_update` TIMESTAMP NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        PRIMARY KEY (`id`),
        KEY `idx_sba_supplier` (`supplier_id`),
        CONSTRAINT `fk_sba_supplier` FOREIGN KEY (`supplier_id`) REFERENCES `suppliers` (`supplier_id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    echo "   Created: supplier_bank_accounts\n";
} else {
    echo "   Already exists: supplier_bank_accounts\n";
}

$record = $pdo->prepare('INSERT INTO schema_migrations (migration_key) VALUES (?)
    ON DUPLICATE KEY UPDATE applied_at = CURRENT_TIMESTAMP');
$record->execute(['supplier-master-fields-v1']);

echo "=== Migration complete ===\n";
