<?php
namespace App\Controllers;

use App\Models\LmrModel;
use App\Models\CatalogModel;
use App\Models\AuditModel;
use App\Helpers\RoleHelper;

class LmrController {
    private $lmrModel;
    private $catalogModel;

    public function __construct() {
        if (!isset($_SESSION['user_id'])) {
            header('Location: ?controller=auth&action=login');
            exit;
        }

        $allowedDepartments = ['warehouse', 'admin', 'rnd', 'production'];
        $dept = $_SESSION['department'] ?? '';
        if (!in_array($dept, $allowedDepartments)) {
            $_SESSION['error'] = 'You do not have access to LMRs.';
            header('Location: ' . RoleHelper::homeUrl());
            exit;
        }
        // Role gate: only whse_admin / whse_ppic may use the LMR module.
        if ($dept === 'warehouse') {
            $role = RoleHelper::currentRole();
            if ($role === null) {
                header('Location: ?controller=auth&action=noRole');
                exit;
            }
            if (!RoleHelper::lmrCan($role)) {
                $_SESSION['error'] = 'You do not have access to LMRs.';
                header('Location: ' . RoleHelper::homeUrl());
                exit;
            }
        }

        $this->lmrModel = new LmrModel();
        $this->catalogModel = new CatalogModel();
    }

    public function index() {
        $status = $_GET['status'] ?? 'all';
        $orders = $this->lmrModel->getAll($status);

        $data = [
            'page_title' => 'LMRs',
            'orders' => $orders,
            'status' => $status,
            'customers' => $this->catalogModel->getCustomers(),
        ];

        $this->render('lmr/index', $data);
    }

    public function create() {
        $data = [
            'page_title' => 'Create LMR',
            'customers' => $this->catalogModel->getCustomers(),
            'items' => [],
            'allItems' => $this->catalogModel->getLmrProductItems(),
            'boms' => $this->lmrModel->getActiveBoms(),
        ];

        $this->render('lmr_entry', $data);
    }

    public function store() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ?controller=lmr&action=index');
            exit;
        }

        $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
              && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest';

        $itemsJson = $_POST['line_items_json'] ?? '[]';
        $items = json_decode($itemsJson, true);
        if (!is_array($items)) {
            $items = [];
        }

        $customerId = $_POST['customer_id'] ?? $_POST['customer_code'] ?? null;
        $customer = null;
        if ($customerId) {
            foreach ($this->catalogModel->getCustomers() as $cust) {
                if ((string) $cust['customer_id'] === (string) $customerId) {
                    $customer = $cust;
                    break;
                }
            }
        }

        $header = [
            'lmr_number' => trim($_POST['lmr_number'] ?? ''),
            'lmr_type' => $_POST['lmr_type'] ?? 'Standard',
            'lmr_site' => $_POST['lmr_site'] ?? '001 - Sterling Technopark',
            'order_date' => $_POST['order_date'] ?? date('Y-m-d'),
            'due_date' => $_POST['due_date'] ?? date('Y-m-d'),
            'planned_start_date' => $_POST['planned_start_date'] ?? date('Y-m-d'),
            'priority' => (int) ($_POST['priority'] ?? 3),
            'reference_no' => $_POST['reference_no'] ?? null,
            'lmr_status' => $_POST['lmr_status'] ?? 'Planned',
            'customer_id' => $customer['customer_id'] ?? null,
            'customer_code' => $customer['customer_code'] ?? ($_POST['customer_code'] ?? null),
            'customer_name' => $customer['customer_name'] ?? ($_POST['customer_name'] ?? null),
            'batch_lot_no' => $_POST['batch_lot_no'] ?? null,
            'lot_series' => $_POST['lot_series'] ?? null,
            'lot_number' => $_POST['lot_number'] ?? null,
            'date_started' => !empty($_POST['date_started']) ? $_POST['date_started'] : null,
            'date_finished' => !empty($_POST['date_finished']) ? $_POST['date_finished'] : null,
            'expiry_date' => !empty($_POST['expiry_date']) ? $_POST['expiry_date'] : null,
            'bom_code' => $_POST['bom_code'] ?? null,
            'item_code' => $_POST['item_code'] ?? null,
            'item_description' => $_POST['item_description'] ?? null,
            'qty_ordered' => ($_POST['qty_ordered'] ?? '') !== '' && ($_POST['qty_ordered'] ?? null) !== null ? (float) $_POST['qty_ordered'] : null,
            'po_number' => $_POST['po_number'] ?? null,
        ];

        if (empty($header['lmr_number'])) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'LMR Number is required.']);
                exit;
            }
            $_SESSION['error'] = 'LMR Number is required.';
            header('Location: ?controller=lmr&action=create');
            exit;
        }

        if (empty($header['customer_id']) && empty($header['customer_code'])) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'Please select a customer.']);
                exit;
            }
            $_SESSION['error'] = 'Please select a customer.';
            header('Location: ?controller=lmr&action=create');
            exit;
        }

        if (trim((string) ($header['lot_number'] ?? '')) === '') {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'Lot Number is required.']);
                exit;
            }
            $_SESSION['error'] = 'Lot Number is required.';
            header('Location: ?controller=lmr&action=create');
            exit;
        }

        $bomError = $this->validateHeaderBom($header);
        if ($bomError !== null) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => $bomError]);
                exit;
            }
            $_SESSION['error'] = $bomError;
            header('Location: ?controller=lmr&action=create');
            exit;
        }

        // Bulk (SFG) vs FG workflow classification — derived server-side from
        // the formulation parent item type, never trusted from the client.
        $header['bom_type'] = $this->lmrModel->getBomTypeByCode($header['bom_code']);
        $header['bulk_uom'] = $this->getBomParentUom($header['bom_code']);

        $allocs = $this->parseLotAllocations();
        if (!empty($allocs)) {
            $fgItemId = intval($this->lmrModel->getItemIdByBomCode($header['bom_code'] ?? ''));
            $allocError = $this->validateLotAllocations($allocs, $header, $fgItemId);
            if ($allocError !== null) {
                if ($isAjax) {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'error' => $allocError]);
                    exit;
                }
                $_SESSION['error'] = $allocError;
                header('Location: ?controller=lmr&action=create');
                exit;
            }
        }

        try {
            $lmrId = $this->lmrModel->create($header, $items);
            if (!empty($allocs)) {
                $this->lmrModel->saveLotAllocations($lmrId, $this->linkLotAllocationsToItemRows($lmrId, $allocs));
            }
            $this->lmrModel->syncBulkLotRecord($lmrId, $header);
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => true, 'redirect' => '?controller=lmr&action=index']);
                exit;
            }
            $_SESSION['success'] = 'LMR created successfully.';
            header('Location: ?controller=lmr&action=index');
            exit;
        } catch (\Exception $e) {
            error_log('LmrController::store error: ' . $e->getMessage());
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'Failed to save LMR: ' . $e->getMessage()]);
                exit;
            }
            $_SESSION['error'] = 'Failed to save LMR: ' . $e->getMessage();
            header('Location: ?controller=lmr&action=create');
            exit;
        }
    }

    public function update() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ?controller=lmr&action=index');
            exit;
        }

        $isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH'])
              && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest';

        $lmrId = intval($_POST['lmr_id'] ?? 0);
        if (!$lmrId) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'Invalid LMR ID.']);
                exit;
            }
            $_SESSION['error'] = 'Invalid LMR ID.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }

        $order = $this->lmrModel->findById($lmrId);
        if (!$order) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'LMR not found.']);
                exit;
            }
            $_SESSION['error'] = 'LMR not found.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }

        $itemsJson = $_POST['line_items_json'] ?? '[]';
        $items = json_decode($itemsJson, true);
        if (!is_array($items)) {
            $items = [];
        }

        $customerId = $_POST['customer_id'] ?? $_POST['customer_code'] ?? null;
        $customer = null;
        if ($customerId) {
            foreach ($this->catalogModel->getCustomers() as $cust) {
                if ((string) $cust['customer_id'] === (string) $customerId) {
                    $customer = $cust;
                    break;
                }
            }
        }

        // Header form no longer posts these meta/schedule fields — preserve the
        // existing record values so editing doesn't silently reset them.
        $header = [
            'lmr_number' => trim($_POST['lmr_number'] ?? ''),
            'lmr_type' => isset($_POST['lmr_type']) && $_POST['lmr_type'] !== '' ? $_POST['lmr_type'] : ($order['lmr_type'] ?? 'Standard'),
            'lmr_site' => $_POST['lmr_site'] ?? '001 - Sterling Technopark',
            'order_date' => isset($_POST['order_date']) && $_POST['order_date'] !== '' ? $_POST['order_date'] : ($order['order_date'] ?? date('Y-m-d')),
            'due_date' => isset($_POST['due_date']) && $_POST['due_date'] !== '' ? $_POST['due_date'] : ($order['due_date'] ?? date('Y-m-d')),
            'planned_start_date' => isset($_POST['planned_start_date']) && $_POST['planned_start_date'] !== '' ? $_POST['planned_start_date'] : ($order['planned_start_date'] ?? date('Y-m-d')),
            'priority' => (int) ($_POST['priority'] ?? ($order['priority'] ?? 3)),
            'reference_no' => isset($_POST['reference_no']) ? $_POST['reference_no'] : ($order['reference_no'] ?? null),
            'lmr_status' => isset($_POST['lmr_status']) && $_POST['lmr_status'] !== '' ? $_POST['lmr_status'] : ($order['lmr_status'] ?? 'Planned'),
            'customer_id' => $customer['customer_id'] ?? null,
            'customer_code' => $customer['customer_code'] ?? ($_POST['customer_code'] ?? null),
            'customer_name' => $customer['customer_name'] ?? ($_POST['customer_name'] ?? null),
            'batch_lot_no' => $_POST['batch_lot_no'] ?? null,
            'lot_series' => $_POST['lot_series'] ?? null,
            'lot_number' => $_POST['lot_number'] ?? null,
            'date_started' => !empty($_POST['date_started']) ? $_POST['date_started'] : null,
            'date_finished' => !empty($_POST['date_finished']) ? $_POST['date_finished'] : null,
            'expiry_date' => !empty($_POST['expiry_date']) ? $_POST['expiry_date'] : null,
            'bom_code' => $_POST['bom_code'] ?? null,
            'item_code' => $_POST['item_code'] ?? null,
            'item_description' => $_POST['item_description'] ?? null,
            'qty_ordered' => ($_POST['qty_ordered'] ?? '') !== '' && ($_POST['qty_ordered'] ?? null) !== null ? (float) $_POST['qty_ordered'] : null,
            'po_number' => $_POST['po_number'] ?? null,
        ];

        if (empty($header['lmr_number'])) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'LMR Number is required.']);
                exit;
            }
            $_SESSION['error'] = 'LMR Number is required.';
            header('Location: ?controller=lmr&action=edit&id=' . $lmrId);
            exit;
        }

        if (empty($header['customer_id']) && empty($header['customer_code'])) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'Please select a customer.']);
                exit;
            }
            $_SESSION['error'] = 'Please select a customer.';
            header('Location: ?controller=lmr&action=edit&id=' . $lmrId);
            exit;
        }

        if (trim((string) ($header['lot_number'] ?? '')) === '') {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'Lot Number is required.']);
                exit;
            }
            $_SESSION['error'] = 'Lot Number is required.';
            header('Location: ?controller=lmr&action=edit&id=' . $lmrId);
            exit;
        }

        $bomError = $this->validateHeaderBom($header);
        if ($bomError !== null) {
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => $bomError]);
                exit;
            }
            $_SESSION['error'] = $bomError;
            header('Location: ?controller=lmr&action=edit&id=' . $lmrId);
            exit;
        }

        $header['bom_type'] = $this->lmrModel->getBomTypeByCode($header['bom_code']);
        $header['bulk_uom'] = $this->getBomParentUom($header['bom_code']);

        $allocs = $this->parseLotAllocations();
        if (!empty($allocs)) {
            $fgItemId = intval($this->lmrModel->getItemIdByBomCode($header['bom_code'] ?? ''));
            $allocError = $this->validateLotAllocations($allocs, $header, $fgItemId, $lmrId);
            if ($allocError !== null) {
                if ($isAjax) {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'error' => $allocError]);
                    exit;
                }
                $_SESSION['error'] = $allocError;
                header('Location: ?controller=lmr&action=edit&id=' . $lmrId);
                exit;
            }
        }

        try {
            $this->lmrModel->update($lmrId, $header, $items);
            if (!empty($allocs)) {
                $this->lmrModel->saveLotAllocations($lmrId, $this->linkLotAllocationsToItemRows($lmrId, $allocs));
            } else {
                // Cleared / no lots selected on save → drop previous selections
                $this->lmrModel->saveLotAllocations($lmrId, []);
            }
            // If this edit set the LMR to Released, consume the materials now
            // that the fresh lot allocations are saved (release button does the same).
            if (($header['lmr_status'] ?? '') === 'Released' && !$this->lmrModel->isMaterialsConsumed($lmrId)) {
                $this->lmrModel->consumeMaterials($lmrId);
                $this->notifyQcBulkReleased($lmrId, $header['bom_type'] ?? 'FG', $header['lmr_number'] ?? '', $header['lot_number'] ?? '');
            }
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => true, 'redirect' => '?controller=lmr&action=index']);
                exit;
            }
            $_SESSION['success'] = 'LMR updated successfully.';
            header('Location: ?controller=lmr&action=index');
            exit;
        } catch (\Exception $e) {
            error_log('LmrController::update error: ' . $e->getMessage());
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'error' => 'Failed to update LMR: ' . $e->getMessage()]);
                exit;
            }
            $_SESSION['error'] = 'Failed to update LMR: ' . $e->getMessage();
            header('Location: ?controller=lmr&action=edit&id=' . $lmrId);
            exit;
        }
    }

    public function edit() {
        $id = $_GET['id'] ?? 0;
        $order = $this->lmrModel->findById($id);
        if (!$order) {
            $_SESSION['error'] = 'LMR not found.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }
        // Released / Completed LMRs are locked — cancel first to edit.
        if (in_array($order['lmr_status'] ?? '', ['Released', 'Completed'], true)) {
            $_SESSION['error'] = 'LMR ' . htmlspecialchars($order['lmr_number']) . ' is ' . $order['lmr_status'] . ' and can no longer be edited. Cancel it first to make changes.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }

        $data = [
            'page_title' => 'Edit LMR',
            'lmr' => $order,
            'items' => $this->lmrModel->getItemsByLmrId($id),
            'customers' => $this->catalogModel->getCustomers(),
            'allItems' => $this->catalogModel->getLmrProductItems(),
            'boms' => $this->lmrModel->getActiveBoms(),
            'lot_allocations' => $this->lmrModel->getLotAllocations($id),
        ];

        $this->render('lmr_entry', $data);
    }

    public function release() {
        $id = intval($_GET['id'] ?? 0);
        if (!$id) {
            $_SESSION['error'] = 'Invalid LMR.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }
        $order = $this->lmrModel->findById($id);
        if (!$order) {
            $_SESSION['error'] = 'LMR not found.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }
        if (!in_array($order['lmr_status'] ?? '', ['Planned', 'Cancelled'], true)) {
            $_SESSION['error'] = 'Only Planned or Cancelled LMRs can be released.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }

        $breakdown = $this->lmrModel->getLmrBomBreakdown($id);
        $validation = $this->lmrModel->validateMoRelease($id);

        // Re-release context: was this LMR cancelled, and has it been edited
        // since? Compare the LMR's updated_at with the latest CANCEL audit
        // row — any edit after the cancel bumps updated_at past it.
        $isReRelease = ($order['lmr_status'] ?? '') === 'Cancelled';
        $unchangedSinceCancel = false;
        if ($isReRelease) {
            $lastCancelAt = $this->lmrModel->getLastCancelTime($id);
            if ($lastCancelAt !== null) {
                $unchangedSinceCancel = (strtotime($order['updated_at'] ?? '') <= strtotime($lastCancelAt));
            }
        }

        $data = [
            'page_title' => 'Confirm Release LMR',
            'lmr' => $order,
            'items' => $this->lmrModel->getItemsByLmrId($id),
            'breakdown' => $breakdown,
            'validation' => $validation,
            'isAdmin' => ($_SESSION['department'] ?? '') === 'admin',
            'isReRelease' => $isReRelease,
            'unchangedSinceCancel' => $unchangedSinceCancel,
        ];
        $this->render('lmr/release_confirm', $data);
    }

    public function releaseExecute() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ?controller=lmr&action=index');
            exit;
        }
        $id = intval($_POST['lmr_id'] ?? 0);
        if (!$id) {
            $_SESSION['error'] = 'Invalid LMR.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }
        $order = $this->lmrModel->findById($id);
        if (!$order) {
            $_SESSION['error'] = 'LMR not found.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }
        if (!in_array($order['lmr_status'] ?? '', ['Planned', 'Cancelled'], true)) {
            $_SESSION['error'] = 'Only Planned or Cancelled LMRs can be released.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }
        $isReRelease = ($order['lmr_status'] ?? '') === 'Cancelled';

        if (trim((string) ($order['lot_number'] ?? '')) === '') {
            $_SESSION['error'] = 'Cannot release LMR-' . htmlspecialchars($order['lmr_number']) . ': Lot Number is required. Edit the LMR to set its lot number first.';
            header('Location: ?controller=lmr&action=release&id=' . $id);
            exit;
        }

        $validation = $this->lmrModel->validateMoRelease($id);
        $isForceRelease = !empty($_POST['force_release']);
        $forceReason = trim($_POST['force_reason'] ?? '');
        $isAdmin = ($_SESSION['department'] ?? '') === 'admin';

        if (!$validation['valid']) {
            if ($isForceRelease && $isAdmin && !empty($forceReason)) {
                AuditModel::log(
                    $_SESSION['user_id'], 'FORCE_RELEASE', 'lmr',
                    'Force released LMR ' . $order['lmr_number'] . ' despite stock shortages. Reason: ' . $forceReason,
                    null,
                    ['shortages' => $validation['shortages'], 'reason' => $forceReason],
                    'lmr_order', $id
                );
            } else {
                $shortageList = '';
                foreach ($validation['shortages'] as $s) {
                    $shortageList .= "\n- " . $s['item_code'] . ' (' . ($s['item_description'] ?? '') . ')';
                    if (!empty($s['reason'])) {
                        $shortageList .= ' — ' . $s['reason'];
                    } else {
                        $shortageList .= ' — Short by ' . formatQty($s['short_by'], 2) . ' ' . ($s['uom'] ?? '');
                    }
                }
                $_SESSION['error'] = 'Cannot Release LMR-' . htmlspecialchars($order['lmr_number']) . ': Lacking Materials' . $shortageList;
                header('Location: ?controller=lmr&action=release&id=' . $id);
                exit;
            }
        }

        try {
            \App\Core\BaseModel::beginTransaction();

            // Re-release of a cancelled LMR: restore the operator's previous
            // lot selections so the same lots are issued again.
            if ($isReRelease) {
                $this->lmrModel->reactivateLotAllocations($id);
            }

            $this->lmrModel->updateStatus($id, 'Released');
            $this->lmrModel->consumeMaterials($id);

            \App\Core\BaseModel::commit();
        } catch (\Exception $e) {
            \App\Core\BaseModel::rollback();
            $_SESSION['error'] = 'Release failed: ' . $e->getMessage();
            header('Location: ?controller=lmr&action=release&id=' . $id);
            exit;
        }

        if (!$isForceRelease) {
            AuditModel::log(
                $_SESSION['user_id'], 'RELEASE', 'lmr',
                ($isReRelease ? 'Re-released LMR ' : 'Released LMR ') . $order['lmr_number'],
                null, ['lmr_status' => $order['lmr_status']],
                'lmr_order', $id
            );
        }

        $this->notifyQcBulkReleased($id, $order['bom_type'] ?? 'FG', $order['lmr_number'] ?? '', $order['lot_number'] ?? '');

        $_SESSION['success'] = 'LMR ' . htmlspecialchars($order['lmr_number']) . ($isReRelease ? ' re-released' : ' released') . ' successfully. Materials issued to production from inventory.';
        header('Location: ?controller=lmr&action=index');
        exit;
    }

    public function cancel() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ?controller=lmr&action=index');
            exit;
        }
        $id = intval($_POST['lmr_id'] ?? $_GET['id'] ?? 0);
        if (!$id) {
            $_SESSION['error'] = 'Invalid LMR.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }
        $order = $this->lmrModel->findById($id);
        if (!$order) {
            $_SESSION['error'] = 'LMR not found.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }

        if ($order['lmr_status'] !== 'Released') {
            $_SESSION['error'] = 'Only Released MOs can be cancelled.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }

        try {
            \App\Core\BaseModel::beginTransaction();

            if ($this->lmrModel->isMaterialsConsumed($id)) {
                $this->lmrModel->returnMaterials($id);
            } else {
                $this->lmrModel->deallocateMaterials($id);
            }
            $this->lmrModel->updateStatus($id, 'Cancelled');

            \App\Core\BaseModel::commit();
        } catch (\Exception $e) {
            \App\Core\BaseModel::rollback();
            $_SESSION['error'] = 'Cancel failed: ' . $e->getMessage();
            header('Location: ?controller=lmr&action=index');
            exit;
        }

        AuditModel::log(
            $_SESSION['user_id'], 'CANCEL', 'lmr',
            'Cancelled LMR ' . $order['lmr_number'] . ' and deallocated materials',
            null, ['lmr_status' => 'Released'],
            'lmr_order', $id
        );

        $_SESSION['success'] = 'LMR ' . htmlspecialchars($order['lmr_number']) . ' cancelled. Material allocations released.';
        header('Location: ?controller=lmr&action=index');
        exit;
    }

    public function printLmr() {
        $id = $_GET['id'] ?? 0;
        $order = $this->lmrModel->findById($id);
        if (!$order) {
            $_SESSION['error'] = 'LMR not found.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }

        $data = [
            'page_title' => 'LMR Print',
            'lmr' => $order,
            'items' => $this->lmrModel->getItemsForDisplay($id),
            'breakdown' => $this->lmrModel->getLmrBomBreakdown($id),
            'documentId' => 'LMR-' . $order['lmr_number'],
            'canPrint' => in_array($order['lmr_status'] ?? '', ['Released', 'Completed'], true),
        ];

        extract($data);
        include __DIR__ . "/../views/lmr_print.php";
        exit;
    }

    public function getBomBreakdown() {
        header('Content-Type: application/json');
        try {
            $lmrId = intval($_GET['lmr_id'] ?? 0);
            if ($lmrId <= 0) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid LMR ID']);
                exit;
            }
            $order = $this->lmrModel->findById($lmrId);
            if (!$order) {
                http_response_code(404);
                echo json_encode(['error' => 'LMR not found']);
                exit;
            }
            $breakdown = $this->lmrModel->getLmrBomBreakdown($lmrId);
            echo json_encode([
                'lmr' => $order,
                'breakdown' => $breakdown,
            ]);
        } catch (\Exception $e) {
            error_log('getBomBreakdown error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to load BOM breakdown']);
        }
        exit;
    }

    public function getBomByItem() {
        header('Content-Type: application/json');
        try {
            $itemId = intval($_GET['item_id'] ?? 0);
            $qty = floatval($_GET['qty'] ?? 0);
            if ($itemId <= 0) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid item ID']);
                exit;
            }
            if ($qty <= 0) {
                echo json_encode([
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
                    'no_bom' => false,
                    'not_found' => false,
                ]);
                exit;
            }
            $breakdown = $this->lmrModel->getBomBreakdownForItem($itemId, $qty);
            echo json_encode($breakdown);
        } catch (\Exception $e) {
            error_log('getBomByItem error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to load BOM data']);
        }
        exit;
    }

    public function view() {
        $id = intval($_GET['id'] ?? 0);
        $order = $this->lmrModel->findById($id);
        if (!$order) {
            $_SESSION['error'] = 'LMR not found.';
            header('Location: ?controller=lmr&action=index');
            exit;
        }

        $breakdown = $this->lmrModel->getLmrBomBreakdown($id);

        $data = [
            'page_title' => 'LMR Details',
            'lmr' => $order,
            'items' => $this->lmrModel->getItemsByLmrId($id),
            'breakdown' => $breakdown,
        ];
        $this->render('lmr/view', $data);
    }

    /**
     * JSON: next auto-generated bulk lot number for a BOM
     * ({BOM_CODE}-{MMDD}-{SERIAL}). GET ?controller=lmr&action=nextBulkLot&bom_code=
     */
    public function nextBulkLot() {
        header('Content-Type: application/json');
        try {
            $bomCode = trim((string) ($_GET['bom_code'] ?? ''));
            if ($bomCode === '') {
                http_response_code(400);
                echo json_encode(['error' => 'BOM code required']);
                exit;
            }
            echo json_encode([
                'bom_code' => $bomCode,
                'lot_number' => $this->lmrModel->nextBulkLotNumber($bomCode),
            ]);
        } catch (\Exception $e) {
            error_log('nextBulkLot error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to generate bulk lot number']);
        }
        exit;
    }

    /** UOM of the formulation parent item (for the QTY({UOM}) label + bulk lot record). */
    private function getBomParentUom($bomCode) {
        try {
            $stmt = \App\Core\BaseModel::getConnection()->prepare(
                "SELECT i.item_uom FROM fg_boms b JOIN items i ON i.item_id = b.fg_item_id
                 WHERE b.bom_code = :bom_code AND b.status = 'active' ORDER BY b.id ASC LIMIT 1"
            );
            $stmt->execute(['bom_code' => $bomCode]);
            return $stmt->fetchColumn() ?: null;
        } catch (\Exception $e) {
            return null;
        }
    }

    /** Ping QC when a Bulk (SFG) LMR is released — the lot awaits output QC. */
    private function notifyQcBulkReleased($lmrId, $bomType, $lmrNumber, $lotNumber) {
        if ($bomType !== 'BULK') {
            return;
        }
        try {
            \App\Helpers\NotificationHelper::create(
                'qc',
                'Bulk LMR Released',
                'Bulk LMR ' . $lmrNumber . ' (lot ' . $lotNumber . ') was released — record the actual output quantity in the LMR Bulk tab.',
                'qc',
                '?controller=qc&action=lmrBulk',
                $_SESSION['user_id'] ?? null
            );
        } catch (\Exception $e) {
            error_log('notifyQcBulkReleased error: ' . $e->getMessage());
        }
    }

    /**
     * JSON: FIFO-sorted available lots for one component item.
     * GET ?controller=lmr&action=getLotStock&item_id=&lmr_id=
     */
    public function getLotStock() {
        header('Content-Type: application/json');
        $itemId = intval($_GET['item_id'] ?? 0);
        $lmrId = intval($_GET['lmr_id'] ?? 0);
        if ($itemId <= 0) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid item ID']);
            exit;
        }
        try {
            $lots = $this->lmrModel->getAvailableLotsForItem($itemId, $lmrId);
            $stockSummary = $this->lmrModel->getItemStockSummary($itemId);
            $existing = [];
            if ($lmrId > 0) {
                foreach ($this->lmrModel->getLotAllocations($lmrId) as $a) {
                    if (intval($a['item_id']) === $itemId) {
                        $existing[] = [
                            'lot_number' => $a['lot_number'],
                            'allocated_qty' => floatval($a['allocated_qty']),
                        ];
                    }
                }
            }
            echo json_encode([
                'item_id' => $itemId,
                'soh' => $stockSummary['soh'],
                'allocated' => $stockSummary['allocated'],
                'available_stock' => $stockSummary['available_stock'],
                'lots' => $lots,
                'existing' => $existing,
            ]);
        } catch (\Exception $e) {
            error_log('getLotStock error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to load lots']);
        }
        exit;
    }

    /**
     * Validate operator-entered lot allocations against the BOM quantities
     * of the header formulation. Returns an error string or null.
     * Empty / no allocations → allocation is optional and passes.
     */
    private function validateLotAllocations(array $allocs, array $header, int $fgItemId, int $excludeLmrId = 0) {
        $qty = (float) ($header['qty_ordered'] ?? 0);
        if ($qty <= 0 || $fgItemId <= 0) {
            return 'Qty Ordered / formulation is required before allocating lots.';
        }
        // Group allocations per component item
        $byItem = [];
        foreach ($allocs as $a) {
            $itemId = intval($a['item_id'] ?? 0);
            $lot = trim((string) ($a['lot_number'] ?? ''));
            $q = floatval($a['allocated_qty'] ?? 0);
            if ($itemId <= 0 || $lot === '') {
                return 'Each lot allocation needs a valid lot number.';
            }
            if ($q <= 0) {
                return 'Lot allocation quantities must be greater than zero.';
            }
            $byItem[$itemId][] = $q;
        }
        if (empty($byItem)) {
            return null;
        }

        $breakdown = $this->lmrModel->getBomBreakdownForItem($fgItemId, $qty);
        $requiredMap = [];
        foreach (($breakdown['components'] ?? []) as $c) {
            $cid = intval($c['component_item_id'] ?? 0);
            if ($cid > 0) {
                $requiredMap[$cid] = round((float) $c['required_qty'], 4);
            }
        }

        foreach ($byItem as $itemId => $sums) {
            $allocated = round(array_sum($sums), 4);
            if (!isset($requiredMap[$itemId])) {
                return 'Allocated item is not a component of formulation "' . $header['bom_code'] . '".';
            }
            if ($allocated > $requiredMap[$itemId] + 1e-6) {
                return 'Allocated quantity (' . $allocated . ') exceeds the required quantity (' . $requiredMap[$itemId] . ').';
            }
            if ($allocated < $requiredMap[$itemId] - 1e-6) {
                return 'Allocated quantity (' . $allocated . ') does not match the required quantity (' . $requiredMap[$itemId] . ').';
            }
            // Ensure the lots still exist / have enough balance
            $lots = $this->lmrModel->getAvailableLotsForItem($itemId, $excludeLmrId ?: null);
            $availMap = [];
            foreach ($lots as $l) {
                $availMap[$l['lot_number']] = floatval($l['available_qty']);
            }
            $perLot = [];
            foreach ($byItem[$itemId] as $idx => $q) {
                $lot = trim((string) $allocs[$idx]['lot_number']);
                $perLot[$lot] = ($perLot[$lot] ?? 0) + $q;
            }
            foreach ($perLot as $lot => $q) {
                if (!isset($availMap[$lot])) {
                    return 'Lot "' . $lot . '" is no longer available for allocation.';
                }
                if ($q > $availMap[$lot] + 1e-6) {
                    return 'Requested ' . $q . ' from lot "' . $lot . '" exceeds its available ' . $availMap[$lot] . '.';
                }
            }
        }
        return null;
    }

    /**
     * Apply posted lot_allocations_json against a saved LMR.
     */
    private function parseLotAllocations() {
        $raw = $_POST['lot_allocations_json'] ?? '';
        $allocs = json_decode($raw, true);
        if (is_array($allocs)) {
            return array_values(array_filter($allocs, function ($a) {
                return is_array($a) && floatval($a['allocated_qty'] ?? 0) > 0
                    && trim((string) ($a['lot_number'] ?? '')) !== '' && intval($a['item_id'] ?? 0) > 0;
            }));
        }
        return [];
    }

    private function linkLotAllocationsToItemRows($lmrId, array $allocs) {
        $items = $this->lmrModel->getItemsByLmrId($lmrId);
        $lriByItem = [];
        foreach ($items as $item) {
            $lriByItem[intval($item['item_id'])] = intval($item['lri_id']);
        }
        foreach ($allocs as &$alloc) {
            $alloc['lri_id'] = $lriByItem[intval($alloc['item_id'])] ?? null;
        }
        return $allocs;
    }

    private function validateHeaderBom(array $header) {
        $qty = (float) ($header['qty_ordered'] ?? 0);
        if ($qty <= 0) {
            return 'Qty Ordered is required and must be greater than zero.';
        }
        $bomCode = $header['bom_code'] ?? '';
        if ($bomCode === '' || $bomCode === null) {
            return 'Formulation (BOM Code) is required so raw material availability can be checked.';
        }
        $itemId = $this->lmrModel->getItemIdByBomCode($bomCode);
        if (!$itemId) {
            return 'BOM "' . $bomCode . '" is not an active formulation in the system.';
        }
        $breakdown = $this->lmrModel->getBomBreakdownForItem($itemId, $qty);
        if (!empty($breakdown['no_bom']) || !empty($breakdown['not_found'])) {
            return 'BOM "' . $bomCode . '" is not an active formulation in the system.';
        }
        $short = [];
        foreach (($breakdown['components'] ?? []) as $c) {
            if ((float) ($c['shortage'] ?? 0) > 0) {
                $short[] = $c['item_code'] ?? ($c['item_description'] ?? 'unknown');
            }
        }
        if (!empty($short)) {
            return 'Cannot save: stock shortage exists for the following component items: ' . implode(', ', $short) . '.';
        }
        return null;
    }

    private function render($view, $data = []) {
        if (($_SESSION['department'] ?? '') === 'warehouse') {
            $role = RoleHelper::currentRole();
            $data['role'] = $role;
            $data['roleLabel'] = RoleHelper::label($role);
            $data['sideMenu'] = RoleHelper::warehouseMenu($role);
        }
        extract($data);
        ob_start();
        include __DIR__ . "/../views/{$view}.php";
        $content = ob_get_clean();
        include __DIR__ . "/../views/layouts/main.php";
    }
}
