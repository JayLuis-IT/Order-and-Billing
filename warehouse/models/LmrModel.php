<?php
namespace App\Models;

use App\Core\BaseModel;

class LmrModel extends BaseModel {
    public function getAll($status = null) {
        $sql = "SELECT lmr.*
                FROM lmr_orders lmr";
        $params = [];

        if ($status && $status !== 'all') {
            $sql .= " WHERE lmr.lmr_status = :status";
            $params['status'] = $status;
        }

        $sql .= " ORDER BY lmr.created_at DESC";

        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        $orders = $stmt->fetchAll();

        foreach ($orders as &$order) {
            $order['items'] = $this->getItemsByLmrId($order['lmr_id']);
            // Header-only LMRs (no lmr_order_items rows) fall back to the
            // header's own bom_code / item_code / qty_ordered.
            if (empty($order['items'])) {
                $order['item_code'] = ($order['item_code'] !== null && $order['item_code'] !== '') ? $order['item_code'] : '-';
                $order['qty_ordered'] = $order['qty_ordered'] ?? 0;
            } else {
                $order['item_code'] = $order['items'][0]['item_code'] ?? '-';
                $order['qty_ordered'] = $order['items'][0]['qty_ordered'] ?? 0;
            }
        }

        return $orders;
    }

    public function getItemsByLmrId($lmrId) {
        $sql = "SELECT * FROM lmr_order_items WHERE lmr_id = :lmr_id ORDER BY lri_id ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['lmr_id' => $lmrId]);
        return $stmt->fetchAll();
    }

    /**
     * Line-item shell built from the LMR header itself (bom_code / item_code /
     * item_description / qty_ordered). Used when the entry form stored only the
     * header and no lmr_order_items rows exist, so print/view/validation still
     * resolve the BOM breakdown.
     */
    public function headerAsItemRow($order) {
        return [[
            'lri_id' => 0,
            'lmr_id' => $order['lmr_id'] ?? null,
            'item_id' => null,
            'item_code' => $order['item_code'] ?? null,
            'item_description' => $order['item_description'] ?? null,
            'uom' => null,
            'item_type' => null,
            'site' => $order['lmr_site'] ?? null,
            'qty_ordered' => $order['qty_ordered'] ?? 0,
            'so_number' => null,
            'bom_code' => $order['bom_code'] ?? null,
        ]];
    }

    /**
     * Line items for breakdown/print purposes, falling back to the header row
     * when the LMR has no lmr_order_items entries (header-only entry form).
     */
    public function getItemsForDisplay($lmrId) {
        $items = $this->getItemsByLmrId($lmrId);
        if (empty($items)) {
            $order = $this->findById($lmrId);
            if ($order) {
                $items = $this->headerAsItemRow($order);
            }
        }
        return $items;
    }

    public function getActiveBoms() {
        $sql = "SELECT b.bom_code, b.fg_item_id, b.customer_id, i.item_code, i.item_description,
                       i.item_type AS bom_item_type, i.item_uom AS bom_item_uom
                FROM fg_boms b
                JOIN items i ON i.item_id = b.fg_item_id
                WHERE b.status = 'active' AND i.`remove` = 0
                ORDER BY b.bom_code ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * BOM workflow class: 'BULK' when the formulation parent item is an SFG
     * (bulk) item, otherwise 'FG'.
     */
    public function getBomTypeByCode($bomCode) {
        $sql = "SELECT i.item_type
                FROM fg_boms b
                JOIN items i ON i.item_id = b.fg_item_id
                WHERE b.bom_code = :bom_code AND b.status = 'active'
                ORDER BY b.id ASC LIMIT 1";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['bom_code' => $bomCode]);
        $type = $stmt->fetchColumn();
        return ($type === 'SFG') ? 'BULK' : 'FG';
    }

    /**
     * Next auto-generated bulk lot number for a BOM:
     * {BOM_CODE}-{MMDD}-{SERIAL} with SERIAL a 3-digit zero-padded sequence
     * tracked per (BOM, MMDD), wrapping 999 -> 001.
     */
    public function nextBulkLotNumber($bomCode) {
        $bomCode = trim((string) $bomCode);
        if ($bomCode === '') {
            return null;
        }
        $mmdd = date('md');
        $pdo = self::getConnection();
        $ownsTx = !$pdo->inTransaction();
        if ($ownsTx) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare("SELECT last_serial FROM bom_lot_serials
                WHERE bom_code = :bom_code AND mmdd = :mmdd FOR UPDATE");
            $stmt->execute(['bom_code' => $bomCode, 'mmdd' => $mmdd]);
            $last = $stmt->fetchColumn();
            $next = ($last === false) ? 1 : ((intval($last) >= 999) ? 1 : intval($last) + 1);
            $pdo->prepare("INSERT INTO bom_lot_serials (bom_code, mmdd, last_serial)
                VALUES (:bom_code, :mmdd, :serial)
                ON DUPLICATE KEY UPDATE last_serial = VALUES(last_serial), updated_at = NOW()")
                ->execute(['bom_code' => $bomCode, 'mmdd' => $mmdd, 'serial' => $next]);
            if ($ownsTx) {
                $pdo->commit();
            }
            return $bomCode . '-' . $mmdd . '-' . str_pad((string) $next, 3, '0', STR_PAD_LEFT);
        } catch (\Exception $e) {
            if ($ownsTx) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Keep the QC bulk-lot tracking row in sync with a saved BULK LMR
     * (created on save, refreshed on edit; removed when the LMR is FG).
     */
    public function syncBulkLotRecord($lmrId, array $header) {
        $lmrId = intval($lmrId);
        if ($lmrId <= 0) {
            return;
        }
        $pdo = self::getConnection();
        if (($header['bom_type'] ?? 'FG') !== 'BULK') {
            // FG LMR — drop a pending bulk row if the formulation changed type
            $pdo->prepare("DELETE FROM lmr_bulk_lots WHERE lmr_id = :lmr_id AND qc_status = 'pending_qc'")
                ->execute(['lmr_id' => $lmrId]);
            return;
        }
        $itemId = $this->getItemIdByBomCode($header['bom_code'] ?? '');
        $existing = $pdo->prepare("SELECT id, qc_status, qty_requested, lot_number FROM lmr_bulk_lots WHERE lmr_id = :lmr_id");
        $existing->execute(['lmr_id' => $lmrId]);
        $row = $existing->fetch(\PDO::FETCH_ASSOC);
        $requested = round(floatval($header['qty_ordered'] ?? 0), 4);
        $lot = $header['lot_number'] ?? '';
        if ($row) {
            // Approved/rejected rows keep their recorded numbers; only
            // pending rows follow the edited header.
            if (($row['qc_status'] ?? '') === 'pending_qc') {
                $pdo->prepare("UPDATE lmr_bulk_lots
                    SET bom_code = :bom_code, item_id = :item_id, lot_number = :lot_number,
                        qty_requested = :qty, uom = :uom, updated_at = NOW()
                    WHERE id = :id")
                    ->execute([
                        'bom_code' => $header['bom_code'] ?? null,
                        'item_id' => $itemId,
                        'lot_number' => $lot,
                        'qty' => $requested,
                        'uom' => $header['bulk_uom'] ?? null,
                        'id' => $row['id'],
                    ]);
            }
            return;
        }
        $pdo->prepare("INSERT INTO lmr_bulk_lots
            (lmr_id, bom_code, item_id, lot_number, qty_requested, uom, qc_status)
            VALUES (:lmr_id, :bom_code, :item_id, :lot_number, :qty, :uom, 'pending_qc')")
            ->execute([
                'lmr_id' => $lmrId,
                'bom_code' => $header['bom_code'] ?? null,
                'item_id' => $itemId,
                'lot_number' => $lot,
                'qty' => $requested,
                'uom' => $header['bulk_uom'] ?? null,
            ]);
    }

    /**
     * Released Bulk LMRs for the QC "LMR Bulk" tab.
     * $status: 'pending' (default), 'approved', 'rejected', 'all'.
     */
    public function getBulkLotsForQc($status = 'pending') {
        $sql = "SELECT bl.*, lo.lmr_number, lo.lmr_status, lo.customer_name, lo.order_date,
                       lo.date_started, i.item_code, i.item_description, i.item_uom,
                       u.full_name AS qc_user_name
                FROM lmr_bulk_lots bl
                JOIN lmr_orders lo ON lo.lmr_id = bl.lmr_id
                LEFT JOIN items i ON i.item_id = bl.item_id
                LEFT JOIN users u ON u.user_id = bl.qc_user_id
                WHERE lo.lmr_status = 'Released'";
        $params = [];
        if ($status === 'pending') {
            $sql .= " AND bl.qc_status = 'pending_qc'";
        } elseif (in_array($status, ['approved', 'rejected'], true)) {
            $sql .= " AND bl.qc_status = :st";
            $params['st'] = $status;
        }
        $sql .= " ORDER BY (bl.qc_status = 'pending_qc') DESC, bl.id ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * QC approves a released Bulk LMR lot: records the actual produced
     * quantity and posts it to Bulk SOH — an inventory_stock PASSED lot row
     * (reference_type BULK_LMR) plus the item-level inventory_balances
     * increment the item master / component breakdown already read.
     */
    public function approveBulkLot($bulkLotId, $qtyActual, $remarks = null) {
        $bulkLotId = intval($bulkLotId);
        $qtyActual = floatval($qtyActual);
        if ($bulkLotId <= 0 || $qtyActual <= 0) {
            throw new \Exception('Actual output quantity is required and must be greater than zero.');
        }
        $pdo = self::getConnection();
        $stmt = $pdo->prepare("SELECT * FROM lmr_bulk_lots WHERE id = :id");
        $stmt->execute(['id' => $bulkLotId]);
        $lot = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$lot) {
            throw new \Exception('Bulk lot record not found.');
        }
        if ($lot['qc_status'] !== 'pending_qc') {
            throw new \Exception('This bulk lot has already been dispositioned.');
        }
        $itemId = intval($lot['item_id'] ?? 0);
        if ($itemId <= 0) {
            $itemId = intval($this->getItemIdByBomCode($lot['bom_code']));
        }
        if ($itemId <= 0) {
            throw new \Exception('Bulk lot item could not be resolved.');
        }

        $userId = $_SESSION['user_id'] ?? null;
        $pdo->beginTransaction();
        try {
            // Per-lot stock row (upsert — the lot may already carry stock)
            $pdo->prepare("INSERT INTO inventory_stock
                (item_id, site_code, lot_number, qty_on_hand, qty_blocked, qty_rejected, status, reference_type, reference_id)
                VALUES (:item_id, :site_code, :lot_number, :qty, 0, 0, 'PASSED', 'BULK_LMR', :ref_id)
                ON DUPLICATE KEY UPDATE
                    qty_on_hand = qty_on_hand + VALUES(qty_on_hand),
                    reference_type = VALUES(reference_type),
                    reference_id = VALUES(reference_id)")
                ->execute([
                    'item_id' => $itemId,
                    'site_code' => self::DEFAULT_SITE_CODE,
                    'lot_number' => $lot['lot_number'],
                    'qty' => round($qtyActual, 4),
                    'ref_id' => $bulkLotId,
                ]);

            // Item-level SOH (item master list / component breakdown source)
            $pdo->prepare("INSERT INTO inventory_balances (item_id, site_code, qty_on_hand, qty_allocated)
                VALUES (:item_id, :site_code, :qty, 0)
                ON DUPLICATE KEY UPDATE
                    qty_on_hand = qty_on_hand + VALUES(qty_on_hand),
                    updated_at = NOW()")
                ->execute([
                    'item_id' => $itemId,
                    'site_code' => self::DEFAULT_SITE_CODE,
                    'qty' => round($qtyActual, 4),
                ]);

            // Movement record for the stock logs
            $pdo->prepare("INSERT INTO stock_movements
                (movement_type, item_id, site_code, qty, reference_type, reference_no, remarks, created_by, date_created)
                VALUES ('IN', :item_id, :site_code, :qty, 'BULK_QC', :ref_no, :remarks, :created_by, NOW())")
                ->execute([
                    'item_id' => $itemId,
                    'site_code' => self::DEFAULT_SITE_CODE,
                    'qty' => round($qtyActual, 4),
                    'ref_no' => $lot['lot_number'],
                    'remarks' => 'Bulk LMR QC approval — actual output (LMR ' . $lot['bom_code'] . ')',
                    'created_by' => $userId,
                ]);

            $pdo->prepare("UPDATE lmr_bulk_lots
                SET qc_status = 'approved', qty_actual = :qty, qc_user_id = :uid,
                    qc_remarks = :remarks, approved_at = NOW(), updated_at = NOW()
                WHERE id = :id")
                ->execute([
                    'qty' => round($qtyActual, 4),
                    'uid' => $userId,
                    'remarks' => $remarks,
                    'id' => $bulkLotId,
                ]);

            $pdo->commit();
        } catch (\Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['item_id' => $itemId, 'lot_number' => $lot['lot_number'], 'qty' => $qtyActual, 'lmr_id' => $lot['lmr_id']];
    }

    /** QC rejects a bulk lot (no stock posted). */
    public function rejectBulkLot($bulkLotId, $remarks = null) {
        $bulkLotId = intval($bulkLotId);
        if ($bulkLotId <= 0) {
            throw new \Exception('Invalid bulk lot.');
        }
        $pdo = self::getConnection();
        $stmt = $pdo->prepare("SELECT qc_status FROM lmr_bulk_lots WHERE id = :id");
        $stmt->execute(['id' => $bulkLotId]);
        $status = $stmt->fetchColumn();
        if ($status === false) {
            throw new \Exception('Bulk lot record not found.');
        }
        if ($status !== 'pending_qc') {
            throw new \Exception('This bulk lot has already been dispositioned.');
        }
        $pdo->prepare("UPDATE lmr_bulk_lots
            SET qc_status = 'rejected', qc_user_id = :uid, qc_remarks = :remarks, updated_at = NOW()
            WHERE id = :id")
            ->execute(['uid' => $_SESSION['user_id'] ?? null, 'remarks' => $remarks, 'id' => $bulkLotId]);
    }

    /** Re-open a rejected bulk lot for re-inspection. */
    public function reopenBulkLot($bulkLotId) {
        $pdo = self::getConnection();
        $pdo->prepare("UPDATE lmr_bulk_lots
            SET qc_status = 'pending_qc', qty_actual = NULL, qc_user_id = :uid,
                qc_remarks = NULL, approved_at = NULL, updated_at = NOW()
            WHERE id = :id AND qc_status = 'rejected'")
            ->execute(['uid' => $_SESSION['user_id'] ?? null, 'id' => intval($bulkLotId)]);
    }

    public function getBulkLotById($bulkLotId) {
        $stmt = self::getConnection()->prepare("SELECT * FROM lmr_bulk_lots WHERE id = :id");
        $stmt->execute(['id' => intval($bulkLotId)]);
        return $stmt->fetch(\PDO::FETCH_ASSOC);
    }

    public function getItemIdByBomCode($bomCode) {
        $sql = "SELECT fg_item_id FROM fg_boms WHERE bom_code = :bom_code AND status = 'active' ORDER BY id ASC LIMIT 1";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['bom_code' => $bomCode]);
        return $stmt->fetchColumn() ?: null;
    }

    public function poBelongsToCustomer($poNumber, $customerId) {
        $sql = "SELECT po_id FROM purchase_orders
                WHERE customer_po_number = :po_number
                  AND customer_id = :customer_id
                  AND `remove` = 0
                LIMIT 1";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['po_number' => $poNumber, 'customer_id' => (int) $customerId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Latest receiving lot number per item code (QC positions preferred:
     * PASSED, then any). Used to print the actual lot the RM arrived with.
     */
    public function getReceivingLotNumbers(array $itemCodes) {
        $itemCodes = array_values(array_unique(array_filter($itemCodes, function ($c) {
            return $c !== null && trim((string) $c) !== '';
        })));
        if (empty($itemCodes)) {
            return [];
        }
        $in = implode(',', array_fill(0, count($itemCodes), '?'));
        $sql = "SELECT item_code, lot_number
                FROM receiving_items
                WHERE item_code IN ($in)
                  AND lot_number IS NOT NULL AND lot_number <> ''
                  AND qc_status <> 'CANCELLED'
                ORDER BY item_code,
                         CASE qc_status WHEN 'PASSED' THEN 0 WHEN 'PENDING_QC' THEN 1 ELSE 2 END ASC,
                         received_date DESC,
                         id DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($itemCodes);
        $lots = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $code = $row['item_code'];
            if (!isset($lots[$code])) {
                $lots[$code] = $row['lot_number'];
            }
        }
        return $lots;
    }

    /**
     * FIFO lot list for one component item, sourced from inventory_stock
     * (per-lot rows written by QC receiving) and joined to receiving_items
     * for the received / expiry dates. ALL PASSED lots are returned —
     * fully-reserved lots included (reserved_qty shown, available_qty 0) —
     * so the modal always reconciles with the item's total SOH.
     * Available per lot = on hand - blocked - already reserved by other
     * active LMR lot allocations.
     * Sorted oldest receipt first so FIFO rotation is front of the list.
     */
    public function getAvailableLotsForItem($itemId, $excludeLmrId = null) {
        $itemId = intval($itemId);
        if ($itemId <= 0) {
            return [];
        }
        $excludeLmrId = intval($excludeLmrId);

        $sql = "
            SELECT s.lot_number,
                   SUM(GREATEST(s.qty_on_hand - s.qty_blocked, 0)) AS raw_qty,
                   MAX(r.received_date) AS received_date,
                   MIN(r.expiry_date) AS expiry_date,
                   COALESCE(ua.allocated_qty, 0) AS reserved_qty,
                   COALESCE(SUM(GREATEST(s.qty_on_hand - s.qty_blocked, 0)), 0) -
                   COALESCE(ua.allocated_qty, 0) AS available_qty
            FROM inventory_stock s
            LEFT JOIN receiving_items r ON r.id = s.source_receiving_item_id
            LEFT JOIN (
                SELECT item_id, lot_number, SUM(allocated_qty) AS allocated_qty
                FROM lmr_lot_allocations
                WHERE status = 'active'"
                . ($excludeLmrId > 0 ? " AND lmr_id <> :exclude_lmr" : "") . "
                GROUP BY item_id, lot_number
            ) ua ON ua.item_id = s.item_id AND ua.lot_number = s.lot_number
            WHERE s.item_id = :item_id
              AND s.status = 'PASSED'
            GROUP BY s.lot_number, ua.allocated_qty
            HAVING SUM(GREATEST(s.qty_on_hand - s.qty_blocked, 0)) > 0
            ORDER BY (MAX(r.received_date) IS NULL) ASC,
                     MAX(r.received_date) ASC,
                     MIN(r.expiry_date) ASC";

        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(array_merge(
            $excludeLmrId > 0 ? ['exclude_lmr' => $excludeLmrId] : [],
            ['item_id' => $itemId]
        ));

        return array_map(function ($row) {
            return [
                'lot_number' => $row['lot_number'],
                'available_qty' => round(floatval($row['available_qty']), 4),
                'qty_on_hand' => round(floatval($row['raw_qty']), 4),
                'reserved_qty' => round(floatval($row['reserved_qty']), 4),
                'received_date' => $row['received_date'] ? date('Y-m-d', strtotime($row['received_date'])) : null,
                'expiry_date' => $row['expiry_date'] ? date('Y-m-d', strtotime($row['expiry_date'])) : null,
            ];
        }, $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Item-level stock summary — same source as the MRP sheet
     * ("Open Customer PO / Allocated"): view_inventory_status over
     * inventory_balances, summed across all sites.
     */
    public function getItemStockSummary($itemId) {
        $stmt = self::getConnection()->prepare("
            SELECT COALESCE(v.total_soh, 0) AS soh,
                   COALESCE(v.total_allocated, 0) AS allocated,
                   COALESCE(v.available_stock, 0) AS available_stock
            FROM view_inventory_status v
            WHERE v.item_id = :item_id
        ");
        $stmt->execute(['item_id' => intval($itemId)]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return ['soh' => 0.0, 'allocated' => 0.0, 'available_stock' => 0.0];
        }
        return [
            'soh' => round(floatval($row['soh']), 4),
            'allocated' => round(floatval($row['allocated']), 4),
            'available_stock' => round(floatval($row['available_stock']), 4),
        ];
    }

    /**
     * FG production lots created by LMRs for one FG item.
     *
     * A lot = the Released LMR's header "Lot Number". Only Released LMRs
     * qualify; the FG item matches either an lmr_order_items row of the LMR
     * or (header-only LMRs) the header item_code. Target quantity comes
     * from lmr_order_items.qty_ordered when line items exist, otherwise the
     * header qty_ordered. Produced qty is reconciled from production_history
     * (same source of truth the lot reconcile guard uses).
     *
     * Rows are deduplicated by lot number (several LMRs may share a lot:
     * LMR references are joined, the target is the LARGEST, and the lot is
     * open while produced < target).
     */
    public function getLmrLotsForItem($itemId) {
        $iid = intval($itemId);
        $stmt = self::getConnection()->prepare("
            SELECT lo.lmr_ids, lo.lmr_numbers, lo.lot_number,
                   lo.target_qty,
                   COALESCE(ph.total_qty, 0) AS produced_qty,
                   plo.manual_flag
            FROM (
                SELECT GROUP_CONCAT(l.lmr_id) AS lmr_ids,
                       GROUP_CONCAT(l.lmr_number SEPARATOR ', ') AS lmr_numbers,
                       l.lot_number,
                       MAX(COALESCE(li.total_qty, l.qty_ordered)) AS target_qty
                FROM lmr_orders l
                JOIN items ih
                  ON ih.item_id = :item_1
                 AND ih.item_code = l.item_code AND ih.`remove` = 0
                LEFT JOIN (
                    SELECT lmr_id, SUM(qty_ordered) AS total_qty
                    FROM lmr_order_items
                    WHERE item_id = :item_2
                    GROUP BY lmr_id
                ) li ON li.lmr_id = l.lmr_id
                WHERE l.lmr_status = 'Released'
                  AND TRIM(COALESCE(l.lot_number, '')) <> ''
                  AND (l.bom_type IS NULL OR l.bom_type <> 'BULK')
                  AND (li.lmr_id IS NOT NULL OR EXISTS (SELECT 1 FROM lmr_order_items lx WHERE lx.lmr_id = l.lmr_id LIMIT 1) = 0)
                GROUP BY l.lot_number
            ) lo
            LEFT JOIN (
                SELECT lot_number, SUM(added_quantity) AS total_qty
                FROM production_history
                WHERE item_id = :item_3 AND is_removed = 0
                GROUP BY lot_number
            ) ph ON ph.lot_number = lo.lot_number
            LEFT JOIN (
                SELECT item_id, lot_number, MAX(lot_closed_manual) AS manual_flag
                FROM production_lots
                WHERE is_removed = 0
                GROUP BY item_id, lot_number
            ) plo ON plo.item_id = :item_4 AND plo.lot_number = lo.lot_number
            ORDER BY lo.lmr_ids ASC
        ");
        $stmt->execute(['item_1' => $iid, 'item_2' => $iid, 'item_3' => $iid, 'item_4' => $iid]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        return array_map(function ($row) {
            $target = floatval($row['target_qty'] ?? 0);
            $produced = floatval($row['produced_qty'] ?? 0);
            $flag = $row['manual_flag'];
            $manual = ($flag === null || $flag === '') ? null : (intval($flag) === 1 ? 1 : 0);
            $autoClosed = $target > 0 && $produced >= $target;
            return [
                'lmr_ids' => $row['lmr_ids'] ?? '',
                'lmr_numbers' => $row['lmr_numbers'] ?? '',
                'lot_number' => $row['lot_number'],
                'target_qty' => round($target, 4),
                'produced_qty' => round($produced, 4),
                'remaining_qty' => round(max(0.0, $target - $produced), 4),
                // Manual override wins: 1 = closed, 0 = open; null = automatic
                'manual_closed' => $manual,
                'auto_closed' => $autoClosed,
                'closed' => $manual !== null ? ($manual === 1) : $autoClosed,
            ];
        }, $rows);
    }
    /**
     * Active lot allocations for one LMR ordered by item then receipt order.
     */
    public function getLotAllocations($lmrId) {
        $stmt = self::getConnection()->prepare("
            SELECT id, lmr_id, lri_id, item_id, item_code, lot_number, allocated_qty
            FROM lmr_lot_allocations
            WHERE lmr_id = :lmr_id AND status = 'active'
            ORDER BY item_id, id ASC
        ");
        $stmt->execute(['lmr_id' => intval($lmrId)]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Replace the active lot allocations of an LMR with the given set.
     * Each allocation: [item_id, item_code, lot_number, allocated_qty].
     * lri_id is re-linked separately (see linkLotAllocationsToItemRows).
     */
    public function saveLotAllocations($lmrId, array $allocations) {
        $pdo = self::getConnection();
        $cancel = $pdo->prepare("
            UPDATE lmr_lot_allocations SET status = 'cancelled', updated_at = NOW()
            WHERE lmr_id = :lmr_id AND status = 'active'
        ");
        $cancel->execute(['lmr_id' => intval($lmrId)]);

        if (empty($allocations)) {
            return;
        }

        $insert = $pdo->prepare("
            INSERT INTO lmr_lot_allocations
                (lmr_id, lri_id, item_id, item_code, lot_number, allocated_qty, status, created_by)
            VALUES
                (:lmr_id, :lri_id, :item_id, :item_code, :lot_number, :qty, 'active', :created_by)
        ");
        foreach ($allocations as $alloc) {
            $qty = floatval($alloc['allocated_qty'] ?? 0);
            if ($qty <= 0 || $alloc['lot_number'] === '' || $alloc['lot_number'] === null) {
                continue;
            }
            $insert->execute([
                'lmr_id' => intval($lmrId),
                'lri_id' => $alloc['lri_id'] ?? null,
                'item_id' => intval($alloc['item_id']),
                'item_code' => $alloc['item_code'] ?? null,
                'lot_number' => $alloc['lot_number'],
                'qty' => round($qty, 4),
                'created_by' => $_SESSION['user_id'] ?? null,
            ]);
        }
    }

    /**
     * Legacy-aware required quantity for one BOM component.
     * Legacy: (orderQty / batch_qty) * dosage * wastage
     * New:    RM/SFG → ((orderQty * fill_volume) / divisor) * dosage% * wastage
     *         others → orderQty * dosage * wastage
     */
    private function computeRequiredQty($orderQty, $bom, $comp) {
        $dosage = floatval($comp['dosage_rate'] ?? 0);
        $wastage = floatval($comp['wastage_allowance_pct'] ?? 0);

        if (!empty($bom['is_legacy_formula'])) {
            $batchQty = floatval($bom['fill_volume'] ?? $bom['batch_qty'] ?? 1) ?: 1;
            $base = ($orderQty / $batchQty) * $dosage;
        } elseif (in_array(($comp['item_type'] ?? ''), ['RM', 'SFG'])) {
            $fillVolume = floatval($bom['fill_volume'] ?? $bom['batch_qty'] ?? 0);
            $divisor = floatval($bom['batch_unit_divisor'] ?? 1000) ?: 1000;
            $base = (($orderQty * $fillVolume) / $divisor) * ($dosage / 100);
        } else {
            $base = $orderQty * $dosage;
        }

        return $base * (1 + $wastage / 100);
    }

    /**
     * Display/meta keys for a BOM against an order quantity.
     * Exposes both legacy keys (batch_qty/batches_needed) and new keys
     * (fill_volume/uom/batch_unit_divisor/bulk_batch).
     */
    private function bomMeta($bom, $orderQty) {
        $fillVolume = floatval($bom['fill_volume'] ?? $bom['batch_qty'] ?? 1) ?: 1;
        $uom = $bom['uom'] ?? $bom['batch_uom'] ?? 'PCS';
        $divisor = floatval($bom['batch_unit_divisor'] ?? 1000) ?: 1000;
        $isLegacy = !empty($bom['is_legacy_formula']);

        return [
            'is_legacy_formula' => $isLegacy,
            'fill_volume' => $fillVolume,
            'uom' => $uom,
            'batch_unit_divisor' => $divisor,
            'batch_qty' => $fillVolume,
            'batch_uom' => $uom,
            'batches_needed' => $isLegacy ? ($orderQty / $fillVolume) : 0,
            'bulk_batch' => $isLegacy ? 0 : (($orderQty * $fillVolume) / $divisor),
        ];
    }

    public function create($data, $items) {
        $pdo = self::getConnection();
        $pdo->beginTransaction();

        try {
            $stmt = $pdo->prepare("INSERT INTO lmr_orders (
                lmr_number, lmr_type, lmr_site, order_date, due_date, planned_start_date, priority,
                reference_no, lmr_status, customer_id, customer_code, customer_name,
                batch_lot_no, lot_series, lot_number, date_started, date_finished, expiry_date,
                po_number, bom_code, item_code, item_description, qty_ordered, bom_type, created_by
            ) VALUES (
                :lmr_number, :lmr_type, :lmr_site, :order_date, :due_date, :planned_start_date, :priority,
                :reference_no, :lmr_status, :customer_id, :customer_code, :customer_name,
                :batch_lot_no, :lot_series, :lot_number, :date_started, :date_finished, :expiry_date,
                :po_number, :bom_code, :item_code, :item_description, :qty_ordered, :bom_type, :created_by
            )");

            $stmt->execute([
                'lmr_number' => trim($data['lmr_number']),
                'lmr_type' => $data['lmr_type'] ?? 'Standard',
                'lmr_site' => $data['lmr_site'] ?? '001 - Sterling Technopark',
                'order_date' => $data['order_date'] ?? null,
                'due_date' => $data['due_date'] ?? null,
                'planned_start_date' => $data['planned_start_date'] ?? null,
                'priority' => (int) ($data['priority'] ?? 3),
                'reference_no' => $data['reference_no'] ?? null,
                'lmr_status' => $data['lmr_status'] ?? 'Planned',
                'customer_id' => $data['customer_id'] ?? null,
                'customer_code' => $data['customer_code'] ?? null,
                'customer_name' => $data['customer_name'] ?? null,
                'batch_lot_no' => $data['batch_lot_no'] ?? null,
                'lot_series' => $data['lot_series'] ?? null,
                'lot_number' => $data['lot_number'] ?? null,
                'date_started' => $data['date_started'] ?? null,
                'date_finished' => $data['date_finished'] ?? null,
                'expiry_date' => $data['expiry_date'] ?? null,
                'po_number' => $data['po_number'] ?? null,
                'bom_code' => $data['bom_code'] ?? null,
                'item_code' => $data['item_code'] ?? null,
                'item_description' => $data['item_description'] ?? null,
                'qty_ordered' => isset($data['qty_ordered']) && $data['qty_ordered'] !== '' && $data['qty_ordered'] !== null ? (float) $data['qty_ordered'] : null,
                'bom_type' => $data['bom_type'] ?? 'FG',
                'created_by' => $_SESSION['user_id'] ?? null
            ]);

            $lmrId = $pdo->lastInsertId();

            if (!empty($items)) {
                $itemStmt = $pdo->prepare("INSERT INTO lmr_order_items (
                    lmr_id, item_id, item_code, item_description, uom, item_type, site, qty_ordered, so_number, bom_code
                ) VALUES (
                    :lmr_id, :item_id, :item_code, :item_description, :uom, :item_type, :site, :qty_ordered, :so_number, :bom_code
                )");

                foreach ($items as $item) {
                    $itemStmt->execute([
                        'lmr_id' => $lmrId,
                        'item_id' => $item['item_id'] ?? null,
                        'item_code' => $item['item_code'] ?? null,
                        'item_description' => $item['item_description'] ?? null,
                        'uom' => $item['uom'] ?? null,
                        'item_type' => $item['item_type'] ?? null,
                        'site' => $item['site'] ?? '001 - Sterling Technopark',
                        'qty_ordered' => (float) ($item['qty_ordered'] ?? 0),
                        'so_number' => $item['so_number'] ?? null,
                        'bom_code' => $item['bom_code'] ?? null,
                    ]);
                }
            }

            $pdo->commit();
            return $lmrId;
        } catch (\Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public function update($lmrId, $data, $items) {
        $pdo = self::getConnection();
        $pdo->beginTransaction();

        try {
            $cur = $pdo->prepare("SELECT lmr_status FROM lmr_orders WHERE lmr_id = :lmr_id LIMIT 1");
            $cur->execute(['lmr_id' => $lmrId]);
            $oldStatus = $cur->fetchColumn();
            $newStatus = $data['lmr_status'] ?? 'Planned';

            $cur = $pdo->prepare("SELECT COUNT(*) FROM mrp_allocations WHERE lmr_id = :lmr_id AND status = 'active'");
            $cur->execute(['lmr_id' => $lmrId]);
            $hadActive = (int) $cur->fetchColumn() > 0;
            $oldTerminal = in_array($oldStatus, ['Completed', 'Cancelled'], true);
            $newTerminal = in_array($newStatus, ['Completed', 'Cancelled'], true);

            // Release BEFORE the item wipe: mrp_allocations.lri_id cascades away
            // with lmr_order_items, and that cascade does not return
            // the reserved stock — releasing first keeps qty_allocated honest.
            if ($hadActive || ($newTerminal && !$oldTerminal)) {
                $this->deallocateMaterials($lmrId);
            }

            // Consumed materials are given back if the LMR leaves Released
            // (edit reverts it to Planned, etc.). This must run before the
            // item wipe — consumed allocation rows carry the lots to return.
            if ($oldStatus === 'Released' && $newStatus !== 'Released' && $this->isMaterialsConsumed($lmrId)) {
                $this->returnMaterials($lmrId);
            }

            $stmt = $pdo->prepare("UPDATE lmr_orders SET
                lmr_number = :lmr_number, lmr_type = :lmr_type, lmr_site = :lmr_site,
                order_date = :order_date, due_date = :due_date, planned_start_date = :planned_start_date,
                priority = :priority, reference_no = :reference_no, lmr_status = :lmr_status,
                customer_id = :customer_id, customer_code = :customer_code, customer_name = :customer_name,
                batch_lot_no = :batch_lot_no, lot_series = :lot_series, lot_number = :lot_number,
                date_started = :date_started, date_finished = :date_finished, expiry_date = :expiry_date,
                po_number = :po_number, bom_code = :bom_code, item_code = :item_code,
                item_description = :item_description, qty_ordered = :qty_ordered, bom_type = :bom_type,
                updated_at = NOW()
                WHERE lmr_id = :lmr_id");

            $stmt->execute([
                'lmr_id' => $lmrId,
                'lmr_number' => trim($data['lmr_number']),
                'lmr_type' => $data['lmr_type'] ?? 'Standard',
                'lmr_site' => $data['lmr_site'] ?? '001 - Sterling Technopark',
                'order_date' => $data['order_date'] ?? null,
                'due_date' => $data['due_date'] ?? null,
                'planned_start_date' => $data['planned_start_date'] ?? null,
                'priority' => (int) ($data['priority'] ?? 3),
                'reference_no' => $data['reference_no'] ?? null,
                'lmr_status' => $data['lmr_status'] ?? 'Planned',
                'customer_id' => $data['customer_id'] ?? null,
                'customer_code' => $data['customer_code'] ?? null,
                'customer_name' => $data['customer_name'] ?? null,
                'batch_lot_no' => $data['batch_lot_no'] ?? null,
                'lot_series' => $data['lot_series'] ?? null,
                'lot_number' => $data['lot_number'] ?? null,
                'date_started' => $data['date_started'] ?? null,
                'date_finished' => $data['date_finished'] ?? null,
                'expiry_date' => $data['expiry_date'] ?? null,
                'po_number' => $data['po_number'] ?? null,
                'bom_code' => $data['bom_code'] ?? null,
                'item_code' => $data['item_code'] ?? null,
                'item_description' => $data['item_description'] ?? null,
                'qty_ordered' => isset($data['qty_ordered']) && $data['qty_ordered'] !== '' && $data['qty_ordered'] !== null ? (float) $data['qty_ordered'] : null,
                'bom_type' => $data['bom_type'] ?? 'FG',
            ]);

            $delStmt = $pdo->prepare("DELETE FROM lmr_order_items WHERE lmr_id = :lmr_id");
            $delStmt->execute(['lmr_id' => $lmrId]);

            if (!empty($items)) {
                $itemStmt = $pdo->prepare("INSERT INTO lmr_order_items (
                    lmr_id, item_id, item_code, item_description, uom, item_type, site, qty_ordered, so_number, bom_code
                ) VALUES (
                    :lmr_id, :item_id, :item_code, :item_description, :uom, :item_type, :site, :qty_ordered, :so_number, :bom_code
                )");

                foreach ($items as $item) {
                    $itemStmt->execute([
                        'lmr_id' => $lmrId,
                        'item_id' => $item['item_id'] ?? null,
                        'item_code' => $item['item_code'] ?? null,
                        'item_description' => $item['item_description'] ?? null,
                        'uom' => $item['uom'] ?? null,
                        'item_type' => $item['item_type'] ?? null,
                        'site' => $item['site'] ?? '001 - Sterling Technopark',
                        'qty_ordered' => (float) ($item['qty_ordered'] ?? 0),
                        'so_number' => $item['so_number'] ?? null,
                        'bom_code' => $item['bom_code'] ?? null,
                    ]);
                }
            }

            // Released LMRs no longer book a reservation on save — release now
            // consumes stock directly (see LmrController::update, which calls
            // consumeMaterials after the new lot allocations are saved).

            $pdo->commit();
            return $lmrId;
        } catch (\Exception $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public function findById($lmrId) {
        $sql = "SELECT * FROM lmr_orders WHERE lmr_id = :lmr_id LIMIT 1";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['lmr_id' => $lmrId]);
        return $stmt->fetch();
    }

    public function updateStatus($lmrId, $status) {
        $pdo = self::getConnection();
        $ownsTx = !$pdo->inTransaction();
        if ($ownsTx) {
            $pdo->beginTransaction();
        }
        try {
            $cur = $pdo->prepare("SELECT lmr_status FROM lmr_orders WHERE lmr_id = :lmr_id LIMIT 1");
            $cur->execute(['lmr_id' => $lmrId]);
            $oldStatus = $cur->fetchColumn();

            $terminal = ['Completed', 'Cancelled'];
            if ($oldStatus !== false
                && in_array($status, $terminal, true)
                && !in_array($oldStatus, $terminal, true)) {
                $this->deallocateMaterials($lmrId);
            }

            $sql = "UPDATE lmr_orders SET lmr_status = :status, updated_at = NOW() WHERE lmr_id = :lmr_id";
            $stmt = $pdo->prepare($sql);
            $result = $stmt->execute(['status' => $status, 'lmr_id' => $lmrId]);

            if ($ownsTx) {
                $pdo->commit();
            }
            return $result;
        } catch (\Exception $e) {
            if ($ownsTx) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public function allocateMaterials($lmrId) {
        $pdo = self::getConnection();
        $warehouseModel = new \App\Models\WarehouseModel();

        $items = $this->getItemsByLmrId($lmrId);

        foreach ($items as $item) {
            $bomCode = $item['bom_code'] ?? null;
            $qtyOrdered = floatval($item['qty_ordered'] ?? 0);

            if (empty($bomCode) || $qtyOrdered <= 0) continue;

            $bom = $warehouseModel->getBomByCode($bomCode);
            if (!$bom) continue;

            $components = $warehouseModel->getBOMComponentsWithStock([$bom['id']]);

            foreach ($components as $comp) {
                $requiredQty = round($this->computeRequiredQty($qtyOrdered, $bom, $comp), 4);

                if ($requiredQty <= 0) continue;

                $allocStmt = $pdo->prepare("
                    INSERT INTO mrp_allocations (lmr_id, lri_id, item_id, allocated_qty, status)
                    VALUES (:lmr_id, :lri_id, :item_id, :qty, 'active')
                    ON DUPLICATE KEY UPDATE
                        allocated_qty = allocated_qty + VALUES(allocated_qty),
                        lri_id = VALUES(lri_id),
                        status = 'active',
                        updated_at = NOW()
                ");
                $allocStmt->execute([
                    'lmr_id' => $lmrId,
                    'lri_id' => $item['lri_id'],
                    'item_id' => $comp['component_item_id'],
                    'qty' => $requiredQty,
                ]);

                $invStmt = $pdo->prepare("
                    INSERT INTO inventory_balances (item_id, site_code, qty_on_hand, qty_allocated)
                    VALUES (:item_id, :site_code, 0, :qty)
                    ON DUPLICATE KEY UPDATE
                        qty_allocated = qty_allocated + VALUES(qty_allocated),
                        updated_at = NOW()
                ");
                $invStmt->execute([
                    'item_id' => $comp['component_item_id'],
                    'site_code' => self::DEFAULT_SITE_CODE,
                    'qty' => $requiredQty,
                ]);
            }
        }
    }

    /**
     * Timestamp of the most recent CANCEL audit entry for this LMR
     * (used to detect edits made after a cancellation).
     */
    public function getLastCancelTime($lmrId) {
        $stmt = self::getConnection()->prepare("
            SELECT created_at FROM audit_logs
            WHERE action = 'CANCEL' AND target_type = 'lmr_order' AND target_id = :lmr_id
            ORDER BY log_id DESC LIMIT 1
        ");
        $stmt->execute(['lmr_id' => intval($lmrId)]);
        $at = $stmt->fetchColumn();
        return ($at === false || $at === null) ? null : (string) $at;
    }

    /**
     * Re-activate the operator's lot allocations after a cancel so a
     * re-release issues the exact same lots (consumeMaterials reads
     * status='active' rows only).
     */
    public function reactivateLotAllocations($lmrId) {
        $pdo = self::getConnection();
        $pdo->prepare("
            UPDATE lmr_lot_allocations
            SET status = 'active', updated_at = NOW()
            WHERE lmr_id = :lmr_id AND status IN ('returned', 'cancelled')
        ")->execute(['lmr_id' => intval($lmrId)]);
    }

    public function deallocateMaterials($lmrId) {
        $pdo = self::getConnection();

        $stmt = $pdo->prepare("SELECT item_id, allocated_qty FROM mrp_allocations WHERE lmr_id = :lmr_id AND status = 'active'");
        $stmt->execute(['lmr_id' => $lmrId]);
        $allocations = $stmt->fetchAll();

        foreach ($allocations as $alloc) {
            // Mirror allocateMaterials(): release only from the canonical site
            // row, otherwise every site row for the item gets decremented.
            $invStmt = $pdo->prepare("
                UPDATE inventory_balances
                SET qty_allocated = GREATEST(0, qty_allocated - :qty),
                    updated_at = NOW()
                WHERE item_id = :item_id AND site_code = :site_code
            ");
            $invStmt->execute([
                'item_id' => $alloc['item_id'],
                'site_code' => self::DEFAULT_SITE_CODE,
                'qty' => $alloc['allocated_qty'],
            ]);
        }

        $cancelStmt = $pdo->prepare("
            UPDATE mrp_allocations SET status = 'cancelled', updated_at = NOW()
            WHERE lmr_id = :lmr_id AND status = 'active'
        ");
        $cancelStmt->execute(['lmr_id' => $lmrId]);
    }

    /**
     * Has this LMR's release already consumed (issued) inventory?
     */
    public function isMaterialsConsumed($lmrId) {
        $stmt = self::getConnection()->prepare(
            "SELECT materials_consumed_at FROM lmr_orders WHERE lmr_id = :lmr_id LIMIT 1"
        );
        $stmt->execute(['lmr_id' => intval($lmrId)]);
        $at = $stmt->fetchColumn();
        return $at !== false && $at !== null;
    }

    /**
     * Fetched stock rows per lot for an item, FIFO oldest-received first.
     * Shared by the consume (issue) plan builder.
     */
    private function getFifoLots($itemId) {
        $stmt = self::getConnection()->prepare("
            SELECT s.lot_number,
                   SUM(GREATEST(s.qty_on_hand - s.qty_blocked, 0)) AS qty
            FROM inventory_stock s
            LEFT JOIN receiving_items r ON r.id = s.source_receiving_item_id
            WHERE s.item_id = :item_id AND s.status = 'PASSED'
            GROUP BY s.lot_number
            HAVING qty > 0
            ORDER BY (MAX(r.received_date) IS NULL) ASC,
                     MAX(r.received_date) ASC,
                     MIN(r.expiry_date) ASC
        ");
        $stmt->execute(['item_id' => intval($itemId)]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * One row of the release issue plan: take qty from an item's lot.
     * The deduction is distributed across the physical inventory_stock rows
     * of that lot (oldest first) because a lot may span several receiving
     * rows — a blanket UPDATE would subtract from every row at once.
     * Writes an OUT stock movement and adjusts the item-level
     * inventory_balances row (SOH down, qty_allocated down by the consumed
     * amount). lots with no lot number are issued but NOT recorded as an
     * allocation row (they cannot be individually returned later).
     */
    private function issueFromLot($lmrId, $lmrNumber, $itemId, $itemCode, $lotNumber, $qty, $lriId, $createdBy) {
        if ($qty <= 0) {
            return;
        }
        $pdo = self::getConnection();
        $hasLot = ($lotNumber !== null && trim((string) $lotNumber) !== '');
        $requested = $qty;

        // Distribute the deduction across the stock rows for this lot
        $rowsStmt = $pdo->prepare("
            SELECT stock_id, qty_on_hand
            FROM inventory_stock
            WHERE item_id = :item_id AND status = 'PASSED'
              AND ((:raw_null IS NULL AND lot_number IS NULL) OR lot_number = :lot_match)
            ORDER BY updated_at ASC, stock_id ASC
        ");
        $rowsStmt->execute([
            'item_id' => intval($itemId),
            'raw_null' => $hasLot ? 'LOT' : null,
            'lot_match' => $hasLot ? $lotNumber : '',
        ]);
        foreach ($rowsStmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if ($qty <= 1e-9) {
                break;
            }
            $take = min($qty, floatval($row['qty_on_hand']));
            if ($take <= 0) {
                continue;
            }
            $updStmt = $pdo->prepare("
                UPDATE inventory_stock
                SET qty_on_hand = GREATEST(0, qty_on_hand - :qty), updated_at = NOW()
                WHERE stock_id = :stock_id
            ");
            $updStmt->execute(['qty' => $take, 'stock_id' => intval($row['stock_id'])]);
            $qty -= $take;
        }

        $mvStmt = $pdo->prepare("
            INSERT INTO stock_movements (movement_type, item_id, site_code, qty, reference_type, reference_no, remarks, created_by, date_created)
            VALUES ('OUT', :item_id, :site_code, :qty_mv, 'LMR_ISSUE', :ref_no, :remarks, :created_by, NOW())
        ");
        $mvStmt->execute([
            'item_id' => intval($itemId),
            'site_code' => self::DEFAULT_SITE_CODE,
            'qty_mv' => $requested,
            'ref_no' => $lmrNumber,
            'remarks' => $hasLot ? ('LMR release issue — lot ' . $lotNumber) : 'LMR release issue — unnumbered lots',
            'created_by' => $createdBy,
        ]);

        $invStmt = $pdo->prepare("
            UPDATE inventory_balances
            SET qty_on_hand = GREATEST(0, qty_on_hand - :qty_soh),
                qty_allocated = GREATEST(0, qty_allocated - :qty_alloc),
                updated_at = NOW()
            WHERE item_id = :item_id AND site_code = :site_code
        ");
        $invStmt->execute([
            'qty_soh' => $requested,
            'qty_alloc' => $requested,
            'item_id' => intval($itemId),
            'site_code' => self::DEFAULT_SITE_CODE,
        ]);

        // Record the consumed row so a cancel after release can give the
        // stock back. Unnumbered lots are recorded with an empty lot number.
        $lotKey = $hasLot ? trim((string) $lotNumber) : '';
        $hasRow = $pdo->prepare("
            SELECT COUNT(*) FROM lmr_lot_allocations
            WHERE lmr_id = :lmr_id AND item_id = :item_id AND lot_number = :lot_number
              AND status IN ('active', 'consumed')
        ");
        $hasRow->execute([
            'lmr_id' => intval($lmrId),
            'item_id' => intval($itemId),
            'lot_number' => $lotKey,
        ]);
        if ((int) $hasRow->fetchColumn() === 0) {
            $insStmt = $pdo->prepare("
                INSERT INTO lmr_lot_allocations
                    (lmr_id, lri_id, item_id, item_code, lot_number, allocated_qty, status, created_by)
                VALUES (:lmr_id, :lri_id, :item_id, :item_code, :lot_number, :qty_alloc, 'consumed', :created_by)
            ");
            $insStmt->execute([
                'lmr_id' => intval($lmrId),
                'lri_id' => $lriId,
                'item_id' => intval($itemId),
                'item_code' => $itemCode,
                'lot_number' => $lotKey,
                'qty_alloc' => round($requested, 4),
                'created_by' => $createdBy,
            ]);
        }
    }

    /**
     * Release = materials are used in production.
     * Consumes this LMR's stock: operator lot allocations are issued from
     * their exact lots; any component without allocations is issued FIFO
     * (oldest received first) by the BOM-computed requirement. Every issued
     * lot is recorded as a 'consumed' lmr_lot_allocations row and an OUT
     * stock movement, inventory_stock + inventory_balances are deducted and
     * the item-level qty_allocated booking is reduced by the same amount.
     * Idempotent: no-op if the LMR was already marked consumed.
     */
    public function consumeMaterials($lmrId) {
        $lmrId = intval($lmrId);
        if ($lmrId <= 0 || $this->isMaterialsConsumed($lmrId)) {
            return;
        }
        $pdo = self::getConnection();

        $order = $this->findById($lmrId);
        if (!$order) {
            return;
        }
        $lmrNumber = $order['lmr_number'] ?? ('LMR-' . $lmrId);
        $createdBy = $_SESSION['user_id'] ?? null;

        // Issue plan from saved operator allocations
        $allocRows = $pdo->prepare("
            SELECT id, lri_id, item_id, item_code, lot_number, allocated_qty
            FROM lmr_lot_allocations
            WHERE lmr_id = :lmr_id AND status = 'active' AND allocated_qty > 0
        ");
        $allocRows->execute(['lmr_id' => $lmrId]);
        $activeAllocs = $allocRows->fetchAll(\PDO::FETCH_ASSOC);

        $plan = []; // item_id => ['allocated_total' => f, 'lots' => [lot => qty], 'item_code' => ..]
        foreach ($activeAllocs as $a) {
            $iid = intval($a['item_id']);
            if (!isset($plan[$iid])) {
                $plan[$iid] = ['allocated_total' => 0.0, 'lots' => [], 'item_code' => $a['item_code']];
            }
            $plan[$iid]['lots'][$a['lot_number']] = ($plan[$iid]['lots'][$a['lot_number']] ?? 0) + floatval($a['allocated_qty']);
            $plan[$iid]['allocated_total'] += floatval($a['allocated_qty']);
        }

        // Found lots get issued first; the LMR's own forced FIFO (or partial)
        // remainder comes from the BOM-computed requirement. Header-only LMRs
        // (no lmr_order_items rows) resolve their BOM from the header so a
        // legacy backfill still sweeps every component. Already-consumed
        // records from a prior partial run count toward the target.
        $consumedRows = $pdo->prepare("
            SELECT item_id, SUM(allocated_qty) AS issued
            FROM lmr_lot_allocations
            WHERE lmr_id = :lmr_id AND status = 'consumed'
            GROUP BY item_id
        ");
        $consumedRows->execute(['lmr_id' => $lmrId]);
        $alreadyIssued = [];
        foreach ($consumedRows->fetchAll(\PDO::FETCH_ASSOC) as $c) {
            $alreadyIssued[intval($c['item_id'])] = floatval($c['issued']);
        }

        $requiredByItem = [];
        $items = $this->getItemsForDisplay($lmrId);
        $warehouseModel = new \App\Models\WarehouseModel();
        foreach ($items as $item) {
            $bomCode = $item['bom_code'] ?? null;
            $qtyOrdered = floatval($item['qty_ordered'] ?? 0);
            if (empty($bomCode) || $qtyOrdered <= 0) {
                continue;
            }
            $bom = $warehouseModel->getBomByCode($bomCode);
            if (!$bom) {
                continue;
            }
            foreach ($warehouseModel->getBOMComponentsWithStock([$bom['id']]) as $comp) {
                $requiredQty = round($this->computeRequiredQty($qtyOrdered, $bom, $comp), 4);
                if ($requiredQty <= 0) {
                    continue;
                }
                $iid = intval($comp['component_item_id']);
                $requiredByItem[$iid] = ($requiredByItem[$iid] ?? 0) + $requiredQty;
            }
        }

        // Items with allocations but no computed requirement still issue
        // (whatever the operator allocated); items without allocations fall
        // back to FIFO of the unmet required amount.
        $issueTargets = [];
        foreach ($plan as $iid => $p) {
            $issueTargets[$iid] = max($p['allocated_total'], max(0.0, floatval($requiredByItem[$iid] ?? 0) - ($alreadyIssued[$iid] ?? 0)));
        }
        foreach ($requiredByItem as $iid => $req) {
            if (!isset($issueTargets[$iid])) {
                $issueTargets[$iid] = max(0.0, $req - ($alreadyIssued[$iid] ?? 0));
            }
        }

        foreach ($issueTargets as $iid => $totalToIssue) {
            if ($totalToIssue <= 0) {
                continue;
            }
            $remaining = $totalToIssue;
            $itemCode = $plan[$iid]['item_code'] ?? null;

            if (isset($plan[$iid])) {
                foreach ($plan[$iid]['lots'] as $lot => $qty) {
                    if ($remaining <= 1e-9) break;
                    $take = min($remaining, $qty);
                    $this->issueFromLot($lmrId, $lmrNumber, $iid, $itemCode, $lot, $take, null, $createdBy);
                    $remaining -= $take;
                }
            }

            if ($remaining > 1e-9) {
                foreach ($this->getFifoLots($iid) as $lotRow) {
                    if ($remaining <= 1e-9) break;
                    $take = min($remaining, floatval($lotRow['qty']));
                    if ($take <= 0) continue;
                    $this->issueFromLot($lmrId, $lmrNumber, $iid, $itemCode, $lotRow['lot_number'], $take, null, $createdBy);
                    $remaining -= $take;
                }
            }
        }

        // Flip the operator's active allocations to consumed (keeps history).
        $pdo->prepare("
            UPDATE lmr_lot_allocations
            SET status = 'consumed', updated_at = NOW()
            WHERE lmr_id = :lmr_id AND status = 'active'
        ")->execute(['lmr_id' => $lmrId]);

        $pdo->prepare("
            UPDATE lmr_orders SET materials_consumed_at = NOW(), updated_at = NOW()
            WHERE lmr_id = :lmr_id
        ")->execute(['lmr_id' => $lmrId]);
    }

    /**
     * Give back the materials a released LMR consumed (cancel after release,
     * or release edit reverting to Planned). Returns the exact lots recorded
     * by consumeMaterials, writes IN movements and restores the item-level
     * balance. Idempotent: no-op if nothing was consumed.
     */
    public function returnMaterials($lmrId) {
        $lmrId = intval($lmrId);
        if ($lmrId <= 0 || !$this->isMaterialsConsumed($lmrId)) {
            return;
        }
        $pdo = self::getConnection();

        $order = $this->findById($lmrId);
        $lmrNumber = $order['lmr_number'] ?? ('LMR-' . $lmrId);
        $createdBy = $_SESSION['user_id'] ?? null;

        $stmt = $pdo->prepare("
            SELECT item_id, item_code, lot_number, allocated_qty
            FROM lmr_lot_allocations
            WHERE lmr_id = :lmr_id AND status = 'consumed' AND allocated_qty > 0
        ");
        $stmt->execute(['lmr_id' => $lmrId]);
        $consumed = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($consumed as $c) {
            $qty = floatval($c['allocated_qty']);
            $iid = intval($c['item_id']);
            $lot = $c['lot_number'];

            $stockStmt = $pdo->prepare("
                UPDATE inventory_stock
                SET qty_on_hand = qty_on_hand + :qty, updated_at = NOW()
                WHERE item_id = :item_id AND lot_number = :lot_number AND status = 'PASSED'
            ");
            $stockStmt->execute(['qty' => $qty, 'item_id' => $iid, 'lot_number' => $lot]);
            if ($stockStmt->rowCount() === 0) {
                // Lot row was fully deleted meanwhile — recreate it.
                $insStmt = $pdo->prepare("
                    INSERT INTO inventory_stock
                        (item_id, site_code, lot_number, qty_on_hand, qty_blocked, qty_rejected, status, reference_type)
                    VALUES (:item_id, :site_code, :lot_number, :qty, 0, 0, 'PASSED', 'lmr_return')
                ");
                $insStmt->execute([
                    'item_id' => $iid,
                    'site_code' => self::DEFAULT_SITE_CODE,
                    'lot_number' => $lot,
                    'qty' => $qty,
                ]);
            }

            $mvStmt = $pdo->prepare("
                INSERT INTO stock_movements (movement_type, item_id, site_code, qty, reference_type, reference_no, remarks, created_by, date_created)
                VALUES ('IN', :item_id, :site_code, :qty, 'LMR_RETURN', :ref_no, :remarks, :created_by, NOW())
            ");
            $mvStmt->execute([
                'item_id' => $iid,
                'site_code' => self::DEFAULT_SITE_CODE,
                'qty' => $qty,
                'ref_no' => $lmrNumber,
                'remarks' => 'LMR cancel/restore — lot ' . $lot,
                'created_by' => $createdBy,
            ]);

            $invStmt = $pdo->prepare("
                UPDATE inventory_balances
                SET qty_on_hand = qty_on_hand + :qty_soh,
                    qty_allocated = qty_allocated + :qty_alloc,
                    updated_at = NOW()
                WHERE item_id = :item_id AND site_code = :site_code
            ");
            $invStmt->execute([
                'qty_soh' => $qty,
                'qty_alloc' => $qty,
                'item_id' => $iid,
                'site_code' => self::DEFAULT_SITE_CODE,
            ]);
        }

        $pdo->prepare("
            UPDATE lmr_lot_allocations
            SET status = 'returned', updated_at = NOW()
            WHERE lmr_id = :lmr_id AND status = 'consumed'
        ")->execute(['lmr_id' => $lmrId]);

        $pdo->prepare("
            UPDATE lmr_orders SET materials_consumed_at = NULL, updated_at = NOW()
            WHERE lmr_id = :lmr_id
        ")->execute(['lmr_id' => $lmrId]);
    }

    public function getLmrBomBreakdown($lmrId) {
        $warehouseModel = new \App\Models\WarehouseModel();
        $items = $this->getItemsForDisplay($lmrId);
        $breakdown = [];

        foreach ($items as $item) {
            $bomCode = $item['bom_code'] ?? null;
            $qtyOrdered = floatval($item['qty_ordered'] ?? 0);

            if (empty($bomCode)) {
                $breakdown[] = [
                    'lri_id' => $item['lri_id'],
                    'item_code' => $item['item_code'] ?? '-',
                    'item_description' => $item['item_description'] ?? '-',
                    'qty_ordered' => $qtyOrdered,
                    'bom_code' => null,
                    'bom_status' => 'no_bom',
                    'components' => [],
                ];
                continue;
            }

            $bom = $warehouseModel->getBomByCode($bomCode);
            if (!$bom) {
                $breakdown[] = [
                    'lri_id' => $item['lri_id'],
                    'item_code' => $item['item_code'] ?? '-',
                    'item_description' => $item['item_description'] ?? '-',
                    'qty_ordered' => $qtyOrdered,
                    'bom_code' => $bomCode,
                    'bom_status' => 'not_found',
                    'components' => [],
                ];
                continue;
            }

            $components = $warehouseModel->getBOMComponentsWithStock([$bom['id']]);

            $meta = $this->bomMeta($bom, $qtyOrdered);

            $componentDetails = [];
            $hasShortage = false;
            foreach ($components as $comp) {
                $dosage = floatval($comp['dosage_rate']);
                $wastage = floatval($comp['wastage_allowance_pct']);
                $requiredQty = $this->computeRequiredQty($qtyOrdered, $bom, $comp);
                $soh = floatval($comp['soh']);
                $allocated = floatval($comp['allocated']);
                $availableStock = max(0, $soh - $allocated);
                $shortage = round(max(0, $requiredQty - max(0, $soh)), 4);

                if ($shortage > 0) $hasShortage = true;

                $componentDetails[] = [
                    'component_item_id' => $comp['component_item_id'],
                    'item_code' => $comp['item_code'],
                    'item_description' => $comp['item_description'],
                    'item_uom' => $comp['item_uom'],
                    'item_type' => $comp['item_type'] ?? '',
                    'phase_code' => $comp['phase_code'] ?? '101',
                    'dosage_rate' => $dosage,
                    'wastage_pct' => $wastage,
                    'required_qty' => round($requiredQty, 4),
                    'soh' => $soh,
                    'allocated' => round($allocated, 4),
                    'net_available' => round($availableStock, 4),
                    'shortage' => $shortage,
                    'status' => $shortage > 0 ? 'lacking' : 'available',
                ];
            }

            $breakdown[] = [
                'lri_id' => $item['lri_id'],
                'item_code' => $item['item_code'] ?? '-',
                'item_description' => $item['item_description'] ?? '-',
                'qty_ordered' => $qtyOrdered,
                'bom_code' => $bomCode,
                'bom_status' => 'ok',
                'batch_qty' => $meta['batch_qty'],
                'batches_needed' => round($meta['batches_needed'], 4),
                'fill_volume' => $meta['fill_volume'],
                'uom' => $meta['uom'],
                'batch_unit_divisor' => $meta['batch_unit_divisor'],
                'is_legacy_formula' => $meta['is_legacy_formula'],
                'bulk_batch' => round($meta['bulk_batch'], 4),
                'components' => $componentDetails,
                'has_shortage' => $hasShortage,
            ];
        }

        return $breakdown;
    }

    public function validateMoRelease($lmrId) {
        $breakdown = $this->getLmrBomBreakdown($lmrId);
        $shortages = [];

        foreach ($breakdown as $item) {
            if ($item['bom_status'] === 'not_found') {
                $shortages[] = [
                    'item_code' => $item['item_code'],
                    'item_description' => $item['item_description'] ?? '',
                    'reason' => 'BOM "' . htmlspecialchars($item['bom_code']) . '" not found in system',
                    'required' => 0,
                    'available' => 0,
                    'short_by' => 0,
                    'uom' => '',
                ];
                continue;
            }
            if ($item['bom_status'] === 'no_bom') {
                continue;
            }
            foreach ($item['components'] as $comp) {
                if ($comp['status'] === 'lacking') {
                    $shortages[] = [
                        'item_code' => $comp['item_code'],
                        'item_description' => $comp['item_description'],
                    'required' => $comp['required_qty'],
                    'available' => $comp['soh'],
                    'short_by' => $comp['shortage'],
                        'uom' => $comp['item_uom'],
                    ];
                }
            }
        }

        return [
            'valid' => empty($shortages),
            'shortages' => $shortages,
        ];
    }

    public function getBomBreakdownForItem($itemId, $qty) {
        $warehouseModel = new \App\Models\WarehouseModel();
        $qty = floatval($qty);

        $bom = $warehouseModel->hasBOM($itemId);
        if (!$bom) {
            return [
                'bom_code' => null,
                'batch_qty' => 0,
                'batches_needed' => 0,
                'fill_volume' => 0,
                'uom' => '',
                'batch_unit_divisor' => 1000,
                'is_legacy_formula' => 0,
                'bulk_batch' => 0,
                'components' => [],
                'has_shortage' => false,
                'no_bom' => true,
                'not_found' => false,
            ];
        }

        $bomFull = $warehouseModel->getBomByCode($bom['bom_code']);
        if (!$bomFull) {
            return [
                'bom_code' => $bom['bom_code'],
                'batch_qty' => 0,
                'batches_needed' => 0,
                'fill_volume' => 0,
                'uom' => '',
                'batch_unit_divisor' => 1000,
                'is_legacy_formula' => 0,
                'bulk_batch' => 0,
                'components' => [],
                'has_shortage' => false,
                'no_bom' => false,
                'not_found' => true,
            ];
        }

        $components = $warehouseModel->getBOMComponentsWithStock([$bomFull['id']]);
        $meta = $this->bomMeta($bomFull, $qty);

        $componentDetails = [];
        $hasShortage = false;
        foreach ($components as $comp) {
            $dosage = floatval($comp['dosage_rate']);
            $wastage = floatval($comp['wastage_allowance_pct']);
            $requiredQty = $this->computeRequiredQty($qty, $bomFull, $comp);
            $soh = floatval($comp['soh']);
            $allocated = floatval($comp['allocated']);
            $availableStock = max(0, $soh - $allocated);
            $shortage = round(max(0, $requiredQty - max(0, $soh)), 4);

            if ($shortage > 0) $hasShortage = true;

            $componentDetails[] = [
                'component_item_id' => $comp['component_item_id'] ?? null,
                'item_code' => $comp['item_code'],
                'item_description' => $comp['item_description'],
                'item_uom' => $comp['item_uom'],
                'item_type' => $comp['item_type'] ?? '',
                'phase_code' => $comp['phase_code'] ?? '101',
                'dosage_rate' => $dosage,
                'wastage_pct' => $wastage,
                'required_qty' => round($requiredQty, 4),
                'soh' => $soh,
                'allocated' => round($allocated, 4),
                'net_available' => round($availableStock, 4),
                'status' => $shortage > 0 ? 'lacking' : 'available',
                'shortage' => $shortage,
            ];
        }

        return [
            'bom_code' => $bomFull['bom_code'],
            'bom_type' => ($bomFull['bom_item_type'] ?? '') === 'SFG' ? 'BULK' : 'FG',
            'batch_qty' => $meta['batch_qty'],
            'batches_needed' => round($meta['batches_needed'], 4),
            'fill_volume' => $meta['fill_volume'],
            'uom' => $meta['uom'],
            'batch_unit_divisor' => $meta['batch_unit_divisor'],
            'is_legacy_formula' => $meta['is_legacy_formula'],
            'bulk_batch' => round($meta['bulk_batch'], 4),
            'components' => $componentDetails,
            'has_shortage' => $hasShortage,
            'no_bom' => false,
            'not_found' => false,
        ];
    }
}
