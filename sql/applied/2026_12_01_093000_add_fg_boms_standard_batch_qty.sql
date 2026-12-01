-- Migration: add fg_boms.standard_batch_qty
-- Standard batch quantity for a BOM. The warehouse MRP Sheet offers
-- "Standard Qty" (uses this value as the target) or "Custom Qty"
-- (user-entered target). NULL = no standard set yet.
ALTER TABLE `fg_boms`
  ADD COLUMN `standard_batch_qty` DECIMAL(15,4) DEFAULT NULL AFTER `batch_unit_divisor`;
