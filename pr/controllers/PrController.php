<?php
namespace App\Controllers;

use App\Models\PurchaseRequestModel;
use App\Models\ProcurementPrModel;
use App\Models\GlAccountModel;
use App\Models\SupplierModel;
use App\Models\ItemImportModel;
use App\Models\AuditModel;
use App\Models\WarehouseModel;
use App\Core\BaseModel;

class PrController {
    private $prModel;

    private const ALLOWED_SIGN_TYPES = [
        'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf'
    ];
    private const MAX_SIGN_SIZE = 10 * 1024 * 1024; // 10MB

    public function __construct() {
        if (!isset($_SESSION['user_id'])) {
            header('Location: ?controller=auth&action=login');
            exit;
        }
        $this->prModel = new PurchaseRequestModel();
    }

    /** Requestor list — own PRs; procurement roles + System Admin see all. */
    public function index() {
        $statusFilter = $_GET['status'] ?? '';
        $seeAll = $this->isProcurementAllowed();
        $requests = $this->prModel->getRequests(
            $seeAll ? null : (int) ($_SESSION['user_id'] ?? 0),
            $statusFilter !== '' ? $statusFilter : null
        );
        $this->render('index', [
            'page_title'   => 'Purchase Request Form',
            'requests'     => $requests,
            'statusFilter' => $statusFilter,
            'seeAll'       => $seeAll,
            'canProcess'   => $this->isProcurementAllowed(),
            'isAdmin'      => ($_SESSION['department'] ?? '') === 'admin',
            'suppliers'    => (new SupplierModel())->getAll(true),
            // Formal PRs for In Process rows — the printer opens printPr for them.
            'prsByPrf'     => (new ProcurementPrModel())->getByPrfIds(array_map(
                fn($r) => (int) $r['pr_id'],
                array_filter($requests, fn($r) => $r['status'] === 'in_process')
            )),
            // Supplier-approval payload for the System Admin's ✓ modal.
            'approvalData' => $this->buildApprovalData($requests),
            'dept'         => $_SESSION['department'] ?? '',
            'today'        => date('Y-m-d'),
        ]);
    }

    /** Create a PR (POST from the Add Request modal). */
    public function create() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ?controller=pr');
            exit;
        }
        $purpose = trim($_POST['purpose'] ?? '');
        if ($purpose === '') {
            $_SESSION['error'] = 'Purpose / Project Name is required.';
            header('Location: ?controller=pr');
            exit;
        }
        $items = $this->collectItems();
        if (!$items) {
            $_SESSION['error'] = 'Add at least one line item.';
            header('Location: ?controller=pr');
            exit;
        }
        $header = [
            'pr_number'       => PurchaseRequestModel::nextPrNumber(date('Y')),
            // Empty-safe: layout modal-reset blanks the hidden field on close,
            // so '' must fall back to the session department, not win over it.
            'department'      => trim($_POST['department'] ?? '') ?: ($_SESSION['department'] ?? ''),
            'purpose'         => $purpose,
            'date_created'    => $_POST['date_created'] ?? date('Y-m-d'),
            'classification'  => in_array($_POST['classification'] ?? '', ['new', 'repeat_order'], true) ? $_POST['classification'] : 'new',
            'priority'        => in_array($_POST['priority'] ?? '', ['immediate', 'standard'], true) ? $_POST['priority'] : 'standard',
            'prepared_by'     => trim($_POST['prepared_by'] ?? '') ?: ($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''),
            'checked_by'      => trim($_POST['checked_by'] ?? '') ?: null,
            'approved_by_name'=> trim($_POST['approved_by'] ?? '') ?: 'Ferdinand Ginete',
            'received_by'     => trim($_POST['received_by'] ?? '') ?: null,
            'notes'           => trim($_POST['notes'] ?? '') ?: null,
            'created_by'      => (int) $_SESSION['user_id'],
        ];
        try {
            $prId = $this->prModel->createRequest($header, $items);
            AuditModel::log($_SESSION['user_id'], 'CREATE', 'pr', 'Created Purchase Request ' . $header['pr_number'] . ' (' . $header['purpose'] . ') with ' . count($items) . ' line item(s)', null, ['pr_number' => $header['pr_number']], 'purchase_request', $prId);
            $_SESSION['success'] = 'Purchase Request ' . $header['pr_number'] . ' submitted. Print it for supervisor and President signatures.';
        } catch (\Throwable $e) {
            error_log('PR create error: ' . $e->getMessage());
            $_SESSION['error'] = 'Failed to submit the purchase request.';
        }
        header('Location: ?controller=pr');
        exit;
    }

    /** JSON payload of a submitted PR for the Edit modal (creator only). */
    public function edit() {
        header('Content-Type: application/json');
        $pr = $this->prModel->getById((int) ($_GET['id'] ?? 0));
        if (!$pr || (int) $pr['created_by'] !== (int) $_SESSION['user_id'] || $pr['status'] !== 'pending') {
            http_response_code(404);
            echo json_encode(['error' => 'Purchase request not found or no longer editable.']);
            exit;
        }
        echo json_encode(['pr' => $pr, 'items' => $this->prModel->getItems((int) $pr['pr_id'])]);
        exit;
    }

    /** Update a submitted PR (POST from the Edit modal). Creator only. */
    public function update() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ?controller=pr');
            exit;
        }
        $prId = (int) ($_POST['pr_id'] ?? 0);
        $pr = $this->prModel->getById($prId);
        if (!$pr || (int) $pr['created_by'] !== (int) $_SESSION['user_id'] || $pr['status'] !== 'pending') {
            $_SESSION['error'] = 'Only your own pending requests can be edited.';
            header('Location: ?controller=pr');
            exit;
        }
        $purpose = trim($_POST['purpose'] ?? '');
        if ($purpose === '') {
            $_SESSION['error'] = 'Purpose / Project Name is required.';
            header('Location: ?controller=pr');
            exit;
        }
        $items = $this->collectItems();
        if (!$items) {
            $_SESSION['error'] = 'Add at least one line item.';
            header('Location: ?controller=pr');
            exit;
        }
        // Department, pr_number, status and created_by never change on edit.
        $header = [
            'purpose'          => $purpose,
            'date_created'     => $_POST['date_created'] ?? date('Y-m-d'),
            'classification'   => in_array($_POST['classification'] ?? '', ['new', 'repeat_order'], true) ? $_POST['classification'] : 'new',
            'priority'         => in_array($_POST['priority'] ?? '', ['immediate', 'standard'], true) ? $_POST['priority'] : 'standard',
            'prepared_by'      => trim($_POST['prepared_by'] ?? '') ?: ($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''),
            'checked_by'       => trim($_POST['checked_by'] ?? '') ?: null,
            'approved_by_name' => trim($_POST['approved_by'] ?? '') ?: 'Ferdinand Ginete',
            'received_by'      => trim($_POST['received_by'] ?? '') ?: null,
            'notes'            => trim($_POST['notes'] ?? '') ?: null,
        ];
        try {
            $this->prModel->updateRequest($prId, $header, $items);
            AuditModel::log($_SESSION['user_id'], 'UPDATE', 'pr', 'Edited Purchase Request ' . $pr['pr_number'] . ' (' . $header['purpose'] . ') with ' . count($items) . ' line item(s)', null, ['pr_number' => $pr['pr_number']], 'purchase_request', $prId);
            $_SESSION['success'] = 'Purchase Request ' . $pr['pr_number'] . ' updated.';
        } catch (\Throwable $e) {
            error_log('PR update error: ' . $e->getMessage());
            $_SESSION['error'] = 'Failed to update the purchase request.';
        }
        header('Location: ?controller=pr');
        exit;
    }

    /** Normalize the dynamic line-item rows submitted by the PR form. */
    private function collectItems(): array {
        $items = [];
        // Browsers submit these as arrays (name="field[]"); normalize in case
        // a single scalar value slips through (e.g. hand-crafted requests).
        $names  = (array) ($_POST['item_name'] ?? []);
        $codes  = (array) ($_POST['item_code'] ?? []);
        $ids    = (array) ($_POST['item_id'] ?? []);
        $specs  = (array) ($_POST['specs'] ?? []);
        $dims   = (array) ($_POST['dimension'] ?? []);
        $qtys   = (array) ($_POST['qty'] ?? []);
        $uoms   = (array) ($_POST['uom'] ?? []);
        $sups   = (array) ($_POST['preferred_supplier'] ?? []);
        foreach ($names as $i => $name) {
            if (trim((string) $name) === '') {
                continue;
            }
            $qty = (float) str_replace(',', '', (string) ($qtys[$i] ?? 0));
            $items[] = [
                'item_id'            => (int) ($ids[$i] ?? 0) ?: null,
                'item_code'          => trim((string) ($codes[$i] ?? '')),
                'item_name'          => trim((string) $name),
                'specs'              => trim((string) ($specs[$i] ?? '')),
                'dimension'          => trim((string) ($dims[$i] ?? '')),
                'qty'                => $qty,
                'uom'                => trim((string) ($uoms[$i] ?? '')),
                'preferred_supplier' => trim((string) ($sups[$i] ?? '')),
            ];
        }
        return $items;
    }

    /** JSON autocomplete from the Item Master List (items table only).
     *  Non-warehouse departments may only pick SUPPLIES items; free-text
     *  entry still allows items outside the master list. */
    public function searchItems() {
        header('Content-Type: application/json');
        $query = trim($_GET['q'] ?? '');
        $like = "%{$query}%";
        // Warehouse users and procurement viewers (Process modal) can pick any
        // item type; ordinary requestors are restricted to Supplies only.
        $suppliesOnly = ($_SESSION['department'] ?? '') !== 'warehouse' && !$this->isProcurementAllowed();
        $where = $suppliesOnly ? " AND item_type = 'SUPPLIES'" : '';
        if ($query === '') {
            $sql = "SELECT item_id, item_code, item_description, item_uom
                    FROM items WHERE `remove` = 0 AND status = 1{$where}
                    ORDER BY item_code ASC LIMIT 20";
            $stmt = BaseModel::getConnection()->prepare($sql);
            $stmt->execute();
        } else {
            $sql = "SELECT item_id, item_code, item_description, item_uom
                    FROM items WHERE `remove` = 0 AND status = 1{$where}
                    AND (item_code LIKE :q1 OR item_description LIKE :q2)
                    ORDER BY item_code ASC LIMIT 20";
            $stmt = BaseModel::getConnection()->prepare($sql);
            $stmt->execute(['q1' => $like, 'q2' => $like]);
        }
        echo json_encode($stmt->fetchAll());
        exit;
    }

    /** JSON autocomplete of active GL accounts for the Account Charged field
     *  on the Process modal — procurement viewers only. */
    public function searchGlAccounts() {
        header('Content-Type: application/json');
        if (!$this->isProcurementAllowed()) {
            http_response_code(403);
            echo json_encode(['error' => 'You do not have access to that feature.']);
            exit;
        }
        $query = trim($_GET['q'] ?? '');
        $like = "%{$query}%";
        $sql = "SELECT gl_account_code, gl_account_description
                FROM gl_accounts
                WHERE `remove` = 0 AND status = 1
                  AND (gl_account_code LIKE :q1 OR gl_account_description LIKE :q2)
                ORDER BY gl_account_code ASC
                LIMIT 20";
        $stmt = BaseModel::getConnection()->prepare($sql);
        $stmt->execute(['q1' => $like, 'q2' => $like]);
        echo json_encode($stmt->fetchAll());
        exit;
    }

    /** Approve (POST): requires the signed hardcopy scan. Creator only. */
    public function approve() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ?controller=pr');
            exit;
        }
        $prId = (int) ($_POST['pr_id'] ?? 0);
        $pr = $this->prModel->getById($prId);
        if (!$pr) {
            $_SESSION['error'] = 'Purchase request not found.';
            header('Location: ?controller=pr');
            exit;
        }
        if ((int) $pr['created_by'] !== (int) $_SESSION['user_id']) {
            $_SESSION['error'] = 'Only the requestor who created this PR can approve it.';
            header('Location: ?controller=pr');
            exit;
        }
        if ($pr['status'] !== 'submitted') {
            $_SESSION['error'] = 'This purchase request is already approved.';
            header('Location: ?controller=pr');
            exit;
        }
        if (!isset($_FILES['signed_file']) || $_FILES['signed_file']['error'] !== UPLOAD_ERR_OK) {
            $_SESSION['error'] = 'Attach the signed Purchase Request Form (scan/photo) to approve.';
            header('Location: ?controller=pr');
            exit;
        }
        $file = $_FILES['signed_file'];
        if (!in_array($file['type'], self::ALLOWED_SIGN_TYPES, true)) {
            $_SESSION['error'] = 'Invalid file type. Allowed: JPG, PNG, GIF, WebP, PDF.';
            header('Location: ?controller=pr');
            exit;
        }
        if ($file['size'] > self::MAX_SIGN_SIZE) {
            $_SESSION['error'] = 'File size must be less than 10MB.';
            header('Location: ?controller=pr');
            exit;
        }
        $uploadDir = __DIR__ . '/../../uploads/pr/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }
        $extension = pathinfo($file['name'], PATHINFO_EXTENSION);
        $fileName = 'signed_' . $prId . '_' . time() . '.' . $extension;
        if (!move_uploaded_file($file['tmp_name'], $uploadDir . $fileName)) {
            $_SESSION['error'] = 'Failed to save the attached file.';
            header('Location: ?controller=pr');
            exit;
        }
        $this->prModel->approveWithAttachment($prId, [
            'name' => $file['name'],
            'path' => 'uploads/pr/' . $fileName,
            'type' => $file['type'],
        ], (int) $_SESSION['user_id']);
        AuditModel::log($_SESSION['user_id'], 'UPDATE', 'pr', 'Approved Purchase Request ' . $pr['pr_number'] . ' with signed PRF attachment ' . $fileName, null, ['file' => $fileName], 'purchase_request', $prId);
        $_SESSION['success'] = 'Purchase Request ' . $pr['pr_number'] . ' approved and forwarded to Procurement.';
        header('Location: ?controller=pr');
        exit;
    }

    /** Standalone printable PRF (Cianan Corp. form, MPF-001-01). */
    public function print() {
        $prId = (int) ($_GET['id'] ?? 0);
        $pr = $this->prModel->getById($prId);
        if (!$pr) {
            $_SESSION['error'] = 'Purchase request not found.';
            header('Location: ?controller=pr');
            exit;
        }
        $items = $this->prModel->getItems($prId);
        extract(['pr' => $pr, 'items' => $items, 'quotes' => $this->prModel->getSuppliersForPr($prId)]);
        include __DIR__ . '/../views/print.php';
        exit;
    }

    /** Procurement queue — every status: pending (add suppliers+prices),
     *  submitted (awaiting requestor signatures), approved (create the PR),
     *  in_process (formal PR exists). */
    public function procurement() {
        if (!$this->isProcurementAllowed()) {
            $_SESSION['error'] = 'You do not have access to that feature.';
            header('Location: ' . \App\Helpers\RoleHelper::homeUrl());
            exit;
        }
        $this->render('procurement', [
            'page_title'    => 'Purchased Order — Procurement',
            // PO transaction log: rows born from the Create PO modal only
            // (source_ref = PRF # / MRP ref). MRP-Processed drafts and the
            // PRF request queue live elsewhere — quote & approve PRFs on
            // the Purchase Request Form page.
            'poRows'        => (new \App\Models\WarehouseModel())->getSourcedPoTransactions(),
            'suppliers'     => (new SupplierModel())->getAll(true),
            // Same roles the warehouse Purchasing PO create gate allows.
            'canCreatePo'   => ($_SESSION['department'] ?? '') === 'warehouse'
                && in_array(\App\Helpers\RoleHelper::currentRole(), ['whse_admin', 'whse_procurement'], true),
        ]);
    }

    /** Payload for the supplier-approval modal: per For Approval PRF, its
     *  line items each carrying their quoted suppliers. Used by the
     *  requestor list (the procurement queue now shows PO transactions). */
    private function buildApprovalData(array $requests): array {
        $approvalData = [];
        foreach ($requests as $r) {
            if ($r['status'] !== 'for_approval') {
                continue;
            }
            $quotesByItem = [];
            foreach ($this->prModel->getSuppliersForPr((int) $r['pr_id']) as $q) {
                $quotesByItem[(int) $q['pri_id']][] = [
                    'id'            => (int) $q['id'],
                    'supplier_name' => $q['supplier_name'] ?? ('Supplier #' . $q['supplier_id']),
                    'price'         => (float) $q['price'],
                ];
            }
            $itemRows = [];
            foreach ($this->prModel->getItems((int) $r['pr_id']) as $it) {
                $itemRows[] = [
                    'pri_id'    => (int) $it['pri_id'],
                    'item_name' => $it['item_name'],
                    'qty'       => $it['qty'],
                    'uom'       => $it['uom'],
                    'quotes'    => $quotesByItem[(int) $it['pri_id']] ?? [],
                ];
            }
            $approvalData[(int) $r['pr_id']] = $itemRows;
        }
        return $approvalData;
    }

    /** Supplier & price entry (procurement): pending -> submitted. The quotes
     *  are saved on the request, which returns to the requestor to print,
     *  sign and approve. Strictly pending — submitted is locked. */
    public function supplierSubmit() {
        if (!$this->isProcurementAllowed()) {
            $_SESSION['error'] = 'You do not have access to that feature.';
            header('Location: ' . \App\Helpers\RoleHelper::homeUrl());
            exit;
        }
        $back = (($_POST['back'] ?? 'queue') === 'list')
            ? '?controller=pr'
            : '?controller=pr&action=procurement';
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ' . $back);
            exit;
        }

        $prId = (int) ($_POST['prf_id'] ?? 0);
        $pr = $prId > 0 ? $this->prModel->getById($prId) : null;
        if (!$pr) {
            $_SESSION['error'] = 'Purchase request not found.';
            header('Location: ' . $back);
            exit;
        }
        if ($pr['status'] !== 'pending') {
            $_SESSION['error'] = 'Only pending requests can be quoted. This request is already with the requestor.';
            header('Location: ' . $back);
            exit;
        }

        $supplierModel = new SupplierModel();
        $priIds = (array) ($_POST['pri_id'] ?? []);
        $supplierIds = (array) ($_POST['supplier_id'] ?? []);
        $prices = (array) ($_POST['price'] ?? []);

        // Every line item of this request must end up quoted.
        $itemIds = [];
        foreach ($this->prModel->getItems($prId) as $it) {
            $itemIds[(int) $it['pri_id']] = true;
        }
        if (!$itemIds) {
            $_SESSION['error'] = 'This request has no line items.';
            header('Location: ' . $back);
            exit;
        }

        $rows = [];
        $quoted = [];
        foreach ($supplierIds as $i => $sid) {
            $sid = (int) $sid;
            $priceRaw = trim((string) ($prices[$i] ?? ''));
            $priId = (int) ($priIds[$i] ?? 0);
            if ($sid <= 0 && $priceRaw === '') {
                continue; // untouched draft row
            }
            if (!isset($itemIds[$priId])) {
                $_SESSION['error'] = 'Invalid line item on one of the supplier rows.';
                header('Location: ' . $back);
                exit;
            }
            if ($sid <= 0) {
                $_SESSION['error'] = 'Select a supplier for every priced row.';
                header('Location: ' . $back);
                exit;
            }
            $supplier = $supplierModel->getById($sid);
            if (!$supplier || !$supplier['status']) {
                $_SESSION['error'] = 'One of the selected suppliers is invalid or inactive.';
                header('Location: ' . $back);
                exit;
            }
            if ($priceRaw === '' || !is_numeric($priceRaw) || (float) $priceRaw < 0) {
                $_SESSION['error'] = 'A price greater than or equal to 0 is required for ' . $supplier['supplier_name'] . '.';
                header('Location: ' . $back);
                exit;
            }
            $rows[] = [
                'pri_id'      => $priId,
                'supplier_id' => $sid,
                'price'       => (float) $priceRaw,
            ];
            $quoted[$priId] = true;
        }

        $unquoted = 0;
        foreach (array_keys($itemIds) as $pid) {
            if (empty($quoted[$pid])) {
                $unquoted++;
            }
        }
        if ($unquoted > 0) {
            $_SESSION['error'] = 'Add at least one supplier and price for every requested item — ' . $unquoted . ' item(s) still unquoted.';
            header('Location: ' . $back);
            exit;
        }

        try {
            $this->prModel->replaceSuppliers($prId, $rows, (int) $_SESSION['user_id']);
            if (!$this->prModel->markForApproval($prId)) {
                $_SESSION['error'] = 'This request is no longer pending.';
                header('Location: ' . $back);
                exit;
            }
            AuditModel::log($_SESSION['user_id'], 'UPDATE', 'pr',
                'Added ' . count($rows) . ' supplier quote(s) across ' . count($quoted) . ' item(s) to ' . $pr['pr_number'] . ' and forwarded it to the System Admin (pending -> for_approval)',
                ['status' => 'pending'],
                ['status' => 'for_approval', 'suppliers' => array_map(fn($r) => ['pri_id' => $r['pri_id'], 'supplier_id' => $r['supplier_id'], 'price' => $r['price']], $rows)],
                'purchase_request', $prId);
            $_SESSION['success'] = $pr['pr_number'] . ' quoted with ' . count($rows) . ' supplier quote(s) across ' . count($quoted) . ' item(s) — sent to the System Admin to approve the supplier(s).';
        } catch (\Throwable $e) {
            error_log('supplierSubmit error: ' . $e->getMessage());
            $_SESSION['error'] = 'Failed to save supplier quotes.';
        }
        header('Location: ' . $back);
        exit;
    }

    /** System Admin picks one or more approved suppliers for every line item
     *  (each with an optional remark):
     *  for_approval -> submitted (back to the requestor to print/sign). */
    public function approveSuppliers() {
        if (($_SESSION['department'] ?? '') !== 'admin') {
            $_SESSION['error'] = 'Only the System Admin can approve suppliers.';
            header('Location: ' . \App\Helpers\RoleHelper::homeUrl());
            exit;
        }
        $back = '?controller=pr&action=procurement';
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ' . $back);
            exit;
        }

        $prId = (int) ($_POST['prf_id'] ?? 0);
        $pr = $prId > 0 ? $this->prModel->getById($prId) : null;
        if (!$pr) {
            $_SESSION['error'] = 'Purchase request not found.';
            header('Location: ' . $back);
            exit;
        }
        if ($pr['status'] !== 'for_approval') {
            $_SESSION['error'] = 'Only requests in For Approval status can be approved.';
            header('Location: ' . $back);
            exit;
        }

        // Existing quotes grouped by line item — every quoted item must be
        // covered by at least one approved supplier.
        $quotesByItem = [];
        foreach ($this->prModel->getSuppliersForPr($prId) as $q) {
            $quotesByItem[(int) $q['pri_id']][] = (int) $q['id'];
        }
        if (!$quotesByItem) {
            $_SESSION['error'] = 'This request has no supplier quotes to approve.';
            header('Location: ' . $back);
            exit;
        }

        // Only quote ids belonging to this PR count.
        $validIds = [];
        foreach ($quotesByItem as $quoteIds) {
            foreach ($quoteIds as $qid) {
                $validIds[$qid] = true;
            }
        }
        $chosen = array_values(array_intersect(
            array_unique(array_map('intval', array_filter((array) ($_POST['approved_quote_id'] ?? '')))),
            array_keys($validIds)
        ));
        $chosenSet = array_flip($chosen);
        foreach ($quotesByItem as $priId => $quoteIds) {
            $picked = 0;
            foreach ($quoteIds as $qid) {
                if (isset($chosenSet[$qid])) {
                    $picked++;
                }
            }
            if ($picked < 1) {
                $_SESSION['error'] = 'Select at least one supplier for every requested item.';
                header('Location: ' . $back);
                exit;
            }
        }

        // Per-supplier remarks — only the chosen quotes keep theirs.
        $remarks = [];
        $rawRemarks = (array) ($_POST['approved_remark'] ?? []);
        foreach ($chosen as $qid) {
            $remark = trim(strip_tags((string) ($rawRemarks[$qid] ?? ($rawRemarks[(string) $qid] ?? ''))));
            $remarks[$qid] = mb_substr($remark, 0, 500);
        }

        try {
            $conn = \App\Core\BaseModel::getConnection();
            $conn->beginTransaction();

            // Clear every quote of this PR, then flag the chosen ones with
            // their remark (parameterized per quote id).
            $clear = $conn->prepare(
                "UPDATE purchase_request_suppliers
                 SET is_approved = 0, approval_remark = NULL
                 WHERE pr_id = :pr_id"
            );
            $clear->execute(['pr_id' => $prId]);

            $approve = $conn->prepare(
                "UPDATE purchase_request_suppliers
                 SET is_approved = 1, approval_remark = :remark
                 WHERE id = :id AND pr_id = :pr_id"
            );
            foreach ($chosen as $qid) {
                $approve->execute([
                    'remark' => $remarks[$qid] !== '' ? $remarks[$qid] : null,
                    'id'     => $qid,
                    'pr_id'  => $prId,
                ]);
            }

            if (!$this->prModel->markSubmitted($prId)) {
                $conn->rollBack();
                $_SESSION['error'] = 'This request is no longer awaiting supplier approval.';
                header('Location: ' . $back);
                exit;
            }
            $conn->commit();

            AuditModel::log($_SESSION['user_id'], 'UPDATE', 'pr',
                'Approved supplier(s) for ' . $pr['pr_number'] . ' (' . count($chosen) . ' quote(s) across ' . count($quotesByItem) . ' line item(s)) and returned it to the requestor (for_approval -> submitted)',
                ['status' => 'for_approval'],
                ['status' => 'submitted', 'approved_quote_ids' => $chosen, 'approval_remarks' => $remarks],
                'purchase_request', $prId);
            $_SESSION['success'] = 'Supplier(s) approved for ' . $pr['pr_number'] . ' — the request now goes to the requestor to print, sign and approve.';
        } catch (\Throwable $e) {
            if (isset($conn) && $conn->inTransaction()) {
                $conn->rollBack();
            }
            error_log('approveSuppliers error: ' . $e->getMessage());
            $_SESSION['error'] = 'Failed to approve suppliers.';
        }
        header('Location: ' . $back);
        exit;
    }

    /** Can the current user access Procurement PR actions? */
    private function isProcurementAllowed(): bool {
        $role = $_SESSION['role'] ?? '';
        $department = $_SESSION['department'] ?? '';
        return ($department === 'admin')
            || ($department === 'warehouse' && in_array($role, ['whse_procurement', 'whse_admin'], true));
    }

    /** JSON: fresh supplier details (TIN / address / payment terms) for the
     *  Create PO modal — always reads the current Supplier Details values. */
    public function supplierInfo() {
        header('Content-Type: application/json');
        if (!$this->isProcurementAllowed()) {
            http_response_code(403);
            echo json_encode(['error' => 'You do not have access to that feature.']);
            exit;
        }
        $s = (new SupplierModel())->getById((int) ($_GET['id'] ?? 0));
        if (!$s) {
            http_response_code(404);
            echo json_encode(['error' => 'Supplier not found.']);
            exit;
        }
        echo json_encode([
            'success' => true,
            'tin'     => (string) ($s['tax_id_number'] ?? ''),
            'address' => (string) ($s['address'] ?? ''),
            'terms'   => (string) ($s['credit_term'] ?? ''),
        ]);
        exit;
    }

    /** JSON source browser for Create PO:
     *  no id  → {sources:[…]}  (type=prf → submitted/approved PRFs;
     *                           type=mrp → System-Admin-approved MRP runs)
     *  with id → {items:[…]}   (PRF lines + their approved supplier/price;
     *                           MRP run components + qty/price) */
    public function poSourceData() {
        header('Content-Type: application/json');
        if (!$this->isProcurementAllowed()) {
            http_response_code(403);
            echo json_encode(['error' => 'You do not have access to that feature.']);
            exit;
        }
        $type = trim($_GET['type'] ?? '');
        if (!in_array($type, ['prf', 'mrp'], true)) {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid source type.']);
            exit;
        }
        $id = (int) ($_GET['id'] ?? 0);
        $conn = BaseModel::getConnection();

        if ($id <= 0) {
            if ($type === 'prf') {
                $rows = $conn->query(
                    "SELECT pr.pr_id, pr.pr_number, pr.purpose, u.full_name
                     FROM purchase_requests pr
                     LEFT JOIN users u ON u.user_id = pr.created_by
                     WHERE pr.remove = 0 AND pr.status IN ('submitted','approved')
                       AND EXISTS (SELECT 1 FROM purchase_request_items pri
                                   WHERE pri.pr_id = pr.pr_id
                                     AND NOT EXISTS (SELECT 1 FROM supplier_orders so
                                                     WHERE so.remove = 0
                                                       AND so.status NOT IN ('cancelled','rejected')
                                                       AND so.source_ref = pr.pr_number
                                                       AND so.item_id = pri.item_id))
                     ORDER BY pr.pr_id DESC"
                )->fetchAll();
                $sources = [];
                foreach ($rows as $r) {
                    $sources[] = [
                        'id'    => (int) $r['pr_id'],
                        'code'  => (string) $r['pr_number'],
                        'label' => $r['pr_number'] . ' — ' . $r['purpose']
                            . ($r['full_name'] ? ' · ' . $r['full_name'] : ''),
                    ];
                }
            } else {
                $rows = $conn->query(
                    "SELECT run_id, mrp_ref, fg_code
                     FROM mrp_runs
                     WHERE (approval_status = 'approved'
                            AND EXISTS (SELECT 1 FROM mrp_run_items ri
                                        JOIN items i ON i.item_id = ri.component_item_id AND i.remove = 0
                                        WHERE ri.run_id = mrp_runs.run_id
                                          AND NOT EXISTS (SELECT 1 FROM supplier_orders so
                                                          WHERE so.remove = 0
                                                            AND so.status NOT IN ('cancelled','rejected')
                                                            AND so.item_id = ri.component_item_id
                                                            AND (so.source_ref = mrp_runs.mrp_ref
                                                                 OR (so.mrp_run_id = mrp_runs.run_id AND so.status <> 'requested')))))
                           -- Requisition runs whose supplier(s) the System Admin
                           -- approved — these convert into POs from this modal.
                           OR EXISTS (SELECT 1 FROM supplier_orders so
                                      WHERE so.mrp_run_id = mrp_runs.run_id
                                        AND so.status = 'supplier_approved' AND so.remove = 0)
                     ORDER BY run_id DESC"
                )->fetchAll();
                $sources = [];
                foreach ($rows as $r) {
                    $sources[] = [
                        'id'    => (int) $r['run_id'],
                        'code'  => (string) $r['mrp_ref'],
                        'label' => $r['mrp_ref'] . ($r['fg_code'] ? ' — ' . $r['fg_code'] : ''),
                    ];
                }
            }
            echo json_encode(['success' => true, 'sources' => $sources]);
            exit;
        }

        if ($type === 'prf') {
            // PRF lines still awaiting a PO (no live PO line for this item yet).
            $stmt = $conn->prepare(
                "SELECT pri.pri_id, pri.item_id, pri.item_code, pri.item_name, pri.qty, pri.uom
                 FROM purchase_request_items pri
                 JOIN purchase_requests pr ON pr.pr_id = pri.pr_id AND pr.remove = 0
                 WHERE pri.pr_id = :pr_id
                   AND NOT EXISTS (SELECT 1 FROM supplier_orders so
                                   WHERE so.remove = 0
                                     AND so.status NOT IN ('cancelled','rejected')
                                     AND so.source_ref = pr.pr_number
                                     AND so.item_id = pri.item_id)
                 ORDER BY pri.sort_order ASC, pri.pri_id ASC"
            );
            $stmt->execute(['pr_id' => $id]);
            $items = [];
            $priIds = [];
            foreach ($stmt->fetchAll() as $r) {
                $priId = (int) $r['pri_id'];
                $priIds[$priId] = true;
                $items[] = [
                    'pri_id'      => $priId,
                    'item_id'     => $r['item_id'] !== null ? (int) $r['item_id'] : null,
                    'code'        => (string) ($r['item_code'] ?? ''),
                    'name'        => (string) ($r['item_name'] ?? ''),
                    'qty'         => (float) $r['qty'],
                    'uom'         => (string) ($r['uom'] ?? ''),
                    'supplier_id' => null,
                    'supplier'    => '',
                    'price'       => null,
                    'selectable'  => $r['item_id'] !== null,
                    'suppliers'   => [],
                ];
            }
            // EVERY System-Admin-approved quote per line — the modal lets the
            // buyer split the line qty across several of them.
            if ($priIds) {
                $in = implode(',', array_fill(0, count($priIds), '?'));
                $q = $conn->prepare(
                    "SELECT ps.pri_id, ps.supplier_id, ps.price, ps.approval_remark, s.supplier_name
                     FROM purchase_request_suppliers ps
                     JOIN suppliers s ON s.supplier_id = ps.supplier_id
                     WHERE ps.pri_id IN ({$in}) AND ps.is_approved = 1 AND ps.remove = 0
                     ORDER BY ps.id ASC"
                );
                $q->execute(array_keys($priIds));
                $byPri = [];
                foreach ($q->fetchAll() as $row) {
                    $byPri[(int) $row['pri_id']][] = [
                        'id'     => (int) $row['supplier_id'],
                        'name'   => (string) $row['supplier_name'],
                        'price'  => (float) $row['price'],
                        'remark' => (string) ($row['approval_remark'] ?? ''),
                    ];
                }
                foreach ($items as &$it) {
                    $quotes = $byPri[$it['pri_id']] ?? [];
                    $it['suppliers'] = $quotes;
                    if ($quotes) {
                        // First approved quote = legacy single-supplier fields
                        // (header prefill / MRP-style consumers).
                        $it['supplier_id'] = $quotes[0]['id'];
                        $it['supplier']    = $quotes[0]['name'];
                        $it['price']       = $quotes[0]['price'];
                    }
                }
                unset($it);
            }
            // Hydrate TIN / address / terms of ALL approved suppliers so the
            // modal header fills instantly (no follow-up fetch).
            $detailIds = [];
            foreach ($items as $it) {
                foreach (($it['suppliers'] ?? []) as $sq) {
                    $detailIds[$sq['id']] = true;
                }
            }
            if ($detailIds) {
                $in = implode(',', array_fill(0, count($detailIds), '?'));
                $dq = $conn->prepare(
                    "SELECT supplier_id, tax_id_number, address, credit_term
                     FROM suppliers WHERE supplier_id IN ({$in})"
                );
                $dq->execute(array_keys($detailIds));
                $detail = [];
                foreach ($dq->fetchAll() as $d) {
                    $detail[(int) $d['supplier_id']] = $d;
                }
                foreach ($items as &$it) {
                    foreach ($it['suppliers'] as &$sq) {
                        $d = $detail[$sq['id']] ?? null;
                        $sq['tax']     = $d['tax_id_number'] ?? '';
                        $sq['address'] = $d['address'] ?? '';
                        $sq['terms']   = $d['credit_term'] ?? '';
                    }
                    unset($sq);
                    $d = !empty($it['supplier_id']) ? ($detail[$it['supplier_id']] ?? null) : null;
                    $it['supplier_tax']    = $d['tax_id_number'] ?? '';
                    $it['supplier_address'] = $d['address'] ?? '';
                    $it['supplier_terms']  = $d['credit_term'] ?? '';
                }
                unset($it);
            }
        } else {
            // Supplier-approved lines first — the normal flow (procurement
            // assigns the supplier → SysAdmin approves → Create PO here):
            // each line carries its approved supplier, split qty and price.
            $apStmt = $conn->prepare(
                "SELECT so.item_id, so.quantity, so.unit_cost, so.uom,
                        so.supplier_name,
                        (SELECT s.supplier_id FROM suppliers s
                         WHERE s.supplier_name = so.supplier_name AND s.remove = 0
                         ORDER BY s.supplier_id ASC LIMIT 1) AS supplier_id,
                        i.item_code, i.item_description
                 FROM supplier_orders so
                 JOIN items i ON i.item_id = so.item_id
                 WHERE so.mrp_run_id = :run_id
                   AND so.status = 'supplier_approved' AND so.remove = 0
                 ORDER BY so.supplier_order_id ASC"
            );
            $apStmt->execute(['run_id' => $id]);
            $approvedRows = $apStmt->fetchAll();
            $items = [];
            if ($approvedRows) {
                foreach ($approvedRows as $r) {
                    $items[] = [
                        'item_id'    => (int) $r['item_id'],
                        'code'       => (string) $r['item_code'],
                        'name'       => (string) $r['item_description'],
                        'qty'        => (float) $r['quantity'],
                        'uom'        => (string) ($r['uom'] ?? ''),
                        'supplier_id'=> $r['supplier_id'] !== null ? (int) $r['supplier_id'] : null,
                        'supplier'   => (string) $r['supplier_name'],
                        'price'      => $r['unit_cost'] !== null ? (float) $r['unit_cost'] : null,
                        'selectable' => true,
                    ];
                }
            } else {
            // Zero-lacking runs: MRP run components (System-Admin-approved
            // run) — components already turned into PO lines drop out.
            $stmt = $conn->prepare(
                "SELECT ri.component_item_id AS item_id, i.item_code, i.item_description,
                        i.item_uom, ri.total_reqt AS qty, i.item_amount AS price
                 FROM mrp_run_items ri
                 JOIN items i ON i.item_id = ri.component_item_id
                 JOIN mrp_runs r ON r.run_id = ri.run_id
                 WHERE ri.run_id = :run_id AND i.remove = 0
                   AND NOT EXISTS (SELECT 1 FROM supplier_orders so
                                   WHERE so.remove = 0
                                     AND so.status NOT IN ('cancelled','rejected')
                                     AND so.item_id = ri.component_item_id
                                     AND (so.source_ref = r.mrp_ref
                                          OR (so.mrp_run_id = ri.run_id AND so.status <> 'requested')))
                 ORDER BY ri.id ASC"
            );
            $stmt->execute(['run_id' => $id]);
            $items = [];
            foreach ($stmt->fetchAll() as $r) {
                $items[] = [
                    'item_id'    => (int) $r['item_id'],
                    'code'       => (string) $r['item_code'],
                    'name'       => (string) $r['item_description'],
                    'qty'        => (float) $r['qty'],
                    'uom'        => (string) ($r['item_uom'] ?? ''),
                    'supplier_id'=> null,
                    'supplier'   => '',
                    'price'      => $r['price'] !== null ? (float) $r['price'] : null,
                    'selectable' => true,
                ];
            }
            }
        }
        echo json_encode(['success' => true, 'items' => $items]);
        exit;
    }

    /** JSON: PRF + line items (with default supplier/price prefill) for the
     *  supplier & price modal; also carries the next formal PR number and
     *  site list for reference. */
    public function prfData() {
        header('Content-Type: application/json');
        if (!$this->isProcurementAllowed()) {
            http_response_code(403);
            echo json_encode(['error' => 'You do not have access to Procurement PRs.']);
            exit;
        }
        $prf = $this->prModel->getById((int) ($_GET['id'] ?? 0));
        if (!$prf || !in_array($prf['status'], ['pending', 'submitted', 'approved', 'in_process'], true)) {
            http_response_code(404);
            echo json_encode(['error' => 'Purchase request not found.']);
            exit;
        }
        $prModel = new ProcurementPrModel();
        $items = $this->prModel->getItems((int) $prf['pr_id']);
        // Default supplier + current price per line (Process modal prefill).
        $defaults = (new ItemImportModel())->getItemsDefaults(array_column($items, 'item_id'));
        foreach ($items as &$it) {
            $d = $defaults[(int) ($it['item_id'] ?? 0)] ?? null;
            $it['default_supplier_id'] = $d['supplier_id'] ?? null;
            $it['current_price'] = $d['item_amount'] ?? null;
        }
        unset($it);
        echo json_encode([
            'prf'       => $prf,
            'items'     => $items,
            'pr_number' => ProcurementPrModel::nextPrNumber(),
            'sites'     => ProcurementPrModel::PO_SITES,
        ]);
        exit;
    }

    /** Standalone printable Purchase Requisition (PR###### ERP format). */
    public function printPr() {
        $prModel = new ProcurementPrModel();
        $pr = $prModel->getById((int) ($_GET['id'] ?? 0));
        if (!$pr) {
            $_SESSION['error'] = 'Purchase requisition not found.';
            header('Location: ?controller=pr');
            exit;
        }
        // Procurement/admin, or the requestor who created the source PRF —
        // the Purchase Request list's printer opens this for In Process rows.
        $allowed = $this->isProcurementAllowed();
        if (!$allowed && !empty($pr['prf_id'])) {
            $prf = $this->prModel->getById((int) $pr['prf_id']);
            $allowed = $prf && (int) $prf['created_by'] === (int) $_SESSION['user_id'];
        }
        if (!$allowed) {
            $_SESSION['error'] = 'You do not have access to that feature.';
            header('Location: ' . \App\Helpers\RoleHelper::homeUrl());
            exit;
        }
        $items = $prModel->getItems((int) $pr['pr_id']);
        $prModel->markPrinted((int) $pr['pr_id']);
        $pr['printed'] = 1;
        $sites = ProcurementPrModel::PO_SITES;
        $poSite = $sites[$pr['po_site_code']] ?? reset($sites);
        $shipTo = $sites[$pr['ship_to_code']] ?? reset($sites);
        extract(['pr' => $pr, 'items' => $items, 'poSite' => $poSite, 'shipTo' => $shipTo,
                 'poSiteCode' => $pr['po_site_code'], 'shipToCode' => $pr['ship_to_code']]);
        include __DIR__ . '/../views/print_pr.php';
        exit;
    }

    /** Soft-delete own submitted PR. */
    public function delete() {
        $prId = (int) ($_GET['id'] ?? 0);
        $pr = $this->prModel->getById($prId);
        if ($pr && (int) $pr['created_by'] === (int) $_SESSION['user_id'] && $pr['status'] === 'pending') {
            $this->prModel->softDelete($prId);
            AuditModel::log($_SESSION['user_id'], 'DELETE', 'pr', 'Deleted Purchase Request ' . $pr['pr_number'], null, null, 'purchase_request', $prId);
            $_SESSION['success'] = 'Purchase Request ' . $pr['pr_number'] . ' deleted.';
        } else {
            $_SESSION['error'] = 'Only your own pending requests can be deleted.';
        }
        header('Location: ?controller=pr');
        exit;
    }

    /**
     * Render a PR view inside the logged-in user's own department layout so
     * the full role-based sidebar (Customer PO, Deliveries, Purchasing PO,
     * Approvals, ...) stays intact while on the Purchase Request page.
     * Every department layout already highlights Purchase Request as active
     * when ?controller=pr is requested.
     */
    private function render($view, $data = []) {
        $department = $_SESSION['department'] ?? '';
        switch ($department) {
            case 'admin':
                $layout = __DIR__ . '/../../admin/views/layouts/main.php';
                break;
            case 'production':
                $layout = __DIR__ . '/../../production/views/layouts/main.php';
                break;
            case 'finance':
                $layout = __DIR__ . '/../../finance/views/layouts/main.php';
                break;
            case 'qa':
                $layout = __DIR__ . '/../../qa/views/layouts/main.php';
                break;
            case 'rnd':
                $layout = __DIR__ . '/../../rnd/views/layouts/main.php';
                break;
            case 'qc':
                $layout = __DIR__ . '/../../qc/views/layouts/main.php';
                break;
            case 'warehouse':
                $layout = __DIR__ . '/../../warehouse/views/layouts/main.php';
                break;
            default:
                // Unknown/blank department: standard warehouse layout with
                // only the items a non-warehouse requestor is allowed to see.
                $layout = __DIR__ . '/../../warehouse/views/layouts/main.php';
                break;
        }
        if ($department === 'warehouse') {
            $role = \App\Helpers\RoleHelper::currentRole();
            $data['role'] = $role;
            $data['roleLabel'] = \App\Helpers\RoleHelper::label($role);
            $data['sideMenu'] = \App\Helpers\RoleHelper::warehouseMenu($role);
            try {
                $warehouseModel = new WarehouseModel();
                $data['mrpApprovalCount'] = $warehouseModel->getMrpApprovalCount('whse');
                $data['isMrpApprover'] = $warehouseModel->isWarehouseApprover($_SESSION['user_id'] ?? null);
            } catch (\Throwable $e) {
                $data['mrpApprovalCount'] = 0;
                $data['isMrpApprover'] = false;
            }
        } elseif ($department === '' || $department === null) {
            $data['sideMenu'] = \App\Helpers\RoleHelper::warehouseMenu(null);
        }
        extract($data);
        ob_start();
        include __DIR__ . "/../views/{$view}.php";
        $content = ob_get_clean();
        include $layout;
    }
}
