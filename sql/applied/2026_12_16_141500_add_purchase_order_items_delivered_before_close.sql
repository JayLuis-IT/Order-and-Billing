ALTER TABLE `purchase_order_items`
  ADD COLUMN IF NOT EXISTS `delivered_before_close` int(11) DEFAULT NULL
  AFTER `delivered_quantity`;
