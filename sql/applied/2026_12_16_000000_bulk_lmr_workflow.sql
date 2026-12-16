CREATE TABLE IF NOT EXISTS `bom_lot_serials` (
  `bom_code` varchar(50) NOT NULL,
  `mmdd` char(4) NOT NULL,
  `last_serial` smallint(6) NOT NULL DEFAULT 0,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`bom_code`, `mmdd`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `lmr_orders`
  ADD COLUMN `bom_type` varchar(10) NOT NULL DEFAULT 'FG' AFTER `qty_ordered`;

CREATE TABLE IF NOT EXISTS `lmr_bulk_lots` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `lmr_id` int(11) NOT NULL,
  `bom_code` varchar(50) DEFAULT NULL,
  `item_id` int(11) DEFAULT NULL,
  `lot_number` varchar(100) NOT NULL,
  `qty_requested` decimal(15,4) NOT NULL DEFAULT 0.0000,
  `qty_actual` decimal(15,4) DEFAULT NULL,
  `uom` varchar(50) DEFAULT NULL,
  `qc_status` enum('pending_qc','approved','rejected') NOT NULL DEFAULT 'pending_qc',
  `qc_user_id` int(11) DEFAULT NULL,
  `qc_remarks` text DEFAULT NULL,
  `approved_at` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bulk_lot_lmr` (`lmr_id`),
  KEY `idx_bulk_lot_status` (`qc_status`),
  CONSTRAINT `fk_bulk_lot_lmr` FOREIGN KEY (`lmr_id`) REFERENCES `lmr_orders` (`lmr_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
