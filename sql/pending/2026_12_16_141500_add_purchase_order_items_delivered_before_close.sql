-- Migration: purchase_order_items.delivered_before_close
-- Part of the manual close/reopen PO feature (close_po.sql adds the flags;
-- this column stashes delivered_quantity while an item is closed and restores
-- it on reopen — written by WarehouseModel close/reopen queries).
-- Upstream shipped the code + schema entry but no migration; added here so
-- fresh databases get the column too.
ALTER TABLE `purchase_order_items`
  ADD COLUMN IF NOT EXISTS `delivered_before_close` int(11) DEFAULT NULL
  AFTER `delivered_quantity`;
