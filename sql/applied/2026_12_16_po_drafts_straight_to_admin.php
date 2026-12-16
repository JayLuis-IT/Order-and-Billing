<?php
/**
 * Processed PO drafts skip the WHSE Admin gate — one decision change:
 * PO drafts (po_group_id set: manual cart, MRP group process, batch
 * consolidation) are born/moved straight to pending_admin_approval;
 * only born MRP run requisitions (po_group_id NULL) keep the run gate
 * chain pending_whse_approval -> pending_sysadmin_approval.
 *
 * Moves any already-processed PO drafts stranded at the old WHSE gate.
 * Idempotent.
 */
$pdo = App\Core\BaseModel::getConnection();

$n = (int) $pdo->query(
    "SELECT COUNT(*) FROM supplier_orders
     WHERE po_group_id IS NOT NULL AND status = 'pending_whse_approval' AND `remove` = 0"
)->fetchColumn();

if ($n === 0) {
    echo "No processed PO drafts awaiting the WHSE gate.\n";
    return;
}

$u = $pdo->exec(
    "UPDATE supplier_orders
     SET status = 'pending_admin_approval', last_update = NOW()
     WHERE po_group_id IS NOT NULL AND status = 'pending_whse_approval' AND `remove` = 0"
);
echo "Migrated {$u} processed PO draft line(s) pending_whse_approval -> pending_admin_approval.\n";
