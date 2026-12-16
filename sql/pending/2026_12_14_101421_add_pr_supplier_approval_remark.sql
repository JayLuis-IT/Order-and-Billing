-- Migration: purchase_request_suppliers.approval_remark
-- Per-supplier remark entered by the System Admin when approving suppliers
-- on a Purchase Request (multi-select approval). Shown on the printed PRF
-- next to the approved supplier.
ALTER TABLE `purchase_request_suppliers`
  ADD COLUMN IF NOT EXISTS `approval_remark` varchar(500) DEFAULT NULL AFTER `is_approved`;
