<?php
namespace App\Models;

use App\Core\BaseModel;

class WarehouseModel extends BaseModel {
    protected $table = 'users';

    public function getByUsername($username) {
        $sql = "SELECT * FROM users WHERE username = :username AND `remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['username' => $username]);
        return $stmt->fetch();
    }

    public function getCustomers() {
        $sql = "SELECT * FROM customers WHERE `remove` = 0 AND status = 1 ORDER BY customer_code ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getItems() {
        $sql = "SELECT * FROM items WHERE `remove` = 0 AND status = 1 ORDER BY item_code ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getItemsByCustomer($customer_id) {
        $sql = "SELECT * FROM items WHERE `remove` = 0 AND status = 1 AND customer_id = :customer_id ORDER BY item_code ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['customer_id' => $customer_id]);
        return $stmt->fetchAll();
    }

    public function createPurchaseOrder($data) {
        $sql = "INSERT INTO purchase_orders (customer_po_number, customer_po_date, customer_id, requested_by, customer_terms, production_type, date_created) 
                VALUES (:customer_po_number, :customer_po_date, :customer_id, :requested_by, :customer_terms, :production_type, NOW())";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute([
            'customer_po_number' => $data['customer_po_number'],
            'customer_po_date' => $data['customer_po_date'],
            'customer_id' => $data['customer_id'],
            'requested_by' => $data['requested_by'],
            'customer_terms' => $data['customer_terms'] ?? 0,
            'production_type' => $data['production_type'] ?? 'normal'
        ]);
        return self::getConnection()->lastInsertId();
    }

    public function createPurchaseOrderItem($po_id, $item_id, $quantity, $unit_price, $uom = 'PCS') {
        $sql = "INSERT INTO purchase_order_items (po_id, item_id, quantity, unit_price, item_uom) 
                VALUES (:po_id, :item_id, :quantity, :unit_price, :item_uom)";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute([
            'po_id' => $po_id,
            'item_id' => $item_id,
            'quantity' => $quantity,
            'unit_price' => $unit_price,
            'item_uom' => $uom
        ]);
        
        $poi_id = self::getConnection()->lastInsertId();
        
        // Update the total quantity for the PO
        $this->updatePOTotalQuantity($po_id);
        
        return $poi_id;
    }
    
    public function updatePOTotalQuantity($po_id) {
        $sql = "UPDATE purchase_orders po 
                SET total_quantity = (
                    SELECT COALESCE(SUM(quantity), 0) 
                    FROM purchase_order_items 
                    WHERE po_id = :po_id
                )
                WHERE po.po_id = :po_id2";
        $stmt = self::getConnection()->prepare($sql);
        return $stmt->execute(['po_id' => $po_id, 'po_id2' => $po_id]);
    }

    public function updatePurchaseOrderItem($poi_id, $quantity, $item_id = null, $unit_price = null, $item_uom = null) {
        $fields = ['quantity' => $quantity, 'poi_id' => $poi_id];
        $set = "quantity = :quantity";
        if ($item_id !== null) {
            $set .= ", item_id = :item_id";
            $fields['item_id'] = $item_id;
        }
        if ($unit_price !== null) {
            $set .= ", unit_price = :unit_price";
            $fields['unit_price'] = $unit_price;
        }
        if ($item_uom !== null) {
            $set .= ", item_uom = :item_uom";
            $fields['item_uom'] = $item_uom;
        }
        $sql = "UPDATE purchase_order_items SET $set WHERE poi_id = :poi_id";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($fields);
        
        $poSql = "SELECT po_id FROM purchase_order_items WHERE poi_id = :poi_id";
        $poStmt = self::getConnection()->prepare($poSql);
        $poStmt->execute(['poi_id' => $poi_id]);
        $row = $poStmt->fetch();
        if ($row) {
            $this->updatePOTotalQuantity($row['po_id']);
        }
        
        return $stmt->rowCount();
    }

    public function getPurchaseOrders() {
        $sql = "SELECT po.*, c.customer_name, u.full_name as requested_by_name
                FROM purchase_orders po
                LEFT JOIN customers c ON po.customer_id = c.customer_id
                LEFT JOIN users u ON po.requested_by = u.user_id
                WHERE po.`remove` = 0
                ORDER BY CASE
                        WHEN po.manually_closed = 1
                            OR (SELECT COALESCE(SUM(poiS.delivered_quantity), 0) FROM purchase_order_items poiS WHERE poiS.po_id = po.po_id) >= (SELECT COALESCE(SUM(poiQ.quantity), 0) FROM purchase_order_items poiQ WHERE poiQ.po_id = po.po_id)
                            OR NOT EXISTS (SELECT 1 FROM purchase_order_items cci WHERE cci.po_id = po.po_id AND cci.manually_closed = 0 AND cci.delivered_quantity < cci.quantity) THEN 2
                        WHEN (SELECT COALESCE(SUM(poiD.delivered_quantity), 0) FROM purchase_order_items poiD WHERE poiD.po_id = po.po_id) > 0 THEN 0
                        ELSE 1
                    END ASC,
                    po.last_update DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getActivePOsForDashboard($limit = 5) {
        $sql = "SELECT po.*, c.customer_name, u.full_name as requested_by_name 
                FROM purchase_orders po 
                LEFT JOIN customers c ON po.customer_id = c.customer_id 
                LEFT JOIN users u ON po.requested_by = u.user_id 
                WHERE po.`remove` = 0 AND po.delivered_quantity < po.total_quantity
                AND po.production_type != 'advance'
                ORDER BY po.last_update DESC
                LIMIT :limit";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->bindValue(':limit', (int)$limit, \PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getPurchaseOrderById($id) {
        $sql = "SELECT po.*, c.customer_name, c.customer_code, c.customer_tin, c.customer_address
                FROM purchase_orders po 
                LEFT JOIN customers c ON po.customer_id = c.customer_id 
                WHERE po.po_id = :id AND po.`remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['id' => $id]);
        return $stmt->fetch();
    }

    public function getPurchaseOrderItems($po_id) {
        $sql = "SELECT poi.*, i.item_code, i.item_description, COALESCE(poi.item_uom, i.item_uom) as item_uom, i.uom_conversion 
            FROM purchase_order_items poi 
            LEFT JOIN items i ON poi.item_id = i.item_id 
            WHERE poi.po_id = :po_id AND i.remove = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['po_id' => $po_id]);
        $rows = $stmt->fetchAll();
        return $rows;
    }

    public function getPurchaseOrderItemById($poi_id) {
        $sql = "SELECT poi.*, i.item_code, i.item_description, COALESCE(poi.item_uom, i.item_uom) as item_uom, i.uom_conversion,
            po.po_number, po.customer_po_number, c.customer_name
            FROM purchase_order_items poi 
            LEFT JOIN items i ON poi.item_id = i.item_id 
            LEFT JOIN purchase_orders po ON poi.po_id = po.po_id
            LEFT JOIN customers c ON po.customer_id = c.customer_id
            WHERE poi.poi_id = :poi_id AND i.remove = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['poi_id' => $poi_id]);
        return $stmt->fetch();
    }

    public function getPurchaseOrderItemsByPOIds($poIds) {
        if (empty($poIds)) return [];
        $placeholders = implode(',', array_fill(0, count($poIds), '?'));
        $sql = "SELECT poi.*, i.item_code, i.item_description, COALESCE(poi.item_uom, i.item_uom) as item_uom, i.uom_conversion 
                FROM purchase_order_items poi 
                LEFT JOIN items i ON poi.item_id = i.item_id 
                WHERE poi.po_id IN ($placeholders) AND i.remove = 0
                ORDER BY poi.po_id, poi.produced_quantity DESC, poi.poi_id ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($poIds);
        $rows = $stmt->fetchAll();
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['po_id']][] = $row;
        }
        return $grouped;
    }

    public function createDelivery($data) {
        $conn = self::getConnection();
        $conn->beginTransaction();
        try {
        $lotItems = json_decode($data['lot_items'] ?? '[]', true);
        $actualDeliveryQty = intval($data['delivery_quantity']);

        if (is_array($lotItems) && count($lotItems) > 0) {
            $actualDeliveryQty = 0;
            $perPoi = [];
            foreach ($lotItems as $li) {
                $qty = intval($li['qty'] ?? 0);
                $actualDeliveryQty += $qty;
                $poiId = $li['poi_id'] ?? null;
                if ($poiId) {
                    $perPoi[$poiId] = ($perPoi[$poiId] ?? 0) + $qty;
                }
            }
        } else {
            $perPoi = [];
        }

        $sql = "INSERT INTO deliveries (po_id, poi_id, lot_id, delivered_by, delivery_date, delivery_quantity, dr_number, plate_number, vehicle_type, logistic_provider, lot_items, remarks, is_over_shipment) 
                VALUES (:po_id, :poi_id, :lot_id, :delivered_by, :delivery_date, :delivery_quantity, :dr_number, :plate_number, :vehicle_type, :logistic_provider, :lot_items, :remarks, :is_over_shipment)";
        $stmt = $conn->prepare($sql);
        $stmt->execute([
            'po_id' => $data['po_id'],
            'poi_id' => $data['poi_id'] ?? null,
            'lot_id' => $data['lot_id'] ?? null,
            'delivered_by' => $data['delivered_by'],
            'delivery_date' => $data['delivery_date'],
            'delivery_quantity' => $actualDeliveryQty,
            'dr_number' => $data['dr_number'] ?? null,
            'plate_number' => $data['plate_number'] ?? null,
            'vehicle_type' => $data['vehicle_type'] ?? null,
            'logistic_provider' => $data['logistic_provider'] ?? null,
            'lot_items' => $data['lot_items'] ?? null,
            'remarks' => $data['remarks'] ?? '',
            'is_over_shipment' => $data['is_over_shipment'] ?? 0
        ]);
        $deliveryId = $conn->lastInsertId();

        if (!empty($perPoi)) {
            foreach ($perPoi as $poiId => $qty) {
                $conn->prepare("UPDATE purchase_order_items poi SET delivered_quantity = GREATEST(0,
                    (SELECT COALESCE(SUM(d.delivery_quantity), 0) FROM deliveries d
                    WHERE d.poi_id = poi.poi_id AND d.`remove` = 0)
                    - COALESCE((SELECT SUM(b.quantity) FROM backloads b WHERE b.poi_id = poi.poi_id AND b.`remove` = 0), 0)
                ) WHERE poi.poi_id = :poi_id")
                    ->execute(['poi_id' => $poiId]);
            }
        } elseif (!empty($data['poi_id'])) {
            $conn->prepare("UPDATE purchase_order_items poi SET delivered_quantity = GREATEST(0,
                (SELECT COALESCE(SUM(d.delivery_quantity), 0) FROM deliveries d
                WHERE d.poi_id = poi.poi_id AND d.`remove` = 0)
                - COALESCE((SELECT SUM(b.quantity) FROM backloads b WHERE b.poi_id = poi.poi_id AND b.`remove` = 0), 0)
            ) WHERE poi.poi_id = :poi_id")
                ->execute(['poi_id' => $data['poi_id']]);
        }

        $conn->prepare("UPDATE purchase_orders po SET delivered_quantity = (
            SELECT COALESCE(SUM(delivered_quantity), 0) FROM purchase_order_items WHERE po_id = :po_id
        ) WHERE po.po_id = :po_id2")
            ->execute(['po_id' => $data['po_id'], 'po_id2' => $data['po_id']]);

        if (!empty($data['po_id'])) {
            $this->recalculatePODeliveryStatus($data['po_id']);
        }

        $conn->commit();
        return $deliveryId;
        } catch (\Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function recalculatePODeliveryStatus($poId) {
        $poId = intval($poId);
        if ($poId <= 0) return false;

        $conn = self::getConnection();
        $itemStmt = $conn->prepare("SELECT poi_id, quantity FROM purchase_order_items WHERE po_id = :po_id");
        $itemStmt->execute(['po_id' => $poId]);
        $poItems = $itemStmt->fetchAll();
        if (empty($poItems)) return false;

        $deliveredByPoi = [];
        $deliveryStmt = $conn->prepare("SELECT poi_id, delivery_quantity, lot_items FROM deliveries
                WHERE po_id = :po_id AND `remove` = 0");
        $deliveryStmt->execute(['po_id' => $poId]);
        while ($delivery = $deliveryStmt->fetch()) {
            $lotItems = json_decode($delivery['lot_items'] ?? '', true);
            if (is_array($lotItems) && !empty($lotItems)) {
                foreach ($lotItems as $lotItem) {
                    $poiId = intval($lotItem['poi_id'] ?? 0);
                    if ($poiId > 0) {
                        $deliveredByPoi[$poiId] = ($deliveredByPoi[$poiId] ?? 0) + intval($lotItem['qty'] ?? 0);
                    }
                }
            } elseif (!empty($delivery['poi_id'])) {
                $poiId = intval($delivery['poi_id']);
                $deliveredByPoi[$poiId] = ($deliveredByPoi[$poiId] ?? 0) + intval($delivery['delivery_quantity'] ?? 0);
            }
        }

        $backloadStmt = $conn->prepare("SELECT poi_id, SUM(quantity) AS quantity FROM backloads
                WHERE po_id = :po_id AND `remove` = 0 GROUP BY poi_id");
        $backloadStmt->execute(['po_id' => $poId]);
        while ($backload = $backloadStmt->fetch()) {
            $poiId = intval($backload['poi_id'] ?? 0);
            if ($poiId > 0) {
                $deliveredByPoi[$poiId] = max(0, ($deliveredByPoi[$poiId] ?? 0) - intval($backload['quantity'] ?? 0));
            }
        }

        $totalDelivered = 0;
        $allItemsComplete = true;
        foreach ($poItems as $poItem) {
            $poiId = intval($poItem['poi_id']);
            $delivered = max(0, intval($deliveredByPoi[$poiId] ?? 0));
            $ordered = intval($poItem['quantity'] ?? 0);
            $totalDelivered += $delivered;
            if ($delivered < $ordered) $allItemsComplete = false;
            $conn->prepare("UPDATE purchase_order_items SET delivered_quantity = :delivered WHERE poi_id = :poi_id")
                ->execute(['delivered' => $delivered, 'poi_id' => $poiId]);
        }

        $conn->prepare("UPDATE purchase_orders SET delivered_quantity = :delivered WHERE po_id = :po_id")
            ->execute(['delivered' => $totalDelivered, 'po_id' => $poId]);

        $hasCompletedAt = (bool)$conn->query("SHOW COLUMNS FROM purchase_orders LIKE 'completed_at'")->fetch();
        if ($allItemsComplete) {
            if ($hasCompletedAt) {
                $conn->prepare("UPDATE purchase_orders SET status = 'delivered', completed_at = COALESCE(completed_at, NOW()) WHERE po_id = :po_id")
                    ->execute(['po_id' => $poId]);
            } else {
                $conn->prepare("UPDATE purchase_orders SET status = 'delivered' WHERE po_id = :po_id")
                    ->execute(['po_id' => $poId]);
            }
        } elseif ($hasCompletedAt) {
            $conn->prepare("UPDATE purchase_orders SET status = CASE WHEN :delivered > 0 THEN 'accepted' ELSE 'pending' END,
                    completed_at = NULL WHERE po_id = :po_id")
                ->execute(['delivered' => $totalDelivered, 'po_id' => $poId]);
        } else {
            $conn->prepare("UPDATE purchase_orders SET status = CASE WHEN :delivered > 0 THEN 'accepted' ELSE 'pending' END
                    WHERE po_id = :po_id")
                ->execute(['delivered' => $totalDelivered, 'po_id' => $poId]);
        }
        return true;
    }

    public function getDeliveryById($delivery_id) {
        $sql = "SELECT d.*, po.customer_po_number, po.total_quantity, po.delivered_quantity, 
                       po.customer_terms, po.customer_id,
                       c.customer_name, c.customer_code, c.customer_address, c.customer_tin,
                       u.full_name as delivered_by_name,
                       i.item_code as delivery_item_code, i.item_description as delivery_item_description,
                       COALESCE(poi.item_uom, i.item_uom) as item_uom, i.uom_conversion,
                       l.lot_number
                FROM deliveries d 
                LEFT JOIN purchase_orders po ON d.po_id = po.po_id 
                LEFT JOIN customers c ON po.customer_id = c.customer_id 
                LEFT JOIN users u ON d.delivered_by = u.user_id
                LEFT JOIN purchase_order_items poi ON d.poi_id = poi.poi_id
                LEFT JOIN items i ON poi.item_id = i.item_id
                LEFT JOIN production_lots l ON d.lot_id = l.lot_id
                WHERE d.delivery_id = :delivery_id AND d.`remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['delivery_id' => $delivery_id]);
        return $stmt->fetch();
    }

    public function getDeliveries() {
        $sql = "SELECT d.*, po.customer_po_number, po.customer_po_date, po.total_quantity, po.delivered_quantity, po.production_type, c.customer_name,
                   poi.quantity as item_quantity, i.item_code, i.item_description, COALESCE(poi.item_uom, i.item_uom) as item_uom, i.uom_conversion, pl.lot_number,
                   u.full_name as delivered_by_name
            FROM deliveries d 
            LEFT JOIN purchase_orders po ON d.po_id = po.po_id 
            LEFT JOIN customers c ON po.customer_id = c.customer_id 
            LEFT JOIN purchase_order_items poi ON d.poi_id = poi.poi_id
            LEFT JOIN items i ON poi.item_id = i.item_id
            LEFT JOIN production_lots pl ON d.lot_id = pl.lot_id
            LEFT JOIN users u ON d.delivered_by = u.user_id
            WHERE d.`remove` = 0
            ORDER BY d.date_created DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function deleteDelivery($deliveryId) {
        $conn = self::getConnection();
        $stmt = $conn->prepare("SELECT delivery_id, po_id, poi_id, lot_items FROM deliveries WHERE delivery_id = :delivery_id AND `remove` = 0");
        $stmt->execute(['delivery_id' => $deliveryId]);
        $delivery = $stmt->fetch();
        if (!$delivery) return false;

        $conn->beginTransaction();
        try {
            $conn->prepare("UPDATE deliveries SET `remove` = 1 WHERE delivery_id = :delivery_id")
                ->execute(['delivery_id' => $deliveryId]);

            $poiIds = [];
            if (!empty($delivery['poi_id'])) {
                $poiIds[] = $delivery['poi_id'];
            }
            $lotItems = json_decode($delivery['lot_items'] ?? '[]', true);
            if (is_array($lotItems)) {
                foreach ($lotItems as $li) {
                    if (!empty($li['poi_id']) && !in_array($li['poi_id'], $poiIds)) {
                        $poiIds[] = $li['poi_id'];
                    }
                }
            }

            foreach ($poiIds as $poiId) {
                $conn->prepare("UPDATE purchase_order_items poi SET delivered_quantity = GREATEST(0,
                    (SELECT COALESCE(SUM(d.delivery_quantity), 0) FROM deliveries d
                    WHERE d.poi_id = poi.poi_id AND d.`remove` = 0)
                    - COALESCE((SELECT SUM(b.quantity) FROM backloads b WHERE b.poi_id = poi.poi_id AND b.`remove` = 0), 0)
                ) WHERE poi.poi_id = :poi_id")
                    ->execute(['poi_id' => $poiId]);
            }

            if (!empty($delivery['po_id'])) {
                $conn->prepare("UPDATE purchase_orders po SET delivered_quantity = (
                    SELECT COALESCE(SUM(delivered_quantity), 0) FROM purchase_order_items WHERE po_id = :po_id
                ) WHERE po.po_id = :po_id2")
                    ->execute(['po_id' => $delivery['po_id'], 'po_id2' => $delivery['po_id']]);
                $this->recalculatePODeliveryStatus($delivery['po_id']);
            }

            $conn->commit();
            return true;
        } catch (\Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function deleteProductionHistory($historyId) {
        $conn = self::getConnection();
        $stmt = $conn->prepare("SELECT poi_id, po_id, added_quantity, lot_number, item_id FROM production_history WHERE history_id = :history_id");
        $stmt->execute(['history_id' => $historyId]);
        $history = $stmt->fetch();
        if (!$history) return false;

        $conn->beginTransaction();
        try {
            // 1. Revoke stock: strip the added quantity from Stock on Hand / inventory
            if (!empty($history['lot_number'])) {
                if (!empty($history['poi_id'])) {
                    $conn->prepare("UPDATE production_lots SET quantity_produced = GREATEST(0, quantity_produced - :removed_qty)
                        WHERE poi_id = :poi_id AND lot_number = :lot_number AND `is_removed` = 0")
                        ->execute([
                            'removed_qty' => $history['added_quantity'],
                            'poi_id' => $history['poi_id'],
                            'lot_number' => $history['lot_number']
                        ]);
                } elseif (!empty($history['item_id'])) {
                    // Independent FG lot: revoke by item + lot
                    $conn->prepare("UPDATE production_lots SET quantity_produced = GREATEST(0, quantity_produced - :removed_qty)
                        WHERE item_id = :item_id AND lot_number = :lot_number AND `is_removed` = 0")
                        ->execute([
                            'removed_qty' => $history['added_quantity'],
                            'item_id' => $history['item_id'],
                            'lot_number' => $history['lot_number']
                        ]);
                }
            }

            // 2. Purge lot tracking: empty lot rows vanish completely when unreferenced
            if (!empty($history['lot_number'])) {
                $purgeCondition = "`is_removed` = 0 AND quantity_produced <= 0 AND lot_number = :lot_number";
                $purgeParams = ['lot_number' => $history['lot_number']];
                if (!empty($history['poi_id'])) {
                    $purgeCondition .= " AND poi_id = :poi_id";
                    $purgeParams['poi_id'] = $history['poi_id'];
                }
                $purgeGet = $conn->prepare("SELECT lot_id FROM production_lots WHERE $purgeCondition");
                $purgeGet->execute($purgeParams);
                foreach ($purgeGet->fetchAll() as $lotRow) {
                    // Only soft-remove if deliveries or backloads still reference the lot
                    $refCheck = $conn->prepare("SELECT
                        (SELECT COUNT(*) FROM deliveries WHERE lot_id = :lot_id1 AND `remove` = 0) +
                        (SELECT COUNT(*) FROM backloads WHERE lot_id = :lot_id2 AND `remove` = 0) as refs");
                    $refCheck->execute(['lot_id1' => $lotRow['lot_id'], 'lot_id2' => $lotRow['lot_id']]);
                    if ((int)$refCheck->fetchColumn() === 0) {
                        $conn->prepare("DELETE FROM production_lots WHERE lot_id = :lot_id")
                            ->execute(['lot_id' => $lotRow['lot_id']]);
                    } else {
                        $conn->prepare("UPDATE production_lots SET `is_removed` = 1 WHERE lot_id = :lot_id")
                            ->execute(['lot_id' => $lotRow['lot_id']]);
                    }
                }
            }

            // 2b. Orphan purge: remove leftover lot rows of this lot that no active
            //     production history entry backs anymore (e.g. residue from edits/tests)
            if (!empty($history['lot_number'])) {
                $scopeItem = null;
                if (!empty($history['poi_id'])) {
                    $scopeItem = self::getConnection()->prepare("SELECT item_id FROM purchase_order_items WHERE poi_id = :poi_id");
                    $scopeItem->execute(['poi_id' => $history['poi_id']]);
                    $scopeItem = $scopeItem->fetchColumn() ?: ($history['item_id'] ?: null);
                } else {
                    $scopeItem = $history['item_id'] ?: null;
                }
                if ($scopeItem) {
                    $orphanGet = $conn->prepare("SELECT pl.lot_id, pl.quantity_produced FROM production_lots pl
                        WHERE pl.lot_number = :lot_number AND pl.`is_removed` = 0
                          AND (pl.item_id = :item_id OR pl.poi_id IN (SELECT poi_id FROM purchase_order_items WHERE item_id = :item_id2))");
                    $orphanGet->execute(['lot_number' => $history['lot_number'], 'item_id' => $scopeItem, 'item_id2' => $scopeItem]);
                    foreach ($orphanGet->fetchAll() as $orphan) {
                        $histCheck = $conn->prepare("SELECT COUNT(*) FROM production_history ph
                            WHERE ph.`is_removed` = 0 AND ph.lot_number = :lot_number
                              AND (ph.item_id = :item_id OR ph.poi_id IN (SELECT poi_id FROM purchase_order_items WHERE item_id = :item_id2))");
                        $histCheck->execute(['lot_number' => $history['lot_number'], 'item_id' => $scopeItem, 'item_id2' => $scopeItem]);
                        if ((int)$histCheck->fetchColumn() === 0) {
                            $refCheck = $conn->prepare("SELECT
                                (SELECT COUNT(*) FROM deliveries WHERE lot_id = :lot_id1 AND `remove` = 0) +
                                (SELECT COUNT(*) FROM backloads WHERE lot_id = :lot_id2 AND `remove` = 0) as refs");
                            $refCheck->execute(['lot_id1' => $orphan['lot_id'], 'lot_id2' => $orphan['lot_id']]);
                            if ((int)$refCheck->fetchColumn() === 0) {
                                $conn->prepare("DELETE FROM production_lots WHERE lot_id = :lot_id")
                                    ->execute(['lot_id' => $orphan['lot_id']]);
                            } else {
                                $conn->prepare("UPDATE production_lots SET `is_removed` = 1, quantity_produced = 0 WHERE lot_id = :lot_id")
                                    ->execute(['lot_id' => $orphan['lot_id']]);
                            }
                        }
                    }
                }
            }

            // 3. Cascade produced counts on PO item and PO
            if (!empty($history['poi_id'])) {
                $this->recalculateProducedQuantity($history['poi_id'], $conn);
            } elseif (!empty($history['item_id'])) {
                // Recalculate produced_quantity for any PO items that carried this lot's stock
                $fixStmt = $conn->prepare("UPDATE purchase_order_items poi
                    SET produced_quantity = (
                        SELECT COALESCE(SUM(pl.quantity_produced), 0) FROM production_lots pl
                        WHERE pl.poi_id = poi.poi_id AND pl.`is_removed` = 0
                    )
                    WHERE poi.item_id = :item_id AND poi.`produced_quantity` > 0");
                $fixStmt->execute(['item_id' => $history['item_id']]);
                $fixStmt = $conn->prepare("UPDATE purchase_orders po
                    SET produced_quantity = (SELECT COALESCE(SUM(produced_quantity), 0) FROM purchase_order_items WHERE po_id = po.po_id)
                    WHERE po.po_id IN (SELECT DISTINCT po_id FROM purchase_order_items WHERE item_id = :item_id)");
                $fixStmt->execute(['item_id' => $history['item_id']]);
            }

            // 4. Remove related records so no residual trace remains
            $conn->prepare("DELETE FROM production_reports WHERE history_id = :history_id")
                ->execute(['history_id' => $historyId]);

            // 5. Hard delete the production history record itself
            $conn->prepare("DELETE FROM production_history WHERE history_id = :history_id")
                ->execute(['history_id' => $historyId]);

            // 6. Final guard: re-sync the lot group so quantities can never drift
            if (!empty($history['item_id']) && !empty($history['lot_number'])) {
                $this->reconcileLotGroup($history['item_id'], $history['lot_number'], $conn);
            }

            $conn->commit();
            return true;
        } catch (\Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function getNextPONumber() {
        $sql = "SELECT MAX(CAST(SUBSTRING(customer_po_number, 4) AS UNSIGNED)) as max_num FROM purchase_orders WHERE `remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        $result = $stmt->fetch();
        $next = ($result['max_num'] ?? 0) + 1;
        return 'PO-' . str_pad($next, 5, '0', STR_PAD_LEFT);
    }

    public function updateProducedQuantity($po_id, $added_quantity, $user_id) {
        $conn = self::getConnection();
        $conn->beginTransaction();
        try {
        $stmt = $conn->prepare("SELECT produced_quantity FROM purchase_orders WHERE po_id = :po_id FOR UPDATE");
        $stmt->execute(['po_id' => $po_id]);
        $po = $stmt->fetch();
        $previous_quantity = $po['produced_quantity'] ?? 0;
        $new_quantity = $previous_quantity + $added_quantity;
        
        $conn->prepare("UPDATE purchase_orders SET produced_quantity = :produced_quantity WHERE po_id = :po_id")
            ->execute(['produced_quantity' => $new_quantity, 'po_id' => $po_id]);
        
        $conn->prepare("INSERT INTO production_history (po_id, user_id, previous_quantity, added_quantity, new_quantity, date_created) VALUES (:po_id, :user_id, :previous_quantity, :added_quantity, :new_quantity, NOW())")
            ->execute([
                'po_id' => $po_id,
                'user_id' => $user_id,
                'previous_quantity' => $previous_quantity,
                'added_quantity' => $added_quantity,
                'new_quantity' => $new_quantity
            ]);
        
        $conn->commit();
        return true;
        } catch (\Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function recalculateProducedQuantity($poiId, $conn = null) {
        return $this->recalculateProducedQuantityFromDelivery($poiId, $conn);
    }

    public function updateItemProducedQuantity($poi_id, $added_quantity, $user_id = null, $lot_number = null, $item_description = null, $sts_ref = null, $extraStsData = []) {
        $conn = self::getConnection();

        $stmt = $conn->prepare("SELECT produced_quantity, po_id FROM purchase_order_items WHERE poi_id = :poi_id");
        $stmt->execute(['poi_id' => $poi_id]);
        $item = $stmt->fetch();
        $previous_quantity = $item['produced_quantity'] ?? 0;
        $new_quantity = $previous_quantity + $added_quantity;

        $this->recalculateProducedQuantity($poi_id, $conn);

        if ($item) {
            $stmt2 = $conn->prepare("SELECT produced_quantity FROM purchase_order_items WHERE poi_id = :poi_id");
            $stmt2->execute(['poi_id' => $poi_id]);
            $new_quantity = intval($stmt2->fetchColumn());

            if ($user_id) {
                $shift = $extraStsData['shift'] ?? null;
                $rejectStatus = $extraStsData['reject_status'] ?? null;
                $stsRemarks = $extraStsData['sts_remarks'] ?? null;
                $pcsPerCase = $extraStsData['pcs_per_case'] ?? null;
                $preparedByName = $extraStsData['prepared_by_name'] ?? null;
                $checkedByName = $extraStsData['checked_by_name'] ?? null;
                $receivedByName = $extraStsData['received_by_name'] ?? null;

                $conn->prepare("INSERT INTO production_history (po_id, poi_id, lot_number, item_description, sts_ref, shift, reject_status, sts_remarks, pcs_per_case, prepared_by_name, checked_by_name, received_by_name, user_id, previous_quantity, added_quantity, new_quantity, date_created) 
                    VALUES (:po_id, :poi_id, :lot_number, :item_description, :sts_ref, :shift, :reject_status, :sts_remarks, :pcs_per_case, :prepared_by_name, :checked_by_name, :received_by_name, :user_id, :previous_quantity, :added_quantity, :new_quantity, NOW())")
                    ->execute([
                        'po_id' => $item['po_id'],
                        'poi_id' => $poi_id,
                        'lot_number' => $lot_number,
                        'item_description' => $item_description,
                        'sts_ref' => $sts_ref,
                        'shift' => $shift,
                        'reject_status' => $rejectStatus,
                        'sts_remarks' => $stsRemarks,
                        'pcs_per_case' => $pcsPerCase,
                        'prepared_by_name' => $preparedByName,
                        'checked_by_name' => $checkedByName,
                        'received_by_name' => $receivedByName,
                        'user_id' => $user_id,
                        'previous_quantity' => $previous_quantity,
                        'added_quantity' => $added_quantity,
                        'new_quantity' => $new_quantity
                    ]);
            }
        }
        return true;
    }

    public function getProductionHistory() {
        $sql = "SELECT ph.*, po.customer_po_number, po.production_type, c.customer_name, u.full_name,
                UNIX_TIMESTAMP(ph.date_created) + 300 as undo_deadline,
                (ph.date_created >= NOW() - INTERVAL 5 MINUTE) as undo_available,
                    eu.full_name as edited_by_name, ph.date_edited,
                    pr.report_id, pr.status as report_status, pr.reason as report_reason,
                    pr.report_type as report_type, pr.new_lot_number as resolved_lot,
                    poi.quantity as ordered_quantity, poi.produced_quantity as poi_produced_quantity,
                    ph.qc_remark, ph.qc_inspected_by, ph.qc_inspected_at,
                    ph.qc_inspector_name,
                    ph.qa_remark, ph.qa_inspected_by, ph.qa_inspected_at,
                    ph.qa_inspector_name,
                    COALESCE(i.item_code, ifa.item_code) as item_code
                FROM production_history ph 
                LEFT JOIN purchase_orders po ON ph.po_id = po.po_id 
                LEFT JOIN customers c ON po.customer_id = c.customer_id 
                LEFT JOIN users u ON ph.user_id = u.user_id
                LEFT JOIN users eu ON ph.edited_by = eu.user_id
                LEFT JOIN production_reports pr ON ph.history_id = pr.history_id AND pr.status = 'pending'
                LEFT JOIN purchase_order_items poi ON ph.poi_id = poi.poi_id
                LEFT JOIN items i ON ph.item_id = i.item_id
                LEFT JOIN items ifa ON ph.item_description = ifa.item_description AND ph.item_id IS NULL
                WHERE ph.is_removed = 0
                ORDER BY ph.date_created ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $transferredLots = self::getConnection()->query("
            SELECT pl.item_id, pl.po_id as target_po_id, pl.poi_id, pl.lot_number, i.item_description, SUM(pl.quantity_produced) as transfer_qty, po.customer_po_number as source_po_number
            FROM production_lots pl
            LEFT JOIN purchase_order_items poi ON pl.poi_id = poi.poi_id
            LEFT JOIN items i ON poi.item_id = i.item_id
            LEFT JOIN purchase_orders po ON pl.transferred_from_po_id = po.po_id
            WHERE pl.transferred_from_po_id IS NOT NULL AND pl.is_removed = 0
            GROUP BY pl.item_id, pl.po_id, pl.poi_id, pl.lot_number, i.item_description, po.customer_po_number
        ")->fetchAll(\PDO::FETCH_ASSOC);
        $transferredMap = [];
        foreach ($transferredLots as $tl) {
            $key = ($tl['item_id'] ?? 0) . '|' . $tl['lot_number'];
            $transferredMap[$key] = ['qty' => (int)$tl['transfer_qty'], 'source' => $tl['source_po_number'] ?? ''];
        }

        $lotItemTotals = [];
        foreach ($rows as &$row) {
            $lot = $row['lot_number'] ?? '';
            $lotItemKey = ($row['item_id'] ?? 0) . '|' . $lot;

            if (!isset($lotItemTotals[$lotItemKey])) {
                if (isset($transferredMap[$lotItemKey]) && !empty($transferredMap[$lotItemKey]['qty'])) {
                    $lotItemTotals[$lotItemKey] = $transferredMap[$lotItemKey]['qty'];
                    $row['transfer_source_po'] = $transferredMap[$lotItemKey]['source'];
                    $row['transfer_qty'] = $transferredMap[$lotItemKey]['qty'];
                } else {
                    $lotItemTotals[$lotItemKey] = 0;
                }
            }
            $row['computed_prev_lot_qty'] = $lotItemTotals[$lotItemKey];
            $lotItemTotals[$lotItemKey] += $row['added_quantity'];
            $row['computed_new_lot_qty'] = $lotItemTotals[$lotItemKey];
        }
        unset($row);

        usort($rows, function ($first, $second) {
            $dateComparison = strcmp($second['date_created'] ?? '', $first['date_created'] ?? '');
            return $dateComparison !== 0
                ? $dateComparison
                : ((int)($second['history_id'] ?? 0) <=> (int)($first['history_id'] ?? 0));
        });
        return array_values($rows);
    }

    public function getProductionHistoryById($historyId) {
        $stmt = self::getConnection()->prepare("SELECT history_id, poi_id, po_id, lot_number, added_quantity, previous_quantity, new_quantity, item_id, item_description FROM production_history WHERE history_id = :history_id");
        $stmt->execute(['history_id' => $historyId]);
        return $stmt->fetch();
    }

    public function getNormalProductionPOs() {
        $sql = "SELECT po.*, c.customer_name, u.full_name as requested_by_name 
                FROM purchase_orders po 
                LEFT JOIN customers c ON po.customer_id = c.customer_id 
                LEFT JOIN users u ON po.requested_by = u.user_id 
                WHERE po.production_type = 'normal' AND po.`remove` = 0
                ORDER BY po.last_update DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getPurchaseOrdersFiltered($filters = []) {
        $sql = "SELECT po.*, c.customer_name, u.full_name as requested_by_name 
                FROM purchase_orders po 
                LEFT JOIN customers c ON po.customer_id = c.customer_id 
                LEFT JOIN users u ON po.requested_by = u.user_id 
                WHERE po.`remove` = 0";
        $params = [];

        if (!empty($filters['search'])) {
            $like = '%' . $filters['search'] . '%';
            $sql .= " AND (po.customer_po_number LIKE :search1 
                       OR po.po_number LIKE :search2 
                       OR c.customer_name LIKE :search3
                       OR u.full_name LIKE :search4
                       OR po.production_type LIKE :search5)";
            $params['search1'] = $like;
            $params['search2'] = $like;
            $params['search3'] = $like;
            $params['search4'] = $like;
            $params['search5'] = $like;
        }
        if (!empty($filters['customer_name'])) {
            $sql .= " AND c.customer_name LIKE :filter_customer";
            $params['filter_customer'] = '%' . $filters['customer_name'] . '%';
        }
        if (!empty($filters['date'])) {
            $sql .= " AND DATE(po.date_created) = :filter_date";
            $params['filter_date'] = $filters['date'];
        }
        if (!empty($filters['item_description'])) {
            $sql .= " AND EXISTS (
                SELECT 1 FROM purchase_order_items poi2
                LEFT JOIN items i2 ON poi2.item_id = i2.item_id
                WHERE poi2.po_id = po.po_id AND i2.item_description LIKE :filter_item
            )";
            $params['filter_item'] = '%' . $filters['item_description'] . '%';
        }
        if (!empty($filters['production_type'])) {
            $sql .= " AND po.production_type = :filter_prod_type";
            $params['filter_prod_type'] = $filters['production_type'];
        }
        if (!empty($filters['delivery_status'])) {
            if ($filters['delivery_status'] === 'open') {
                $sql .= " AND po.manually_closed = 0 AND po.delivered_quantity < po.total_quantity
                          AND EXISTS (SELECT 1 FROM purchase_order_items oc WHERE oc.po_id = po.po_id AND oc.manually_closed = 0 AND oc.delivered_quantity < oc.quantity)";
            } elseif ($filters['delivery_status'] === 'closed') {
                $sql .= " AND (po.manually_closed = 1 OR po.delivered_quantity >= po.total_quantity
                          OR NOT EXISTS (SELECT 1 FROM purchase_order_items cc WHERE cc.po_id = po.po_id AND cc.manually_closed = 0 AND cc.delivered_quantity < cc.quantity))";
            }
        }

        $sql .= " ORDER BY CASE
                        WHEN po.manually_closed = 1
                            OR (SELECT COALESCE(SUM(poiS2.delivered_quantity), 0) FROM purchase_order_items poiS2 WHERE poiS2.po_id = po.po_id) >= (SELECT COALESCE(SUM(poiQ2.quantity), 0) FROM purchase_order_items poiQ2 WHERE poiQ2.po_id = po.po_id)
                            OR NOT EXISTS (SELECT 1 FROM purchase_order_items cci2 WHERE cci2.po_id = po.po_id AND cci2.manually_closed = 0 AND cci2.delivered_quantity < cci2.quantity) THEN 2
                        WHEN (SELECT COALESCE(SUM(poiD2.delivered_quantity), 0) FROM purchase_order_items poiD2 WHERE poiD2.po_id = po.po_id) > 0 THEN 0
                        ELSE 1
                    END ASC,
                    po.last_update DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function closePurchaseOrder($poId) {
        $conn = self::getConnection();
        $stmt = $conn->prepare("UPDATE purchase_orders SET manually_closed = 1, closed_at = NOW() WHERE po_id = :po_id AND `remove` = 0");
        $stmt->execute(['po_id' => $poId]);
        $conn->prepare("UPDATE purchase_order_items
                        SET delivered_before_close = delivered_quantity,
                            delivered_quantity = quantity,
                            manually_closed = 1,
                            closed_at = NOW()
                        WHERE po_id = :po_id AND manually_closed = 0")
            ->execute(['po_id' => $poId]);
        $conn->prepare("UPDATE purchase_orders po
                        SET po.delivered_quantity = (SELECT COALESCE(SUM(poi.delivered_quantity), 0) FROM purchase_order_items poi WHERE poi.po_id = po.po_id)
                        WHERE po.po_id = :po_id")
            ->execute(['po_id' => $poId]);
        return $stmt->rowCount() > 0;
    }

    public function reopenPurchaseOrder($poId) {
        $conn = self::getConnection();
        $stmt = $conn->prepare("UPDATE purchase_orders SET manually_closed = 0, closed_at = NULL WHERE po_id = :po_id AND `remove` = 0");
        $stmt->execute(['po_id' => $poId]);
        $conn->prepare("UPDATE purchase_order_items
                        SET delivered_quantity = COALESCE(delivered_before_close, delivered_quantity),
                            delivered_before_close = NULL,
                            manually_closed = 0,
                            closed_at = NULL
                        WHERE po_id = :po_id")
            ->execute(['po_id' => $poId]);
        $conn->prepare("UPDATE purchase_orders po
                        SET po.delivered_quantity = (SELECT COALESCE(SUM(poi.delivered_quantity), 0) FROM purchase_order_items poi WHERE poi.po_id = po.po_id)
                        WHERE po.po_id = :po_id")
            ->execute(['po_id' => $poId]);
        return $stmt->rowCount() > 0;
    }

    public function deletePurchaseOrder($poId) {
        $conn = self::getConnection();

        $poStmt = $conn->prepare("SELECT po_id FROM purchase_orders WHERE po_id = :po_id AND `remove` = 0");
        $poStmt->execute(['po_id' => $poId]);
        if (!$poStmt->fetch()) {
            return ['success' => false, 'error' => 'Purchase order not found'];
        }

        $deliveryStmt = $conn->prepare("SELECT COUNT(*) FROM deliveries WHERE po_id = :po_id AND `remove` = 0");
        $deliveryStmt->execute(['po_id' => $poId]);
        if ($deliveryStmt->fetchColumn() > 0) {
            return ['success' => false, 'error' => 'Cannot delete: PO has existing deliveries'];
        }

        $lotStmt = $conn->prepare("SELECT COUNT(*) FROM production_lots WHERE po_id = :po_id AND `is_removed` = 0");
        $lotStmt->execute(['po_id' => $poId]);
        if ($lotStmt->fetchColumn() > 0) {
            return ['success' => false, 'error' => 'Cannot delete: PO has production lots'];
        }

        $histStmt = $conn->prepare("SELECT COUNT(*) FROM production_history WHERE po_id = :po_id AND `is_removed` = 0");
        $histStmt->execute(['po_id' => $poId]);
        if ($histStmt->fetchColumn() > 0) {
            return ['success' => false, 'error' => 'Cannot delete: PO has production history'];
        }

        $stmt = $conn->prepare("UPDATE purchase_orders SET `remove` = 1 WHERE po_id = :po_id AND `remove` = 0");
        $stmt->execute(['po_id' => $poId]);
        if ($stmt->rowCount() === 0) {
            return ['success' => false, 'error' => 'Failed to delete purchase order'];
        }

        return ['success' => true];
    }

    public function closePurchaseOrderItem($poiId) {
        $conn = self::getConnection();
        $stmt = $conn->prepare("UPDATE purchase_order_items
                                SET delivered_before_close = delivered_quantity,
                                    delivered_quantity = quantity,
                                    manually_closed = 1,
                                    closed_at = NOW()
                                WHERE poi_id = :poi_id");
        $stmt->execute(['poi_id' => $poiId]);
        if ($stmt->rowCount() > 0) {
            $conn->prepare("UPDATE purchase_orders po
                            SET po.manually_closed = 1,
                                po.closed_at = NOW(),
                                po.delivered_quantity = (SELECT COALESCE(SUM(poi.delivered_quantity), 0) FROM purchase_order_items poi WHERE poi.po_id = po.po_id)
                            WHERE po.po_id = (SELECT po_id FROM purchase_order_items WHERE poi_id = :poi_id)
                            AND po.`remove` = 0
                            AND NOT EXISTS (SELECT 1 FROM purchase_order_items oi WHERE oi.po_id = po.po_id AND oi.manually_closed = 0 AND oi.delivered_quantity < oi.quantity)")
                ->execute(['poi_id' => $poiId]);
        }
        return $stmt->rowCount() > 0;
    }

    public function reopenPurchaseOrderItem($poiId) {
        $conn = self::getConnection();
        $stmt = $conn->prepare("UPDATE purchase_order_items
                                SET delivered_quantity = COALESCE(delivered_before_close, delivered_quantity),
                                    delivered_before_close = NULL,
                                    manually_closed = 0,
                                    closed_at = NULL
                                WHERE poi_id = :poi_id");
        $stmt->execute(['poi_id' => $poiId]);
        if ($stmt->rowCount() > 0) {
            $conn->prepare("UPDATE purchase_orders po
                            SET po.manually_closed = 0,
                                po.closed_at = NULL,
                                po.delivered_quantity = (SELECT COALESCE(SUM(poi.delivered_quantity), 0) FROM purchase_order_items poi WHERE poi.po_id = po.po_id)
                            WHERE po.po_id = (SELECT po_id FROM purchase_order_items WHERE poi_id = :poi_id)
                            AND po.`remove` = 0")
                ->execute(['poi_id' => $poiId]);
        }
        return $stmt->rowCount() > 0;
    }

    public function getDeliveriesFiltered($filters = []) {
        $sql = "SELECT d.*, po.customer_po_number, po.customer_po_date, po.total_quantity, po.delivered_quantity, po.production_type, c.customer_name,
                   poi.quantity as item_quantity, i.item_code, i.item_description, COALESCE(poi.item_uom, i.item_uom) as item_uom, i.uom_conversion, pl.lot_number,
                   u.full_name as delivered_by_name
            FROM deliveries d 
            LEFT JOIN purchase_orders po ON d.po_id = po.po_id 
            LEFT JOIN customers c ON po.customer_id = c.customer_id 
            LEFT JOIN purchase_order_items poi ON d.poi_id = poi.poi_id
            LEFT JOIN items i ON poi.item_id = i.item_id
            LEFT JOIN production_lots pl ON d.lot_id = pl.lot_id
            LEFT JOIN users u ON d.delivered_by = u.user_id
            WHERE d.`remove` = 0";
        $params = [];

        if (!empty($filters['search'])) {
            $like = '%' . $filters['search'] . '%';
            $sql .= " AND (d.dr_number LIKE :search1 
                       OR po.customer_po_number LIKE :search2
                       OR c.customer_name LIKE :search3
                       OR i.item_description LIKE :search4
                       OR pl.lot_number LIKE :search5
                       OR u.full_name LIKE :search6
                       OR d.remarks LIKE :search7)";
            $params['search1'] = $like;
            $params['search2'] = $like;
            $params['search3'] = $like;
            $params['search4'] = $like;
            $params['search5'] = $like;
            $params['search6'] = $like;
            $params['search7'] = $like;
        }
        if (!empty($filters['customer_name'])) {
            $sql .= " AND c.customer_name LIKE :filter_customer";
            $params['filter_customer'] = '%' . $filters['customer_name'] . '%';
        }
        if (!empty($filters['item_description'])) {
            $sql .= " AND i.item_description LIKE :filter_item";
            $params['filter_item'] = '%' . $filters['item_description'] . '%';
        }
        if (!empty($filters['dr_number'])) {
            $sql .= " AND d.dr_number LIKE :filter_dr";
            $params['filter_dr'] = '%' . $filters['dr_number'] . '%';
        }
        if (!empty($filters['delivery_date'])) {
            $sql .= " AND DATE(d.delivery_date) = :filter_date";
            $params['filter_date'] = $filters['delivery_date'];
        }
        if (!empty($filters['po_number'])) {
            $sql .= " AND po.customer_po_number LIKE :filter_po";
            $params['filter_po'] = '%' . $filters['po_number'] . '%';
        }
        if (!empty($filters['delivered_by'])) {
            $sql .= " AND u.full_name LIKE :filter_delivered_by";
            $params['filter_delivered_by'] = '%' . $filters['delivered_by'] . '%';
        }
        if (!empty($filters['production_type'])) {
            $sql .= " AND po.production_type = :filter_prod_type";
            $params['filter_prod_type'] = $filters['production_type'];
        }
        if (!empty($filters['has_reports'])) {
            $sql .= " AND d.remarks_type = 'report'";
        }

        $sql .= " ORDER BY d.date_created DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function getProductionHistoryFiltered($filters = []) {
        $sql = "SELECT ph.*, po.customer_po_number, po.production_type, c.customer_name, u.full_name,
                UNIX_TIMESTAMP(ph.date_created) + 300 as undo_deadline,
                (ph.date_created >= NOW() - INTERVAL 5 MINUTE) as undo_available,
                    eu.full_name as edited_by_name, ph.date_edited,
                    pr.report_id, pr.status as report_status, pr.reason as report_reason,
                    pr.report_type as report_type, pr.new_lot_number as resolved_lot,
                    poi.quantity as ordered_quantity, poi.produced_quantity as poi_produced_quantity,
                    ph.qc_remark, ph.qc_inspected_by, ph.qc_inspected_at,
                    ph.qc_inspector_name,
                    ph.qa_remark, ph.qa_inspected_by, ph.qa_inspected_at,
                    ph.qa_inspector_name,
                    COALESCE(i.item_code, ifa.item_code) as item_code
                FROM production_history ph 
                LEFT JOIN purchase_orders po ON ph.po_id = po.po_id 
                LEFT JOIN customers c ON po.customer_id = c.customer_id 
                LEFT JOIN users u ON ph.user_id = u.user_id
                LEFT JOIN users eu ON ph.edited_by = eu.user_id
                LEFT JOIN production_reports pr ON ph.history_id = pr.history_id AND pr.status = 'pending'
                LEFT JOIN purchase_order_items poi ON ph.poi_id = poi.poi_id
                LEFT JOIN items i ON ph.item_id = i.item_id
                LEFT JOIN items ifa ON ph.item_description = ifa.item_description AND ph.item_id IS NULL
                WHERE ph.is_removed = 0";
        $params = [];

        if (!empty($filters['search'])) {
            $like = '%' . $filters['search'] . '%';
            $sql .= " AND (ph.lot_number LIKE :search1 
                       OR ph.item_description LIKE :search2
                       OR po.customer_po_number LIKE :search3
                       OR c.customer_name LIKE :search4
                       OR ph.sts_ref LIKE :search5
                       OR u.full_name LIKE :search6
                       OR pr.reason LIKE :search7)";
            $params['search1'] = $like;
            $params['search2'] = $like;
            $params['search3'] = $like;
            $params['search4'] = $like;
            $params['search5'] = $like;
            $params['search6'] = $like;
            $params['search7'] = $like;
        }
        if (!empty($filters['customer_name'])) {
            $sql .= " AND c.customer_name LIKE :filter_customer";
            $params['filter_customer'] = '%' . $filters['customer_name'] . '%';
        }
        if (!empty($filters['item_description'])) {
            $sql .= " AND ph.item_description LIKE :filter_item";
            $params['filter_item'] = '%' . $filters['item_description'] . '%';
        }
        if (!empty($filters['lot_number'])) {
            $sql .= " AND ph.lot_number = :filter_lot";
            $params['filter_lot'] = $filters['lot_number'];
        }
        if (!empty($filters['po_number'])) {
            $sql .= " AND po.customer_po_number LIKE :filter_po";
            $params['filter_po'] = '%' . $filters['po_number'] . '%';
        }
        if (!empty($filters['date_from'])) {
            $sql .= " AND DATE(ph.date_created) >= :filter_date_from";
            $params['filter_date_from'] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $sql .= " AND DATE(ph.date_created) <= :filter_date_to";
            $params['filter_date_to'] = $filters['date_to'];
        }
        if (!empty($filters['has_reports'])) {
            $sql .= " AND pr.status = 'pending'";
        }

        $sql .= " ORDER BY ph.date_created ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        $transferredSql = "SELECT pl.item_id, pl.po_id as target_po_id, pl.poi_id, pl.lot_number, i.item_description, SUM(pl.quantity_produced) as transfer_qty, po.customer_po_number as source_po_number
            FROM production_lots pl
            LEFT JOIN purchase_order_items poi ON pl.poi_id = poi.poi_id
            LEFT JOIN items i ON poi.item_id = i.item_id
            LEFT JOIN purchase_orders po ON pl.transferred_from_po_id = po.po_id
            WHERE pl.transferred_from_po_id IS NOT NULL AND pl.is_removed = 0";
        $transferredParams = [];
        if (!empty($filters['lot_number'])) {
            $transferredSql .= " AND pl.lot_number = :filter_lot";
            $transferredParams['filter_lot'] = $filters['lot_number'];
        }
        $transferredSql .= " GROUP BY pl.item_id, pl.po_id, pl.poi_id, pl.lot_number, i.item_description, po.customer_po_number";
        $transferredStmt = self::getConnection()->prepare($transferredSql);
        $transferredStmt->execute($transferredParams);
        $transferredLots = $transferredStmt->fetchAll(\PDO::FETCH_ASSOC);
        $transferredMap = [];
        foreach ($transferredLots as $tl) {
            $key = ($tl['item_id'] ?? 0) . '|' . $tl['lot_number'];
            $transferredMap[$key] = ['qty' => (int)$tl['transfer_qty'], 'source' => $tl['source_po_number'] ?? ''];
        }

        $lotItemTotals = [];
        foreach ($rows as &$row) {
            $lot = $row['lot_number'] ?? '';
            $lotItemKey = ($row['item_id'] ?? 0) . '|' . $lot;

            if (!isset($lotItemTotals[$lotItemKey])) {
                if (isset($transferredMap[$lotItemKey]) && !empty($transferredMap[$lotItemKey]['qty'])) {
                    $lotItemTotals[$lotItemKey] = $transferredMap[$lotItemKey]['qty'];
                    $row['transfer_source_po'] = $transferredMap[$lotItemKey]['source'];
                    $row['transfer_qty'] = $transferredMap[$lotItemKey]['qty'];
                } else {
                    $lotItemTotals[$lotItemKey] = 0;
                }
            }
            $row['computed_prev_lot_qty'] = $lotItemTotals[$lotItemKey];
            $lotItemTotals[$lotItemKey] += $row['added_quantity'];
            $row['computed_new_lot_qty'] = $lotItemTotals[$lotItemKey];
        }
        unset($row);

        usort($rows, function ($first, $second) {
            $dateComparison = strcmp($second['date_created'] ?? '', $first['date_created'] ?? '');
            return $dateComparison !== 0
                ? $dateComparison
                : ((int)($second['history_id'] ?? 0) <=> (int)($first['history_id'] ?? 0));
        });
        return array_values($rows);
    }

    public function getPOsReadyToDeliverFiltered($filters = []) {
        $sql = "SELECT po.*, c.customer_name, c.customer_code, u.full_name as requested_by_name,
                (po.produced_quantity - po.delivered_quantity) as available_for_delivery
                FROM purchase_orders po 
                LEFT JOIN customers c ON po.customer_id = c.customer_id 
                LEFT JOIN users u ON po.requested_by = u.user_id 
                WHERE po.`remove` = 0
                AND po.manually_closed = 0
                AND EXISTS (SELECT 1 FROM purchase_order_items oi2 WHERE oi2.po_id = po.po_id AND oi2.manually_closed = 0)
                AND po.delivered_quantity < po.total_quantity";
        $params = [];

        if (!empty($filters['search'])) {
            $like = '%' . $filters['search'] . '%';
            $sql .= " AND (po.customer_po_number LIKE :search1 
                       OR po.po_number LIKE :search2
                       OR c.customer_name LIKE :search3
                       OR u.full_name LIKE :search4)";
            $params['search1'] = $like;
            $params['search2'] = $like;
            $params['search3'] = $like;
            $params['search4'] = $like;
        }

        $sql .= " ORDER BY po.last_update DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function updateDRNumber($delivery_id, $dr_number) {
        $sql = "UPDATE deliveries SET dr_number = :dr_number WHERE delivery_id = :delivery_id";
        $stmt = self::getConnection()->prepare($sql);
        return $stmt->execute([
            'dr_number' => $dr_number,
            'delivery_id' => $delivery_id
        ]);
    }

    public function getDRNumbersByPOIds($poIds) {
        if (empty($poIds)) return [];
        $placeholders = implode(',', array_fill(0, count($poIds), '?'));
        $sql = "SELECT po_id, dr_number FROM deliveries 
                WHERE po_id IN ($placeholders) AND dr_number IS NOT NULL AND dr_number != '' AND `remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($poIds);
        $rows = $stmt->fetchAll();
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['po_id']][] = $row['dr_number'];
        }
        return $grouped;
    }

    public function getDeliveriesByPOId($po_id) {
        $sql = "SELECT d.*, l.lot_number
                FROM deliveries d
                LEFT JOIN production_lots l ON d.lot_id = l.lot_id
                WHERE d.po_id = :po_id AND d.`remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['po_id' => $po_id]);
        return $stmt->fetchAll();
    }

    public function createLot($data) {
        $sql = "INSERT INTO production_lots (po_id, poi_id, lot_number, quantity_produced, pcs_per_case, lot_date, created_by)
                VALUES (:po_id, :poi_id, :lot_number, :quantity_produced, :pcs_per_case, :lot_date, :created_by)";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute([
            'po_id' => $data['po_id'],
            'poi_id' => $data['poi_id'],
            'lot_number' => $data['lot_number'],
            'quantity_produced' => $data['quantity_produced'] ?? 0,
            'pcs_per_case' => $data['pcs_per_case'] ?? null,
            'lot_date' => $data['lot_date'] ?? date('Y-m-d'),
            'created_by' => $data['created_by'] ?? null
        ]);
        return self::getConnection()->lastInsertId();
    }

    public function updateLotQuantity($poi_id, $lot_number, $added_quantity, $user_id, $po_id = null, $pcs_per_case = null) {
        $conn = self::getConnection();
        $sql = "SELECT lot_id, quantity_produced, pcs_per_case FROM production_lots 
                WHERE poi_id = :poi_id AND lot_number = :lot_number AND `is_removed` = 0 FOR UPDATE";
        $stmt = $conn->prepare($sql);
        $stmt->execute(['poi_id' => $poi_id, 'lot_number' => $lot_number]);
        $lot = $stmt->fetch();

        if ($lot) {
            $existingPcs = $lot['pcs_per_case'] !== null ? intval($lot['pcs_per_case']) : null;
            $newPcs = $pcs_per_case !== null ? intval($pcs_per_case) : null;
            $pcsMatches = ($existingPcs === $newPcs);

            if ($pcsMatches) {
                $newQty = $lot['quantity_produced'] + $added_quantity;
                $sql = "UPDATE production_lots SET quantity_produced = :qty WHERE lot_id = :lot_id";
                $stmt = $conn->prepare($sql);
                $stmt->execute(['qty' => $newQty, 'lot_id' => $lot['lot_id']]);
                return $lot['lot_id'];
            } else {
                return $this->createLot([
                    'po_id' => $po_id,
                    'poi_id' => $poi_id,
                    'lot_number' => $lot_number,
                    'quantity_produced' => $added_quantity,
                    'pcs_per_case' => $pcs_per_case,
                    'created_by' => $user_id
                ]);
            }
        } else {
            return $this->createLot([
                'po_id' => $po_id,
                'poi_id' => $poi_id,
                'lot_number' => $lot_number,
                'quantity_produced' => $added_quantity,
                'pcs_per_case' => $pcs_per_case,
                'created_by' => $user_id
            ]);
        }
    }

    public function getLotsByPOItem($poi_id) {
        $conn = self::getConnection();

        $poiStmt = $conn->prepare("SELECT item_id FROM purchase_order_items WHERE poi_id = :poi_id LIMIT 1");
        $poiStmt->execute(['poi_id' => $poi_id]);
        $item_id = $poiStmt->fetchColumn();

        // Group strictly by lot_number so every lot appears once with all quantities summed
        $sql = "SELECT MIN(lot_id) as lot_id, MIN(poi_id) as poi_id, lot_number, SUM(quantity_produced) as quantity_produced,
                       MIN(lot_date) as lot_date, MIN(created_by) as created_by, MIN(date_created) as date_created
                FROM production_lots
                WHERE (poi_id = :poi_id" . ($item_id ? " OR (item_id = :item_id AND poi_id IS NULL)" : "") . ")
                AND `is_removed` = 0
                GROUP BY lot_number
                ORDER BY lot_number ASC, date_created ASC";
        $params = ['poi_id' => $poi_id];
        if ($item_id) $params['item_id'] = $item_id;

        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function getAvailableLotsForPO($po_id) {
        $conn = self::getConnection();
        $stmt = $conn->prepare("SELECT delivery_id, delivery_date, lot_items FROM deliveries 
                WHERE po_id = :po_id AND lot_items IS NOT NULL AND `remove` = 0
                ORDER BY delivery_date ASC, delivery_id ASC");
        $stmt->execute(['po_id' => $po_id]);
        $jsonDelivered = [];
        $returnedConsumed = [];
        while ($r = $stmt->fetch()) {
            $items = json_decode($r['lot_items'], true);
            if (!is_array($items)) continue;
            foreach ($items as $li) {
                if (isset($li['lot_id'])) {
                    $lid = intval($li['lot_id']);
                    $qty = intval($li['qty'] ?? 0);
                    $jsonDelivered[$lid] = ($jsonDelivered[$lid] ?? 0) + $qty;
                    $returnedConsumed[$lid] = ($returnedConsumed[$lid] ?? 0) + intval($li['returned_qty'] ?? 0);
                }
            }
        }

        $jsonBackloaded = [];
        $blStmt = $conn->prepare("SELECT b.lot_id, b.quantity
                FROM backloads b WHERE b.po_id = :po_id AND b.`remove` = 0");
        $blStmt->execute(['po_id' => $po_id]);
        while ($bl = $blStmt->fetch()) {
            $lid = intval($bl['lot_id']);
            $jsonBackloaded[$lid] = ($jsonBackloaded[$lid] ?? 0) + intval($bl['quantity']);
        }

        $stmtPoi = $conn->prepare("SELECT poi_id, item_id FROM purchase_order_items WHERE po_id = :po_id");
        $stmtPoi->execute(['po_id' => $po_id]);
        $normalItems = $stmtPoi->fetchAll();
        $allPoiIds = array_column($normalItems, 'poi_id');
        if (empty($allPoiIds)) return [];

        // Include PO-item-bound lots AND independent lots (poi_id NULL) matching the PO's items
        $placeholders = implode(',', array_fill(0, count($allPoiIds), '?'));
        $itemIds = array_values(array_unique(array_filter(array_column($normalItems, 'item_id'))));
        $itemPlaceholders = $itemIds ? implode(',', array_fill(0, count($itemIds), '?')) : null;
        $sql = "SELECT l.* FROM production_lots l
                WHERE (l.poi_id IN ($placeholders)
                " . ($itemPlaceholders ? "OR (l.poi_id IS NULL AND l.item_id IN ($itemPlaceholders))" : "") . ")
                AND l.`is_removed` = 0";
        $order = array_merge(array_values($allPoiIds), $itemIds);
        $stmt2 = $conn->prepare($sql);
        $stmt2->execute($order);
        $lots = $stmt2->fetchAll();

        $merged = [];
        foreach ($lots as $lot) {
            $lid = $lot['lot_id'];
            $lot['available_quantity'] = max(0, $lot['quantity_produced'] - ($jsonDelivered[$lid] ?? 0) + ($jsonBackloaded[$lid] ?? 0));
            $lot['backloaded_qty'] = max(0, ($jsonBackloaded[$lid] ?? 0) - ($returnedConsumed[$lid] ?? 0));
            if ($lot['available_quantity'] <= 0) continue;

            $key = $lot['lot_number'] . '_' . $lot['poi_id'];
            if (isset($merged[$key])) {
                $merged[$key]['available_quantity'] += $lot['available_quantity'];
                $merged[$key]['quantity_produced'] += $lot['quantity_produced'];
                $merged[$key]['backloaded_qty'] += $lot['backloaded_qty'];
            } else {
                $merged[$key] = $lot;
            }
        }
        $result = array_values($merged);
        usort($result, function($a, $b) {
            $dateCmp = strtotime($a['date_created']) - strtotime($b['date_created']);
            return $dateCmp !== 0 ? $dateCmp : strcmp($a['lot_number'], $b['lot_number']);
        });
        return $result;
    }

    public function getAvailableLotsForDelivery($poi_id) {
        $conn = self::getConnection();
        $poiStmt = $conn->prepare("SELECT po_id, item_id FROM purchase_order_items WHERE poi_id = :poi_id");
        $poiStmt->execute(['poi_id' => $poi_id]);
        $item = $poiStmt->fetch();
        if (!$item || empty($item['po_id'])) return [];
        $po_id = $item['po_id'];
        $item_id = $item['item_id'];

        // PO-item-bound lots AND independent lots (poi_id NULL) of the same item
        $sql = "SELECT l.* FROM production_lots l
                WHERE (l.poi_id = :poi_id OR (l.poi_id IS NULL AND l.item_id = :item_id))
                AND l.`is_removed` = 0";
        $stmt = $conn->prepare($sql);
        $stmt->execute(['poi_id' => $poi_id, 'item_id' => $item_id]);
        $lots = $stmt->fetchAll();

        $stmt2 = $conn->prepare("SELECT delivery_id, lot_items FROM deliveries 
                WHERE po_id = :po_id AND lot_items IS NOT NULL AND `remove` = 0");
        $stmt2->execute(['po_id' => $po_id]);
        $jsonDelivered = [];
        $returnedConsumed = [];
        while ($r = $stmt2->fetch()) {
            $items = json_decode($r['lot_items'], true);
            if (!is_array($items)) continue;
            foreach ($items as $li) {
                if (isset($li['lot_id'])) {
                    $lid = intval($li['lot_id']);
                    $jsonDelivered[$lid] = ($jsonDelivered[$lid] ?? 0) + intval($li['qty'] ?? 0);
                    $returnedConsumed[$lid] = ($returnedConsumed[$lid] ?? 0) + intval($li['returned_qty'] ?? 0);
                }
            }
        }

        $jsonBackloaded = [];
        $blStmt = $conn->prepare("SELECT b.lot_id, b.quantity
                FROM backloads b INNER JOIN deliveries d ON b.delivery_id = d.delivery_id
                WHERE d.po_id = :po_id AND b.`remove` = 0");
        $blStmt->execute(['po_id' => $po_id]);
        while ($bl = $blStmt->fetch()) {
            $lid = intval($bl['lot_id']);
            $jsonBackloaded[$lid] = ($jsonBackloaded[$lid] ?? 0) + intval($bl['quantity']);
        }

        $merged = [];
        foreach ($lots as $lot) {
            $lid = $lot['lot_id'];
            $lot['available_quantity'] = max(0, $lot['quantity_produced'] - ($jsonDelivered[$lid] ?? 0) + ($jsonBackloaded[$lid] ?? 0));
            $lot['backloaded_qty'] = max(0, ($jsonBackloaded[$lid] ?? 0) - ($returnedConsumed[$lid] ?? 0));
            if ($lot['available_quantity'] <= 0) continue;
            $key = $lot['lot_number'] . '_' . $lot['poi_id'];
            if (isset($merged[$key])) {
                $merged[$key]['available_quantity'] += $lot['available_quantity'];
                $merged[$key]['quantity_produced'] += $lot['quantity_produced'];
                $merged[$key]['backloaded_qty'] += $lot['backloaded_qty'];
            } else {
                $merged[$key] = $lot;
            }
        }
        $result = array_values($merged);
        usort($result, function($a, $b) {
            $dateCmp = strtotime($a['date_created']) - strtotime($b['date_created']);
            return $dateCmp !== 0 ? $dateCmp : strcmp($a['lot_number'], $b['lot_number']);
        });
        return $result;
    }

    public function getItemByPoiId($poi_id) {
        if (!$poi_id) return null;
        $sql = "SELECT i.item_id, i.item_code, i.item_description, i.item_uom, i.uom_conversion, poi.unit_price
                FROM purchase_order_items poi
                JOIN items i ON poi.item_id = i.item_id
            WHERE poi.poi_id = :poi_id AND i.remove = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['poi_id' => $poi_id]);
        return $stmt->fetch();
    }

    public function getItemById($item_id) {
        if (!$item_id) return null;
        $sql = "SELECT item_id, item_code, item_description, item_uom, uom_conversion 
                FROM items WHERE item_id = :item_id AND `remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['item_id' => $item_id]);
        return $stmt->fetch();
    }

    public function getLotById($lot_id) {
        $sql = "SELECT * FROM production_lots WHERE lot_id = :lot_id AND `is_removed` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['lot_id' => $lot_id]);
        return $stmt->fetch();
    }

    public function getLotsByLotNumber($lot_number, $poi_id) {
        $conn = self::getConnection();
        $stmt = $conn->prepare("SELECT * FROM production_lots 
                WHERE lot_number = :lot_number AND poi_id = :poi_id AND `is_removed` = 0");
        $stmt->execute(['lot_number' => $lot_number, 'poi_id' => $poi_id]);
        return $stmt->fetchAll();
    }

    public function getLotRemaining($lot_id) {
        $lot = $this->getLotById($lot_id);
        if (!$lot) return 0;
        $conn = self::getConnection();
        $poi_id = $lot['poi_id'];

        if ($poi_id) {
            $poiStmt = $conn->prepare("SELECT po_id FROM purchase_order_items WHERE poi_id = :poi_id");
            $poiStmt->execute(['poi_id' => $poi_id]);
            $po_id = $poiStmt->fetchColumn();
            if (!$po_id) return 0;
            $stmt2 = $conn->prepare("SELECT lot_items FROM deliveries 
                    WHERE po_id = :po_id AND lot_items IS NOT NULL AND `remove` = 0");
            $stmt2->execute(['po_id' => $po_id]);
        } else {
            $stmt2 = $conn->prepare("SELECT lot_items FROM deliveries 
                    WHERE lot_items IS NOT NULL AND `remove` = 0");
            $stmt2->execute();
        }
        $deliveredJson = 0;
        while ($r = $stmt2->fetch()) {
            $items = json_decode($r['lot_items'], true);
            if (!is_array($items)) continue;
            foreach ($items as $li) {
                if (isset($li['lot_id']) && intval($li['lot_id']) === intval($lot_id)) {
                    $deliveredJson += intval($li['qty'] ?? 0);
                }
            }
        }

        if ($poi_id) {
            $backloadedStmt = $conn->prepare("SELECT COALESCE(SUM(b.quantity), 0) FROM backloads b
                    INNER JOIN deliveries d ON b.delivery_id = d.delivery_id
                    WHERE d.po_id = :po_id AND b.lot_id = :lot_id AND b.`remove` = 0");
            $backloadedStmt->execute(['po_id' => $po_id, 'lot_id' => $lot_id]);
        } else {
            $backloadedStmt = $conn->prepare("SELECT COALESCE(SUM(b.quantity), 0) FROM backloads b
                    WHERE b.lot_id = :lot_id AND b.`remove` = 0");
            $backloadedStmt->execute(['lot_id' => $lot_id]);
        }
        $backloaded = intval($backloadedStmt->fetchColumn());

        return max(0, $lot['quantity_produced'] - $deliveredJson + $backloaded);
    }

    public function getLotsByPOForPrint($po_id) {
        $sql = "SELECT l.*, 
                    poi.quantity AS poi_quantity, poi.unit_price, poi.item_id,
                    i.item_code, i.item_description, i.item_uom, i.uom_conversion,
                    COALESCE(
                        (SELECT SUM(d.delivery_quantity) FROM deliveries d 
                         WHERE d.lot_id = l.lot_id AND d.`remove` = 0), 0
                    ) AS delivered_legacy
                FROM production_lots l
                LEFT JOIN purchase_order_items poi ON l.poi_id = poi.poi_id
                LEFT JOIN items i ON poi.item_id = i.item_id
                WHERE l.po_id = :po_id AND l.`is_removed` = 0
                ORDER BY i.item_description ASC, l.lot_number ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['po_id' => $po_id]);
        $rows = $stmt->fetchAll();
        $conn = self::getConnection();
        $stmt2 = $conn->prepare("SELECT lot_items FROM deliveries 
                WHERE lot_items IS NOT NULL AND `remove` = 0");
        $stmt2->execute();
        $jsonDelivered = [];
        $lotActualConv = [];
        while ($r = $stmt2->fetch()) {
            $items = json_decode($r['lot_items'], true);
            if (!is_array($items)) continue;
            foreach ($items as $li) {
                if (isset($li['lot_id'])) {
                    $lid = intval($li['lot_id']);
                    $jsonDelivered[$lid] = ($jsonDelivered[$lid] ?? 0) + intval($li['qty'] ?? 0);
                    if (!isset($lotActualConv[$lid]) && !empty($li['actual_uom_conversion'])) {
                        $lotActualConv[$lid] = intval($li['actual_uom_conversion']);
                    }
                }
            }
        }
        foreach ($rows as &$row) {
            $row['available_quantity'] = max(0, $row['quantity_produced'] - ($row['delivered_legacy'] ?? 0) - ($jsonDelivered[$row['lot_id']] ?? 0));
            if (isset($lotActualConv[$row['lot_id']])) {
                $row['actual_uom_conversion'] = $lotActualConv[$row['lot_id']];
            }
        }
        unset($row);

        $grouped = [];
        foreach ($rows as $row) {
            $itemId = $row['item_id'];
            if (!isset($grouped[$itemId])) {
                $grouped[$itemId] = [
                    'item_id' => $itemId,
                    'item_code' => $row['item_code'],
                    'item_description' => $row['item_description'],
                    'item_uom' => $row['item_uom'],
                    'uom_conversion' => $row['uom_conversion'],
                    'unit_price' => $row['unit_price'],
                    'lots' => []
                ];
            }
            $grouped[$itemId]['lots'][] = $row;
        }
        return $grouped;
    }

    public function getLotsByIds($lotIds) {
        if (empty($lotIds)) return [];
        $placeholders = implode(',', array_fill(0, count($lotIds), '?'));
        $sql = "SELECT l.*, 
                    poi.quantity AS poi_quantity, poi.unit_price, poi.item_id,
                    i.item_code, i.item_description, i.item_uom, i.uom_conversion,
                    COALESCE((SELECT SUM(d.delivery_quantity) FROM deliveries d WHERE d.lot_id = l.lot_id AND d.`remove` = 0), 0) AS total_delivered
                FROM production_lots l
                LEFT JOIN purchase_order_items poi ON l.poi_id = poi.poi_id
                LEFT JOIN items i ON poi.item_id = i.item_id
                WHERE l.lot_id IN ($placeholders) AND l.`is_removed` = 0
                ORDER BY i.item_description ASC, l.lot_number ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($lotIds);
        return $stmt->fetchAll();
    }

    public function getDeliveriesByDRNumber($dr_number) {
        $sql = "SELECT d.*, po.customer_po_number, po.customer_terms, c.customer_name, c.customer_code, c.customer_address, c.customer_tin
                FROM deliveries d
                LEFT JOIN purchase_orders po ON d.po_id = po.po_id
                LEFT JOIN customers c ON po.customer_id = c.customer_id
                WHERE d.dr_number = :dr_number AND d.`remove` = 0
                ORDER BY d.date_created DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['dr_number' => $dr_number]);
        $deliveries = $stmt->fetchAll();
        $temp = [];
        foreach ($deliveries as $d) {
            $lotItems = json_decode($d['lot_items'] ?? '[]', true);
            if (is_array($lotItems) && count($lotItems) > 0) {
                foreach ($lotItems as $li) {
                    $key = ($li['lot_number'] ?? '') . '||' . ($li['item_code'] ?? '');
                    if (isset($temp[$key])) {
                        $temp[$key]['delivery_quantity'] += $li['qty'] ?? 0;
                    } else {
                        $temp[$key] = [
                            'delivery_id' => $d['delivery_id'],
                            'po_id' => $d['po_id'],
                            'pallet_count' => $d['pallet_count'] ?? null,
                            'lot_number' => $li['lot_number'] ?? '',
                            'item_code' => $li['item_code'] ?? '',
                            'item_description' => $li['item_description'] ?? '',
                            'delivery_quantity' => $li['qty'] ?? 0,
                            'delivery_date' => $d['delivery_date'],
                            'dr_number' => $d['dr_number'],
                            'customer_po_number' => $d['customer_po_number'] ?? '',
                            'customer_name' => $d['customer_name'] ?? '',
                            'customer_code' => $d['customer_code'] ?? '',
                            'customer_address' => $d['customer_address'] ?? '',
                            'customer_tin' => $d['customer_tin'] ?? '',
                            'customer_terms' => $d['customer_terms'] ?? 0,
                            'unit_price' => $li['unit_price'] ?? 0,
                            'item_uom' => $li['item_uom'] ?? '',
                            'uom_conversion' => $li['uom_conversion'] ?? null,
                            'actual_uom_conversion' => $li['actual_uom_conversion'] ?? null,
                            'item_id' => $li['item_id'] ?? null,
                            'remarks' => $d['remarks'] ?? '',
                            'plate_number' => $d['plate_number'] ?? '',
                            'vehicle_type' => $d['vehicle_type'] ?? '',
                            'logistic_provider' => $d['logistic_provider'] ?? '',
                        ];
                    }
                }
            } else {
                $temp[] = $d;
            }
        }
        return array_values($temp);
    }

    public function getLotsByDRNumber($dr_number) {
        $sql = "SELECT l.lot_id
                FROM deliveries d
                LEFT JOIN production_lots l ON d.lot_id = l.lot_id
                WHERE d.dr_number = :dr_number AND d.`remove` = 0 AND d.lot_id IS NOT NULL";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['dr_number' => $dr_number]);
        return array_column($stmt->fetchAll(), 'lot_id');
    }

    public function saveDRNumberForLots($lotIds, $dr_number) {
        if (empty($lotIds)) return;
        $placeholders = implode(',', array_fill(0, count($lotIds), '?'));
        $sql = "UPDATE deliveries SET dr_number = ? WHERE lot_id IN ($placeholders) AND `remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $params = array_merge([$dr_number], $lotIds);
        $stmt->execute($params);
    }

    public function checkDRNumber($dr_number) {
        $sql = "SELECT DISTINCT po_id FROM deliveries WHERE dr_number = :dr_number AND `remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['dr_number' => $dr_number]);
        $rows = $stmt->fetchAll();
        return [
            'exists' => count($rows) > 0,
            'po_ids' => array_column($rows, 'po_id')
        ];
    }

    public function reportDelivery($deliveryId, $remarks) {
        $sql = "UPDATE deliveries SET report_remarks = :remarks, remarks_type = 'report'
                WHERE delivery_id = :delivery_id AND `remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['remarks' => $remarks, 'delivery_id' => $deliveryId]);
    }

    public function createDeliveryReport($deliveryId, $poiId, $poId, $lotId, $oldQuantity, $userId, $reason, $reportType = 'dr_number') {
        $sql = "INSERT INTO delivery_reports (delivery_id, poi_id, po_id, lot_id, old_quantity, reported_by, reason, report_type)
                VALUES (:delivery_id, :poi_id, :po_id, :lot_id, :old_quantity, :reported_by, :reason, :report_type)";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute([
            'delivery_id' => $deliveryId,
            'poi_id' => $poiId,
            'po_id' => $poId,
            'lot_id' => $lotId,
            'old_quantity' => $oldQuantity,
            'reported_by' => $userId,
            'reason' => $reason,
            'report_type' => $reportType
        ]);
        return self::getConnection()->lastInsertId();
    }

    public function getDeliveryReportsByDeliveryId($deliveryId) {
        $sql = "SELECT dr.*, u.full_name as reporter_name, ru.full_name as resolver_name
                FROM delivery_reports dr
                LEFT JOIN users u ON dr.reported_by = u.user_id
                LEFT JOIN users ru ON dr.resolved_by = ru.user_id
                WHERE dr.delivery_id = :delivery_id
                ORDER BY dr.date_reported DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['delivery_id' => $deliveryId]);
        return $stmt->fetchAll();
    }

    public function getDeliveryReportsCount() {
        $sql = "SELECT COUNT(DISTINCT dr.delivery_id) FROM delivery_reports dr
                INNER JOIN deliveries d ON dr.delivery_id = d.delivery_id
                WHERE dr.status = 'pending' AND d.remove = 0";
        return self::getConnection()->query($sql)->fetchColumn();
    }

    public function getDeliveryReportById($reportId) {
        $sql = "SELECT dr.*, u.full_name as reporter_name, d.lot_items, d.dr_number
                FROM delivery_reports dr
                LEFT JOIN users u ON dr.reported_by = u.user_id
                LEFT JOIN deliveries d ON dr.delivery_id = d.delivery_id
                WHERE dr.report_id = :report_id";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['report_id' => $reportId]);
        return $stmt->fetch();
    }

    public function resolveDeliveryReport($reportId, $newQuantity, $resolvedBy, $newDrNumber = null) {
        $conn = self::getConnection();
        $conn->beginTransaction();
        try {
        $report = $this->getDeliveryReportById($reportId);
        if (!$report) { $conn->rollBack(); return false; }

        $deliveryId = $report['delivery_id'];

        // 1. Mark report as resolved
        $conn->prepare("UPDATE delivery_reports SET status = 'resolved', resolved_by = :resolved_by,
            new_quantity = :new_quantity, date_resolved = NOW() WHERE report_id = :report_id")
            ->execute(['resolved_by' => $resolvedBy, 'new_quantity' => $newQuantity, 'report_id' => $reportId]);

        // 2. Update delivery remarks_type from 'report' to 'edited'
        $conn->prepare("UPDATE deliveries SET remarks_type = 'edited'
            WHERE delivery_id = :delivery_id AND remarks_type = 'report'")
            ->execute(['delivery_id' => $deliveryId]);

        if ($report['report_type'] === 'quantity' && $report['lot_id']) {
            // 3a. Quantity report — update lot_items JSON
            $lotId = $report['lot_id'];
            $lotItems = json_decode($report['lot_items'] ?? '[]', true);
            if (!is_array($lotItems)) $lotItems = [];
            foreach ($lotItems as &$li) {
                if (isset($li['lot_id']) && intval($li['lot_id']) === intval($lotId)) {
                    $li['qty'] = $newQuantity;
                    break;
                }
            }
            unset($li);
            $newLotItemsJson = json_encode($lotItems);

            // 4a. Recalculate delivery_quantity = SUM of all lot_items qty
            $newDeliveryQty = 0;
            foreach ($lotItems as $li) {
                $newDeliveryQty += intval($li['qty'] ?? 0);
            }

            $conn->prepare("UPDATE deliveries SET lot_items = :lot_items, delivery_quantity = :delivery_quantity
                WHERE delivery_id = :delivery_id")
                ->execute(['lot_items' => $newLotItemsJson, 'delivery_quantity' => $newDeliveryQty, 'delivery_id' => $deliveryId]);

            // 5a. Recalculate purchase_order_items.delivered_quantity
            $conn->prepare("UPDATE purchase_order_items poi SET delivered_quantity = GREATEST(0,
                (SELECT COALESCE(SUM(d.delivery_quantity), 0) FROM deliveries d
                WHERE d.poi_id = poi.poi_id AND d.`remove` = 0)
                - COALESCE((SELECT SUM(b.quantity) FROM backloads b WHERE b.poi_id = poi.poi_id AND b.`remove` = 0), 0)
            ) WHERE poi.poi_id = :poi_id")
                ->execute(['poi_id' => $report['poi_id']]);

            // 6a. Recalculate purchase_orders.delivered_quantity
            $conn->prepare("UPDATE purchase_orders po SET delivered_quantity = (
                SELECT COALESCE(SUM(delivered_quantity), 0) FROM purchase_order_items WHERE po_id = :po_id
            ) WHERE po.po_id = :po_id2")
                ->execute(['po_id' => $report['po_id'], 'po_id2' => $report['po_id']]);
        } elseif ($report['report_type'] === 'dr_number' && $newDrNumber) {
            // 3b. DR Number report — update dr_number
            $conn->prepare("UPDATE deliveries SET dr_number = :dr_number
                WHERE delivery_id = :delivery_id")
                ->execute(['dr_number' => $newDrNumber, 'delivery_id' => $deliveryId]);
        }

        $conn->commit();
        return true;
        } catch (\Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function updateDelivery($deliveryId, $data) {
        $conn = self::getConnection();
        $conn->beginTransaction();
        try {
        $fields = [];
        $params = ['delivery_id' => $deliveryId];

        if (isset($data['dr_number'])) {
            $fields[] = 'dr_number = :dr_number';
            $params['dr_number'] = trim($data['dr_number']);
        }
        if (isset($data['delivery_date'])) {
            $fields[] = 'delivery_date = :delivery_date';
            $params['delivery_date'] = $data['delivery_date'];
        }
        if (array_key_exists('plate_number', $data)) {
            $fields[] = 'plate_number = :plate_number';
            $params['plate_number'] = trim($data['plate_number']);
        }
        if (array_key_exists('vehicle_type', $data)) {
            $fields[] = 'vehicle_type = :vehicle_type';
            $params['vehicle_type'] = trim($data['vehicle_type']);
        }
        if (array_key_exists('logistic_provider', $data)) {
            $fields[] = 'logistic_provider = :logistic_provider';
            $params['logistic_provider'] = trim($data['logistic_provider']);
        }

        // Recalculation targets, populated by PO reassignment and lot changes
        $recalcPoiIds = [];
        $recalcPoIds = [];

        // Working copy of the delivery JSON shared by all change handlers
        $stmt = $conn->prepare("SELECT po_id, poi_id, lot_items, delivery_quantity, old_quantity FROM deliveries WHERE delivery_id = :delivery_id");
        $stmt->execute(['delivery_id' => $deliveryId]);
        $deliveryBase = $stmt->fetch();
        $workingLotItems = [];
        $jsonDirty = false;
        if ($deliveryBase) {
            $workingLotItems = json_decode($deliveryBase['lot_items'] ?? '[]', true);
            if (!is_array($workingLotItems)) $workingLotItems = [];
        }

        // Handle PO reassignment (clean overwrite: delivery re-linked to the new PO)
        $newPoId = !empty($data['po_id']) ? intval($data['po_id']) : 0;
        $codeToItemStmt = $conn->prepare("SELECT item_id, item_code FROM items WHERE item_code = :code");
        $codeItemCache = [];
        $getItemIdByCode = function($code) use ($conn, $codeToItemStmt, &$codeItemCache) {
            $code = trim($code ?? '');
            if ($code === '') return null;
            if (array_key_exists($code, $codeItemCache)) return $codeItemCache[$code];
            $codeToItemStmt->execute(['code' => $code]);
            $iid = $codeToItemStmt->fetchColumn() ?: null;
            $codeItemCache[$code] = $iid ? intval($iid) : null;
            return $codeItemCache[$code];
        };
        if ($newPoId > 0 && $deliveryBase && intval($deliveryBase['po_id']) !== $newPoId) {
            $poCheck = $conn->prepare("SELECT po_id FROM purchase_orders WHERE po_id = :po_id AND `remove` = 0");
            $poCheck->execute(['po_id' => $newPoId]);
            if ($poCheck->fetchColumn()) {
                // remap each lot item to the POI of the new PO matching its item
                $newPoisStmt = $conn->prepare("SELECT poi_id, item_id FROM purchase_order_items WHERE po_id = :po_id ORDER BY poi_id ASC");
                $newPoisStmt->execute(['po_id' => $newPoId]);
                $itemPoiMap = [];
                $firstPoi = null;
                foreach ($newPoisStmt->fetchAll() as $np) {
                    if ($firstPoi === null) $firstPoi = intval($np['poi_id']);
                    if (!isset($itemPoiMap[$np['item_id']])) $itemPoiMap[$np['item_id']] = intval($np['poi_id']);
                }
                if (!empty($workingLotItems)) {
                    $mappedPoi = null;
                    foreach ($workingLotItems as &$li) {
                        $itemRef = $getItemIdByCode($li['item_code'] ?? '');
                        if ($itemRef && isset($itemPoiMap[$itemRef])) {
                            $li['poi_id'] = $itemPoiMap[$itemRef];
                            if ($mappedPoi === null) $mappedPoi = $li['poi_id'];
                            if (!in_array($li['poi_id'], $recalcPoiIds)) $recalcPoiIds[] = $li['poi_id'];
                        }
                    }
                    unset($li);
                    $jsonDirty = true;
                    $fields[] = 'poi_id = :poi_id_remap';
                    $params['poi_id_remap'] = $mappedPoi ?? ($firstPoi ?? null);
                }
                $fields[] = 'po_id = :po_id';
                $params['po_id'] = $newPoId;
                // old PO keeps its delivered figures correct after re-link
                if (!empty($deliveryBase['poi_id']) && !in_array(intval($deliveryBase['poi_id']), $recalcPoiIds)) {
                    $recalcPoiIds[] = intval($deliveryBase['poi_id']);
                }
                if (!empty($deliveryBase['po_id'])) $recalcPoIds[] = intval($deliveryBase['po_id']);
                $recalcPoIds[] = $newPoId;
                // re-link uploaded DR receipts to the new PO
                $conn->prepare("UPDATE delivery_receipts SET po_id = :po_id WHERE delivery_id = :delivery_id AND `remove` = 0")
                    ->execute(['po_id' => $newPoId, 'delivery_id' => $deliveryId]);
            }
        }

        $targetPoId = $newPoId > 0 ? $newPoId : intval($deliveryBase['po_id'] ?? 0);

        // Helper: map of item_id => poi_id for a PO
        $getPoiMapForPo = function($poId) use ($conn) {
            $stmtP = $conn->prepare("SELECT poi_id, item_id FROM purchase_order_items WHERE po_id = :po_id");
            $stmtP->execute(['po_id' => $poId]);
            $map = [];
            foreach ($stmtP->fetchAll() as $p) {
                if (!isset($map[$p['item_id']])) $map[$p['item_id']] = intval($p['poi_id']);
            }
            return $map;
        };
        // Helper: consumed qty for (item_id, lot_number) from OTHER deliveries' JSON,
        // keyed by (item_code, lot_number) so orphaned lot_id references can't skew it
        $consumedByOthers = function($itemId, $lotNumber) use ($conn, $deliveryId, $getItemIdByCode) {
            $codeStmt = $conn->prepare("SELECT item_code, item_description FROM items WHERE item_id = :item_id");
            $codeStmt->execute(['item_id' => $itemId]);
            $itemRow = $codeStmt->fetch();
            $itemCode = $itemRow['item_code'] ?? '';
            $key = $itemCode . '|' . $lotNumber;
            $consumedStmt = $conn->prepare("SELECT lot_items FROM deliveries WHERE `remove` = 0 AND delivery_id != :delivery_id AND lot_items IS NOT NULL");
            $consumedStmt->execute(['delivery_id' => $deliveryId]);
            $consumed = 0;
            while ($row = $consumedStmt->fetch()) {
                $items = json_decode($row['lot_items'], true);
                if (!is_array($items)) continue;
                foreach ($items as $li) {
                    if (($li['item_code'] ?? '') . '|' . ($li['lot_number'] ?? '') === $key) {
                        $consumed += intval($li['qty'] ?? 0);
                    }
                }
            }
            $rowsStmt = $conn->prepare("SELECT COALESCE(SUM(quantity_produced), 0) FROM production_lots
                WHERE lot_number = :lot_number AND `is_removed` = 0
                AND (item_id = :item_id OR poi_id IN (SELECT poi_id FROM purchase_order_items WHERE item_id = :item_id2))");
            $rowsStmt->execute(['lot_number' => $lotNumber, 'item_id' => $itemId, 'item_id2' => $itemId]);
            return ['available_lots' => [], 'produced' => (int)$rowsStmt->fetchColumn(), 'consumed' => $consumed];
        };

        // Handle item / lot reassignment (clean overwrite of mis-clicked item or lot)
        $itemChanges = $data['item_changes'] ?? [];
        foreach ($itemChanges as $change) {
            if (empty($workingLotItems)) break;
            $groupLot = trim($change['old_lot_number'] ?? '');
            $groupItemCode = trim($change['old_item_code'] ?? '');
            $newLotId = intval($change['new_lot_id'] ?? 0);
            $newQty = intval($change['new_qty'] ?? 0) ?: intval($change['old_qty'] ?? 0);

            $groupIndices = [];
            $oldQtySum = 0;
            $oldPois = [];
            foreach ($workingLotItems as $idx => $li) {
                if (($li['lot_number'] ?? '') === $groupLot && ($li['item_code'] ?? '') === $groupItemCode) {
                    $groupIndices[] = $idx;
                    $oldQtySum += intval($li['qty'] ?? 0);
                    if (!empty($li['poi_id'])) $oldPois[] = intval($li['poi_id']);
                }
            }
            if (empty($groupIndices) || !$newLotId) continue;

            $stmtLot = $conn->prepare("SELECT pl.lot_id, pl.poi_id, pl.item_id, pl.lot_number, pl.pcs_per_case,
                    i.item_code, i.item_description, i.item_uom, i.uom_conversion
                FROM production_lots pl
                LEFT JOIN items i ON pl.item_id = i.item_id
                WHERE pl.lot_id = :lot_id AND pl.`is_removed` = 0");
            $stmtLot->execute(['lot_id' => $newLotId]);
            $newLot = $stmtLot->fetch();
            if (!$newLot) {
                return ['success' => false, 'error' => 'The selected lot is no longer available.'];
            }
            $newItemId = intval($newLot['item_id'] ?? 0);
            if (!$newItemId && !empty($newLot['poi_id'])) {
                $stmtItem = $conn->prepare("SELECT item_id FROM purchase_order_items WHERE poi_id = :poi_id");
                $stmtItem->execute(['poi_id' => $newLot['poi_id']]);
                $newItemId = intval($stmtItem->fetchColumn() ?: 0);
            }
            if (!$newItemId) {
                return ['success' => false, 'error' => 'The selected lot has no resolvable item.'];
            }

            // Availability across all rows sharing (item, lot_number), minus other deliveries' consumption
            $scope = $consumedByOthers($newItemId, $newLot['lot_number']);
            $available = $scope['produced'] - $scope['consumed'];
            if ($newQty > $available) {
                return ['success' => false, 'error' => 'Cannot deliver ' . $newQty . ' of lot ' . $newLot['lot_number'] . '. Only ' . max(0, $available) . ' available (produced: ' . $scope['produced'] . ', delivered by others: ' . $scope['consumed'] . ').'];
            }

            // Apply overwrite: first group entry becomes the reference, other duplicates removed
            $firstIdx = $groupIndices[0];
            $keepEntry = $workingLotItems[$firstIdx];
            $keepEntry['lot_id'] = intval($newLot['lot_id']);
            $keepEntry['lot_number'] = $newLot['lot_number'];
            if (!empty($newLot['item_code'])) $keepEntry['item_code'] = $newLot['item_code'];
            if (!empty($newLot['item_description'])) $keepEntry['item_description'] = $newLot['item_description'];
            if (!empty($newLot['item_uom'])) $keepEntry['item_uom'] = $newLot['item_uom'];
            if (!empty($newLot['uom_conversion'])) $keepEntry['uom_conversion'] = intval($newLot['uom_conversion']);
            $keepEntry['qty'] = $newQty;
            $poiMap = $getPoiMapForPo($targetPoId);
            if (isset($poiMap[$newItemId])) {
                $keepEntry['poi_id'] = $poiMap[$newItemId];
            }

            $replace = [];
            foreach ($workingLotItems as $idx => $li) {
                if ($idx === $firstIdx) $replace[] = $keepEntry;
                elseif (!in_array($idx, $groupIndices)) $replace[] = $li;
            }
            $workingLotItems = $replace;
            $jsonDirty = true;

            // Old linkage gets its delivered figures re-checked
            foreach ($oldPois as $op) {
                if (!in_array($op, $recalcPoiIds)) $recalcPoiIds[] = $op;
            }
            if (!empty($deliveryBase['po_id'])) $recalcPoIds[] = intval($deliveryBase['po_id']);
            if ($targetPoId) $recalcPoIds[] = $targetPoId;
            if (!empty($keepEntry['poi_id']) && !in_array(intval($keepEntry['poi_id']), $recalcPoiIds)) {
                $recalcPoiIds[] = intval($keepEntry['poi_id']);
            }
        }

        // Handle lot quantity changes
        $lotChanges = $data['lot_changes'] ?? [];
        if ($deliveryBase && !empty($lotChanges)) {
            // Validate: check available quantity for each lot change (group-level math:
            // produced across all rows of (item, lot_number) minus other deliveries' consumption)
            foreach ($lotChanges as $change) {
                $changeLotId = intval($change['lot_id'] ?? 0);
                $newQty = intval($change['new_qty'] ?? 0);

                // Find the current entry to learn its item/lot identity
                $entryCode = null;
                $entryLot = null;
                foreach ($workingLotItems as $li) {
                    if (isset($li['lot_id']) && intval($li['lot_id']) === $changeLotId) {
                        $entryCode = $li['item_code'] ?? '';
                        $entryLot = $li['lot_number'] ?? '';
                        break;
                    }
                }
                if ($entryLot === null || !$entryCode) continue;

                $entryItemId = $getItemIdByCode($entryCode);
                if (!$entryItemId) continue;

                // Group produced across all rows sharing (item, lot_number)
                $stmtLot = $conn->prepare("SELECT COALESCE(SUM(quantity_produced), 0) FROM production_lots
                    WHERE lot_number = :lot_number AND `is_removed` = 0
                    AND (item_id = :item_id OR poi_id IN (SELECT poi_id FROM purchase_order_items WHERE item_id = :item_id2))");
                $stmtLot->execute(['lot_number' => $entryLot, 'item_id' => $entryItemId, 'item_id2' => $entryItemId]);
                $lotProduced = (int)$stmtLot->fetchColumn();

                // Count consumption by (item_code, lot_number) from OTHER deliveries' JSON
                $stmtJson = $conn->prepare("SELECT lot_items FROM deliveries WHERE `remove` = 0 AND delivery_id != :delivery_id AND lot_items IS NOT NULL");
                $stmtJson->execute(['delivery_id' => $deliveryId]);
                $otherJsonDelivered = 0;
                while ($row = $stmtJson->fetch()) {
                    $items = json_decode($row['lot_items'], true);
                    if (!is_array($items)) continue;
                    foreach ($items as $li) {
                        if (($li['item_code'] ?? '') === $entryCode && ($li['lot_number'] ?? '') === $entryLot) {
                            $otherJsonDelivered += intval($li['qty'] ?? 0);
                        }
                    }
                }

                // Available = produced - (other deliveries' qty for this lot)
                // The current delivery's old qty is being replaced, so it doesn't count
                $available = $lotProduced - $otherJsonDelivered;

                if ($newQty > $available) {
                    return ['success' => false, 'error' => 'Cannot set quantity to ' . $newQty . '. Only ' . max(0, $available) . ' available for lot ' . $entryLot . ' (produced: ' . $lotProduced . ', delivered by others: ' . $otherJsonDelivered . ')'];
                }
            }

            foreach ($lotChanges as $change) {
                $changeLotId = intval($change['lot_id'] ?? 0);
                $newQty = intval($change['new_qty'] ?? 0);
                $actualConv = !empty($change['actual_uom_conversion']) ? intval($change['actual_uom_conversion']) : null;
                foreach ($workingLotItems as &$li) {
                    if (isset($li['lot_id']) && intval($li['lot_id']) === $changeLotId) {
                        $oldQty = intval($li['qty'] ?? 0);
                        $li['qty'] = $newQty;
                        if ($actualConv !== null) {
                            $li['actual_uom_conversion'] = $actualConv;
                        }
                        if ($oldQty !== $newQty) {
                            $existingOld = json_decode($deliveryBase['old_quantity'] ?? '{}', true);
                            if (!is_array($existingOld)) $existingOld = [];
                            $existingOld[strval($changeLotId)] = $oldQty;
                            $fields[] = 'old_quantity = :old_quantity';
                            $params['old_quantity'] = json_encode($existingOld);
                        }
                        break;
                    }
                }
                unset($li);
            }
            $jsonDirty = true;
        }

        // Persist the (possibly rewritten) lot items JSON and recompute delivery quantity
        if ($deliveryBase && ($jsonDirty || !empty($lotChanges))) {
            // Group lot_items by lot_number to merge same lots
            $groupedLotItems = [];
            foreach ($workingLotItems as $li) {
                $key = $li['lot_number'] ?? uniqid();
                if (!isset($groupedLotItems[$key])) {
                    $groupedLotItems[$key] = $li;
                    $groupedLotItems[$key]['qty'] = 0;
                }
                $groupedLotItems[$key]['qty'] += intval($li['qty'] ?? 0);
                if (isset($li['returned_qty'])) {
                    $groupedLotItems[$key]['returned_qty'] = ($groupedLotItems[$key]['returned_qty'] ?? 0) + intval($li['returned_qty']);
                }
            }
            $lotItems = array_values($groupedLotItems);

            // Recalculate delivery_quantity
            $newDeliveryQty = 0;
            foreach ($lotItems as $li) {
                $newDeliveryQty += intval($li['qty'] ?? 0);
            }

            $fields[] = 'lot_items = :lot_items';
            $params['lot_items'] = json_encode($lotItems);
            $fields[] = 'delivery_quantity = :delivery_quantity';
            $params['delivery_quantity'] = $newDeliveryQty;

            // Re-point delivery poi to the first (possibly remapped) item entry
            if (!empty($lotItems[0]['poi_id'])) {
                $fields[] = 'poi_id = :poi_id_main';
                $params['poi_id_main'] = $lotItems[0]['poi_id'];
            }

            // Collect POI ids for delivered recalculation (performed after row update)
            $poiIds = [];
            if (!empty($deliveryBase['poi_id'])) {
                $poiIds[] = $deliveryBase['poi_id'];
            }
            foreach ($lotItems as $li) {
                if (!empty($li['poi_id']) && !in_array($li['poi_id'], $poiIds)) {
                    $poiIds[] = $li['poi_id'];
                }
            }
            foreach ($poiIds as $poiId) {
                if (!in_array(intval($poiId), $recalcPoiIds)) $recalcPoiIds[] = intval($poiId);
            }
            $recalcPoIds[] = intval($deliveryBase['po_id']);
        }

        // Auto-resolve pending delivery reports when editing
        $conn->prepare("UPDATE delivery_reports SET status = 'resolved', resolved_by = 1,
            date_resolved = NOW() WHERE delivery_id = :delivery_id AND status = 'pending'")
            ->execute(['delivery_id' => $deliveryId]);

        if (!empty($fields)) {
            $fields[] = "remarks_type = 'edited'";
        }

        if (!empty($fields)) {
            $sql = "UPDATE deliveries SET " . implode(', ', $fields) .
                   " WHERE delivery_id = :delivery_id AND `remove` = 0";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
        }

        // Recalculate delivered quantities AFTER the delivery row reflects the edits
        foreach (array_unique($recalcPoiIds) as $poiId) {
            $conn->prepare("UPDATE purchase_order_items poi SET delivered_quantity = GREATEST(0,
                (SELECT COALESCE(SUM(d.delivery_quantity), 0) FROM deliveries d
                WHERE d.poi_id = poi.poi_id AND d.`remove` = 0)
                - COALESCE((SELECT SUM(b.quantity) FROM backloads b WHERE b.poi_id = poi.poi_id AND b.`remove` = 0), 0)
            ) WHERE poi.poi_id = :poi_id")->execute(['poi_id' => $poiId]);
        }
        foreach (array_unique(array_filter($recalcPoIds)) as $poId) {
            $conn->prepare("UPDATE purchase_orders po SET delivered_quantity = (
                SELECT COALESCE(SUM(delivered_quantity), 0) FROM purchase_order_items WHERE po_id = :po_id
            ) WHERE po.po_id = :po_id2")->execute(['po_id' => $poId, 'po_id2' => $poId]);
            $this->recalculatePODeliveryStatus($poId);
        }

        $conn->commit();
        return true;
        } catch (\Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function attachDRPhoto($data) {
        $sql = "INSERT INTO delivery_receipts (delivery_id, po_id, file_name, file_path, file_type, file_size, uploaded_by)
                VALUES (:delivery_id, :po_id, :file_name, :file_path, :file_type, :file_size, :uploaded_by)";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute([
            'delivery_id' => $data['delivery_id'],
            'po_id' => $data['po_id'],
            'file_name' => $data['file_name'],
            'file_path' => $data['file_path'],
            'file_type' => $data['file_type'],
            'file_size' => $data['file_size'],
            'uploaded_by' => $data['uploaded_by']
        ]);
        return self::getConnection()->lastInsertId();
    }

    public function getDRPhotoByDeliveryId($delivery_id) {
        $sql = "SELECT * FROM delivery_receipts
                WHERE delivery_id = :delivery_id AND `remove` = 0
                ORDER BY date_created DESC LIMIT 1";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['delivery_id' => $delivery_id]);
        return $stmt->fetch();
    }

    public function getReceiptsByPOId($po_id) {
        $sql = "SELECT dr.* FROM delivery_receipts dr
                WHERE dr.po_id = :po_id AND dr.`remove` = 0
                ORDER BY dr.date_created DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['po_id' => $po_id]);
        return $stmt->fetchAll();
    }

    public function deleteDRPhoto($receiptId) {
        $receipt = $this->getReceiptById($receiptId);
        if ($receipt && file_exists(__DIR__ . '/../../' . $receipt['file_path'])) {
            unlink(__DIR__ . '/../../' . $receipt['file_path']);
        }
        $sql = "UPDATE delivery_receipts SET `remove` = 1 WHERE receipt_id = :receipt_id";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['receipt_id' => $receiptId]);
    }

    public function getReceiptById($receiptId) {
        $sql = "SELECT * FROM delivery_receipts WHERE receipt_id = :receipt_id AND `remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['receipt_id' => $receiptId]);
        return $stmt->fetch();
    }

    public function toggleDeliveryStatus($deliveryId) {
        $conn = self::getConnection();
        $sql = "UPDATE deliveries SET active_status = IF(active_status = 1, 0, 1)
                WHERE delivery_id = :delivery_id AND `remove` = 0";
        $stmt = $conn->prepare($sql);
        $stmt->execute(['delivery_id' => $deliveryId]);

        $sql2 = "SELECT active_status FROM deliveries WHERE delivery_id = :delivery_id";
        $stmt2 = $conn->prepare($sql2);
        $stmt2->execute(['delivery_id' => $deliveryId]);
        return $stmt2->fetchColumn();
    }

    public function getReportedRemarksCount() {
        $sql = "SELECT COUNT(*) FROM deliveries WHERE remarks_type = 'report' AND `remove` = 0";
        return self::getConnection()->query($sql)->fetchColumn();
    }

    public function getPOsReadyToDeliver() {
        $sql = "SELECT po.*, c.customer_name, c.customer_code, u.full_name as requested_by_name,
                (po.produced_quantity - po.delivered_quantity) as available_for_delivery
                FROM purchase_orders po 
                LEFT JOIN customers c ON po.customer_id = c.customer_id 
                LEFT JOIN users u ON po.requested_by = u.user_id 
                WHERE po.`remove` = 0
                AND po.manually_closed = 0
                AND EXISTS (SELECT 1 FROM purchase_order_items oi WHERE oi.po_id = po.po_id AND oi.manually_closed = 0)
                AND po.produced_quantity > po.delivered_quantity
                ORDER BY po.last_update DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function createProductionReport($history_id, $poi_id, $po_id, $old_lot_number, $user_id, $reason, $report_type = 'lot_number') {
        $sql = "INSERT INTO production_reports (history_id, poi_id, po_id, old_lot_number, reported_by, reason, report_type)
                VALUES (:history_id, :poi_id, :po_id, :old_lot_number, :reported_by, :reason, :report_type)";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute([
            'history_id' => $history_id,
            'poi_id' => $poi_id,
            'po_id' => $po_id,
            'old_lot_number' => $old_lot_number,
            'reported_by' => $user_id,
            'reason' => $reason,
            'report_type' => $report_type
        ]);
        return self::getConnection()->lastInsertId();
    }

    public function getProductionReportsCount() {
        $sql = "SELECT COUNT(*) FROM production_reports WHERE status = 'pending'";
        return self::getConnection()->query($sql)->fetchColumn();
    }

    public function getProductionReportById($report_id) {
        $sql = "SELECT pr.*, ph.lot_number as history_lot, ph.item_description, ph.added_quantity,
                    u.full_name as reporter_name
                FROM production_reports pr
                LEFT JOIN production_history ph ON pr.history_id = ph.history_id
                LEFT JOIN users u ON pr.reported_by = u.user_id
                WHERE pr.report_id = :report_id";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['report_id' => $report_id]);
        return $stmt->fetch();
    }

    public function resolveProductionReport($report_id, $new_lot_number, $resolved_by) {
        $conn = self::getConnection();
        $conn->beginTransaction();
        try {
        $report = $this->getProductionReportById($report_id);
        if (!$report) { $conn->rollBack(); return false; }

        $conn->prepare("UPDATE production_reports SET status = 'resolved', resolved_by = :resolved_by, 
            new_lot_number = :new_lot_number, date_resolved = NOW() WHERE report_id = :report_id")
            ->execute(['resolved_by' => $resolved_by, 'new_lot_number' => $new_lot_number, 'report_id' => $report_id]);

        $conn->prepare("UPDATE production_history SET lot_number = :lot_number WHERE history_id = :history_id")
            ->execute(['lot_number' => $new_lot_number, 'history_id' => $report['history_id']]);

        if ($report['poi_id'] && $report['old_lot_number']) {
            $conn->prepare("UPDATE production_lots SET lot_number = :new_lot 
                WHERE poi_id = :poi_id AND lot_number = :old_lot AND `is_removed` = 0")
                ->execute(['new_lot' => $new_lot_number, 'poi_id' => $report['poi_id'], 'old_lot' => $report['old_lot_number']]);
        }

        $conn->commit();
        return true;
        } catch (\Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function updateHistoryLotNumber($history_id, $new_lot_number) {
        $conn = self::getConnection();
        $conn->beginTransaction();
        try {
        $stmt = $conn->prepare("SELECT poi_id, lot_number FROM production_history WHERE history_id = :history_id");
        $stmt->execute(['history_id' => $history_id]);
        $history = $stmt->fetch();
        if (!$history) { $conn->rollBack(); return false; }

        $conn->prepare("UPDATE production_history SET lot_number = :lot_number WHERE history_id = :history_id")
            ->execute(['lot_number' => $new_lot_number, 'history_id' => $history_id]);

        if ($history['poi_id'] && $history['lot_number']) {
            $conn->prepare("UPDATE production_lots SET lot_number = :new_lot 
                WHERE poi_id = :poi_id AND lot_number = :old_lot AND `is_removed` = 0")
                ->execute(['new_lot' => $new_lot_number, 'poi_id' => $history['poi_id'], 'old_lot' => $history['lot_number']]);
        }

        $conn->prepare("UPDATE production_reports SET status = 'resolved', new_lot_number = :new_lot, date_resolved = NOW()
            WHERE history_id = :history_id AND status = 'pending'")
            ->execute(['new_lot' => $new_lot_number, 'history_id' => $history_id]);

        $conn->commit();
        return true;
        } catch (\Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function editHistoryRecord($history_id, $new_added_quantity, $new_lot_number, $edited_by, $new_item_id = null) {
        $conn = self::getConnection();
        $conn->beginTransaction();
        try {
            $stmt = $conn->prepare("SELECT poi_id, po_id, added_quantity, previous_quantity, lot_number, item_id, item_description, date_created FROM production_history WHERE history_id = :history_id");
            $stmt->execute(['history_id' => $history_id]);
            $history = $stmt->fetch();
            if (!$history) { $conn->rollBack(); return false; }

            $old_added = (int)$history['added_quantity'];
            $old_lot = $history['lot_number'];
            $old_item_id = $history['item_id'] ?: null;
            $new_item_id = $new_item_id ? (int)$new_item_id : ($old_item_id ?: ($history['poi_id'] ? $this->getItemIdByPoi($history['poi_id']) : null));
            $itemDescription = $history['item_description'];
            if ($new_item_id) {
                $itemStmt = $conn->prepare("SELECT item_code, item_description FROM items WHERE item_id = :item_id");
                $itemStmt->execute(['item_id' => $new_item_id]);
                $itemRow = $itemStmt->fetch();
                if ($itemRow) {
                    $itemDescription = $itemRow['item_description'];
                }
            }

            $new_new_quantity = $history['previous_quantity'] + $new_added_quantity;
            $lot_changed = $new_lot_number !== $old_lot;
            $item_changed = $new_item_id && $old_item_id && (int)$new_item_id !== (int)$old_item_id;

            // Reverse old stock contribution from production_lots (delivery availability source)
            if ($old_lot && ($history['poi_id'] || $old_item_id)) {
                if ($history['poi_id']) {
                    if ($lot_changed || $item_changed) {
                        $conn->prepare("UPDATE production_lots SET quantity_produced = GREATEST(0, quantity_produced - :removed_qty)
                            WHERE poi_id = :poi_id AND lot_number = :lot_number AND item_id = :item_id AND `is_removed` = 0")
                            ->execute([
                                'removed_qty' => $old_added,
                                'poi_id' => $history['poi_id'],
                                'lot_number' => $old_lot,
                                'item_id' => $old_item_id
                            ]);
                    } else {
                        $conn->prepare("UPDATE production_lots SET quantity_produced = GREATEST(0, quantity_produced - :removed_qty)
                            WHERE poi_id = :poi_id AND lot_number = :lot_number AND `is_removed` = 0")
                            ->execute([
                                'removed_qty' => $old_added,
                                'poi_id' => $history['poi_id'],
                                'lot_number' => $old_lot
                            ]);
                    }

                    // Cleanly empty old lot rows when nothing remains after reversal
                    if ($lot_changed || $item_changed) {
                        $conn->prepare("UPDATE production_lots SET `is_removed` = 1
                            WHERE poi_id = :poi_id AND lot_number = :lot_number AND quantity_produced <= 0 AND `is_removed` = 0")
                            ->execute([
                                'poi_id' => $history['poi_id'],
                                'lot_number' => $old_lot
                            ]);
                    }
                } elseif ($old_item_id) {
                    // Independent FG lot: no POI link, reverse by item + lot
                    $conn->prepare("UPDATE production_lots SET quantity_produced = GREATEST(0, quantity_produced - :removed_qty)
                        WHERE item_id = :item_id AND lot_number = :lot_number AND `is_removed` = 0")
                        ->execute([
                            'removed_qty' => $old_added,
                            'item_id' => $old_item_id,
                            'lot_number' => $old_lot
                        ]);

                    $conn->prepare("UPDATE production_lots SET `is_removed` = 1
                        WHERE item_id = :item_id AND lot_number = :lot_number AND quantity_produced <= 0 AND `is_removed` = 0")
                        ->execute([
                            'item_id' => $old_item_id,
                            'lot_number' => $old_lot
                        ]);
                }
            }

            // Overwrite the history record as the original entry (no edited tags, no old values)
            $conn->prepare("UPDATE production_history
                SET added_quantity = :added, new_quantity = :new_qty, lot_number = :lot,
                    item_id = :item_id, item_description = :item_desc,
                    old_added_quantity = NULL, old_lot_number = NULL,
                    edited_by = NULL, date_edited = NULL
                WHERE history_id = :history_id")
                ->execute([
                    'added' => $new_added_quantity,
                    'new_qty' => $new_new_quantity,
                    'lot' => $new_lot_number,
                    'item_id' => $new_item_id,
                    'item_desc' => $itemDescription,
                    'history_id' => $history_id
                ]);

            // Apply the new stock contribution to production_lots under the new lot/item
            if ($history['poi_id'] || $new_item_id) {
                if ($history['poi_id']) {
                    $applyCondition = "poi_id = :poi_id";
                    $applyParams = ['poi_id' => $history['poi_id']];
                } else {
                    $applyCondition = "poi_id IS NULL AND item_id = :item_id";
                    $applyParams = ['item_id' => $new_item_id];
                }
                if ($new_item_id) {
                    $applyStmt = $conn->prepare("SELECT lot_id FROM production_lots
                        WHERE $applyCondition AND lot_number = :lot_number AND `is_removed` = 0
                        ORDER BY (item_id = :item_id_ord) DESC, (item_id IS NULL) DESC, lot_id ASC LIMIT 1");
                    $applyParams['lot_number'] = $new_lot_number;
                    $applyParams['item_id'] = $new_item_id;
                    $applyParams['item_id_ord'] = $new_item_id;
                    $applyStmt->execute($applyParams);
                } else {
                    $applyStmt = $conn->prepare("SELECT lot_id FROM production_lots
                        WHERE $applyCondition AND lot_number = :lot_number AND `is_removed` = 0
                        ORDER BY lot_id ASC LIMIT 1");
                    $applyParams['lot_number'] = $new_lot_number;
                    $applyStmt->execute($applyParams);
                }
                $targetLot = $applyStmt->fetch();

                if ($targetLot) {
                    $conn->prepare("UPDATE production_lots SET quantity_produced = quantity_produced + :added, item_id = :item_id
                        WHERE lot_id = :lot_id")
                        ->execute(['added' => $new_added_quantity, 'item_id' => $new_item_id, 'lot_id' => $targetLot['lot_id']]);
                } else {
                    $conn->prepare("INSERT INTO production_lots (po_id, poi_id, item_id, lot_number, quantity_produced, lot_date, created_by, `is_removed`)
                        VALUES (:po_id, :poi_id, :item_id, :lot_number, :qty, :lot_date, :created_by, 0)")
                        ->execute([
                            'po_id' => $history['po_id'],
                            'poi_id' => $history['poi_id'],
                            'item_id' => $new_item_id,
                            'lot_number' => $new_lot_number,
                            'qty' => $new_added_quantity,
                            'lot_date' => date('Y-m-d', strtotime($history['date_created'] ?? 'now')),
                            'created_by' => $edited_by
                        ]);
                }

                if ($history['poi_id']) {
                    $this->recalculateProducedQuantity($history['poi_id'], $conn);
                }
            }

            // Re-sync both lot groups from production history so quantities can never drift
            if ($new_item_id) {
                $this->reconcileLotGroup($new_item_id, $new_lot_number, $conn);
            }
            if (($lot_changed || $item_changed) && $old_item_id) {
                $this->reconcileLotGroup($old_item_id, $old_lot, $conn);
            }

            // Resolve any pending reports for this record so no old flags linger
            $conn->prepare("DELETE FROM production_reports WHERE history_id = :history_id")
                ->execute(['history_id' => $history_id]);

            $conn->commit();
            return true;
        } catch (\Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    private function getItemIdByPoi($poiId) {
        $stmt = self::getConnection()->prepare("SELECT item_id FROM purchase_order_items WHERE poi_id = :poi_id");
        $stmt->execute(['poi_id' => $poiId]);
        return $stmt->fetchColumn() ?: null;
    }

    public function getWeeklyDeliveryStats($customerId = null, $weekOffset = 0) {
        $startOffset = $weekOffset * 12;
        $sql = "SELECT 
                    YEARWEEK(d.delivery_date, 1) as year_week,
                    COUNT(*) as delivery_count,
                    COALESCE(SUM(CASE 
                        WHEN i.uom_conversion IS NOT NULL AND i.uom_conversion > 0 
                        THEN FLOOR(d.delivery_quantity / i.uom_conversion) 
                        ELSE d.delivery_quantity 
                    END), 0) as total_cases
                FROM deliveries d
                LEFT JOIN purchase_order_items poi ON d.poi_id = poi.poi_id
                LEFT JOIN items i ON poi.item_id = i.item_id
                WHERE d.`remove` = 0
                  AND d.delivery_date >= DATE_SUB(CURDATE(), INTERVAL " . ($startOffset + 24) . " WEEK)";
        $params = [];

        if ($customerId) {
            $sql .= " AND d.po_id IN (SELECT po_id FROM purchase_orders WHERE customer_id = :customer_id)";
            $params['customer_id'] = $customerId;
        }

        $sql .= " GROUP BY year_week ORDER BY year_week ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function getCustomersWithDeliveries() {
        $sql = "SELECT DISTINCT c.customer_id, c.customer_name
                FROM customers c
                INNER JOIN purchase_orders po ON c.customer_id = po.customer_id
                INNER JOIN deliveries d ON po.po_id = d.po_id
                WHERE d.`remove` = 0
                ORDER BY c.customer_name";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getDeliveryDetailsForWeek($yearWeek, $customerId = null) {
        $sql = "SELECT 
                    d.delivery_id,
                    d.delivery_date,
                    d.dr_number,
                    d.delivery_quantity,
                    d.lot_items,
                    po.customer_po_number,
                    c.customer_name,
                    i.item_description,
                    i.item_uom,
                    i.uom_conversion,
                    u.full_name as delivered_by_name
                FROM deliveries d
                LEFT JOIN purchase_orders po ON d.po_id = po.po_id
                LEFT JOIN customers c ON po.customer_id = c.customer_id
                LEFT JOIN purchase_order_items poi ON d.poi_id = poi.poi_id
                LEFT JOIN items i ON poi.item_id = i.item_id
                LEFT JOIN users u ON d.delivered_by = u.user_id
                WHERE d.`remove` = 0
                  AND YEARWEEK(d.delivery_date, 1) = :year_week";
        $params = ['year_week' => $yearWeek];

        if ($customerId) {
            $sql .= " AND d.po_id IN (SELECT po_id FROM purchase_orders WHERE customer_id = :customer_id)";
            $params['customer_id'] = $customerId;
        }

        $sql .= " ORDER BY d.delivery_date DESC, d.delivery_id DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        foreach ($rows as &$row) {
            $lotItems = json_decode($row['lot_items'], true);
            if (is_array($lotItems) && count($lotItems) > 0) {
                $totalCases = 0;
                foreach ($lotItems as $li) {
                    $qty = intval($li['qty'] ?? 0);
                    $conv = !empty($li['actual_uom_conversion']) ? intval($li['actual_uom_conversion']) : 0;
                    if ($conv > 0) {
                        $totalCases += floor($qty / $conv);
                    } else {
                        $itemUom = $row['uom_conversion'] ?? 0;
                        $totalCases += $itemUom > 0 ? floor($qty / $itemUom) : 0;
                    }
                }
                $row['cases_delivered'] = $totalCases;
            } else {
                $conv = $row['uom_conversion'] ?? 0;
                $row['cases_delivered'] = ($conv > 0) ? floor($row['delivery_quantity'] / $conv) : $row['delivery_quantity'];
            }
        }
        return $rows;
    }

    public function getPoItemSummary($customerId = null) {
        $sql = "SELECT 
                    poi.poi_id,
                    poi.po_id,
                    poi.quantity as po_qty,
                    poi.produced_quantity,
                    poi.delivered_quantity,
                    poi.unit_price,
                    poi.manually_closed,
                    po.manually_closed AS po_manually_closed,
                    po.customer_po_number,
                    po.date_created as po_date,
                    c.customer_name,
                    i.item_code,
                    i.item_description,
                    i.item_uom,
                    i.uom_conversion
                FROM purchase_order_items poi
                LEFT JOIN purchase_orders po ON poi.po_id = po.po_id
                LEFT JOIN customers c ON po.customer_id = c.customer_id
                LEFT JOIN items i ON poi.item_id = i.item_id
                WHERE poi.quantity > 0";
        $params = [];

        if ($customerId) {
            $sql .= " AND po.customer_id = :customer_id";
            $params['customer_id'] = $customerId;
        }

        $sql .= " ORDER BY c.customer_name ASC, po.customer_po_number ASC, i.item_description ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        return $rows;
    }

    public function getUniqueItemsForLots() {
        $sql = "SELECT DISTINCT i.item_id, i.item_code, i.item_description
                FROM production_lots pl
                LEFT JOIN purchase_order_items poi ON pl.poi_id = poi.poi_id
            LEFT JOIN items i ON COALESCE(poi.item_id, pl.item_id) = i.item_id
                WHERE pl.is_removed = 0
                  AND i.item_id IS NOT NULL
                ORDER BY i.item_description ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getLotsByItem($itemId) {
        // Fetch PO-linked lots for this item
        $poLotsSql = "SELECT 
                    pl.lot_number,
                    pl.po_id,
                    MIN(pl.poi_id) as poi_id,
                    MIN(pl.lot_date) as lot_date,
                    MIN(pl.created_by) as created_by,
                    SUM(pl.quantity_produced) as quantity_produced,
                    po.customer_po_number,
                    c.customer_name,
                    MIN(u.full_name) as created_by_name,
                    i.uom_conversion,
                    i.item_description,
                    i.item_code
                FROM production_lots pl
                LEFT JOIN purchase_order_items poi ON pl.poi_id = poi.poi_id
                LEFT JOIN items i ON poi.item_id = i.item_id
                LEFT JOIN purchase_orders po ON pl.po_id = po.po_id
                LEFT JOIN customers c ON po.customer_id = c.customer_id
                LEFT JOIN users u ON pl.created_by = u.user_id
                WHERE pl.is_removed = 0
                  AND pl.poi_id IS NOT NULL
                  AND pl.item_id = :item_id
                GROUP BY pl.lot_number, pl.po_id, po.customer_po_number, c.customer_name, i.uom_conversion, i.item_description, i.item_code";
        $stmt = self::getConnection()->prepare($poLotsSql);
        $stmt->execute(['item_id' => $itemId]);
        $poLots = $stmt->fetchAll();

        // Fetch independent lots (poi_id IS NULL) for this item
        $indLotsSql = "SELECT 
                    pl.lot_number,
                    pl.po_id,
                    MIN(pl.poi_id) as poi_id,
                    MIN(pl.lot_date) as lot_date,
                    MIN(pl.created_by) as created_by,
                    SUM(pl.quantity_produced) as quantity_produced,
                    NULL as customer_po_number,
                    NULL as customer_name,
                    MIN(u.full_name) as created_by_name,
                    i.uom_conversion,
                    i.item_description,
                    i.item_code
                FROM production_lots pl
                LEFT JOIN items i ON pl.item_id = i.item_id
                LEFT JOIN users u ON pl.created_by = u.user_id
                WHERE pl.is_removed = 0
                  AND pl.poi_id IS NULL
                  AND pl.item_id = :item_id
                GROUP BY pl.lot_number, i.uom_conversion, i.item_description, i.item_code";
        $stmt2 = self::getConnection()->prepare($indLotsSql);
        $stmt2->execute(['item_id' => $itemId]);
        $indLots = $stmt2->fetchAll();

        $lots = array_merge($poLots, $indLots);

        $allDelivered = $this->getLotDeliveries();
        $allLotIds = $this->getLotIdsByItem($itemId);

        $backloadStmt = self::getConnection()->prepare(
            "SELECT lot_id, SUM(quantity) as total_backloaded FROM backloads WHERE `remove` = 0 GROUP BY lot_id"
        );
        $backloadStmt->execute();
        $allBackloaded = [];
        while ($bl = $backloadStmt->fetch()) {
            $allBackloaded[intval($bl['lot_id'])] = intval($bl['total_backloaded']);
        }

        $deliveredByKey = [];
        foreach ($allLotIds as $lid) {
            $key = $lid['lot_number'] . '_' . $lid['po_id'] . '_' . $lid['item_id'];
            $deliveredByKey[$key] = ($deliveredByKey[$key] ?? 0) + ($allDelivered[$lid['lot_id']] ?? 0);
        }
        foreach ($lots as &$lot) {
            $key = $lot['lot_number'] . '_' . $lot['po_id'] . '_' . $itemId;
            $lot['quantity_delivered'] = $deliveredByKey[$key] ?? 0;
            $lotBackloaded = 0;
            foreach ($allLotIds as $lid) {
                if ($lid['lot_number'] === $lot['lot_number'] && $lid['po_id'] == $lot['po_id'] && $lid['item_id'] == $itemId) {
                    $lotBackloaded += $allBackloaded[$lid['lot_id']] ?? 0;
                }
            }
            $lot['quantity_backloaded'] = $lotBackloaded;
        }
        return $lots;
    }

    public function getAllLotsStockOnHand() {
        // Fetch PO-linked lots (with poi_id set)
        $poLotsSql = "SELECT 
                    pl.lot_number,
                    pl.po_id,
                    poi.item_id,
                    MIN(pl.lot_id) as lot_id,
                    MIN(pl.poi_id) as poi_id,
                    MIN(pl.lot_date) as lot_date,
                    MIN(pl.created_by) as created_by,
                    SUM(pl.quantity_produced) as quantity_produced,
                    po.customer_po_number,
                    c.customer_name,
                    MIN(u.full_name) as created_by_name,
                    i.uom_conversion,
                    i.item_code,
                    i.item_description
                FROM production_lots pl
                LEFT JOIN purchase_order_items poi ON pl.poi_id = poi.poi_id
                LEFT JOIN items i ON poi.item_id = i.item_id
                LEFT JOIN purchase_orders po ON pl.po_id = po.po_id
                LEFT JOIN customers c ON po.customer_id = c.customer_id
                LEFT JOIN users u ON pl.created_by = u.user_id
                WHERE pl.is_removed = 0 AND pl.poi_id IS NOT NULL
                GROUP BY pl.lot_number, pl.po_id, poi.item_id, po.customer_po_number, c.customer_name, i.uom_conversion, i.item_code, i.item_description
                ORDER BY MIN(pl.lot_id) DESC, i.item_description ASC";
        $stmt = self::getConnection()->prepare($poLotsSql);
        $stmt->execute();
        $poLots = $stmt->fetchAll();

        // Fetch independent lots (poi_id IS NULL, but item_id is set)
        $independentLotsSql = "SELECT 
                    pl.lot_number,
                    pl.po_id,
                    pl.item_id as item_id,
                    MIN(pl.lot_id) as lot_id,
                    MIN(pl.poi_id) as poi_id,
                    MIN(pl.lot_date) as lot_date,
                    MIN(pl.created_by) as created_by,
                    SUM(pl.quantity_produced) as quantity_produced,
                    NULL as customer_po_number,
                    NULL as customer_name,
                    MIN(u.full_name) as created_by_name,
                    i.uom_conversion,
                    i.item_code,
                    i.item_description
                FROM production_lots pl
                LEFT JOIN items i ON pl.item_id = i.item_id
                LEFT JOIN users u ON pl.created_by = u.user_id
                WHERE pl.is_removed = 0 AND pl.poi_id IS NULL
                GROUP BY pl.lot_number, pl.item_id, i.uom_conversion, i.item_code, i.item_description
                ORDER BY MIN(pl.lot_id) DESC, i.item_description ASC";
        $stmt2 = self::getConnection()->prepare($independentLotsSql);
        $stmt2->execute();
        $independentLots = $stmt2->fetchAll();

        $allLots = array_merge($poLots, $independentLots);

        $allDelivered = $this->getLotDeliveries();

        $backloadStmt = self::getConnection()->prepare(
            "SELECT lot_id, SUM(quantity) as total_backloaded FROM backloads WHERE `remove` = 0 GROUP BY lot_id"
        );
        $backloadStmt->execute();
        $allBackloaded = [];
        while ($bl = $backloadStmt->fetch()) {
            $allBackloaded[intval($bl['lot_id'])] = intval($bl['total_backloaded']);
        }

        $lotIdMap = self::getConnection()->prepare(
            "SELECT pl.lot_id, pl.lot_number, pl.po_id, pl.item_id
                FROM production_lots pl
                WHERE pl.is_removed = 0"
        );
        $lotIdMap->execute();
        $allLotIds = $lotIdMap->fetchAll();

        $deliveredByKey = [];
        $ddStmt = self::getConnection()->query("SELECT lot_items FROM deliveries WHERE `remove` = 0 AND lot_items IS NOT NULL");
        while ($r = $ddStmt->fetch()) {
            $items = json_decode($r['lot_items'], true);
            if (!is_array($items)) continue;
            foreach ($items as $li) {
                // keyed by (item_code, lot_number) — the immutable lot identity
                $k = ($li['item_code'] ?? '') . '|' . ($li['lot_number'] ?? '');
                $deliveredByKey[$k] = ($deliveredByKey[$k] ?? 0) + intval($li['qty'] ?? 0);
            }
        }

        foreach ($allLots as &$lot) {
            $key = ($lot['item_code'] ?? '') . '|' . $lot['lot_number'];
            $lot['quantity_delivered'] = $deliveredByKey[$key] ?? 0;
            $lotBackloaded = 0;
            foreach ($allLotIds as $lid) {
                if ($lid['lot_number'] === $lot['lot_number'] && $lid['po_id'] == $lot['po_id'] && $lid['item_id'] == $lot['item_id']) {
                    $lotBackloaded += $allBackloaded[intval($lid['lot_id'])] ?? 0;
                }
            }
            $lot['quantity_backloaded'] = $lotBackloaded;
        }
        unset($lot);

        // Consolidate to exactly one row per (Item, Lot Number): aggregate all quantities
        $consolidated = [];
        foreach ($allLots as $lot) {
            $key = ($lot['item_id'] ?? 0) . '|' . $lot['lot_number'];
            if (!isset($consolidated[$key])) {
                $consolidated[$key] = $lot;
                continue;
            }
            $agg = &$consolidated[$key];
            $agg['quantity_produced'] += $lot['quantity_produced'];
            $agg['quantity_delivered'] += $lot['quantity_delivered'];
            $agg['quantity_backloaded'] += $lot['quantity_backloaded'];
            // Prefer PO-linked representative info when available
            if (empty($agg['poi_id']) && !empty($lot['poi_id'])) {
                $agg['poi_id'] = $lot['poi_id'];
                $agg['po_id'] = $lot['po_id'];
                $agg['customer_po_number'] = $lot['customer_po_number'];
                $agg['customer_name'] = $lot['customer_name'];
            }
            // Keep latest lot metadata
            if (strtotime($lot['lot_date'] ?? '') > strtotime($agg['lot_date'] ?? '')) {
                $agg['lot_date'] = $lot['lot_date'];
                $agg['created_by_name'] = $lot['created_by_name'];
                $agg['created_by'] = $lot['created_by'];
            }
        }
        unset($agg);

        $result = array_values($consolidated);
        foreach ($result as &$lot) {
            $lot['available_balance'] = max(0,
                intval($lot['quantity_produced']) - intval($lot['quantity_delivered']) + intval($lot['quantity_backloaded']));
        }
        unset($lot);
        return $result;
    }

    private function getLotIdsByItem($itemId) {
        $sql = "SELECT pl.lot_id, pl.lot_number, pl.po_id, pl.item_id
                FROM production_lots pl
                WHERE pl.is_removed = 0 AND pl.item_id = :item_id";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['item_id' => $itemId]);
        return $stmt->fetchAll();
    }

    private function getLotDeliveries() {
        $result = [];

        $sql = "SELECT delivery_id, lot_items FROM deliveries WHERE remove = 0 AND lot_items IS NOT NULL";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        $rows = $stmt->fetchAll();
        foreach ($rows as $row) {
            $items = json_decode($row['lot_items'], true);
            if (!is_array($items)) continue;
            foreach ($items as $li) {
                $lotId = intval($li['lot_id']);
                $qty = intval($li['qty'] ?? 0);
                if ($lotId > 0) {
                    $result[$lotId] = ($result[$lotId] ?? 0) + $qty;
                }
            }
        }

        $sql2 = "SELECT lot_id, delivery_quantity FROM deliveries WHERE remove = 0 AND lot_items IS NULL AND lot_id IS NOT NULL AND delivery_quantity > 0";
        $stmt2 = self::getConnection()->prepare($sql2);
        $stmt2->execute();
        $rows2 = $stmt2->fetchAll();
        foreach ($rows2 as $row) {
            $lotId = intval($row['lot_id']);
            $qty = intval($row['delivery_quantity']);
            if ($lotId > 0) {
                $result[$lotId] = ($result[$lotId] ?? 0) + $qty;
            }
        }

        return $result;
    }

    public function getDeliveryReportData($filters = []) {
        $sql = "SELECT d.delivery_id, d.dr_number, d.si_number, d.plate_number, d.vehicle_type, d.logistic_provider,
                       d.delivery_date, d.delivery_quantity,
                       d.lot_items, d.remarks, d.report_remarks, d.date_created,
                       po.customer_po_number, po.customer_po_date, po.total_quantity, po.production_type,
                       c.customer_name,
                       poi.quantity as item_quantity, poi.poi_id,
                       i.item_code, i.item_description, COALESCE(poi.item_uom, i.item_uom) as item_uom,
                       pl.lot_number,
                       u.full_name as delivered_by_name
                FROM deliveries d
                LEFT JOIN purchase_orders po ON d.po_id = po.po_id
                LEFT JOIN customers c ON po.customer_id = c.customer_id
                LEFT JOIN purchase_order_items poi ON d.poi_id = poi.poi_id
                LEFT JOIN items i ON poi.item_id = i.item_id
                LEFT JOIN production_lots pl ON d.lot_id = pl.lot_id
                LEFT JOIN users u ON d.delivered_by = u.user_id
                WHERE d.`remove` = 0";
        $params = [];

        if (!empty($filters['search'])) {
            $like = '%' . $filters['search'] . '%';
            $sql .= " AND (d.dr_number LIKE :s1 OR d.si_number LIKE :s2
                       OR po.customer_po_number LIKE :s3 OR c.customer_name LIKE :s4
                       OR i.item_description LIKE :s5 OR pl.lot_number LIKE :s6
                       OR u.full_name LIKE :s7 OR d.remarks LIKE :s8)";
            $params['s1'] = $like;
            $params['s2'] = $like;
            $params['s3'] = $like;
            $params['s4'] = $like;
            $params['s5'] = $like;
            $params['s6'] = $like;
            $params['s7'] = $like;
            $params['s8'] = $like;
        }
        if (!empty($filters['date_from'])) {
            $sql .= " AND d.delivery_date >= :date_from";
            $params['date_from'] = $filters['date_from'];
        }
        if (!empty($filters['date_to'])) {
            $sql .= " AND d.delivery_date <= :date_to";
            $params['date_to'] = $filters['date_to'];
        }
        if (!empty($filters['customer_id'])) {
            $sql .= " AND po.customer_id = :customer_id";
            $params['customer_id'] = $filters['customer_id'];
        }

        $sql .= " ORDER BY d.date_created DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function getDeliveryReportCustomers() {
        $sql = "SELECT DISTINCT c.customer_id, c.customer_name
                FROM deliveries d
                JOIN purchase_orders po ON d.po_id = po.po_id
                JOIN customers c ON po.customer_id = c.customer_id
                WHERE d.`remove` = 0
                ORDER BY c.customer_name ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getActivePOsByCustomer($customer_id) {
        $sql = "SELECT po.po_id, po.customer_po_number, po.date_created, po.production_type
                FROM purchase_orders po
                WHERE po.customer_id = :customer_id AND po.`remove` = 0
                ORDER BY po.date_created DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['customer_id' => $customer_id]);
        return $stmt->fetchAll();
    }

    public function getAllActivePOs() {
        $sql = "SELECT po.po_id, po.po_number, po.customer_po_number, c.customer_name
                FROM purchase_orders po
                JOIN customers c ON c.customer_id = po.customer_id
                WHERE po.`remove` = 0
                AND po.manually_closed = 0
                AND po.delivered_quantity < po.total_quantity
                AND EXISTS (SELECT 1 FROM purchase_order_items ai
                            WHERE ai.po_id = po.po_id
                            AND ai.manually_closed = 0
                            AND ai.delivered_quantity < ai.quantity)
                ORDER BY po.date_created DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function createBackload($data) {
        $conn = self::getConnection();
        $conn->beginTransaction();
        try {
            $conn->prepare("INSERT INTO backloads (delivery_id, po_id, poi_id, lot_id, lot_number, quantity, `cases`, reason, backloaded_by, backload_date)
                VALUES (:delivery_id, :po_id, :poi_id, :lot_id, :lot_number, :quantity, :cases, :reason, :backloaded_by, :backload_date)")
                ->execute([
                    'delivery_id' => $data['delivery_id'],
                    'po_id' => $data['po_id'],
                    'poi_id' => $data['poi_id'],
                    'lot_id' => $data['lot_id'],
                    'lot_number' => $data['lot_number'] ?? '',
                    'quantity' => $data['quantity'],
                    'cases' => $data['cases'] ?? null,
                    'reason' => $data['reason'] ?? '',
                    'backloaded_by' => $data['backloaded_by'],
                    'backload_date' => $data['backload_date'] ?? date('Y-m-d')
                ]);

            $backloadId = $conn->lastInsertId();

            $poiId = $data['poi_id'];

            $delStmt = $conn->prepare("SELECT lot_items FROM deliveries WHERE po_id = :po_id AND `remove` = 0 AND lot_items IS NOT NULL");
            $delStmt->execute(['po_id' => $data['po_id']]);
            $totalDelivered = 0;
            while ($delRow = $delStmt->fetch()) {
                $items = json_decode($delRow['lot_items'], true);
                if (!is_array($items)) continue;
                foreach ($items as $li) {
                    if (intval($li['poi_id'] ?? 0) === intval($poiId)) {
                        $totalDelivered += intval($li['qty'] ?? 0);
                    }
                }
            }

            $backStmt = $conn->prepare("SELECT COALESCE(SUM(quantity), 0) FROM backloads WHERE poi_id = :poi_id AND `remove` = 0");
            $backStmt->execute(['poi_id' => $poiId]);
            $totalBackloaded = intval($backStmt->fetchColumn());

            $newDeliveredQty = max(0, $totalDelivered - $totalBackloaded);
            $conn->prepare("UPDATE purchase_order_items SET delivered_quantity = :qty WHERE poi_id = :poi_id")
                ->execute(['qty' => $newDeliveredQty, 'poi_id' => $poiId]);

            $conn->prepare("UPDATE purchase_orders SET delivered_quantity = (
                SELECT COALESCE(SUM(delivered_quantity), 0) FROM purchase_order_items WHERE po_id = :po_id
            ) WHERE po_id = :po_id2")
                ->execute(['po_id' => $data['po_id'], 'po_id2' => $data['po_id']]);

            $this->recalculatePODeliveryStatus($data['po_id']);

            $conn->commit();
            return $backloadId;
        } catch (\Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function getBackloads($filters = []) {
        $sql = "SELECT b.*, d.dr_number, po.customer_po_number, c.customer_name,
                       i.item_code, i.item_description, u.full_name as backloaded_by_name
                FROM backloads b
                INNER JOIN deliveries d ON b.delivery_id = d.delivery_id
                INNER JOIN purchase_orders po ON b.po_id = po.po_id
                INNER JOIN customers c ON po.customer_id = c.customer_id
                INNER JOIN purchase_order_items poi ON b.poi_id = poi.poi_id
                INNER JOIN items i ON poi.item_id = i.item_id
                INNER JOIN users u ON b.backloaded_by = u.user_id
                WHERE b.`remove` = 0";
        $params = [];

        if (!empty($filters['search'])) {
            $sql .= " AND (po.customer_po_number LIKE :search OR d.dr_number LIKE :search2)";
            $params['search'] = '%' . $filters['search'] . '%';
            $params['search2'] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['customer_id'])) {
            $sql .= " AND po.customer_id = :customer_id";
            $params['customer_id'] = $filters['customer_id'];
        }

        $sql .= " ORDER BY b.date_created DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function getBackloadsByDeliveryId($delivery_id) {
        $sql = "SELECT b.*, i.item_code, i.item_description, u.full_name as backloaded_by_name
                FROM backloads b
                INNER JOIN purchase_order_items poi ON b.poi_id = poi.poi_id
                INNER JOIN items i ON poi.item_id = i.item_id
                INNER JOIN users u ON b.backloaded_by = u.user_id
                WHERE b.delivery_id = :delivery_id AND b.`remove` = 0
                ORDER BY b.date_created DESC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['delivery_id' => $delivery_id]);
        return $stmt->fetchAll();
    }

    public function getDeliveryLotsForBackload($delivery_id) {
        $sql = "SELECT d.lot_items, d.delivery_id, d.po_id
                FROM deliveries d
                WHERE d.delivery_id = :delivery_id AND d.`remove` = 0 AND d.lot_items IS NOT NULL";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['delivery_id' => $delivery_id]);
        $delivery = $stmt->fetch();
        if (!$delivery) return [];

        $lotItems = json_decode($delivery['lot_items'], true);
        if (!is_array($lotItems)) return [];

        $result = [];
        foreach ($lotItems as $li) {
            $lotId = $li['lot_id'] ?? 0;
            $poiId = $li['poi_id'] ?? 0;
            $deliveredQty = intval($li['qty'] ?? 0);

            $backloadedStmt = self::getConnection()->prepare(
                "SELECT COALESCE(SUM(b.quantity), 0) as total_backloaded
                 FROM backloads b
                 WHERE b.delivery_id = :delivery_id AND b.lot_id = :lot_id AND b.`remove` = 0"
            );
            $backloadedStmt->execute(['delivery_id' => $delivery_id, 'lot_id' => $lotId]);
            $backloaded = intval($backloadedStmt->fetchColumn());

            $available = $deliveredQty - $backloaded;

            if ($available > 0) {
                $result[] = [
                    'lot_id' => $lotId,
                    'poi_id' => $poiId,
                    'lot_number' => $li['lot_number'] ?? '',
                    'item_code' => $li['item_code'] ?? '',
                    'item_description' => $li['item_description'] ?? '',
                    'uom_conversion' => intval($li['actual_uom_conversion'] ?? $li['uom_conversion'] ?? 0),
                    'item_uom' => $li['item_uom'] ?? 'PCS',
                    'delivered_qty' => $deliveredQty,
                    'already_backloaded' => $backloaded,
                    'available_to_backload' => $available
                ];
            }
        }
        return $result;
    }

    // ==================== INDEPENDENT FG PRODUCTION ====================

    public function createIndependentLot($data) {
        $sql = "INSERT INTO production_lots (po_id, poi_id, item_id, lot_number, quantity_produced, pcs_per_case, lot_date, created_by)
                VALUES (NULL, NULL, :item_id, :lot_number, :quantity_produced, :pcs_per_case, :lot_date, :created_by)";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute([
            'item_id' => $data['item_id'] ?? null,
            'lot_number' => $data['lot_number'],
            'quantity_produced' => $data['quantity_produced'] ?? 0,
            'pcs_per_case' => $data['pcs_per_case'] ?? null,
            'lot_date' => $data['lot_date'] ?? date('Y-m-d'),
            'created_by' => $data['created_by'] ?? null
        ]);
        return self::getConnection()->lastInsertId();
    }

    public function getLotByItemAndLotNumber($item_id, $lot_number) {
        $sql = "SELECT lot_id, quantity_produced, pcs_per_case FROM production_lots
                WHERE item_id = :item_id AND lot_number = :lot_number AND `is_removed` = 0
                LIMIT 1";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['item_id' => $item_id, 'lot_number' => $lot_number]);
        return $stmt->fetch() ?: null;
    }

    public function undoProductionHistory($historyIds, $userId = null) {
        $conn = self::getConnection();
        $conn->beginTransaction();
        try {
            $ids = array_map('intval', $historyIds);
            if (empty($ids)) {
                $conn->rollBack();
                return false;
            }
            $placeholders = implode(',', array_fill(0, count($ids), '?'));

                $userCondition = $userId !== null ? ' AND user_id = ?' : '';
                $queryParams = $ids;
                if ($userId !== null) {
                $queryParams[] = $userId;
                }
                $stmt = $conn->prepare("SELECT history_id, item_id, lot_number, added_quantity, date_created
                    FROM production_history
                    WHERE history_id IN ($placeholders) AND is_removed = 0
                    AND date_created >= NOW() - INTERVAL 5 MINUTE$userCondition");
                $stmt->execute($queryParams);
            $rows = $stmt->fetchAll();
            if (empty($rows)) {
                $conn->rollBack();
                return false;
            }

            $validIds = array_column($rows, 'history_id');
            $validPlaceholders = implode(',', array_fill(0, count($validIds), '?'));
            $conn->prepare("UPDATE production_history SET is_removed = 1 WHERE history_id IN ($validPlaceholders)")
                ->execute($validIds);

            $lotDeductions = [];
            foreach ($rows as $row) {
                $key = $row['item_id'] . '_' . $row['lot_number'];
                if (!isset($lotDeductions[$key])) {
                    $lotDeductions[$key] = [
                        'item_id' => $row['item_id'],
                        'lot_number' => $row['lot_number'],
                        'total_deducted' => 0,
                    ];
                }
                $lotDeductions[$key]['total_deducted'] += intval($row['added_quantity']);
            }

            foreach ($lotDeductions as $deduction) {
                $conn->prepare("UPDATE production_lots SET quantity_produced = GREATEST(0, quantity_produced - :deducted)
                        WHERE item_id = :item_id AND lot_number = :lot_number AND is_removed = 0")
                    ->execute([
                        'deducted' => $deduction['total_deducted'],
                        'item_id' => $deduction['item_id'],
                        'lot_number' => $deduction['lot_number'],
                    ]);
                // Guard: re-sync the group from history so quantities can never drift
                $this->reconcileLotGroup($deduction['item_id'], $deduction['lot_number'], $conn);
            }

            $conn->commit();
            return true;
        } catch (\Exception $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    public function upsertItemLot($data) {
        $conn = self::getConnection();
        $item_id = $data['item_id'];
        $lot_number = $data['lot_number'];
        $added_quantity = intval($data['quantity_produced'] ?? 0);
        $pcs_per_case = $data['pcs_per_case'] ?? null;

        $sql = "SELECT lot_id, quantity_produced, pcs_per_case FROM production_lots
                WHERE item_id = :item_id AND lot_number = :lot_number AND `is_removed` = 0
                FOR UPDATE";
        $stmt = $conn->prepare($sql);
        $stmt->execute(['item_id' => $item_id, 'lot_number' => $lot_number]);
        $existing = $stmt->fetch();

        if ($existing) {
            $existingPcs = $existing['pcs_per_case'] !== null ? intval($existing['pcs_per_case']) : null;
            $newPcs = $pcs_per_case !== null ? intval($pcs_per_case) : null;
            if ($existingPcs === $newPcs) {
                $newQty = intval($existing['quantity_produced']) + $added_quantity;
                $upd = $conn->prepare("UPDATE production_lots SET quantity_produced = :qty WHERE lot_id = :lot_id");
                $upd->execute(['qty' => $newQty, 'lot_id' => $existing['lot_id']]);
                return $existing['lot_id'];
            } else {
                return $this->createIndependentLot([
                    'item_id' => $item_id,
                    'lot_number' => $lot_number,
                    'quantity_produced' => $added_quantity,
                    'pcs_per_case' => $pcs_per_case,
                    'created_by' => $data['created_by'] ?? null
                ]);
            }
        } else {
            return $this->createIndependentLot([
                'item_id' => $item_id,
                'lot_number' => $lot_number,
                'quantity_produced' => $added_quantity,
                'pcs_per_case' => $pcs_per_case,
                'created_by' => $data['created_by'] ?? null
            ]);
        }
    }

    public function getAllAvailableItemsForDelivery($po_id = null) {
        $conn = self::getConnection();
        $selectedPoId = $po_id !== null && $po_id !== '' ? intval($po_id) : null;

        $selectedPoMatch = $selectedPoId === null
            ? '1'
            : '(EXISTS (
                    SELECT 1 FROM purchase_order_items selected_poi
                    WHERE selected_poi.po_id = ?
                    AND selected_poi.item_id = COALESCE(i2.item_id, i.item_id)
                    AND selected_poi.manually_closed = 0
                    AND selected_poi.delivered_quantity < selected_poi.quantity
                ))';
        $sql = "SELECT COALESCE(i2.item_id, i.item_id) as item_id,
                COALESCE(i2.item_code, i.item_code) as item_code,
                COALESCE(i2.item_description, i.item_description) as item_description,
                COALESCE(i2.item_uom, i.item_uom) as item_uom,
                COALESCE(i2.uom_conversion, i.uom_conversion) as uom_conversion,
                l.lot_id, l.lot_number, l.quantity_produced, l.pcs_per_case, l.lot_date, l.po_id, l.date_created,
                po.po_number, po.customer_po_number,
                CASE WHEN $selectedPoMatch THEN 1 ELSE 0 END AS in_selected_po
                FROM production_lots l
                LEFT JOIN items i ON l.item_id = i.item_id
                LEFT JOIN purchase_order_items poi ON l.poi_id = poi.poi_id
                LEFT JOIN items i2 ON poi.item_id = i2.item_id
                LEFT JOIN purchase_orders po ON l.po_id = po.po_id
                WHERE l.`is_removed` = 0
                AND (i.`remove` = 0 OR i2.`remove` = 0)
                AND COALESCE(i2.item_id, i.item_id) IS NOT NULL
                AND EXISTS (SELECT 1 FROM purchase_order_items open_poi
                            JOIN purchase_orders open_po ON open_po.po_id = open_poi.po_id
                            WHERE open_poi.item_id = COALESCE(i2.item_id, i.item_id)
                            AND open_po.`remove` = 0
                            AND open_po.manually_closed = 0
                            AND open_po.delivered_quantity < open_po.total_quantity
                            AND open_poi.manually_closed = 0
                            AND open_poi.delivered_quantity < open_poi.quantity)";

        $params = $selectedPoId === null ? [] : [$selectedPoId];

        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        $lots = $stmt->fetchAll();
        if (empty($lots) && $selectedPoId === null) return [];

        $deliveredStmt = $conn->prepare("SELECT lot_items FROM deliveries 
                WHERE lot_items IS NOT NULL AND `remove` = 0
                ORDER BY delivery_date ASC, delivery_id ASC");
        $deliveredStmt->execute();
        // Delivered is keyed by (item_code, lot_number) — the immutable identity of a lot —
        // not by internal lot_id, so availability can never be inflated by lot_id drift
        $jsonDelivered = [];
        while ($r = $deliveredStmt->fetch()) {
            $items = json_decode($r['lot_items'], true);
            if (!is_array($items)) continue;
            foreach ($items as $li) {
                $k = ($li['item_code'] ?? '') . '|' . ($li['lot_number'] ?? '');
                $jsonDelivered[$k] = ($jsonDelivered[$k] ?? 0) + intval($li['qty'] ?? 0);
            }
        }

        $jsonBackloaded = [];
        $blStmt = $conn->prepare("SELECT lot_id, quantity FROM backloads WHERE `remove` = 0");
        $blStmt->execute();
        while ($bl = $blStmt->fetch()) {
            $lid = intval($bl['lot_id']);
            $jsonBackloaded[$lid] = ($jsonBackloaded[$lid] ?? 0) + intval($bl['quantity']);
        }

        $grouped = [];
        // First pass: aggregate produced per (item, lot_number) group
        $groupProduced = [];
        $groupBackload = [];
        foreach ($lots as $lot) {
            $iid = $lot['item_id'];
            $ln = $lot['lot_number'];
            $gk = $iid . '|' . $ln;
            if (!isset($groupProduced[$gk])) {
                $groupProduced[$gk] = 0;
                $groupBackload[$gk] = 0;
            }
            $groupProduced[$gk] += intval($lot['quantity_produced']);
            $groupBackload[$gk] += $jsonBackloaded[intval($lot['lot_id'])] ?? 0;
        }
        foreach ($lots as $lot) {
            $iid = $lot['item_id'];
            $ln = $lot['lot_number'];
            $gk = $iid . '|' . $ln;
            if (!isset($grouped[$iid])) {
                $grouped[$iid] = [
                    'item_id' => $iid,
                    'item_code' => $lot['item_code'],
                    'item_description' => $lot['item_description'],
                    'item_uom' => $lot['item_uom'] ?? 'PCS',
                    'uom_conversion' => $lot['uom_conversion'] ?? null,
                    'lots' => [],
                ];
            }

            $deliveredKey = ($lot['item_code'] ?? '') . '|' . $ln;
            $available = max(0, $groupProduced[$gk] - ($jsonDelivered[$deliveredKey] ?? 0) + $groupBackload[$gk]);
            if ($available <= 0) continue;

            $key = $iid . '_' . $ln;
            if (!isset($grouped[$iid]['lots'][$key])) {
                $grouped[$iid]['lots'][$key] = [
                    'lot_id' => $lot['lot_id'],
                    'lot_ids' => [$lot['lot_id']],
                    'lot_number' => $ln,
                    'available_quantity' => $available,
                    'po_id' => $lot['po_id'] ? intval($lot['po_id']) : null,
                    'po_number' => $lot['customer_po_number'] ?: $lot['po_number'] ?? null,
                    'pcs_per_case' => $lot['pcs_per_case'],
                    'lot_date' => $lot['lot_date'],
                    'date_created' => $lot['date_created'],
                    'uom_conversion' => $lot['uom_conversion'] ?? null,
                    'in_selected_po' => (int)($lot['in_selected_po'] ?? 1),
                    'sub_lots' => [['lot_id' => $lot['lot_id'], 'available' => $available]],
                ];
            } else {
                $gl = &$grouped[$iid]['lots'][$key];
                $gl['lot_ids'][] = $lot['lot_id'];
                $gl['available_quantity'] = $available;
                // Lot stays selectable when ANY of its stock rows belongs to the selected PO
                $gl['in_selected_po'] = (int)(($gl['in_selected_po'] ?? 0) || (int)($lot['in_selected_po'] ?? 0));
                $gl['sub_lots'][] = ['lot_id' => $lot['lot_id'], 'available' => $available];
            }
        }

        // When a PO is selected, only its open items are visible (closed items
        // of that PO are hidden), and every open item is listed even if it
        // currently has no available stock.
        if ($selectedPoId !== null) {
            $openStmt = $conn->prepare("SELECT poi.item_id, i.item_code, i.item_description, i.item_uom, i.uom_conversion
                    FROM purchase_order_items poi
                    JOIN items i ON i.item_id = poi.item_id
                    WHERE poi.po_id = ? AND poi.manually_closed = 0 AND poi.delivered_quantity < poi.quantity AND i.remove = 0");
            $openStmt->execute([$selectedPoId]);
            $openItemIds = [];
            while ($oi = $openStmt->fetch()) {
                $iid = intval($oi['item_id']);
                $openItemIds[$iid] = true;
                if (!isset($grouped[$iid])) {
                    $grouped[$iid] = [
                        'item_id' => $iid,
                        'item_code' => $oi['item_code'],
                        'item_description' => $oi['item_description'],
                        'item_uom' => $oi['item_uom'] ?? 'PCS',
                        'uom_conversion' => $oi['uom_conversion'] ? intval($oi['uom_conversion']) : null,
                        'lots' => [],
                    ];
                }
            }
            $grouped = array_filter($grouped, function($gi) use ($openItemIds) {
                return isset($openItemIds[intval($gi['item_id'])]);
            });
        }

        $result = array_values($grouped);
        foreach ($result as &$item) {
            $item['lots'] = array_values($item['lots']);
            usort($item['lots'], function($a, $b) {
                return strtotime($a['date_created']) - strtotime($b['date_created']);
            });
        }
        unset($item);

        if ($selectedPoId !== null) {
            $poiStmt = $conn->prepare("SELECT poi.item_id, poi.quantity, poi.delivered_quantity, i.uom_conversion,
                                              po.manually_closed AS po_manually_closed
                    FROM purchase_order_items poi
                    JOIN items i ON poi.item_id = i.item_id
                    JOIN purchase_orders po ON poi.po_id = po.po_id
                    WHERE poi.po_id = ?");
            $poiStmt->execute([$selectedPoId]);
            $poiFulfillment = [];
            while ($row = $poiStmt->fetch()) {
                $poiFulfillment[intval($row['item_id'])] = [
                    'quantity' => intval($row['quantity']),
                    'delivered_quantity' => intval($row['delivered_quantity']),
                    'uom_conversion' => $row['uom_conversion'] ? intval($row['uom_conversion']) : null,
                    'po_manually_closed' => intval($row['po_manually_closed']),
                ];
            }

            // A PO item is visible only while it is open in the selected PO
            // (not manually closed and not fully delivered). Open items are
            // always listed — even if they currently have no available stock —
            // so the user sees what the PO needs instead of an empty box.

            foreach ($result as &$item) {
                $iid = intval($item['item_id']);
                if (isset($poiFulfillment[$iid])) {
                    $item['po_quantity'] = $poiFulfillment[$iid]['quantity'];
                    $item['po_delivered'] = $poiFulfillment[$iid]['delivered_quantity'];
                    $item['po_uom_conversion'] = $poiFulfillment[$iid]['uom_conversion'];
                    $item['po_manually_closed'] = $poiFulfillment[$iid]['po_manually_closed'];
                }
            }
            unset($item);
        }

        usort($result, function($a, $b) { return strcmp($a['item_code'], $b['item_code']); });
        return $result;
    }

    public function getPOsContainingItem($item_id) {
        $sql = "SELECT po.po_id, po.customer_po_number, po.customer_po_date, po.production_type,
                       c.customer_name, poi.poi_id, poi.quantity, poi.produced_quantity, poi.delivered_quantity
                FROM purchase_order_items poi
                JOIN purchase_orders po ON poi.po_id = po.po_id
                JOIN customers c ON po.customer_id = c.customer_id
                WHERE poi.item_id = :item_id AND po.`remove` = 0 AND poi.`remove` = 0
                AND po.status != 'rejected'
                ORDER BY po.customer_po_number ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['item_id' => $item_id]);
        return $stmt->fetchAll();
    }

    public function recalculateProducedQuantityFromDelivery($poiId, $conn = null) {
        $ownsConn = false;
        if (!$conn) {
            $conn = self::getConnection();
            $ownsConn = true;
        }

        $prodStmt = $conn->prepare("SELECT COALESCE(SUM(quantity_produced), 0) FROM production_lots WHERE poi_id = :poi_id AND is_removed = 0");
        $prodStmt->execute(['poi_id' => $poiId]);
        $produced = intval($prodStmt->fetchColumn());

        $conn->prepare("UPDATE purchase_order_items SET produced_quantity = :produced WHERE poi_id = :poi_id")
            ->execute(['produced' => $produced, 'poi_id' => $poiId]);

        $poStmt = $conn->prepare("SELECT po_id FROM purchase_order_items WHERE poi_id = :poi_id");
        $poStmt->execute(['poi_id' => $poiId]);
        $poId = $poStmt->fetchColumn();

        if ($poId) {
            $conn->prepare("UPDATE purchase_orders SET produced_quantity = (
                SELECT COALESCE(SUM(produced_quantity), 0) FROM purchase_order_items WHERE po_id = :po_id
            ) WHERE po_id = :po_id2")
                ->execute(['po_id' => $poId, 'po_id2' => $poId]);
        }

        return $produced;
    }

    // ==================== LOT RECONCILIATION (invariant guard) ====================

    /**
     * Re-syncs one (item_id, lot_number) group so it can never drift from production
     * history (the source of truth). Called after every mutation that touches lot
     * quantities: production edit, hard delete, undo, and new production entries.
     *
     * Guarantees:
     *  - exactly one holder row carries the group total (no quantity multiplication)
     *  - duplicates referenced by deliveries/backloads are kept active with qty 0
     *  - unreferenced duplicates are removed
     *  - runs with row locks (FOR UPDATE) so concurrent saves cannot double-write
     */
    public function reconcileLotGroup($item_id, $lot_number, $conn = null) {
        $owns = false;
        if (!$conn) {
            $conn = self::getConnection();
            $owns = true;
            $conn->beginTransaction();
        }
        try {
            $item_id = (int)$item_id;
            if (!$item_id || $lot_number === null || trim($lot_number) === '') {
                if ($owns) $conn->commit();
                return;
            }

            // Source of truth
            $histStmt = $conn->prepare("SELECT COALESCE(SUM(added_quantity), 0) FROM production_history
                WHERE `is_removed` = 0 AND item_id = :item_id AND lot_number = :lot_number");
            $histStmt->execute(['item_id' => $item_id, 'lot_number' => $lot_number]);
            $total = (int)$histStmt->fetchColumn();

            // Lock the group rows
            $rowsStmt = $conn->prepare("SELECT lot_id, quantity_produced FROM production_lots
                WHERE lot_number = :lot_number AND `is_removed` = 0
                AND (item_id = :item_id OR poi_id IN (SELECT poi_id FROM purchase_order_items WHERE item_id = :item_id2))
                ORDER BY date_created DESC, lot_id DESC
                FOR UPDATE");
            $rowsStmt->execute(['lot_number' => $lot_number, 'item_id' => $item_id, 'item_id2' => $item_id]);
            $rows = $rowsStmt->fetchAll();

            if (empty($rows)) {
                if ($owns) $conn->commit();
                return;
            }

            // Already consistent
            $currentTotal = array_sum(array_map(fn($r) => (int)$r['quantity_produced'], $rows));
            if (count($rows) === 1 && $currentTotal === $total) {
                if ($owns) $conn->commit();
                return;
            }

            // Holder: prefer a row referenced by deliveries/backloads, else the newest
            $holder = null;
            foreach ($rows as $row) {
                $lid = (int)$row['lot_id'];
                $refStmt = $conn->prepare("SELECT
                    (SELECT COUNT(*) FROM deliveries WHERE lot_id = :l1 AND `remove` = 0) +
                    (SELECT COUNT(*) FROM backloads WHERE lot_id = :l2 AND `remove` = 0) +
                    (SELECT COUNT(*) FROM deliveries WHERE lot_items LIKE CONCAT('%\"lot_id\":', :l3, '\"') AND `remove` = 0) AS refs");
                $refStmt->execute(['l1' => $lid, 'l2' => $lid, 'l3' => $lid]);
                if ((int)$refStmt->fetchColumn() > 0) { $holder = $row; break; }
            }
            if ($holder === null) $holder = $rows[0];

            $conn->prepare("UPDATE production_lots SET quantity_produced = :qty WHERE lot_id = :lot_id")
                ->execute(['qty' => $total, 'lot_id' => $holder['lot_id']]);

            foreach ($rows as $row) {
                if ((int)$row['lot_id'] === (int)$holder['lot_id']) continue;
                $lid = (int)$row['lot_id'];
                $refStmt = $conn->prepare("SELECT
                    (SELECT COUNT(*) FROM deliveries WHERE lot_id = :l1 AND `remove` = 0) +
                    (SELECT COUNT(*) FROM backloads WHERE lot_id = :l2 AND `remove` = 0) +
                    (SELECT COUNT(*) FROM deliveries WHERE lot_items LIKE CONCAT('%\"lot_id\":', :l3, '\"') AND `remove` = 0) AS refs");
                $refStmt->execute(['l1' => $lid, 'l2' => $lid, 'l3' => $lid]);
                if ((int)$refStmt->fetchColumn() === 0) {
                    $conn->prepare("DELETE FROM production_lots WHERE lot_id = :lot_id")
                        ->execute(['lot_id' => $lid]);
                } else {
                    $conn->prepare("UPDATE production_lots SET quantity_produced = 0 WHERE lot_id = :lot_id")
                        ->execute(['lot_id' => $lid]);
                }
            }

            if ($owns) $conn->commit();
        } catch (\Exception $e) {
            if ($owns && $conn->inTransaction()) $conn->rollBack();
            throw $e;
        }
    }

    // ==================== FG INVENTORY ====================

    // Consolidated available lots for a single item (used by the Admin DR edit modal).
    // Availability excludes the delivery being edited so the current lot can be re-picked.
    public function getLotChoicesForDeliveryEdit($item_id, $delivery_id = null) {
        $conn = self::getConnection();
        $sql = "SELECT pl.lot_id, pl.lot_number, pl.pcs_per_case, pl.quantity_produced, pl.lot_date,
                       COALESCE(i2.item_id, i.item_id) as item_id,
                       COALESCE(i2.item_code, i.item_code) as item_code,
                       COALESCE(i2.item_description, i.item_description) as item_description,
                       i.uom_conversion
                FROM production_lots pl
                LEFT JOIN purchase_order_items poi ON pl.poi_id = poi.poi_id
                LEFT JOIN items i ON pl.item_id = i.item_id
                LEFT JOIN items i2 ON poi.item_id = i2.item_id
                WHERE pl.`is_removed` = 0 AND COALESCE(i2.item_id, i.item_id) = :item_id";
        $stmt = $conn->prepare($sql);
        $stmt->execute(['item_id' => $item_id]);
        $rows = $stmt->fetchAll();
        if (empty($rows)) return [];

        $groups = [];
        foreach ($rows as $row) {
            $key = $row['lot_number'];
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'lot_id' => intval($row['lot_id']),
                    'lot_ids' => [intval($row['lot_id'])],
                    'item_id' => intval($row['item_id']),
                    'item_code' => $row['item_code'],
                    'item_description' => $row['item_description'],
                    'lot_number' => $row['lot_number'],
                    'pcs_per_case' => $row['pcs_per_case'] !== null ? intval($row['pcs_per_case']) : null,
                    'uom_conversion' => $row['uom_conversion'] !== null ? intval($row['uom_conversion']) : null,
                    'quantity_produced' => 0,
                    'lot_date' => $row['lot_date'],
                ];
            }
            $groups[$key]['quantity_produced'] += intval($row['quantity_produced']);
            $groups[$key]['lot_ids'][] = intval($row['lot_id']);
            if ($row['lot_date'] && ($groups[$key]['lot_date'] === null || strtotime($row['lot_date']) < strtotime($groups[$key]['lot_date']))) {
                $groups[$key]['lot_date'] = $row['lot_date'];
            }
        }

        // Consumption from OTHER deliveries keyed by (item_code, lot_number) — the
        // immutable lot identity — so delivered counting cannot drift from lot_id churn
        $deliveredStmt = $conn->prepare("SELECT lot_items FROM deliveries WHERE `remove` = 0 AND delivery_id != :delivery_id AND lot_items IS NOT NULL");
        $deliveredStmt->execute(['delivery_id' => $delivery_id ?: 0]);
        $consumed = [];
        while ($r = $deliveredStmt->fetch()) {
            $items = json_decode($r['lot_items'], true);
            if (!is_array($items)) continue;
            foreach ($items as $li) {
                $k = ($li['item_code'] ?? '') . '|' . ($li['lot_number'] ?? '');
                $consumed[$k] = ($consumed[$k] ?? 0) + intval($li['qty'] ?? 0);
            }
        }

        $blStmt = $conn->prepare("SELECT lot_id, SUM(quantity) q FROM backloads WHERE `remove` = 0 GROUP BY lot_id");
        $blStmt->execute();
        $backloaded = [];
        while ($b = $blStmt->fetch()) $backloaded[intval($b['lot_id'])] = intval($b['q']);

        $result = [];
        foreach ($groups as $key => &$group) {
            $consumedKey = ($group['item_code'] ?? '') . '|' . $group['lot_number'];
            $consumedQty = $consumed[$consumedKey] ?? 0;
            $backQty = 0;
            foreach ($group['lot_ids'] as $lid) $backQty += $backloaded[$lid] ?? 0;
            $group['quantity_delivered'] = $consumedQty;
            $group['available_quantity'] = max(0, $group['quantity_produced'] - $consumedQty + $backQty);
            $result[] = $group;
        }
        unset($group);

        usort($result, function($a, $b) {
            $d = strtotime($b['lot_date'] ?? '') <=> strtotime($a['lot_date'] ?? '');
            return $d !== 0 ? $d : strcmp($a['lot_number'], $b['lot_number']);
        });
        return $result;
    }

    public function getFGInventory($filters = []) {
        $conn = self::getConnection();

        $sql = "SELECT 
                    i.item_id, i.item_code, i.item_description, i.item_uom, i.uom_conversion,
                    COALESCE(SUM(pl.quantity_produced), 0) as total_produced,
                    COUNT(pl.lot_id) as total_lots,
                    MAX(pl.last_update) as last_updated
                FROM items i
                LEFT JOIN production_lots pl ON pl.item_id = i.item_id AND pl.is_removed = 0
                WHERE i.`remove` = 0 AND i.status = 1
                GROUP BY i.item_id, i.item_code, i.item_description, i.item_uom, i.uom_conversion
                HAVING total_produced > 0";

        $params = [];

        if (!empty($filters['search'])) {
            $like = '%' . $filters['search'] . '%';
            $sql .= " AND (i.item_code LIKE :search1 OR i.item_description LIKE :search2)";
            $params['search1'] = $like;
            $params['search2'] = $like;
        }

        $sql .= " ORDER BY MAX(pl.last_update) DESC, i.item_code ASC";

        $stmt = $conn->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        if (empty($rows)) return [];

        $itemIds = array_column($rows, 'item_id');
        $placeholders = implode(',', array_fill(0, count($itemIds), '?'));

        $lotStmt = $conn->prepare("SELECT lot_id, item_id, quantity_produced FROM production_lots WHERE item_id IN ($placeholders) AND is_removed = 0");
        $lotStmt->execute($itemIds);
        $allLotIds = [];
        while ($r = $lotStmt->fetch()) {
            $allLotIds[intval($r['lot_id'])] = ['item_id' => intval($r['item_id']), 'qty' => intval($r['quantity_produced'])];
        }

        $allDelivered = $this->getLotDeliveries();

        $backloadStmt = $conn->prepare("SELECT lot_id, SUM(quantity) as total_backloaded FROM backloads WHERE `remove` = 0 GROUP BY lot_id");
        $backloadStmt->execute();
        $allBackloaded = [];
        while ($bl = $backloadStmt->fetch()) {
            $allBackloaded[intval($bl['lot_id'])] = intval($bl['total_backloaded']);
        }

        $itemDelivered = [];
        $itemBackloaded = [];
        foreach ($allLotIds as $lid => $lotInfo) {
            $iid = $lotInfo['item_id'];
            $itemDelivered[$iid] = ($itemDelivered[$iid] ?? 0) + ($allDelivered[$lid] ?? 0);
            $itemBackloaded[$iid] = ($itemBackloaded[$iid] ?? 0) + ($allBackloaded[$lid] ?? 0);
        }

        foreach ($rows as &$row) {
            $iid = $row['item_id'];
            $delivered = $itemDelivered[$iid] ?? 0;
            $backloaded = $itemBackloaded[$iid] ?? 0;
            $row['total_delivered'] = $delivered;
            $row['available_stock'] = max(0, intval($row['total_produced']) - $delivered + $backloaded);
        }
        unset($row);

        return $rows;
    }

    public function getLotsByItemForInventory($item_id) {
        $conn = self::getConnection();

        $sql = "SELECT pl.lot_id, pl.lot_number, pl.pcs_per_case, pl.quantity_produced,
                       pl.lot_date, pl.created_by, pl.item_id, pl.date_created,
                       u.full_name as created_by_name
                FROM production_lots pl
                LEFT JOIN users u ON pl.created_by = u.user_id
                WHERE pl.item_id = :item_id AND pl.is_removed = 0
                ORDER BY pl.last_update DESC, pl.date_created DESC";
        $stmt = $conn->prepare($sql);
        $stmt->execute(['item_id' => $item_id]);
        $lots = $stmt->fetchAll();
        if (empty($lots)) return [];

        $allDelivered = $this->getLotDeliveries();

        $blStmt = $conn->prepare("SELECT lot_id, SUM(quantity) as total_backloaded FROM backloads WHERE `remove` = 0 GROUP BY lot_id");
        $blStmt->execute();
        $allBackloaded = [];
        while ($bl = $blStmt->fetch()) {
            $allBackloaded[intval($bl['lot_id'])] = intval($bl['total_backloaded']);
        }

        // Consolidate to one row per (lot_number, pcs_per_case): same lot with the same case
        // packing is a single entry; different packings (e.g. 24 pcs/cs) stay separate
        $perLotQty = [];
        foreach ($lots as $lot) {
            $key = $lot['lot_number'] . '|' . ($lot['pcs_per_case'] ?? 'NULL');
            if (!isset($perLotQty[$key])) $perLotQty[$key] = 0;
            $perLotQty[$key] += intval($lot['quantity_produced']);
        }

        $merged = [];
        foreach ($lots as $lot) {
            $key = $lot['lot_number'] . '|' . ($lot['pcs_per_case'] ?? 'NULL');
            if (isset($merged[$key])) {
                $g = &$merged[$key];
                $g['lot_ids'][] = intval($lot['lot_id']);
                if (strtotime($lot['lot_date'] ?? '') < strtotime($g['lot_date'] ?? '')) {
                    $g['lot_date'] = $lot['lot_date'];
                    $g['created_by'] = $lot['created_by'];
                    $g['created_by_name'] = $lot['created_by_name'];
                }
                continue;
            }
            $lot['lot_ids'] = [intval($lot['lot_id'])];
            $lot['quantity_produced'] = $perLotQty[$key];
            $merged[$key] = $lot;
        }
        unset($g);

        $result = array_values($merged);
        foreach ($result as &$lot) {
            $delivered = 0;
            $backloaded = 0;
            foreach ($lot['lot_ids'] as $lid) {
                $delivered += $allDelivered[$lid] ?? 0;
                $backloaded += $allBackloaded[$lid] ?? 0;
            }
            $lot['quantity_delivered'] = $delivered;
            $lot['available_balance'] = max(0, intval($lot['quantity_produced']) - $delivered + $backloaded);
            // representative physical lot row for consuming deliveries
            $lot['lot_id'] = $lot['lot_ids'][0];
        }
        unset($lot);

        return $result;
    }

public function searchItems($query) {
        $sql = "SELECT i.item_id, i.item_code, i.item_description, i.item_uom, i.uom_conversion
                FROM items i
                WHERE i.`remove` = 0 AND i.status = 1
                AND (i.item_code LIKE :q1 OR i.item_description LIKE :q2)
                                AND i.item_id = (
                                        SELECT i2.item_id
                                        FROM items i2
                                        WHERE i2.item_code = i.item_code
                                            AND i2.`remove` = 0
                                            AND i2.status = 1
                                        ORDER BY (
                                                SELECT COUNT(*)
                                                FROM production_lots pl2
                                                WHERE pl2.item_id = i2.item_id AND pl2.is_removed = 0
                                        ) DESC, i2.item_id ASC
                                        LIMIT 1
                                )
                ORDER BY i.item_code ASC,
                    CASE WHEN EXISTS (
                        SELECT 1 FROM production_lots pl
                        WHERE pl.item_id = i.item_id AND pl.is_removed = 0
                    ) THEN 0 ELSE 1 END,
                    i.item_id ASC
                LIMIT 20";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['q1' => "%{$query}%", 'q2' => "%{$query}%"]);
        return $stmt->fetchAll();
    }
}