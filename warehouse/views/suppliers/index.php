<?php
/**
 * Supplier Management — warehouse module entry.
 * Single source of truth for the view lives in the admin module
 * (admin/views/suppliers/index.php, parameterized by $supController);
 * rendered here so whse_procurement gets the warehouse layout/sidebar.
 * Precedent: admin/views/mrpApproval/index.php requires the warehouse view.
 */
require BASE_PATH . 'admin/views/suppliers/index.php';
