<?php
namespace App\Controllers;

use App\Models\CustomerModel;
use App\Models\ItemModel;
use App\Models\WarehouseModel;
use App\Helpers\Pagination;
use App\Helpers\CsvExport;
use App\Helpers\XlsxExport;
use App\Models\AuditModel;
use App\Helpers\NotificationHelper;

class AdminController {
    private $customerModel;
    private $itemModel;
    private $warehouseModel;

    public function __construct() {
        if (!isset($_SESSION['user_id'])) {
            header('Location: ?controller=auth&action=login');
            exit;
        }
        $this->customerModel = new CustomerModel();
        $this->itemModel = new ItemModel();
        $this->warehouseModel = new WarehouseModel();
    }

    public function index() {
        $data['customers'] = $this->customerModel->getAll(false);
        $data['items'] = $this->itemModel->getAll(false);
        $allPOs = $this->warehouseModel->getPurchaseOrders();
        $data['allPOCount'] = count($allPOs);
        $data['purchase_orders'] = $this->warehouseModel->getActivePOsForDashboard(5);
        $poIds = array_column($data['purchase_orders'], 'po_id');
        $data['po_items_map'] = $this->warehouseModel->getPurchaseOrderItemsByPOIds($poIds);

        $data['deliveries'] = $this->warehouseModel->getDeliveries();
        $data['deliveryReportsCount'] = $this->warehouseModel->getDeliveryReportsCount();
        $data['reportsCount'] = $this->warehouseModel->getProductionReportsCount();
        $data['history'] = $this->warehouseModel->getProductionHistory();
        $data['page_title'] = 'Admin Dashboard';
        $this->render('dashboard', $data);
    }

    public function customers() {
        $search = $_GET['search'] ?? '';
        $filters = [];
        if ($search) $filters['search'] = $search;

        $hasFilters = ($search !== '');
        if ($hasFilters) {
            $allCustomers = $this->customerModel->getAllFiltered($filters);
            $data['customers'] = $allCustomers;
            $data['page'] = 1;
            $data['totalPages'] = 1;
            $data['total'] = count($allCustomers);
        } else {
            $allCustomers = $this->customerModel->getAll(false);
            $pagination = Pagination::paginate($allCustomers, 10);
            $data['customers'] = $pagination['items'];
            $data['page'] = $pagination['page'];
            $data['totalPages'] = $pagination['totalPages'];
            $data['total'] = $pagination['total'];
        }
        $data['search'] = $search;
        $data['deliveryReportsCount'] = $this->warehouseModel->getDeliveryReportsCount();
        $data['reportsCount'] = $this->warehouseModel->getProductionReportsCount();
        $data['page_title'] = 'Customer Management';
        $this->render('customers/index', $data);
    }

    public function customersExport() {
        $search = $_GET['search'] ?? '';
        $filters = [];
        if ($search) $filters['search'] = $search;
        $allCustomers = $this->customerModel->getAllFiltered($filters);

        $headers = ['Code', 'Name', 'Delivery Address', 'TIN', 'Terms'];
        $rows = [];
        foreach ($allCustomers as $c) {
            $terms = $c['customer_terms'] ?? '';
            $termsDisplay = $terms !== '' && $terms !== '0' ? $terms . (is_numeric($terms) ? ' days' : '') : '-';
            $rows[] = [
                $c['customer_code'],
                $c['customer_name'],
                $c['customer_address'] ?? '-',
                $c['customer_tin'] ?? '-',
                $termsDisplay
            ];
        }
        CsvExport::export('customers_' . date('Y-m-d') . '.csv', $headers, $rows);
    }

    public function customersPrint() {
        $search = $_GET['search'] ?? '';
        $filters = [];
        if ($search) $filters['search'] = $search;
        $allCustomers = $this->customerModel->getAllFiltered($filters);

        $data['customers'] = $allCustomers;
        $data['search'] = $search;
        $data['total'] = count($allCustomers);
        $data['pageTitle'] = 'Customer List';
        extract($data);
        include __DIR__ . "/../views/customers/print.php";
        exit;
    }

    public function customerCreate() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                $result = $this->customerModel->create($_POST);
                if ($result) {
                    AuditModel::log($_SESSION['user_id'], 'CREATE', 'admin', 'Created customer: ' . ($_POST['customer_name'] ?? ''), null, ['customer_name' => $_POST['customer_name'] ?? '', 'customer_code' => $_POST['customer_code'] ?? ''], 'customer', $result);
                    $_SESSION['success'] = 'Customer created successfully';
                    header('Location: ?controller=admin&action=customers');
                    exit;
                }
            } catch (\PDOException $e) {
                $_SESSION['error'] = $this->getDbErrorMessage($e, 'customer_code', 'Customer code');
                header('Location: ?controller=admin&action=customers');
                exit;
            }
        }
        $data['page_title'] = 'Add Customer';
        $this->render('customers/form', $data);
    }

    public function customerEdit() {
        $id = $_GET['id'] ?? null;
        $data['customer'] = $this->customerModel->getById($id);
        if (!$data['customer']) {
            $_SESSION['error'] = 'Customer not found';
            header('Location: ?controller=admin&action=customers');
            exit;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                $oldCustomer = $this->customerModel->getById($id);
                $result = $this->customerModel->update($id, $_POST);
                if ($result) {
                    AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Updated customer: ' . ($oldCustomer['customer_name'] ?? ''), $oldCustomer, ['customer_name' => $_POST['customer_name'] ?? '', 'customer_code' => $_POST['customer_code'] ?? ''], 'customer', $id);
                    $_SESSION['success'] = 'Customer updated successfully';
                    header('Location: ?controller=admin&action=customers');
                    exit;
                }
            } catch (\Exception $e) {
                error_log('customerEdit error: ' . $e->getMessage());
                $_SESSION['error'] = 'Failed to update customer: ' . $e->getMessage();
                header('Location: ?controller=admin&action=customers');
                exit;
            }
        }
        $data['page_title'] = 'Edit Customer';
        $this->render('customers/form', $data);
    }

    public function customerDelete() {
        $id = $_GET['id'] ?? null;
        try {
            $oldCustomer = $this->customerModel->getById($id);
            $this->customerModel->softDelete($id);
            AuditModel::log($_SESSION['user_id'], 'DELETE', 'admin', 'Deleted customer: ' . ($oldCustomer['customer_name'] ?? $id), $oldCustomer, null, 'customer', $id);
            $_SESSION['success'] = 'Customer deleted successfully';
        } catch (\Exception $e) {
            error_log('customerDelete error: ' . $e->getMessage());
            $_SESSION['error'] = 'Failed to delete customer: ' . $e->getMessage();
        }
        header('Location: ?controller=admin&action=customers');
        exit;
    }

    public function items() {
        $search = $_GET['search'] ?? '';
        $customerFilter = $_GET['customer_id'] ?? '';
        $filters = [];
        if ($search) $filters['search'] = $search;
        if ($customerFilter) $filters['customer_id'] = $customerFilter;

        $hasFilters = ($search !== '' || $customerFilter !== '');
        if ($hasFilters) {
            $allItems = $this->itemModel->getAllFiltered($filters);
            $data['items'] = $allItems;
            $data['page'] = 1;
            $data['totalPages'] = 1;
            $data['total'] = count($allItems);
        } else {
            $allItems = $this->itemModel->getAll(false);
            $pagination = Pagination::paginate($allItems, 10);
            $data['items'] = $pagination['items'];
            $data['page'] = $pagination['page'];
            $data['totalPages'] = $pagination['totalPages'];
            $data['total'] = $pagination['total'];
        }
        $data['customers'] = $this->customerModel->getWithItems();
        $data['allCustomers'] = $this->customerModel->getAll(false);
        $data['search'] = $search;
        $data['customerFilter'] = $customerFilter;
        $data['page_title'] = 'Item Management';
        $this->render('items/index', $data);
    }

    public function itemsExport() {
        $search = $_GET['search'] ?? '';
        $customerFilter = $_GET['customer_id'] ?? '';
        $filters = [];
        if ($search) $filters['search'] = $search;
        if ($customerFilter) $filters['customer_id'] = $customerFilter;
        $allItems = $this->itemModel->getAllFiltered($filters);

        $headers = ['Code', 'Description', 'Customer', 'UOM', 'Conversion'];
        $rows = [];
        foreach ($allItems as $item) {
            $rows[] = [
                $item['item_code'],
                $item['item_description'],
                $item['customer_name'] ?? '-',
                $item['item_uom'],
                $item['uom_conversion'] ?? '-'
            ];
        }
        CsvExport::export('items_' . date('Y-m-d') . '.csv', $headers, $rows);
    }

    public function itemsPrint() {
        $search = $_GET['search'] ?? '';
        $customerFilter = $_GET['customer_id'] ?? '';
        $filters = [];
        if ($search) $filters['search'] = $search;
        if ($customerFilter) $filters['customer_id'] = $customerFilter;
        $allItems = $this->itemModel->getAllFiltered($filters);

        $data['items'] = $allItems;
        $data['search'] = $search;
        $data['customerFilter'] = $customerFilter;
        $data['total'] = count($allItems);
        $data['pageTitle'] = 'Item List';
        extract($data);
        include __DIR__ . "/../views/items/print.php";
        exit;
    }

    public function itemCreate() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                $result = $this->itemModel->create($_POST);
                if ($result) {
                    AuditModel::log($_SESSION['user_id'], 'CREATE', 'admin', 'Created item: ' . ($_POST['item_description'] ?? ''), null, ['item_code' => $_POST['item_code'] ?? '', 'description' => $_POST['item_description'] ?? ''], 'item', $result);
                    $_SESSION['success'] = 'Item created successfully';
                    $search = $_POST['filter_search'] ?? '';
                    $customerFilter = $_POST['filter_customer_id'] ?? '';
                    $redirect = '?controller=admin&action=items';
                    if ($search !== '' || $customerFilter !== '') {
                        $redirect .= '&search=' . urlencode($search) . '&customer_id=' . urlencode($customerFilter);
                    }
                    header('Location: ' . $redirect);
                    exit;
                }
            } catch (\Exception $e) {
                $_SESSION['error'] = $e->getMessage();
                $search = $_POST['filter_search'] ?? '';
                $customerFilter = $_POST['filter_customer_id'] ?? '';
                $redirect = '?controller=admin&action=items';
                if ($search !== '' || $customerFilter !== '') {
                    $redirect .= '&search=' . urlencode($search) . '&customer_id=' . urlencode($customerFilter);
                }
                header('Location: ' . $redirect);
                exit;
            }
        }
        $data['customers'] = $this->customerModel->getAll(false);
        $data['page_title'] = 'Add Item';
        $this->render('items/form', $data);
    }

    public function itemEdit() {
        $id = $_GET['id'] ?? null;
        $search = $_GET['search'] ?? '';
        $customerFilter = $_GET['customer_id'] ?? '';
        $data['item'] = $this->itemModel->getById($id);
        if (!$data['item']) {
            $_SESSION['error'] = 'Item not found';
            $redirect = '?controller=admin&action=items';
            if ($search !== '' || $customerFilter !== '') {
                $redirect .= '&search=' . urlencode($search) . '&customer_id=' . urlencode($customerFilter);
            }
            header('Location: ' . $redirect);
            exit;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $oldItem = $this->itemModel->getById($id);
            $result = $this->itemModel->update($id, $_POST);
            if ($result) {
                AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Updated item: ' . ($oldItem['item_description'] ?? ''), $oldItem, ['item_code' => $_POST['item_code'] ?? '', 'description' => $_POST['item_description'] ?? ''], 'item', $id);
                $_SESSION['success'] = 'Item updated successfully';
                $redirect = '?controller=admin&action=items';
                if ($search !== '' || $customerFilter !== '') {
                    $redirect .= '&search=' . urlencode($search) . '&customer_id=' . urlencode($customerFilter);
                }
                header('Location: ' . $redirect);
                exit;
            }
        }
        $data['customers'] = $this->customerModel->getAll(false);
        $data['page_title'] = 'Edit Item';
        $this->render('items/form', $data);
    }

    public function itemDelete() {
        $id = $_GET['id'] ?? null;
        try {
            $oldItem = $this->itemModel->getById($id);
            $this->itemModel->softDelete($id);
            AuditModel::log($_SESSION['user_id'], 'DELETE', 'admin', 'Deleted item: ' . ($oldItem['item_description'] ?? $id), $oldItem, null, 'item', $id);
            $_SESSION['success'] = 'Item deleted successfully';
        } catch (\Exception $e) {
            error_log('itemDelete error: ' . $e->getMessage());
            $_SESSION['error'] = 'Failed to delete item: ' . $e->getMessage();
        }
        $search = $_GET['search'] ?? '';
        $customerFilter = $_GET['customer_id'] ?? '';
        $redirect = '?controller=admin&action=items';
        if ($search !== '' || $customerFilter !== '') {
            $redirect .= '&search=' . urlencode($search) . '&customer_id=' . urlencode($customerFilter);
        }
        header('Location: ' . $redirect);
        exit;
    }

    public function itemToggleStatus() {
        $id = $_GET['id'] ?? null;
        try {
            $oldItem = $this->itemModel->getById($id);
            $this->itemModel->toggleStatus($id);
            $newStatus = $oldItem['status'] ? 'Inactive' : 'Active';
            AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Toggled item status to ' . $newStatus . ': ' . ($oldItem['item_description'] ?? $id), $oldItem, null, 'item', $id);
            $_SESSION['success'] = 'Item status changed to ' . $newStatus;
        } catch (\Exception $e) {
            error_log('itemToggleStatus error: ' . $e->getMessage());
            $_SESSION['error'] = 'Failed to update status: ' . $e->getMessage();
        }
        $redirect = '?controller=admin&action=items';
        $search = $_GET['search'] ?? '';
        $customerFilter = $_GET['customer_id'] ?? '';
        if ($search !== '' || $customerFilter !== '') {
            $redirect .= '&search=' . urlencode($search) . '&customer_id=' . urlencode($customerFilter);
        }
        header('Location: ' . $redirect);
        exit;
    }

    public function customerToggleStatus() {
        $id = $_GET['id'] ?? null;
        try {
            $oldCustomer = $this->customerModel->getById($id);
            $this->customerModel->toggleStatus($id);
            AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Toggled customer status: ' . ($oldCustomer['customer_name'] ?? $id), $oldCustomer, null, 'customer', $id);
            $_SESSION['success'] = 'Customer status updated';
        } catch (\Exception $e) {
            error_log('customerToggleStatus error: ' . $e->getMessage());
            $_SESSION['error'] = 'Failed to update status: ' . $e->getMessage();
        }
        header('Location: ?controller=admin&action=customers');
        exit;
    }

    private function getDbErrorMessage(\PDOException $e, $indexName, $fieldLabel) {
        $errorCode = $e->errorInfo[1] ?? null;
        $errorMessage = $e->getMessage();
        if ($errorCode === 1062) {
            return "$fieldLabel already exists. Please try a new value.";
        }
        return "Database error: $errorMessage";
    }

    public function customerUpdate() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                $id = $_POST['customer_id'] ?? null;
                $oldCustomer = $this->customerModel->getById($id);
                $result = $this->customerModel->update($id, $_POST);
                if ($result) {
                    AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Updated customer (inline): ' . ($oldCustomer['customer_name'] ?? ''), $oldCustomer, ['customer_name' => $_POST['customer_name'] ?? '', 'customer_code' => $_POST['customer_code'] ?? ''], 'customer', $id);
                    $_SESSION['success'] = 'Customer updated successfully';
                }
            } catch (\Exception $e) {
                error_log('customerUpdate error: ' . $e->getMessage());
                $_SESSION['error'] = 'Failed to update customer: ' . $e->getMessage();
            }
        }
        header('Location: ?controller=admin&action=customers');
        exit;
    }

    public function itemUpdate() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                $id = $_POST['item_id'] ?? null;
                $oldItem = $this->itemModel->getById($id);
                $result = $this->itemModel->update($id, $_POST);
                if ($result) {
                    AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Updated item (inline): ' . ($oldItem['item_description'] ?? ''), $oldItem, ['item_code' => $_POST['item_code'] ?? '', 'description' => $_POST['item_description'] ?? ''], 'item', $id);
                    $_SESSION['success'] = 'Item updated successfully';
                }
            } catch (\Exception $e) {
                $_SESSION['error'] = $e->getMessage();
            }
        }
        $search = $_POST['filter_search'] ?? '';
        $customerFilter = $_POST['filter_customer_id'] ?? '';
        $redirect = '?controller=admin&action=items';
        if ($search !== '' || $customerFilter !== '') {
            $redirect .= '&search=' . urlencode($search) . '&customer_id=' . urlencode($customerFilter);
        }
        header('Location: ' . $redirect);
        exit;
    }

public function purchaseOrders() {
    $search = $_GET['search'] ?? '';
    $filterCustomer = $_GET['filter_customer'] ?? '';
    $filterItem = $_GET['filter_item'] ?? '';
    $filterDate = $_GET['filter_date'] ?? '';
    $filterDeliveryStatus = $_GET['delivery_status'] ?? '';

    $hasFilter = $search || $filterCustomer || $filterItem || $filterDate || $filterDeliveryStatus;
    if ($hasFilter) {
        $filters = [];
        if ($search) $filters['search'] = $search;
        if ($filterCustomer) $filters['customer_name'] = $filterCustomer;
        if ($filterItem) $filters['item_description'] = $filterItem;
        if ($filterDate) $filters['date'] = $filterDate;
        if ($filterDeliveryStatus) $filters['delivery_status'] = $filterDeliveryStatus;
        $allPOs = $this->warehouseModel->getPurchaseOrdersFiltered($filters);
        $allCustomers = array_values(array_unique(array_filter(array_column($allPOs, 'customer_name'))));
        $pagination = ['items' => $allPOs, 'page' => 1, 'perPage' => count($allPOs), 'total' => count($allPOs), 'totalPages' => 1, 'hasNext' => false, 'hasPrev' => false];
    } else {
        $allPOs = $this->warehouseModel->getPurchaseOrders();
        $allCustomers = array_values(array_unique(array_filter(array_column($allPOs, 'customer_name'))));
        $pagination = Pagination::paginate($allPOs, 10);
    }

    $poIds = array_column($pagination['items'], 'po_id');
    $data['allPOs'] = $pagination['items'];
    $data['po_items_map'] = $this->warehouseModel->getPurchaseOrderItemsByPOIds($poIds);

    $data['page'] = $pagination['page'];
    $data['totalPages'] = $pagination['totalPages'];
    $data['total'] = $pagination['total'];
    $data['search'] = $search;
    $data['filterCustomer'] = $filterCustomer;
    $data['filterItem'] = $filterItem;
    $data['filterDate'] = $filterDate;
    $data['filterDeliveryStatus'] = $filterDeliveryStatus;
    $data['allCustomers'] = $allCustomers;
    $data['deliveryReportsCount'] = $this->warehouseModel->getDeliveryReportsCount();
    $data['reportsCount'] = $this->warehouseModel->getProductionReportsCount();
    $data['page_title'] = 'Customer PO';
    $this->render('purchase_orders/index', $data);
}

public function closePO() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: ?controller=admin&action=purchaseOrders');
        exit;
    }
    $poId = intval($_POST['po_id'] ?? 0);
    if ($poId > 0 && $this->warehouseModel->closePurchaseOrder($poId)) {
        AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Manually closed PO #' . $poId, null, ['po_id' => $poId], 'purchase_order', $poId);
        $_SESSION['success'] = 'PO closed successfully';
    } else {
        $_SESSION['error'] = 'Failed to close PO';
    }
    header('Location: ?controller=admin&action=purchaseOrders');
    exit;
}

public function reopenPO() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: ?controller=admin&action=purchaseOrders');
        exit;
    }
    $poId = intval($_POST['po_id'] ?? 0);
    if ($poId > 0 && $this->warehouseModel->reopenPurchaseOrder($poId)) {
        AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Reopened PO #' . $poId, null, ['po_id' => $poId], 'purchase_order', $poId);
        $_SESSION['success'] = 'PO reopened successfully';
    } else {
        $_SESSION['error'] = 'Failed to reopen PO';
    }
    header('Location: ?controller=admin&action=purchaseOrders');
    exit;
}

public function closePOItem() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: ?controller=admin&action=purchaseOrders');
        exit;
    }
    $poiId = intval($_POST['poi_id'] ?? 0);
    if ($poiId > 0 && $this->warehouseModel->closePurchaseOrderItem($poiId)) {
        AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Manually closed PO item #' . $poiId, null, ['poi_id' => $poiId], 'purchase_order_item', $poiId);
        $_SESSION['success'] = 'PO item closed successfully';
    } else {
        $_SESSION['error'] = 'Failed to close PO item';
    }
    header('Location: ?controller=admin&action=purchaseOrders');
    exit;
}

public function reopenPOItem() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Location: ?controller=admin&action=purchaseOrders');
        exit;
    }
    $poiId = intval($_POST['poi_id'] ?? 0);
    if ($poiId > 0 && $this->warehouseModel->reopenPurchaseOrderItem($poiId)) {
        AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Reopened PO item #' . $poiId, null, ['poi_id' => $poiId], 'purchase_order_item', $poiId);
        $_SESSION['success'] = 'PO item reopened successfully';
    } else {
        $_SESSION['error'] = 'Failed to reopen PO item';
    }
    header('Location: ?controller=admin&action=purchaseOrders');
    exit;
}

public function deletePO() {
    if (($_SESSION['department'] ?? '') !== 'admin') {
        header('Location: ?controller=admin&action=purchaseOrders');
        exit;
    }
    $poId = intval($_GET['id'] ?? 0);
    if ($poId <= 0) {
        $_SESSION['error'] = 'Invalid purchase order';
        header('Location: ?controller=admin&action=purchaseOrders');
        exit;
    }
    $result = $this->warehouseModel->deletePurchaseOrder($poId);
    if ($result['success']) {
        AuditModel::log($_SESSION['user_id'], 'DELETE', 'admin', 'Deleted purchase order #' . $poId, null, ['po_id' => $poId], 'purchase_order', $poId);
        $_SESSION['success'] = 'Purchase order deleted successfully';
    } else {
        $_SESSION['error'] = $result['error'] ?? 'Failed to delete purchase order';
    }
    header('Location: ?controller=admin&action=purchaseOrders');
    exit;
}

public function delivered() {
    $search = $_GET['search'] ?? '';
    $filterCustomer = $_GET['filter_customer'] ?? '';
    $filterItem = $_GET['filter_item'] ?? '';
    $filterDR = $_GET['filter_dr'] ?? '';
    $filterDate = $_GET['filter_date'] ?? '';
    $filterPo = $_GET['filter_po'] ?? '';
    $filterDeliveredBy = $_GET['filter_delivered_by'] ?? '';
    $filterType = $_GET['filter_type'] ?? '';
    $filterReports = isset($_GET['filter_reports']) && $_GET['filter_reports'] === '1';

    $hasFilter = $search || $filterCustomer || $filterItem || $filterDR || $filterDate || $filterPo || $filterDeliveredBy || $filterType || $filterReports;
    if ($hasFilter) {
        $filters = [];
        if ($search) $filters['search'] = $search;
        if ($filterCustomer) $filters['customer_name'] = $filterCustomer;
        if ($filterItem) $filters['item_description'] = $filterItem;
        if ($filterDR) $filters['dr_number'] = $filterDR;
        if ($filterDate) $filters['delivery_date'] = $filterDate;
        if ($filterPo) $filters['po_number'] = $filterPo;
        if ($filterDeliveredBy) $filters['delivered_by'] = $filterDeliveredBy;
        if ($filterType) $filters['production_type'] = $filterType;
        if ($filterReports) $filters['has_reports'] = true;
        $allDeliveries = $this->warehouseModel->getDeliveriesFiltered($filters);
    } else {
        $allDeliveries = $this->warehouseModel->getDeliveries();
    }

    $reportedCount = 0;
    foreach ($allDeliveries as $d) {
        if (($d['remarks_type'] ?? '') === 'report') $reportedCount++;
    }

    usort($allDeliveries, function($a, $b) {
        $aReported = ($a['remarks_type'] ?? '') === 'report' ? 1 : 0;
        $bReported = ($b['remarks_type'] ?? '') === 'report' ? 1 : 0;
        if ($aReported !== $bReported) return $bReported - $aReported;
        return strtotime($b['date_created'] ?? '') - strtotime($a['date_created'] ?? '');
    });

    $allCustomers = array_values(array_unique(array_filter(array_column($allDeliveries, 'customer_name'))));
    $allItems = [];
    foreach ($allDeliveries as $d) {
        $lotItems = json_decode($d['lot_items'] ?? '[]', true);
        if (is_array($lotItems)) {
            foreach ($lotItems as $li) { if (!empty($li['item_description'])) $allItems[] = $li['item_description']; }
        } elseif (!empty($d['item_description'])) {
            $allItems[] = $d['item_description'];
        }
    }
    $allItems = array_values(array_unique($allItems));
    $allDRs = array_values(array_unique(array_filter(array_column($allDeliveries, 'dr_number'))));
    $allPOs = array_values(array_unique(array_filter(array_column($allDeliveries, 'customer_po_number'))));
    $allDeliveredBy = array_values(array_unique(array_filter(array_column($allDeliveries, 'delivered_by_name'))));

    if ($hasFilter) {
        $pagination = ['items' => $allDeliveries, 'page' => 1, 'perPage' => count($allDeliveries), 'total' => count($allDeliveries), 'totalPages' => 1, 'hasNext' => false, 'hasPrev' => false];
    } else {
        $pagination = Pagination::paginate($allDeliveries, 20);
    }

    $data['deliveries'] = $pagination['items'];
    $deliveryIds = array_column($pagination['items'], 'delivery_id');
        $receiptsMap = [];
        if (!empty($deliveryIds)) {
            $placeholders = implode(',', array_fill(0, count($deliveryIds), '?'));
            $conn = $this->warehouseModel::getConnection();
            $stmt = $conn->prepare("SELECT * FROM delivery_receipts WHERE delivery_id IN ($placeholders) AND `remove` = 0 ORDER BY date_created ASC");
            $stmt->execute($deliveryIds);
            foreach ($stmt->fetchAll() as $r) {
                $receiptsMap[$r['delivery_id']][] = $r;
            }
        }
        $data['receipts_map'] = $receiptsMap;

    $data['page'] = $pagination['page'];
    $data['totalPages'] = $pagination['totalPages'];
    $data['total'] = $pagination['total'];
    $data['search'] = $search;
    $data['filterCustomer'] = $filterCustomer;
    $data['filterItem'] = $filterItem;
    $data['filterDR'] = $filterDR;
    $data['filterDate'] = $filterDate;
    $data['filterPo'] = $filterPo;
    $data['filterDeliveredBy'] = $filterDeliveredBy;
    $data['filterType'] = $filterType;
    $data['filterReports'] = $filterReports;
    $data['reportedCount'] = $reportedCount;
    $data['allCustomers'] = $allCustomers;
    $data['allItems'] = $allItems;
    $data['allDRs'] = $allDRs;
    $data['allPOs'] = $allPOs;
    $data['allDeliveredBy'] = $allDeliveredBy;
    $data['reportedCount'] = $this->warehouseModel->getReportedRemarksCount();
    $data['deliveryReportsCount'] = $this->warehouseModel->getDeliveryReportsCount();
    $data['poEditOptions'] = $this->warehouseModel->getPurchaseOrders();
    $data['itemEditOptions'] = $this->itemModel->getActiveItems();
    $data['page_title'] = 'Deliveries';
    $this->render('delivered', $data);
}

public function toggleDeliveryStatus() {
    header('Content-Type: application/json');
    try {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            exit;
        }
        $deliveryId = $_POST['delivery_id'] ?? null;
        if (!$deliveryId) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing delivery_id']);
            exit;
        }
        $newStatus = $this->warehouseModel->toggleDeliveryStatus($deliveryId);
        AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Toggled delivery status #' . $deliveryId, null, ['active_status' => (int)$newStatus], 'delivery', $deliveryId);
        echo json_encode(['success' => true, 'active_status' => (int)$newStatus]);
    } catch (\Exception $e) {
        error_log('toggleDeliveryStatus error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Failed to toggle delivery status']);
    }
    exit;
}

public function deleteDelivery() {
    $deliveryId = $_GET['id'] ?? null;
    if (!$deliveryId) {
        $_SESSION['error'] = 'Missing delivery id';
        header('Location: ?controller=admin&action=delivered');
        exit;
    }

    try {
        $deleted = $this->warehouseModel->deleteDelivery($deliveryId);
        if ($deleted) {
            AuditModel::log($_SESSION['user_id'], 'DELETE', 'admin', 'Deleted delivery #' . $deliveryId, null, ['delivery_id' => $deliveryId], 'delivery', $deliveryId);
            $_SESSION['success'] = 'Delivery deleted and quantities were rolled back.';
        } else {
            $_SESSION['error'] = 'Delivery not found';
        }
    } catch (\Exception $e) {
        $_SESSION['error'] = 'Failed to delete delivery: ' . $e->getMessage();
    }

    header('Location: ?controller=admin&action=delivered');
    exit;
}

public function updateDelivery() {
    header('Content-Type: application/json');
    try {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            exit;
        }
        $deliveryId = $_POST['delivery_id'] ?? null;
        $drNumber = trim($_POST['dr_number'] ?? '');
        $deliveryDate = $_POST['delivery_date'] ?? '';
        $poId = intval($_POST['po_id'] ?? 0);
        $plateNumber = trim($_POST['plate_number'] ?? '');
        $vehicleType = trim($_POST['vehicle_type'] ?? '');
        $logisticProvider = trim($_POST['logistic_provider'] ?? '');
        $lotChangesJson = $_POST['lot_changes'] ?? '[]';

        if (!$deliveryId) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing delivery_id']);
            exit;
        }

        $lotChanges = json_decode($lotChangesJson, true);
        if (!is_array($lotChanges)) $lotChanges = [];
        $itemChangesJson = $_POST['item_changes'] ?? '[]';
        $itemChanges = json_decode($itemChangesJson, true);
        if (!is_array($itemChanges)) $itemChanges = [];

        $result = $this->warehouseModel->updateDelivery($deliveryId, [
            'dr_number' => $drNumber,
            'delivery_date' => $deliveryDate,
            'po_id' => $poId,
            'plate_number' => $plateNumber,
            'vehicle_type' => $vehicleType,
            'logistic_provider' => $logisticProvider,
            'lot_changes' => $lotChanges,
            'item_changes' => $itemChanges
        ]);

        if (is_array($result) && isset($result['success']) && !$result['success']) {
            http_response_code(400);
            echo json_encode(['error' => $result['error']]);
        } else {
            AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Updated delivery #' . $deliveryId, null, [
                'dr_number' => $drNumber,
                'delivery_date' => $deliveryDate,
                'po_id' => $poId,
                'plate_number' => $plateNumber,
                'vehicle_type' => $vehicleType,
                'logistic_provider' => $logisticProvider
            ], 'delivery', $deliveryId);
            echo json_encode(['success' => true]);
        }
    } catch (\Exception $e) {
        error_log('updateDelivery error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update delivery']);
    }
    exit;
}

    public function getItemsForDeliveryEdit() {
        header('Content-Type: application/json');
        try {
            $poId = !empty($_GET['po_id']) ? intval($_GET['po_id']) : 0;
            if (!$poId) {
                echo json_encode([]);
                exit;
            }
            $pois = $this->warehouseModel->getPurchaseOrderItems($poId);
            $items = [];
            foreach ($pois as $poi) {
                $items[] = [
                    'item_id' => intval($poi['item_id']),
                    'item_code' => $poi['item_code'],
                    'item_description' => $poi['item_description'],
                ];
            }
            echo json_encode($items);
        } catch (\Exception $e) {
            error_log('getItemsForDeliveryEdit error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to load PO items']);
        }
        exit;
    }

    public function getLotChoicesForDeliveryEdit() {
        header('Content-Type: application/json');
        try {
            $itemId = !empty($_GET['item_id']) ? intval($_GET['item_id']) : 0;
            $deliveryId = !empty($_GET['delivery_id']) ? intval($_GET['delivery_id']) : 0;
            if (!$itemId) {
                echo json_encode([]);
                exit;
            }
            echo json_encode($this->warehouseModel->getLotChoicesForDeliveryEdit($itemId, $deliveryId));
        } catch (\Exception $e) {
            error_log('getLotChoicesForDeliveryEdit error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to load lots']);
        }
        exit;
    }

    public function resolveDeliveryReport() {
    header('Content-Type: application/json');
    try {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            exit;
        }
        $reportId = $_POST['report_id'] ?? null;
        $newQuantity = $_POST['new_quantity'] ?? null;
        $newDrNumber = trim($_POST['new_dr_number'] ?? '');

        if (!$reportId) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing report_id']);
            exit;
        }

        $result = $this->warehouseModel->resolveDeliveryReport(
            $reportId,
            $newQuantity !== null ? intval($newQuantity) : null,
            $_SESSION['user_id'],
            $newDrNumber ?: null
        );
        if ($result) {
            AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Resolved delivery report #' . $reportId, null, ['new_quantity' => $newQuantity, 'new_dr_number' => $newDrNumber], 'delivery_report', $reportId);
            NotificationHelper::deliveryReportResolved($reportId, $_SESSION['user_id']);
            echo json_encode(['success' => true]);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'Report not found']);
        }
    } catch (\Exception $e) {
        error_log('resolveDeliveryReport error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Failed to resolve report']);
    }
    exit;
}

public function getDeliveryReports() {
    header('Content-Type: application/json');
    $deliveryId = $_GET['delivery_id'] ?? null;
    if (!$deliveryId) {
        echo json_encode([]);
        exit;
    }
    $reports = $this->warehouseModel->getDeliveryReportsByDeliveryId($deliveryId);
    echo json_encode($reports);
    exit;
}

public function productionHistory() {
    $search = $_GET['search'] ?? '';
    $filterCustomer = $_GET['filter_customer'] ?? '';
    $filterItem = $_GET['filter_item'] ?? '';
    $filterLot = $_GET['filter_lot'] ?? '';
    $filterPo = $_GET['filter_po'] ?? '';
    $filterDateFrom = $_GET['filter_date_from'] ?? '';
    $filterDateTo = $_GET['filter_date_to'] ?? '';
    $filterReports = isset($_GET['filter_reports']) && $_GET['filter_reports'] === '1';

    $hasFilter = $search || $filterCustomer || $filterItem || $filterLot || $filterPo || $filterDateFrom || $filterDateTo || $filterReports;
    if ($hasFilter) {
        $filters = [];
        if ($search) $filters['search'] = $search;
        if ($filterCustomer) $filters['customer_name'] = $filterCustomer;
        if ($filterItem) $filters['item_description'] = $filterItem;
        if ($filterLot) $filters['lot_number'] = $filterLot;
        if ($filterPo) $filters['po_number'] = $filterPo;
        if ($filterDateFrom) $filters['date_from'] = $filterDateFrom;
        if ($filterDateTo) $filters['date_to'] = $filterDateTo;
        if ($filterReports) $filters['has_reports'] = true;
        $allHistory = $this->warehouseModel->getProductionHistoryFiltered($filters);
    } else {
        $allHistory = $this->warehouseModel->getProductionHistory();
    }

    $reportsCount = 0;
    foreach ($allHistory as $h) {
        if (($h['report_status'] ?? '') === 'pending') $reportsCount++;
    }

    usort($allHistory, function($a, $b) {
        $aReported = ($a['report_status'] ?? '') === 'pending' ? 1 : 0;
        $bReported = ($b['report_status'] ?? '') === 'pending' ? 1 : 0;
        if ($aReported !== $bReported) return $bReported - $aReported;
        return strtotime($b['date_created'] ?? '') - strtotime($a['date_created'] ?? '');
    });

    $allCustomers = array_values(array_unique(array_filter(array_column($allHistory, 'customer_name'))));
    $allItems = array_values(array_unique(array_filter(array_column($allHistory, 'item_description'))));
    $allLots = array_values(array_unique(array_filter(array_column($allHistory, 'lot_number'))));
    $allPos = array_values(array_unique(array_filter(array_column($allHistory, 'customer_po_number'))));

    if ($hasFilter) {
        $pagination = ['items' => $allHistory, 'page' => 1, 'perPage' => count($allHistory), 'total' => count($allHistory), 'totalPages' => 1, 'hasNext' => false, 'hasPrev' => false];
    } else {
        $pagination = Pagination::paginate($allHistory, 10);
    }
    $data['history'] = $pagination['items'];

    $data['page'] = $pagination['page'];
    $data['totalPages'] = $pagination['totalPages'];
    $data['total'] = $pagination['total'];
    $data['search'] = $search;
    $data['filterCustomer'] = $filterCustomer;
    $data['filterItem'] = $filterItem;
    $data['filterLot'] = $filterLot;
    $data['filterPo'] = $filterPo;
    $data['filterDateFrom'] = $filterDateFrom;
    $data['filterDateTo'] = $filterDateTo;
    $data['filterReports'] = $filterReports;
    $data['allCustomers'] = $allCustomers;
    $data['allItems'] = $allItems;
    $data['allLots'] = $allLots;
    $data['allPos'] = $allPos;
    $data['reportsCount'] = $reportsCount;
    $data['deliveryReportsCount'] = $this->warehouseModel->getDeliveryReportsCount();
    $data['itemList'] = $this->itemModel->getActiveItems();
    $data['page_title'] = 'Production History';
    $this->render('production_history/index', $data);
}

public function editHistoryRecord() {
    header('Content-Type: application/json');
    try {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['error' => 'Method not allowed']);
            exit;
        }
        $history_id = $_POST['history_id'] ?? null;
        $new_added_quantity = intval($_POST['new_added_quantity'] ?? 0);
        $new_lot = trim($_POST['new_lot_number'] ?? '');
        $new_item_id = intval($_POST['new_item_id'] ?? 0) ?: null;
        if (!$history_id || $new_added_quantity <= 0 || empty($new_lot)) {
            http_response_code(400);
            echo json_encode(['error' => 'Missing required fields']);
            exit;
        }
        $before = $this->warehouseModel->getProductionHistoryById($history_id);
        $result = $this->warehouseModel->editHistoryRecord($history_id, $new_added_quantity, $new_lot, $_SESSION['user_id'], $new_item_id);
        if ($result) {
            $after = $this->warehouseModel->getProductionHistoryById($history_id);
            $oldValues = $before ? [
                'added_quantity' => $before['added_quantity'] ?? null,
                'new_quantity' => $before['new_quantity'] ?? null,
                'lot_number' => $before['lot_number'] ?? null,
                'item_id' => $before['item_id'] ?? null,
                'item_description' => $before['item_description'] ?? null,
            ] : null;
            $newValues = $after ? [
                'added_quantity' => $after['added_quantity'] ?? null,
                'new_quantity' => $after['new_quantity'] ?? null,
                'lot_number' => $after['lot_number'] ?? null,
                'item_id' => $after['item_id'] ?? null,
                'item_description' => $after['item_description'] ?? null,
            ] : null;
            AuditModel::log($_SESSION['user_id'], 'UPDATE', 'admin', 'Updated production record for history #' . $history_id, $oldValues, $newValues, 'production_history', $history_id);
            echo json_encode(['success' => true]);
        } else {
            http_response_code(404);
            echo json_encode(['error' => 'History record not found']);
        }
    } catch (\Exception $e) {
        error_log('editHistoryRecord error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Failed to update history record']);
    }
    exit;
}

public function deleteProductionHistory() {
    $historyId = $_GET['id'] ?? null;
    if (!$historyId) {
        $_SESSION['error'] = 'Missing history id';
        header('Location: ?controller=admin&action=productionHistory');
        exit;
    }

    try {
        $deleted = $this->warehouseModel->deleteProductionHistory($historyId);
        if ($deleted) {
            AuditModel::log($_SESSION['user_id'], 'DELETE', 'admin', 'Deleted production history #' . $historyId, null, ['history_id' => $historyId], 'production_history', $historyId);
            $_SESSION['success'] = 'Production history permanently deleted. Stock was revoked and the lot was purged from tracking and DR availability.';
        } else {
            $_SESSION['error'] = 'Production history not found';
        }
    } catch (\Exception $e) {
        $_SESSION['error'] = 'Failed to delete production history: ' . $e->getMessage();
    }

    header('Location: ?controller=admin&action=productionHistory');
    exit;
}

    public function activityLogs() {
        $auditModel = new AuditModel();
        $filters = [
            'user_id'    => $_GET['user_id'] ?? '',
            'department' => $_GET['department'] ?? '',
            'module'     => $_GET['module'] ?? '',
            'log_action' => $_GET['log_action'] ?? '',
            'date_from'  => $_GET['date_from'] ?? '',
            'date_to'    => $_GET['date_to'] ?? '',
            'search'     => $_GET['search'] ?? '',
        ];
        foreach ($filters as $k => $v) { if ($v === '') unset($filters[$k]); }
        $logs = $auditModel->getLogs($filters, $_GET['page'] ?? 1, 20);
        $data['logs'] = $logs;
        $data['users'] = $auditModel->getAllUsers();
        $data['filters'] = $_GET;
        $data['logController'] = 'admin';
        $data['departmentLocked'] = false;
        $data['hideDeptColumn'] = false;
        $data['stats'] = [
            'today_count' => AuditModel::getLogStats()['today_count'] ?? 0,
            'by_department' => [],
        ];
        $data['page_title'] = 'Activity Logs';
        $this->render('activity_logs/index', $data);
    }

    public function getLotsByPOItem() {
        header('Content-Type: application/json');
        $poiId = $_GET['poi_id'] ?? null;
        if (!$poiId) {
            echo json_encode([]);
            exit;
        }
        $lots = $this->warehouseModel->getLotsByPOItem($poiId);
        echo json_encode($lots);
        exit;
    }

    public function reports() {
        $customerId = $_GET['customer_id'] ?? null;
        $weekOffset = max(0, intval($_GET['week_offset'] ?? 0));

        $weeklyStats = $this->warehouseModel->getWeeklyDeliveryStats($customerId, $weekOffset);
        $customers = $this->warehouseModel->getCustomersWithDeliveries();

        $allStats = $this->warehouseModel->getWeeklyDeliveryStats(null, $weekOffset);
        $startYearWeek = !empty($allStats) ? intval($allStats[0]['year_week']) : 0;

        $weeklyDetails = [];
        foreach ($weeklyStats as $ws) {
            $yearWeek = $ws['year_week'];
            $weeklyDetails[$yearWeek] = $this->warehouseModel->getDeliveryDetailsForWeek($yearWeek, $customerId);
        }

        $poItemSummary = $this->warehouseModel->getPoItemSummary();

        $lotItems = $this->warehouseModel->getUniqueItemsForLots();
        $selectedLotItem = $_GET['lot_item_id'] ?? null;
        if ($selectedLotItem) {
            $lotData = $this->warehouseModel->getLotsByItem($selectedLotItem);
        } else {
            $lotData = $this->warehouseModel->getAllLotsStockOnHand();
        }

        $data = [
            'weeklyStats' => $weeklyStats,
            'customers' => $customers,
            'selectedCustomer' => $customerId,
            'weeklyDetails' => $weeklyDetails,
            'weekOffset' => $weekOffset,
            'startYearWeek' => $startYearWeek,
            'hasMoreWeeks' => count(array_filter($weeklyStats, fn($s) => intval($s['delivery_count']) > 0)) >= 12,
            'poItemSummary' => $poItemSummary,
            'lotItems' => $lotItems,
            'selectedLotItem' => $selectedLotItem,
            'lotData' => $lotData,
            'page_title' => 'Reports'
        ];
        $this->render('reports/index', $data);
    }

    public function deliveryReport() {
        $filters = [
            'search'      => $_GET['search'] ?? '',
            'date_from'   => $_GET['date_from'] ?? '',
            'date_to'     => $_GET['date_to'] ?? '',
            'customer_id' => $_GET['customer_id'] ?? '',
        ];
        $deliveries = $this->warehouseModel->getDeliveryReportData($filters);
        $customers = $this->warehouseModel->getDeliveryReportCustomers();

        $data = [
            'deliveries'      => $deliveries,
            'customers'       => $customers,
            'filters'         => $filters,
            'page_title'      => 'Delivery Report'
        ];
        $this->render('reports/delivery_report', $data);
    }

    public function exportDeliveryReport() {
        $filters = [
            'search'      => $_GET['search'] ?? '',
            'date_from'   => $_GET['date_from'] ?? '',
            'date_to'     => $_GET['date_to'] ?? '',
            'customer_id' => $_GET['customer_id'] ?? '',
        ];
        $deliveries = $this->warehouseModel->getDeliveryReportData($filters);

        $xlsx = new XlsxExport();
        $xlsx->addSheet('Delivery Report');
        $xlsx->addRow(['DELIVERY REPORT'], 2);
        $xlsx->addMerge('A', 1, 'I', 1);
        $xlsx->addRow([
            ['value' => 'SI Number', 'style' => 2],
            ['value' => 'Customer', 'style' => 2],
            ['value' => 'DR Date', 'style' => 2],
            ['value' => 'DR Number', 'style' => 2],
            ['value' => 'Item Code', 'style' => 2],
            ['value' => 'Item Name', 'style' => 2],
            ['value' => 'Qty Delivered (Case)', 'style' => 2],
            ['value' => 'Lot Number', 'style' => 2],
            ['value' => 'Multiplier (PCS to CS)', 'style' => 2],
        ], 2);
        $headerRow = 2;
        $xlsx->setAutoFilter('A', $headerRow, 'I', $headerRow);
        $rowNum = 0;
        foreach ($deliveries as $d) {
            $lotItems = json_decode($d['lot_items'] ?? '[]', true);
            if (!is_array($lotItems) || count($lotItems) === 0) {
                $lotItems = [[
                    'item_description' => $d['item_description'] ?? 'Unknown',
                    'item_code' => $d['item_code'] ?? '',
                    'lot_number' => $d['lot_number'] ?? '—',
                    'qty' => $d['delivery_quantity'] ?? 0,
                    'actual_uom_conversion' => $d['actual_uom_conversion'] ?? null,
                    'uom_conversion' => $d['uom_conversion'] ?? null,
                    'item_uom' => $d['item_uom'] ?? ''
                ]];
            }
            foreach ($lotItems as $li) {
                $rowNum++;
                $qty = intval($li['qty'] ?? 0);
                $conv = $li['actual_uom_conversion'] ?? $li['uom_conversion'] ?? null;
                $multiplier = ($conv && intval($conv) > 0) ? intval($conv) : '';
                $qtyCs = ($conv && intval($conv) > 0) ? intval(floor($qty / intval($conv))) : $qty;
                $xlsx->addRow([
                    $d['si_number'] ?? '',
                    $d['customer_name'] ?? '',
                    !empty($d['delivery_date']) ? date('Y-m-d', strtotime($d['delivery_date'])) : '',
                    $d['dr_number'] ?? '',
                    $li['item_code'] ?? '',
                    $li['item_description'] ?? '',
                    $qtyCs,
                    $li['lot_number'] ?? '',
                    $multiplier
                ]);
            }
        }
        $xlsx->autoFitColumns();

        $xlsx->download('delivery_report_' . date('Y-m-d') . '.xlsx');
    }

    public function exportReports() {
        $customerId = $_GET['customer_id'] ?? null;
        $weekOffset = max(0, intval($_GET['week_offset'] ?? 0));

        $allStats = $this->warehouseModel->getWeeklyDeliveryStats($customerId, $weekOffset);

        $poItemSummary = $this->warehouseModel->getPoItemSummary();

        $lotItems = $this->warehouseModel->getUniqueItemsForLots();
        $selectedLotItem = $_GET['lot_item_id'] ?? null;
        $allLotData = [];
        if ($selectedLotItem) {
            $allLotData = $this->warehouseModel->getLotsByItem($selectedLotItem);
        } else {
            foreach ($lotItems as $li) {
                $lots = $this->warehouseModel->getLotsByItem($li['item_id']);
                $allLotData = array_merge($allLotData, $lots);
            }
        }

        $filterSearch = $_GET['search'] ?? '';
        $filterPo = $_GET['po_filter'] ?? '';
        $filterItem = $_GET['item_filter'] ?? '';
        $filterStatus = $_GET['status_filter'] ?? '';
        $filterDateFrom = $_GET['date_from'] ?? '';
        $filterDateTo = $_GET['date_to'] ?? '';

        $filteredItems = $poItemSummary;
        if ($filterSearch !== '') {
            $searchLower = strtolower($filterSearch);
            $filteredItems = array_filter($filteredItems, fn($i) =>
                str_contains(strtolower($i['customer_name'] ?? ''), $searchLower)
                || str_contains(strtolower($i['customer_po_number'] ?? ''), $searchLower)
                || str_contains(strtolower($i['item_description'] ?? ''), $searchLower)
                || str_contains(strtolower($i['item_code'] ?? ''), $searchLower)
            );
        }
        if ($filterPo !== '') {
            $filteredItems = array_filter($filteredItems, fn($i) => strtolower($i['customer_po_number']) === $filterPo);
        }
        if ($filterItem !== '') {
            $filteredItems = array_filter($filteredItems, fn($i) => strtolower($i['item_description']) === $filterItem);
        }
        if ($filterStatus !== '') {
            $filteredItems = array_filter($filteredItems, function($i) use ($filterStatus) {
                $p = intval($i['produced_quantity']);
                $d = intval($i['delivered_quantity']);
                $q = intval($i['po_qty']);
                $isClosed = ($d >= $q && $q > 0) || intval($i['manually_closed'] ?? 0) === 1 || intval($i['po_manually_closed'] ?? 0) === 1;
                if ($filterStatus === 'closed') return $isClosed;
                if ($filterStatus === 'open') return !$isClosed;
                return true;
            });
        }
        $filteredItems = array_values($filteredItems);
        if ($filterDateFrom !== '') {
            $filteredItems = array_filter($filteredItems, fn($i) => !empty($i['po_date']) && date('Y-m-d', strtotime($i['po_date'])) >= $filterDateFrom);
        }
        if ($filterDateTo !== '') {
            $filteredItems = array_filter($filteredItems, fn($i) => !empty($i['po_date']) && date('Y-m-d', strtotime($i['po_date'])) <= $filterDateTo);
        }
        $filteredItems = array_values($filteredItems);

        $xlsx = new XlsxExport();

        $weekFrom = ($weekOffset * 12) + 1;
        $sheet = $_GET['sheet'] ?? '';

        if ($sheet === '' || $sheet === 'weekly') {
        $xlsx->addSheet('Weekly Delivery Graph');
        $xlsx->addRow(['WEEKLY DELIVERY GRAPH'], 1);
        $xlsx->addMerge('A', 1, 'E', 1);
        $weekHeaderRow = $xlsx->addRow(['Week', 'Year', 'Date Range', 'Deliveries', 'Cases'], 2);
        $xlsx->setAutoFilter('A', $weekHeaderRow, 'E', $weekHeaderRow);
        $weekNum = $weekFrom;
        foreach ($allStats as $ws) {
            $yw = $ws['year_week'];
            $year = intval(floor($yw / 100));
            $week = intval($yw % 100);
            $jan4 = mktime(0, 0, 0, 1, 4, $year);
            $dayOffset = ($week - 1) * 7 - date('w', $jan4) + 1;
            $mon = date('M d', mktime(0, 0, 0, 1, 4 + $dayOffset, $year));
            $sun = date('M d', mktime(0, 0, 0, 1, 4 + $dayOffset + 6, $year));
            $xlsx->addRow([$weekNum, $year, $mon . ' - ' . $sun, intval($ws['delivery_count']), intval($ws['total_cases'])]);
            $weekNum++;
        }
        $xlsx->autoFitColumns();
        }

        if ($sheet === '' || $sheet === 'po_items') {
        $xlsx->addSheet('PO Item Summary');

        // --- Column selection (from export preview modal) ---
        $colLabels = [
            'customer' => 'Customer',
            'po_number' => 'PO#',
            'po_date' => 'PO Date',
            'item_code' => 'Item Code',
            'item' => 'Item Name',
            'order_qty' => 'Order Qty',
            'delivered_qty' => 'Delivered Qty',
            'balance_qty' => 'Balance Qty',
            'status' => 'Status',
        ];
        $allColKeys = array_keys($colLabels);
        $requestedCols = isset($_GET['cols']) ? (array)$_GET['cols'] : $allColKeys;
        $cols = array_values(array_intersect($allColKeys, $requestedCols));
        if (empty($cols)) $cols = $allColKeys;

        // Compute per-row values once (status is needed for sorting too)
        $rows = [];
        foreach ($filteredItems as $item) {
            $conv = intval($item['uom_conversion'] ?? 0);
            $orderedPcs = intval($item['po_qty']);
            $deliveredPcs = intval($item['delivered_quantity']);
            $balancePcs = max(0, $orderedPcs - $deliveredPcs);
            $orderedCs = $conv > 0 ? intval(floor($orderedPcs / $conv)) : $orderedPcs;
            $deliveredCs = $conv > 0 ? intval(floor($deliveredPcs / $conv)) : $deliveredPcs;
            $balanceCs = $conv > 0 ? intval(floor($balancePcs / $conv)) : $balancePcs;

            $itemManuallyClosed = intval($item['manually_closed'] ?? 0) === 1;
            $poManuallyClosed = intval($item['po_manually_closed'] ?? 0) === 1;
            if ($deliveredPcs >= $orderedPcs || $itemManuallyClosed || $poManuallyClosed) {
                $status = 'Closed';
            } else {
                $status = 'Open';
            }

            $values = [
                'customer' => $item['customer_name'] ?? '',
                'po_number' => $item['customer_po_number'] ?? '',
                'po_date' => $item['po_date'] ? date('Y-m-d', strtotime($item['po_date'])) : '',
                'item_code' => $item['item_code'] ?? '',
                'item' => $item['item_description'] ?? '',
                'order_qty' => [$orderedPcs, $orderedCs],
                'delivered_qty' => [$deliveredPcs, $deliveredCs],
                'balance_qty' => [$balancePcs, $balanceCs],
                'status' => $status,
            ];
            $rows[] = $values;
        }

        // --- Sorting ---
        $sort = $_GET['sort'] ?? 'customer';
        if (!in_array($sort, ['customer', 'po_number', 'po_date', 'item', 'item_code', 'status'])) $sort = 'customer';
        $statusRank = ['Open' => 0, 'Closed' => 1];
        usort($rows, function($a, $b) use ($sort, $statusRank) {
            $av = $a[$sort];
            $bv = $b[$sort];
            if (is_array($av)) $av = $av[0];
            if (is_array($bv)) $bv = $bv[0];
            if ($sort === 'status') return $statusRank[$av] <=> $statusRank[$bv];
            if ($sort === 'po_date') return strcmp($av, $bv);
            return strcasecmp((string)$av, (string)$bv);
        });

        // --- Header (two-row grouped layout when any qty pair is selected) ---
        $hasPairs = count(array_intersect(['order_qty', 'delivered_qty', 'balance_qty'], $cols)) > 0;
        $simpleKeys = ['customer', 'po_number', 'po_date', 'item', 'item_code', 'status'];
        $pairKeys = ['order_qty', 'delivered_qty', 'balance_qty'];

        $colLetter = function($n) {
            $r = '';
            while ($n >= 0) { $r = chr(65 + ($n % 26)) . $r; $n = intdiv($n, 26) - 1; }
            return $r;
        };
        $totalCols = 0;
        foreach ($cols as $c) {
            $totalCols += in_array($c, $pairKeys) ? 2 : 1;
        }
        $lastCol = $colLetter($totalCols - 1);

        $xlsx->addRow(['PO ITEM SUMMARY'], 2);
        $xlsx->addMerge('A', 1, $lastCol, 1);

        if ($hasPairs) {
            $headerRow1 = [];
            $headerRow2 = [];
            $colIdx = 0;
            foreach ($cols as $col) {
                if (in_array($col, $simpleKeys)) {
                    $headerRow1[] = ['value' => $colLabels[$col], 'style' => 2];
                    $headerRow2[] = ['value' => '', 'style' => 2];
                    $colIdx++;
                } else {
                    $headerRow1[] = ['value' => $colLabels[$col], 'style' => 2];
                    $headerRow1[] = ['value' => '', 'style' => 2];
                    $headerRow2[] = ['value' => 'PCS', 'style' => 2];
                    $headerRow2[] = ['value' => 'CS', 'style' => 2];
                    $colIdx += 2;
                }
            }
            $xlsx->addRow($headerRow1, 2);
            $xlsx->addRow($headerRow2, 2);
            $colIdx = 0;
            foreach ($cols as $col) {
                if (in_array($col, $simpleKeys)) {
                    $xlsx->addMerge($colLetter($colIdx), 2, $colLetter($colIdx), 3);
                    $colIdx++;
                } else {
                    $xlsx->addMerge($colLetter($colIdx), 2, $colLetter($colIdx + 1), 2);
                    $colIdx += 2;
                }
            }
            $xlsx->setAutoFilter('A', 3, $lastCol, 3);
        } else {
            $headerRow = [];
            foreach ($cols as $col) {
                $headerRow[] = ['value' => $colLabels[$col], 'style' => 2];
            }
            $xlsx->addRow($headerRow, 2);
            $xlsx->setAutoFilter('A', 2, $lastCol, 2);
        }

        foreach ($rows as $values) {
            $rowCells = [];
            foreach ($cols as $col) {
                $v = $values[$col];
                if (is_array($v)) {
                    $rowCells[] = $v[0];
                    $rowCells[] = $v[1];
                } elseif ($col === 'po_date' && (($filterDateFrom !== '' && $v === $filterDateFrom) || ($filterDateTo !== '' && $v === $filterDateTo))) {
                    $rowCells[] = ['value' => $v, 'style' => 5];
                } else {
                    $rowCells[] = $v;
                }
            }
            $xlsx->addRow($rowCells);
        }
        $xlsx->autoFitColumns();
        }

        if ($sheet === '' || $sheet === 'stock') {
        $xlsx->addSheet('Stock on Hand');
        $xlsx->addRow(['STOCK ON HAND'], 1);
        $xlsx->addMerge('A', 1, 'G', 1);
        $sohHeaderRow = $xlsx->addRow(['Customer', 'PO Number', 'Lot Number', 'Stock on Hand (cs)', 'Delivered (cs)', 'Expiration Date', 'Created By'], 2);
        $xlsx->setAutoFilter('A', $sohHeaderRow, 'G', $sohHeaderRow);
        foreach ($allLotData as $lot) {
            $stockOnHandPcs = max(0, $lot['quantity_produced'] - $lot['quantity_delivered']);
            $conv = intval($lot['uom_conversion'] ?? 0);
            $stockCs = $conv > 0 ? floor($stockOnHandPcs / $conv) : $stockOnHandPcs;
            $deliveredCs = $conv > 0 ? floor($lot['quantity_delivered'] / $conv) : $lot['quantity_delivered'];
            $stockLabel = $conv > 0 ? $stockCs . ' cs' : $stockOnHandPcs . ' pcs';
            $deliveredLabel = $conv > 0 ? $deliveredCs . ' cs' : $lot['quantity_delivered'] . ' pcs';
            $expiry = $lot['lot_date'] ? date('M Y', strtotime($lot['lot_date'] . ' +3 years')) : '-';
            $xlsx->addRow([
                $lot['customer_name'] ?? '',
                $lot['customer_po_number'] ?? '',
                $lot['lot_number'] ?? '',
                $stockLabel,
                $deliveredLabel,
                $expiry,
                $lot['created_by_name'] ?? '-'
            ]);
        }
        $xlsx->autoFitColumns();
        }

        $sheetFileNames = ['weekly' => 'weekly-deliveries', 'po_items' => 'po-item-summary', 'stock' => 'stock-on-hand'];
        $filename = isset($sheetFileNames[$sheet])
            ? $sheetFileNames[$sheet] . '(' . date('m/d/y') . ').xlsx'
            : 'admin_reports_' . date('Y-m-d') . '.xlsx';
        $xlsx->download($filename);
    }

    public function viewBackloads() {
        $search = $_GET['search'] ?? '';
        $filterCustomer = $_GET['filter_customer'] ?? '';

        $filters = [];
        if ($search) $filters['search'] = $search;
        if ($filterCustomer) $filters['customer_id'] = $filterCustomer;

        $allBackloads = $this->warehouseModel->getBackloads($filters);
        $pagination = Pagination::paginate($allBackloads, 15);

        $customers = $this->warehouseModel->getCustomers();

        $data['backloads'] = $pagination['items'];
        $data['page'] = $pagination['page'];
        $data['totalPages'] = $pagination['totalPages'];
        $data['total'] = $pagination['total'];
        $data['search'] = $search;
        $data['filterCustomer'] = $filterCustomer;
        $data['customers'] = $customers;
        $data['page_title'] = 'Backloads';
        $this->render('backloads/index', $data);
    }

    private function render($view, $data = []) {
        $data['reportedCount'] = $this->warehouseModel->getReportedRemarksCount();
        $data['reportsCount'] = $this->warehouseModel->getProductionReportsCount();
        extract($data);
        ob_start();
        include __DIR__ . "/../views/{$view}.php";
        $content = ob_get_clean();
        include __DIR__ . "/../views/layouts/main.php";
    }
}