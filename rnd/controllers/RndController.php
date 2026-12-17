<?php
namespace App\Controllers;

use App\Models\ItemModel;
use App\Models\WarehouseModel;
use App\Models\BomModel;
use App\Models\ItemImportModel;
use App\Models\SupplierModel;
use App\Helpers\Pagination;
use App\Models\AuditModel;
use App\Helpers\SpreadsheetReader;

class RndController {
    private $itemModel;
    private $warehouseModel;
    private $bomModel;
    private $itemImportModel;
    private $supplierModel;
    private $lmrModel;

    public function __construct() {
        if (!isset($_SESSION['user_id'])) {
            header('Location: ?controller=auth&action=login');
            exit;
        }
        if (($_SESSION['department'] ?? '') !== 'rnd') {
            $_SESSION['error'] = 'Unauthorized access';
            header('Location: ' . \App\Helpers\RoleHelper::homeUrl());
            exit;
        }
        $this->itemModel = new ItemModel();
        $this->warehouseModel = new WarehouseModel();
        $this->bomModel = new BomModel();
        $this->itemImportModel = new ItemImportModel();
        $this->supplierModel = new SupplierModel();
        $this->lmrModel = new \App\Models\LmrProcedureModel();
    }

    public function index() {
        $this->boms();
    }

    // â”€â”€â”€ Raw Materials Management â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    // â”€â”€â”€ Raw Materials (Deprecated â€” use Warehouse Items module) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function rawMaterials() {
        $_SESSION['error'] = 'Items (RM PM FG) are now managed under Warehouse.';
        header('Location: ?controller=rnd&action=items');
        exit;
    }

    public function rawMaterialCreate() { $this->rawMaterials(); }
    public function rawMaterialUpdate() { $this->rawMaterials(); }
    public function rawMaterialDelete() { $this->rawMaterials(); }
    public function rawMaterialToggleStatus() { $this->rawMaterials(); }
    public function rawMaterialImportPreview() { $this->rawMaterials(); }
    public function rawMaterialImportConfirm() { $this->rawMaterials(); }

    // â”€â”€â”€ BOM Management â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function boms() {
        $search = $_GET['search'] ?? '';
        $filters = [];
        if ($search) $filters['search'] = $search;

        $hasFilters = ($search !== '');
        if ($hasFilters) {
            $all = $this->bomModel->getAllFiltered($filters);
            $data['boms'] = $all;
            $data['page'] = 1;
            $data['totalPages'] = 1;
            $data['total'] = count($all);
        } else {
            $all = $this->bomModel->getAll();
            $pagination = Pagination::paginate($all, 15);
            $data['boms'] = $pagination['items'];
            $data['page'] = $pagination['page'];
            $data['totalPages'] = $pagination['totalPages'];
            $data['total'] = $pagination['total'];
        }
        $data['search'] = $search;
        $data['allItems'] = $this->itemModel->getAll(false);
        // Active BOM count per FG/SFG â€” drives the "Existing BOM" badge in the
        // Create New BOM dropdown (complete, unlike a page slice of $boms).
        $data['itemBomCounts'] = $this->bomModel->getItemBomCounts();
        $conn = \App\Core\BaseModel::getConnection();
        $stmt = $conn->prepare("SELECT item_id, item_code, item_description, item_uom, item_type
            FROM items WHERE item_type IN ('RM','PM','SFG') AND status = 1 AND `remove` = 0
            ORDER BY item_code ASC");
        $stmt->execute();
        $data['allIngredients'] = $stmt->fetchAll();
        $data['customers'] = $this->warehouseModel->getCustomers();
        $data['page_title'] = 'BOM Components';
        $this->render('boms/index', $data);
    }

    // JSON: primary (default) active BOM of an FG/SFG + its components, used by
    // the Create New BOM modal to pre-fill header fields and ingredient rows
    // when the selected item already has a formulation.
    public function getPrimaryBomDetails() {
        header('Content-Type: application/json');
        try {
            $fgItemId = intval($_GET['fg_item_id'] ?? 0);
            if ($fgItemId <= 0) {
                throw new \Exception('Finished good is required.');
            }
            $details = $this->bomModel->getPrimaryBomDetails($fgItemId);
            if (!$details) {
                echo json_encode(['success' => false, 'error' => 'No active BOM found for this item.']);
                exit;
            }
            echo json_encode(['success' => true] + $details);
        } catch (\Exception $e) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    public function bomCreate() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                $fgItemId = $_POST['fg_item_id'] ?? null;
                $bomCode = trim($_POST['bom_code'] ?? '');
                $fillVolume = floatval($_POST['fill_volume'] ?? 0);
                $uom = trim($_POST['uom'] ?? 'PCS');
                $batchUnitDivisor = floatval($_POST['batch_unit_divisor'] ?? 1000);
                $standardBatchQty = floatval($_POST['standard_batch_qty'] ?? 0);
                $customerIdInput = trim($_POST['customer_id'] ?? '');
                if (!$fgItemId) {
                    throw new \Exception("Finished good item is required.");
                }
                if ($bomCode === '') {
                    throw new \Exception("BOM Code is required.");
                }
                if ($customerIdInput === '') {
                    throw new \Exception("Customer is required.");
                }
                if (!ctype_digit($customerIdInput) || !$this->warehouseModel->getCustomerById((int)$customerIdInput)) {
                    throw new \Exception("Please select a valid customer.");
                }
                $customerId = (int)$customerIdInput;
                if ($fillVolume <= 0) {
                    throw new \Exception("Fill volume must be greater than 0.");
                }
                if ($batchUnitDivisor <= 0) {
                    $batchUnitDivisor = 1000;
                }
                if ($standardBatchQty <= 0) {
                    throw new \Exception("Standard batch qty must be greater than 0.");
                }
                // Multi-BOM: several formulations per FG are allowed; only the
                // BOM code itself must stay unique for that finished good.
                if ($this->bomModel->bomCodeExistsForItem($fgItemId, $bomCode)) {
                    throw new \Exception("BOM code \"{$bomCode}\" already exists for this finished good. Use a different BOM code.");
                }

                $componentItemIds = $_POST['component_item_id'] ?? [];
                $componentDosages = $_POST['component_dosage'] ?? [];
                $componentWastages = $_POST['component_wastage'] ?? [];
                $componentPhases = $_POST['component_phase_code'] ?? [];
                $componentUoms = $_POST['component_uom'] ?? [];

                $items = [];
                if (!empty($componentItemIds)) {
                    foreach ($componentItemIds as $idx => $itemId) {
                        $itemId = intval($itemId);
                        $dosage = floatval($componentDosages[$idx] ?? 0);
                        $wastage = floatval($componentWastages[$idx] ?? 0);
                        $phaseCode = trim($componentPhases[$idx] ?? '');
                        $componentUom = mb_substr(trim($componentUoms[$idx] ?? ''), 0, 50);
                        if ($itemId > 0 && $dosage > 0) {
                            if ($phaseCode === '') {
                                throw new \Exception("Phase / Comp Code is required for every component.");
                            }
                            $items[] = [
                                'item_id' => $itemId,
                                'dosage_rate' => $dosage,
                                'wastage_allowance_pct' => $wastage,
                                'phase_code' => $phaseCode,
                                'uom' => $componentUom
                            ];
                        }
                    }
                }

                if (empty($items)) {
                    throw new \Exception("Please add at least one component with a valid dosage.");
                }

                $bomId = $this->bomModel->create($fgItemId, $bomCode, $fillVolume, $uom ?: 'PCS', $batchUnitDivisor, false, $customerId, 'active', $standardBatchQty);
                $this->bomModel->replaceBomItems($bomId, $items);

                AuditModel::log($_SESSION['user_id'], 'CREATE', 'rnd',
                    'Created BOM for item #' . $fgItemId . ' with ' . count($items) . ' components',
                    null, ['fg_item_id' => $fgItemId, 'bom_code' => $bomCode, 'customer_id' => $customerId, 'fill_volume' => $fillVolume, 'uom' => $uom, 'batch_unit_divisor' => $batchUnitDivisor, 'standard_batch_qty' => $standardBatchQty, 'components' => count($items)],
                    'bom', $bomId);

                $_SESSION['success'] = 'BOM created with ' . count($items) . ' components';
                header('Location: ?controller=rnd&action=boms');
                exit;
            } catch (\Exception $e) {
                $_SESSION['error'] = $e->getMessage();
                header('Location: ?controller=rnd&action=boms');
                exit;
            }
        }
        header('Location: ?controller=rnd&action=boms');
        exit;
    }

    public function bomEdit() {
        $id = $_GET['id'] ?? null;
        $data['bom'] = $this->bomModel->getById($id);
        if (!$data['bom']) {
            $_SESSION['error'] = 'BOM not found';
            header('Location: ?controller=rnd&action=boms');
            exit;
        }
        $data['bomItems'] = $this->bomModel->getItemsByBomId($id);
        $data['allItems'] = $this->itemModel->getAll(false);
        $conn = \App\Core\BaseModel::getConnection();
        $stmt = $conn->prepare("SELECT item_id, item_code, item_description, item_uom, item_type
            FROM items WHERE item_type IN ('RM','PM','SFG') AND status = 1 AND `remove` = 0
            ORDER BY item_code ASC");
        $stmt->execute();
        $data['allIngredients'] = $stmt->fetchAll();
        $data['customers'] = $this->warehouseModel->getCustomers();
        $data['page_title'] = 'Edit BOM - ' . ($data['bom']['fg_name'] ?? '');
        $this->render('boms/edit', $data);
    }

    public function bomUpdate() {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                $id = $_POST['bom_id'] ?? null;
                $fgItemId = $_POST['fg_item_id'] ?? null;
                $bomCode = trim($_POST['bom_code'] ?? '');
                $fillVolume = floatval($_POST['fill_volume'] ?? 0);
                $uom = trim($_POST['uom'] ?? 'PCS');
                $batchUnitDivisor = floatval($_POST['batch_unit_divisor'] ?? 1000);
                $standardBatchQty = floatval($_POST['standard_batch_qty'] ?? 0);
                $customerIdInput = trim($_POST['customer_id'] ?? '');
                if (!$fgItemId) {
                    throw new \Exception("Finished good item is required.");
                }
                if ($bomCode === '') {
                    throw new \Exception("BOM Code is required.");
                }
                if ($customerIdInput === '') {
                    throw new \Exception("Customer is required.");
                }
                if (!ctype_digit($customerIdInput) || !$this->warehouseModel->getCustomerById((int)$customerIdInput)) {
                    throw new \Exception("Please select a valid customer.");
                }
                $customerId = (int)$customerIdInput;
                if ($fillVolume <= 0) {
                    throw new \Exception("Fill volume must be greater than 0.");
                }
                if ($batchUnitDivisor <= 0) {
                    $batchUnitDivisor = 1000;
                }
                if ($standardBatchQty <= 0) {
                    throw new \Exception("Standard batch qty must be greater than 0.");
                }
                $this->bomModel->update($id, $fgItemId, $bomCode, $fillVolume, $uom ?: 'PCS', $batchUnitDivisor, true, $customerId, 'active', $standardBatchQty);
                AuditModel::log($_SESSION['user_id'], 'UPDATE', 'rnd', 'Updated BOM #' . $id, null, ['fg_item_id' => $fgItemId, 'bom_code' => $bomCode, 'customer_id' => $customerId, 'fill_volume' => $fillVolume, 'uom' => $uom, 'batch_unit_divisor' => $batchUnitDivisor, 'standard_batch_qty' => $standardBatchQty], 'bom', $id);
                $_SESSION['success'] = 'BOM updated';
            } catch (\Exception $e) {
                $_SESSION['error'] = $e->getMessage();
            }
        }
        header('Location: ?controller=rnd&action=bomEdit&id=' . ($_POST['bom_id'] ?? ''));
        exit;
    }

    public function bomDelete() {
        $id = $_GET['id'] ?? null;
        try {
            $old = $this->bomModel->getById($id);
            $this->bomModel->delete($id);
            AuditModel::log($_SESSION['user_id'], 'DELETE', 'rnd', 'Deleted BOM: ' . ($old['fg_name'] ?? $id), $old, null, 'bom', $id);
            $_SESSION['success'] = 'BOM deleted';
        } catch (\Exception $e) {
            $_SESSION['error'] = 'Failed to delete BOM: ' . $e->getMessage();
        }
        header('Location: ?controller=rnd&action=boms');
        exit;
    }

    public function bomAddItem() {
        header('Content-Type: application/json');
        try {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['error' => 'Method not allowed']);
                exit;
            }
            $bomId = $_POST['bom_id'] ?? null;
            $itemId = $_POST['item_id'] ?? null;
            $dosageRate = $_POST['dosage_rate'] ?? 0;
            $wastagePct = $_POST['wastage_allowance_pct'] ?? 0;
            $phaseCode = trim($_POST['phase_code'] ?? '');
            $uom = mb_substr(trim($_POST['uom'] ?? ''), 0, 50);

            if (!$bomId || !$itemId) {
                http_response_code(400);
                echo json_encode(['error' => 'BOM ID and ingredient item are required']);
                exit;
            }
            if ($phaseCode === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Phase / Comp Code is required']);
                exit;
            }

            $result = $this->bomModel->addItem($bomId, $itemId, $dosageRate, $wastagePct, $phaseCode, $uom);
            AuditModel::log($_SESSION['user_id'], 'CREATE', 'rnd', 'Added ingredient to BOM #' . $bomId, null, ['item_id' => $itemId, 'dosage_rate' => $dosageRate, 'phase_code' => $phaseCode, 'uom' => $uom], 'bom_item', $result);
            echo json_encode(['success' => true, 'id' => $result]);
        } catch (\Exception $e) {
            error_log('bomAddItem error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to add item: ' . $e->getMessage()]);
        }
        exit;
    }

    public function bomUpdateItem() {
        header('Content-Type: application/json');
        try {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['error' => 'Method not allowed']);
                exit;
            }
            $bomItemId = $_POST['bom_item_id'] ?? null;
            $itemId = $_POST['item_id'] ?? null;
            $dosageRate = $_POST['dosage_rate'] ?? 0;
            $wastagePct = $_POST['wastage_allowance_pct'] ?? 0;
            $phaseCode = trim($_POST['phase_code'] ?? '');
            $uom = mb_substr(trim($_POST['uom'] ?? ''), 0, 50);

            if (!$bomItemId || !$itemId) {
                http_response_code(400);
                echo json_encode(['error' => 'BOM item ID and ingredient item are required']);
                exit;
            }
            if ($phaseCode === '') {
                http_response_code(400);
                echo json_encode(['error' => 'Phase / Comp Code is required']);
                exit;
            }

            $result = $this->bomModel->updateItem($bomItemId, $itemId, $dosageRate, $wastagePct, $phaseCode, $uom);
            echo json_encode(['success' => true]);
        } catch (\Exception $e) {
            error_log('bomUpdateItem error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to update item']);
        }
        exit;
    }

    public function bomRemoveItem() {
        header('Content-Type: application/json');
        try {
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['error' => 'Method not allowed']);
                exit;
            }
            $itemId = $_POST['item_id'] ?? null;
            if (!$itemId) {
                http_response_code(400);
                echo json_encode(['error' => 'Item ID required']);
                exit;
            }
            $this->bomModel->removeItem($itemId);
            echo json_encode(['success' => true]);
        } catch (\Exception $e) {
            error_log('bomRemoveItem error: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Failed to remove item']);
        }
        exit;
    }

    // ─── BOM Calculator (standalone, nothing is saved) ───────────────────────

    public function bomCalculator() {
        $data['page_title'] = 'BOM Calculator';

        $allBoms = $this->bomModel->getAll();
        $data['boms'] = array_values(array_filter($allBoms, function ($b) {
            return ($b['status'] ?? 'active') === 'active';
        }));

        $bomId = isset($_GET['bom_id']) && $_GET['bom_id'] !== '' ? intval($_GET['bom_id']) : null;
        $targetQty = isset($_GET['target_qty']) && $_GET['target_qty'] !== '' ? floatval($_GET['target_qty']) : null;
        $calculate = !empty($_GET['calculate']);

        $data['selectedBomId'] = $bomId;
        $data['targetQty'] = $targetQty;
        $data['didCalculate'] = $calculate;
        $data['calcHeader'] = null;
        $data['calcRows'] = [];

        if ($calculate && $bomId && $targetQty !== null && $targetQty > 0) {
            $bom = $this->bomModel->getById($bomId);
            if ($bom) {
                $fillVolume = floatval($bom['fill_volume'] ?? 1) ?: 1;
                $uom = $bom['uom'] ?? 'PCS';
                $divisor = floatval($bom['batch_unit_divisor'] ?? 1000) ?: 1000;
                $isLegacy = !empty($bom['is_legacy_formula']);

                $components = $this->bomModel->getItemsByBomId($bomId);
                $rows = [];
                foreach ($components as $comp) {
                    $dosage = floatval($comp['dosage_rate'] ?? 0);
                    $wastage = floatval($comp['wastage_allowance_pct'] ?? 0);
                    $type = strtoupper($comp['item_type'] ?? '');

                    if ($isLegacy) {
                        $base = $dosage * ($targetQty / $fillVolume);
                    } elseif ($type === 'RM' || $type === 'SFG') {
                        $base = (($targetQty * $fillVolume) / $divisor) * ($dosage / 100);
                    } else {
                        $base = $targetQty * $dosage;
                    }
                    $required = $base * (1 + $wastage / 100);

                    $rows[] = [
                        'item_code' => $comp['rm_code'],
                        'item_description' => $comp['rm_name'],
                        'item_type' => $comp['item_type'] ?? '-',
                        'uom' => $comp['uom'] ?? $comp['rm_uom'],
                        'dosage_rate' => $dosage,
                        'wastage_allowance_pct' => $wastage,
                        'required_qty' => $required,
                    ];
                }

                $data['calcHeader'] = [
                    'bom_id' => (int) $bom['id'],
                    'bom_code' => $bom['bom_code'],
                    'fg_code' => $bom['fg_code'],
                    'fg_name' => $bom['fg_name'],
                    'fg_item_type' => $bom['fg_item_type'] ?? 'FG',
                    'fg_item_uom' => $bom['fg_item_uom'] ?? null,
                    'fill_volume' => $fillVolume,
                    'uom' => $uom,
                    'batch_unit_divisor' => $divisor,
                    'is_legacy_formula' => $isLegacy,
                    'target_qty' => $targetQty,
                ];
                $data['calcRows'] = $rows;
            }
        }

        $this->render('boms/calculator', $data);
    }

    public function whereUsed() {
        header('Content-Type: application/json');
        $itemId = $_GET['item_id'] ?? null;
        if (!$itemId) {
            echo json_encode([]);
            exit;
        }
        $results = $this->bomModel->getBomsByItem($itemId);
        echo json_encode($results);
        exit;
    }

    // â”€â”€â”€ Bulk Import: BOM Components â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function bomImportPreview() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_FILES['import_file'])) {
            $_SESSION['error'] = 'No file uploaded.';
            header('Location: ?controller=rnd&action=boms');
            exit;
        }

        $file = $_FILES['import_file'];
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['csv', 'xlsx'])) {
            $_SESSION['error'] = 'Only .csv and .xlsx files are supported.';
            header('Location: ?controller=rnd&action=boms');
            exit;
        }
        if ($file['size'] > 5 * 1024 * 1024) {
            $_SESSION['error'] = 'File size must be less than 5MB.';
            header('Location: ?controller=rnd&action=boms');
            exit;
        }

        try {
            $tempPath = sys_get_temp_dir() . '/' . uniqid('bom_') . '.' . $ext;
            move_uploaded_file($file['tmp_name'], $tempPath);
            $rows = SpreadsheetReader::read($tempPath);
            unlink($tempPath);
        } catch (\Exception $e) {
            if (isset($tempPath) && file_exists($tempPath)) unlink($tempPath);
            $_SESSION['error'] = 'Failed to read file: ' . $e->getMessage();
            header('Location: ?controller=rnd&action=boms');
            exit;
        }

        if (empty($rows)) {
            error_log('BOM Import: 0 rows. File: ' . $file['name'] . ' | Ext: ' . $ext);
            $_SESSION['error'] = 'No data rows found. Ensure Row 1 has headers.';
            header('Location: ?controller=rnd&action=boms');
            exit;
        }
        error_log('BOM Import: Headers: ' . json_encode(array_keys($rows[0])) . ' | Rows: ' . count($rows));

        $conn = \App\Core\BaseModel::getConnection();
        $preview = [];

        foreach ($rows as $idx => $row) {
            $rowNum = $idx + 2;
            $errors = [];
            $fgCode = trim($row['fg_item_code'] ?? '');
            $bomCode = trim($row['bom_code'] ?? '');
            $rmCode = trim($row['rm_code'] ?? '');
            $dosage = floatval($row['dosage_rate'] ?? 0);
            $wastage = floatval($row['wastage_pct'] ?? 0);
            $phaseCode = trim($row['phase_code'] ?? '');
            if ($phaseCode === '') $phaseCode = '101';

            if ($fgCode === '') $errors[] = 'FG_ITEM_CODE is required';
            if ($bomCode === '') $errors[] = 'BOM_CODE is required';
            if ($rmCode === '') $errors[] = 'RM_CODE is required';
            if ($dosage <= 0) $errors[] = 'DOSAGE_RATE must be > 0';

            $fgItem = null;
            if ($fgCode !== '') {
                $stmt = $conn->prepare("SELECT item_id, item_code, item_description FROM items WHERE item_code = :code AND `remove` = 0");
                $stmt->execute(['code' => $fgCode]);
                $fgItem = $stmt->fetch();
                if (!$fgItem) $errors[] = 'FG item not found: ' . htmlspecialchars($fgCode);
            }

            $rmItem = null;
            if ($rmCode !== '') {
                $stmt = $conn->prepare("SELECT item_id, item_code, item_description FROM items WHERE item_code = :code AND item_type IN ('RM','PM','SFG') AND `remove` = 0");
                $stmt->execute(['code' => $rmCode]);
                $rmItem = $stmt->fetch();
                if (!$rmItem) $errors[] = 'Ingredient item not found: ' . htmlspecialchars($rmCode);
            }

            $existingBom = null;
            if ($fgItem) {
                $existingBom = $this->bomModel->getBomForItem($fgItem['item_id']);
            }

            $preview[] = [
                'row' => $rowNum,
                'fg_item_code' => $fgCode,
                'fg_item_id' => $fgItem['item_id'] ?? null,
                'fg_name' => $fgItem['item_description'] ?? '',
                'bom_code' => $bomCode,
                'rm_code' => $rmCode,
                'item_id' => $rmItem['item_id'] ?? null,
                'item_name' => $rmItem['item_description'] ?? '',
                'dosage_rate' => $dosage,
                'wastage_pct' => $wastage,
                'phase_code' => $phaseCode,
                'existing_bom_id' => $existingBom['id'] ?? null,
                'status' => $existingBom ? 'update' : 'new',
                'errors' => $errors,
            ];
        }

        $_SESSION['import_preview_bom'] = $preview;
        $validRows = array_filter($preview, fn($r) => empty($r['errors']));
        $fgGroups = [];
        foreach ($validRows as $r) {
            $fgGroups[$r['fg_item_code']] = true;
        }
        $data['preview'] = $preview;
        $data['fgCount'] = count($fgGroups);
        $data['lineCount'] = count($validRows);
        $data['errorCount'] = count(array_filter($preview, fn($r) => !empty($r['errors'])));
        $data['page_title'] = 'Import BOM Components - Preview';
        $this->render('boms/import_preview', $data);
    }

    public function bomImportConfirm() {
        $preview = $_SESSION['import_preview_bom'] ?? null;
        if (!$preview) {
            $_SESSION['error'] = 'No import data found. Please upload again.';
            header('Location: ?controller=rnd&action=boms');
            exit;
        }
        unset($_SESSION['import_preview_bom']);

        $validRows = array_filter($preview, fn($r) => empty($r['errors']));
        $fgGroups = [];
        foreach ($validRows as $r) {
            $fgGroups[$r['fg_item_code']][] = $r;
        }

        $bomsCreated = 0;
        $bomsUpdated = 0;
        $lineCount = 0;
        $errors = count(array_filter($preview, fn($r) => !empty($r['errors'])));

        foreach ($fgGroups as $fgCode => $group) {
            $first = $group[0];
            try {
                $bomId = $first['existing_bom_id'];
                if ($bomId) {
                    // Preserve existing header basis + legacy flag on import
                    $existing = $this->bomModel->getById($bomId);
                    $this->bomModel->update(
                        $bomId,
                        $first['fg_item_id'],
                        $first['bom_code'] ?: ($existing['bom_code'] ?? ''),
                        floatval($existing['fill_volume'] ?? 1.0),
                        $existing['uom'] ?? 'PCS',
                        floatval($existing['batch_unit_divisor'] ?? 1000),
                        false
                    );
                    $bomsUpdated++;
                } else {
                    // Imported recipes are not fill-volume based â†’ legacy formula
                    $bomId = $this->bomModel->create($first['fg_item_id'], $first['bom_code'], 1.0, 'PCS', 1000, true);
                    $bomsCreated++;
                }

                $items = [];
                foreach ($group as $r) {
                    if ($r['item_id']) {
                        $items[] = [
                            'item_id' => $r['item_id'],
                            'dosage_rate' => $r['dosage_rate'],
                            'wastage_allowance_pct' => $r['wastage_pct'],
                            'phase_code' => $r['phase_code'] ?? '101'
                        ];
                        $lineCount++;
                    }
                }
                $this->bomModel->replaceBomItems($bomId, $items);
            } catch (\Exception $e) {
                $errors++;
            }
        }

        AuditModel::log($_SESSION['user_id'], 'IMPORT', 'rnd', "Bulk imported BOMs: {$bomsCreated} created, {$bomsUpdated} updated, {$lineCount} line items, {$errors} errors", null, ['boms_created' => $bomsCreated, 'boms_updated' => $bomsUpdated, 'line_items' => $lineCount, 'errors' => $errors], 'bom', null);
        $_SESSION['success'] = "BOM import complete: {$bomsCreated} created, {$bomsUpdated} updated, {$lineCount} line items imported";
        header('Location: ?controller=rnd&action=boms');
        exit;
    }

    // --- Items (RM PM FG) moved to Warehouse module ---

    public function items() {
        $search = trim($_GET['search'] ?? '');
        $typeFilter = trim($_GET['item_type'] ?? '');
        $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
        if ($page < 1) $page = 1;
        $perPage = 20;

        // R&D list + type filter never include SUPPLIES
        if ($typeFilter === 'SUPPLIES') $typeFilter = '';
        $filters = [];
        if ($search !== '') $filters['search'] = $search;
        if ($typeFilter !== '' && $typeFilter !== 'All Types') $filters['item_type'] = $typeFilter;
        $filters['exclude_supplies'] = true;

        $total = $this->itemImportModel->countWithStock($filters);
        $totalPages = max(1, (int)ceil($total / $perPage));
        if ($page > $totalPages) $page = $totalPages;
        $offset = ($page - 1) * $perPage;

        $data['items'] = $this->itemImportModel->getAllWithStock($filters, $perPage, $offset);
        $data['page'] = $page;
        $data['totalPages'] = $totalPages;
        $data['total'] = $total;
        $data['search'] = $search;
        $data['typeFilter'] = $typeFilter;
        $data['canEdit'] = false;
        $data['canEditItem'] = true;
        // R&D can create items â€” but never SUPPLIES-type ones (see storeItem)
        $data['canAddItem'] = true;
        $data['itemsController'] = 'rnd';
        // Supplier dropdown for the edit modal (all non-deleted; inactive
        // labeled in the view so an existing link is never silently dropped).
        $data['suppliers'] = $this->supplierModel->getAll(false);
        $data['page_title'] = 'Item Master List';
        $this->renderWarehouse('items/index', $data);
    }

    // â”€â”€â”€ Create Item (Add Item modal â€” shared view, R&D copy) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    public function storeItem() {
        $back = '?controller=rnd&action=items';
        $qs = [];
        foreach (['back_search' => 'search', 'back_type' => 'item_type', 'back_page' => 'page'] as $get => $out) {
            $val = trim($_GET[$get] ?? '');
            if ($val !== '' && $val !== '0') {
                $qs[$out] = $val;
            }
        }
        if ($qs) $back .= '&' . http_build_query($qs);

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ' . $back);
            exit;
        }
        if (($_SESSION['department'] ?? '') !== 'rnd') {
            $_SESSION['error'] = 'Unauthorized access';
            header('Location: ' . $back);
            exit;
        }

        $code = trim($_POST['code'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $type = strtoupper(trim($_POST['type'] ?? ''));
        $uom = trim($_POST['uom'] ?? '');
        $supIds = isset($_POST['suppliers']) && is_array($_POST['suppliers']) ? $_POST['suppliers'] : [];
        $supPrices = isset($_POST['prices']) && is_array($_POST['prices']) ? $_POST['prices'] : [];
        $defaultRaw = trim($_POST['default_supplier_id'] ?? '');

        if ($code === '' || $description === '' || $uom === '') {
            $_SESSION['error'] = 'Item code, description and UOM are required.';
            header('Location: ' . $back);
            exit;
        }
        // R&D never creates SUPPLIES-type items
        if (!in_array($type, ['RM', 'PM', 'FG', 'SFG'], true)) {
            $_SESSION['error'] = 'Invalid item type.';
            header('Location: ' . $back);
            exit;
        }

        // Validate the supplier/price pairs before creating anything
        $supRows = [];
        $supErr = null;
        if (count($supIds) !== count($supPrices)) {
            $supErr = 'Supplier/price list mismatch. Please try again.';
        } else {
            foreach ($supIds as $i => $sid) {
                $sid = (int)$sid;
                $price = trim((string)($supPrices[$i] ?? ''));
                if ($sid <= 0 || !$this->supplierModel->getById($sid)) {
                    $supErr = 'Supplier not found.';
                    break;
                }
                if ($price === '' || !is_numeric($price) || (float)$price < 0) {
                    $supErr = 'Every supplier needs a valid price (0 or more).';
                    break;
                }
                if (isset($supRows[$sid])) {
                    $supErr = 'Duplicate supplier in the list.';
                    break;
                }
                $supRows[$sid] = round((float)$price, 2);
            }
        }
        if ($supErr !== null) {
            $_SESSION['error'] = $supErr;
            header('Location: ' . $back);
            exit;
        }

        // Default = most recently added (last) unless an explicit valid choice was posted
        $defaultId = null;
        if ($supRows) {
            $keys = array_keys($supRows);
            $defaultId = (int)end($keys);
            if ($defaultRaw !== '' && isset($supRows[(int)$defaultRaw])) {
                $defaultId = (int)$defaultRaw;
            }
        }

        try {
            $itemId = $this->itemImportModel->createItem([
                'item_code' => $code,
                'item_description' => $description,
                'item_type' => $type,
                'item_uom' => $uom,
                'supplier_id' => $defaultId
            ]);
            $today = date('Y-m-d');
            foreach ($supRows as $sid => $price) {
                $this->itemImportModel->addPrice([
                    'item_id' => $itemId,
                    'supplier_id' => $sid,
                    'price' => $price,
                    'effective_date' => $today,
                    'remarks' => 'Initial price (item creation)',
                    'created_by' => $_SESSION['user_id'] ?? null
                ]);
            }
            if ($supRows) {
                $this->itemImportModel->syncItemAmount($itemId);
            }
        } catch (\Exception $e) {
            $_SESSION['error'] = $e->getMessage();
            header('Location: ' . $back);
            exit;
        }

        AuditModel::log($_SESSION['user_id'], 'CREATE', 'rnd', "Item created: {$code} ({$type})", null, [
            'item_code' => $code,
            'item_description' => $description,
            'item_type' => $type,
            'item_uom' => $uom,
            'supplier_id' => $defaultId,
            'supplier_prices' => $supRows
        ], 'item', (int)$itemId);

        $_SESSION['success'] = 'Item created successfully!';
        header('Location: ' . $back);
        exit;
    }

    public function itemUpdate() {
        $back = '?controller=rnd&action=items';
        $qs = [];
        foreach (['back_search' => 'search', 'back_type' => 'item_type', 'back_page' => 'page'] as $get => $out) {
            $val = trim($_GET[$get] ?? '');
            if ($val !== '' && $val !== '0') {
                $qs[$out] = $val;
            }
        }
        if ($qs) $back .= '&' . http_build_query($qs);

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ' . $back);
            exit;
        }

        $itemId = (int)($_POST['item_id'] ?? 0);
        $description = trim($_POST['item_description'] ?? '');
        $type = strtoupper(trim($_POST['item_type'] ?? ''));
        $uom = trim($_POST['item_uom'] ?? '');

        $item = $itemId > 0 ? $this->itemImportModel->getItemById($itemId) : null;
        if (!$item) {
            $_SESSION['error'] = 'Item not found.';
            header('Location: ' . $back);
            exit;
        }
        if ($description === '' || $uom === '') {
            $_SESSION['error'] = 'Description and UOM are required.';
            header('Location: ' . $back);
            exit;
        }
        if (!in_array($type, ['RM', 'PM', 'FG', 'SFG'], true)) {
            $_SESSION['error'] = 'Invalid item type.';
            header('Location: ' . $back);
            exit;
        }

        $supplierRaw = trim($_POST['supplier_id'] ?? '');
        $supplierId = $supplierRaw === '' ? null : (int)$supplierRaw;
        // Passthrough of the stored primary supplier is accepted even if that
        // supplier was soft-deleted after it was linked (the hidden input in
        // the edit modal just carries the existing value back).
        if ($supplierId !== null && $supplierId !== (int)($item['supplier_id'] ?? 0) && !$this->supplierModel->getById($supplierId)) {
            $_SESSION['error'] = 'Supplier not found.';
            header('Location: ' . $back);
            exit;
        }

        $priceRaw = trim($_POST['item_amount'] ?? '');
        if ($priceRaw === '') {
            // Field removed from the edit modal — the current price is owned by
            // the supplier price history, so keep the stored value untouched.
            $price = (float)($item['item_amount'] ?? 0);
        } elseif (!is_numeric($priceRaw) || (float)$priceRaw < 0) {
            $_SESSION['error'] = 'Price must be a number greater than or equal to 0.';
            header('Location: ' . $back);
            exit;
        } else {
            $price = round((float)$priceRaw, 2);
        }

        $this->itemImportModel->updateItem($itemId, [
            'item_description' => $description,
            'item_type' => $type,
            'item_uom' => $uom,
            'supplier_id' => $supplierId,
            'item_amount' => $price
        ]);
        // Price follows the newly saved default supplier's latest entry.
        $this->itemImportModel->syncItemAmount($itemId);

        AuditModel::log(
            $_SESSION['user_id'],
            'UPDATE',
            'rnd',
            "Item updated: {$item['item_code']}",
            ['item_description' => $item['item_description'], 'item_type' => $item['item_type'], 'item_uom' => $item['item_uom'],
             'supplier_id' => $item['supplier_id'] ?? null, 'item_amount' => $item['item_amount'] ?? 0],
            ['item_description' => $description, 'item_type' => $type, 'item_uom' => $uom,
             'supplier_id' => $supplierId, 'item_amount' => $price],
            'item',
            $itemId
        );

        $_SESSION['success'] = "Item {$item['item_code']} updated successfully.";
        header('Location: ' . $back);
        exit;
    }

    // â”€â”€â”€ Item price history (multi-supplier, dated) â€” AJAX for the edit modal â”€

    /** JSON payload behind the edit modal's Suppliers & Prices panes. */
    public function getItemSuppliersPrices() {
        header('Content-Type: application/json');
        $id = (int)($_GET['item_id'] ?? 0);
        $item = $id > 0 ? $this->itemImportModel->getItemById($id) : null;
        if (!$item) {
            echo json_encode(['success' => false, 'error' => 'Item not found.']);
            exit;
        }

        $rows = $this->itemImportModel->getPricesForItem($id);
        $bySupplier = [];
        foreach ($rows as $p) {   // ordered: supplier ASC, date DESC, id DESC
            $bySupplier[(int)$p['supplier_id']][] = $p;
        }

        $suppliers = [];
        foreach ($bySupplier as $sid => $list) {
            $prices = [];
            $prev = null;
            $all = [];
            foreach ($list as $r) {
                $val = (float)$r['price'];
                $all[] = $val;
                $prices[] = [
                    'id' => (int)$r['id'],
                    'price' => $val,
                    'effective_date' => $r['effective_date'],
                    'remarks' => $r['remarks'],
                    'delta' => $prev === null ? null : round($val - $prev, 2)
                ];
                $prev = $val;
            }
            $suppliers[] = [
                'supplier_id' => $sid,
                'supplier_name' => $list[0]['supplier_name'],
                'status' => (int)$list[0]['supplier_status'],
                'count' => count($list),
                'latest' => $prices[0]['price'],
                'latest_date' => $prices[0]['effective_date'],
                'delta' => $prices[0]['delta'],
                'min' => min($all),
                'max' => max($all),
                'prices' => $prices
            ];
        }

        echo json_encode([
            'success' => true,
            'item' => $item,
            'active_suppliers' => $this->supplierModel->getAll(true),
            'suppliers' => $suppliers
        ]);
        exit;
    }

    public function itemPriceAdd() {
        header('Content-Type: application/json');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'error' => 'Invalid request.']);
            exit;
        }
        $itemId = (int)($_POST['item_id'] ?? 0);
        $item = $itemId > 0 ? $this->itemImportModel->getItemById($itemId) : null;
        if (!$item) {
            echo json_encode(['success' => false, 'error' => 'Item not found.']);
            exit;
        }

        $supplierId = (int)($_POST['supplier_id'] ?? 0);
        $priceRaw = trim($_POST['price'] ?? '');
        // Date is optional in the modal (field removed) â€” stamp today server-side.
        $date = trim($_POST['effective_date'] ?? '') ?: date('Y-m-d');
        $remarks = trim($_POST['remarks'] ?? '') ?: null;

        if ($supplierId <= 0 || !$this->supplierModel->getById($supplierId)) {
            echo json_encode(['success' => false, 'error' => 'Please select a valid supplier.']);
            exit;
        }
        if ($priceRaw === '' || !is_numeric($priceRaw) || (float)$priceRaw < 0) {
            echo json_encode(['success' => false, 'error' => 'Price must be a number greater than or equal to 0.']);
            exit;
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $date);
        if (!$dt || $dt->format('Y-m-d') !== $date) {
            echo json_encode(['success' => false, 'error' => 'Invalid effective date.']);
            exit;
        }

        $price = round((float)$priceRaw, 2);
        $priceId = $this->itemImportModel->addPrice([
            'item_id' => $itemId,
            'supplier_id' => $supplierId,
            'price' => $price,
            'effective_date' => $date,
            'remarks' => $remarks,
            'created_by' => $_SESSION['user_id']
        ]);
        $this->itemImportModel->syncItemAmount($itemId);

        AuditModel::log($_SESSION['user_id'], 'CREATE', 'rnd',
            "Price added for {$item['item_code']}: â‚±" . formatNum($price) . " @ {$date}",
            null,
            ['supplier_id' => $supplierId, 'price' => $price, 'effective_date' => $date, 'remarks' => $remarks],
            'item_price', $priceId);

        echo json_encode(['success' => true, 'message' => 'Price entry added.']);
        exit;
    }

    public function itemPriceDelete() {
        header('Content-Type: application/json');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'error' => 'Invalid request.']);
            exit;
        }
        $id = (int)($_POST['id'] ?? 0);

        $affectedItemId = $id > 0 ? $this->itemImportModel->deletePrice($id) : null;
        if ($affectedItemId === null) {
            echo json_encode(['success' => false, 'error' => 'Price entry not found.']);
            exit;
        }
        $this->itemImportModel->syncItemAmount($affectedItemId);

        AuditModel::log($_SESSION['user_id'], 'DELETE', 'rnd',
            'Deleted price entry #' . $id . ' (item #' . $affectedItemId . ')',
            ['id' => $id, 'item_id' => $affectedItemId], null,
            'item_price', $id);

        echo json_encode(['success' => true, 'message' => 'Price entry deleted.']);
        exit;
    }

    /** Delete Supplier: drop every price row this supplier has for the item. */
    public function itemSupplierRemove() {
        header('Content-Type: application/json');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            echo json_encode(['success' => false, 'error' => 'Invalid request.']);
            exit;
        }
        $itemId = (int)($_POST['item_id'] ?? 0);
        $supplierId = (int)($_POST['supplier_id'] ?? 0);

        $item = $itemId > 0 ? $this->itemImportModel->getItemById($itemId) : null;
        $supplier = $supplierId > 0 ? $this->supplierModel->getById($supplierId) : null;
        if (!$item || !$supplier) {
            echo json_encode(['success' => false, 'error' => 'Item or supplier not found.']);
            exit;
        }

        $affected = $this->itemImportModel->deletePricesForSupplier($itemId, $supplierId);
        if ($affected === null) {
            echo json_encode(['success' => false, 'error' => 'No prices found for that supplier.']);
            exit;
        }
        $this->itemImportModel->syncItemAmount($itemId);

        AuditModel::log($_SESSION['user_id'], 'DELETE', 'rnd',
            "Supplier removed from {$item['item_code']}: " . $supplier['supplier_name'] . ' (all price entries)',
            ['item_id' => $itemId, 'supplier_id' => $supplierId], null,
            'item_price', $itemId);

        echo json_encode(['success' => true, 'message' => 'Supplier removed from this item.']);
        exit;
    }

    public function itemImportForm() {
        $_SESSION['error'] = 'Item management has moved to the Warehouse module.';
        header('Location: ?controller=warehouse&action=items');
        exit;
    }

    public function itemImportPreview() { $this->itemImportForm(); }
    public function itemImportConfirm() { $this->itemImportForm(); }

    // â”€â”€â”€ Suppliers (Supplier Management) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

    /** Redirect target that keeps the supplier list's search/page. The add/edit
     *  forms carry these as a query string on their action URL. */
    private function suppliersBackUrl(string $base): string {
        $qs = [];
        foreach (['search', 'page'] as $key) {
            $val = trim($_GET[$key] ?? '');
            if ($val !== '' && $val !== '0') {
                $qs[$key] = $val;
            }
        }
        return $qs ? $base . '&' . http_build_query($qs) : $base;
    }

    public function suppliers() {
        $search = $_GET['search'] ?? '';
        $filters = [];
        if ($search) $filters['search'] = $search;

        $hasFilters = ($search !== '');
        if ($hasFilters) {
            $data['suppliers'] = $this->supplierModel->getAllFiltered($filters);
            $data['page'] = 1;
            $data['totalPages'] = 1;
            $data['total'] = count($data['suppliers']);
        } else {
            $all = $this->supplierModel->getAll(false);
            $pagination = Pagination::paginate($all, 15);
            $data['suppliers'] = $pagination['items'];
            $data['page'] = $pagination['page'];
            $data['totalPages'] = $pagination['totalPages'];
            $data['total'] = $pagination['total'];
        }
        $data['search'] = $search;
        // Bank rows ride along so the edit button's JSON payload is complete.
        $banksMap = $this->supplierModel->getBanksMap(array_column($data['suppliers'], 'supplier_id'));
        foreach ($data['suppliers'] as $i => $s) {
            $data['suppliers'][$i]['banks'] = $banksMap[(int) $s['supplier_id']] ?? [];
        }
        $data['supController'] = 'rnd';
        $data['page_title'] = 'Supplier Management';
        $this->renderAdmin('suppliers/index', $data);
    }

    public function supplierCreate() {
        $back = $this->suppliersBackUrl('?controller=rnd&action=suppliers');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ' . $back);
            exit;
        }

        [$data, $banks, $err] = SupplierModel::inputFromPost($_POST);
        if ($err !== null) {
            $_SESSION['error'] = $err;
            header('Location: ' . $back);
            exit;
        }
        if ($data['supplier_code'] === '' || $data['supplier_name'] === '') {
            $_SESSION['error'] = 'Supplier code and name are required.';
            header('Location: ' . $back);
            exit;
        }
        if ($data['email'] && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $_SESSION['error'] = 'Invalid email address.';
            header('Location: ' . $back);
            exit;
        }
        if ($this->supplierModel->getByCode($data['supplier_code'])) {
            $_SESSION['error'] = 'Supplier code already exists.';
            header('Location: ' . $back);
            exit;
        }

        try {
            $id = $this->supplierModel->create($data, $banks);
            AuditModel::log($_SESSION['user_id'], 'CREATE', 'rnd', 'Created supplier: ' . $data['supplier_name'], null, [
                'supplier_code' => $data['supplier_code'],
                'supplier_name' => $data['supplier_name'],
                'banks' => count($banks),
            ], 'supplier', (int) $id);
            $_SESSION['success'] = 'Supplier created successfully';
        } catch (\PDOException $e) {
            $_SESSION['error'] = $this->getDbErrorMessage($e, 'supplier_code', 'Supplier code');
        }

        header('Location: ' . $back);
        exit;
    }

    public function supplierUpdate() {
        $back = $this->suppliersBackUrl('?controller=rnd&action=suppliers');
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            header('Location: ' . $back);
            exit;
        }

        $id = (int)($_POST['supplier_id'] ?? 0);
        $existing = $id > 0 ? $this->supplierModel->getById($id) : null;
        if (!$existing) {
            $_SESSION['error'] = 'Supplier not found.';
            header('Location: ' . $back);
            exit;
        }

        [$data, $banks, $err] = SupplierModel::inputFromPost($_POST);
        if ($err !== null) {
            $_SESSION['error'] = $err;
            header('Location: ' . $back);
            exit;
        }
        if ($data['supplier_code'] === '' || $data['supplier_name'] === '') {
            $_SESSION['error'] = 'Supplier code and name are required.';
            header('Location: ' . $back);
            exit;
        }
        if ($data['email'] && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $_SESSION['error'] = 'Invalid email address.';
            header('Location: ' . $back);
            exit;
        }
        $byCode = $this->supplierModel->getByCode($data['supplier_code']);
        if ($byCode && (int)$byCode['supplier_id'] !== $id) {
            $_SESSION['error'] = 'Supplier code already exists.';
            header('Location: ' . $back);
            exit;
        }

        try {
            $this->supplierModel->update($id, $data, $banks);
            AuditModel::log($_SESSION['user_id'], 'UPDATE', 'rnd', 'Updated supplier: ' . $existing['supplier_name'], $existing, [
                'supplier_code' => $data['supplier_code'],
                'supplier_name' => $data['supplier_name'],
                'banks' => count($banks),
            ], 'supplier', $id);
            $_SESSION['success'] = 'Supplier updated successfully';
        } catch (\PDOException $e) {
            $_SESSION['error'] = $this->getDbErrorMessage($e, 'supplier_code', 'Supplier code');
        }

        header('Location: ' . $back);
        exit;
    }

    public function supplierToggleStatus() {
        $back = $this->suppliersBackUrl('?controller=rnd&action=suppliers');
        $id = (int)($_GET['id'] ?? 0);
        $supplier = $id > 0 ? $this->supplierModel->getById($id) : null;
        if (!$supplier) {
            $_SESSION['error'] = 'Supplier not found.';
            header('Location: ' . $back);
            exit;
        }

        try {
            $this->supplierModel->toggleStatus($id);
            $newStatus = $supplier['status'] ? 'Inactive' : 'Active';
            AuditModel::log($_SESSION['user_id'], 'UPDATE', 'rnd', 'Toggled supplier status to ' . $newStatus . ': ' . $supplier['supplier_name'], $supplier, null, 'supplier', $id);
            $_SESSION['success'] = 'Supplier status changed to ' . $newStatus;
        } catch (\Exception $e) {
            error_log('rnd supplierToggleStatus error: ' . $e->getMessage());
            $_SESSION['error'] = 'Failed to update supplier status.';
        }

        header('Location: ' . $back);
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

    // ─── LMR Procedure Library (file explorer) ─────────────────────────────

    public function lmrProcedures() {
        $folderId = isset($_GET['folder_id']) && $_GET['folder_id'] !== '' ? (int) $_GET['folder_id'] : null;
        $search = trim($_GET['search'] ?? '');

        $folder = $folderId !== null ? $this->lmrModel->getFolder($folderId) : null;
        if ($folderId !== null && !$folder) {
            $_SESSION['error'] = 'Folder not found.';
            header('Location: ?controller=rnd&action=lmrProcedures');
            exit;
        }

        if ($search !== '') {
            $folders = $this->lmrModel->searchFoldersIn($folderId, $search);
            $documents = $this->lmrModel->searchDocumentsIn($folderId, $search);
        } else {
            $folders = $this->lmrModel->getFoldersIn($folderId);
            $documents = $this->lmrModel->getDocumentsIn($folderId);
        }

        $this->render('lmr_procedures/index', [
            'folder'    => $folder,
            'folders'   => $folders,
            'documents' => $documents,
            'breadcrumbs' => $this->lmrModel->getBreadcrumbs($folderId),
            'search'    => $search,
            'page_title' => 'LMR Procedures',
        ]);
    }

    public function lmrFolderCreate() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: ?controller=rnd&action=lmrProcedures'); exit; }
        $parentId = ($_POST['parent_id'] ?? '') !== '' ? (int) $_POST['parent_id'] : null;
        $name = trim($_POST['name'] ?? '');
        $notes = trim($_POST['notes'] ?? '');
        if ($name === '' || mb_strlen($name) > 150) {
            $_SESSION['error'] = 'Folder name is required (max 150 characters).';
        } elseif ($parentId !== null && !$this->lmrModel->getFolder($parentId)) {
            $_SESSION['error'] = 'Target folder not found.';
        } else {
            $id = $this->lmrModel->createFolder($name, $notes, $parentId, $_SESSION['user_id']);
            AuditModel::log($_SESSION['user_id'], 'CREATE', 'rnd', "Created LMR procedure folder: {$name}", null, ['name' => $name, 'parent_id' => $parentId], 'lmr_folder', $id);
            $_SESSION['success'] = 'Folder "' . $name . '" created.';
        }
        $back = $parentId !== null ? '&folder_id=' . $parentId : '';
        header('Location: ?controller=rnd&action=lmrProcedures' . $back);
        exit;
    }

    public function lmrFolderRename() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: ?controller=rnd&action=lmrProcedures'); exit; }
        $id = (int) ($_POST['folder_id'] ?? 0);
        $folder = $this->lmrModel->getFolder($id);
        $name = trim($_POST['name'] ?? '');
        $notes = trim($_POST['notes'] ?? '');
        if (!$folder) {
            $_SESSION['error'] = 'Folder not found.';
        } elseif ($name === '' || mb_strlen($name) > 150) {
            $_SESSION['error'] = 'Folder name is required (max 150 characters).';
        } else {
            $this->lmrModel->renameFolder($id, $name, $notes);
            AuditModel::log($_SESSION['user_id'], 'UPDATE', 'rnd', "Renamed LMR procedure folder #{$id}", ['name' => $folder['name']], ['name' => $name], 'lmr_folder', $id);
            $_SESSION['success'] = 'Folder renamed.';
        }
        $back = $folder['parent_id'] !== null ? '&folder_id=' . $folder['parent_id'] : '';
        header('Location: ?controller=rnd&action=lmrProcedures' . $back);
        exit;
    }

    public function lmrFolderDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: ?controller=rnd&action=lmrProcedures'); exit; }
        $id = (int) ($_POST['folder_id'] ?? 0);
        $folder = $this->lmrModel->getFolder($id);
        if (!$folder) {
            $_SESSION['error'] = 'Folder not found.';
        } else {
            $this->lmrModel->deleteFolderRecursive($id);
            AuditModel::log($_SESSION['user_id'], 'DELETE', 'rnd', 'Deleted LMR procedure folder: ' . $folder['name'], $folder, null, 'lmr_folder', $id);
            $_SESSION['success'] = 'Folder "' . $folder['name'] . '" and all its contents were deleted.';
        }
        $back = $folder['parent_id'] !== null ? '&folder_id=' . $folder['parent_id'] : '';
        header('Location: ?controller=rnd&action=lmrProcedures' . $back);
        exit;
    }

    public function lmrUpload() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: ?controller=rnd&action=lmrProcedures'); exit; }
        $folderId = (int) ($_POST['folder_id'] ?? 0);
        $version = trim($_POST['version'] ?? '');
        $notes = trim($_POST['notes'] ?? '');
        $result = $this->lmrModel->upload($folderId, $_FILES['pdf_file'] ?? [], $version, $notes, $_SESSION['user_id']);
        if ($result['ok']) {
            AuditModel::log($_SESSION['user_id'], 'UPLOAD', 'rnd', 'Uploaded LMR procedure PDF into folder #' . $folderId, null, ['folder_id' => $folderId, 'doc_id' => $result['documentId']], 'lmr_document', $result['documentId']);
            $_SESSION['success'] = $result['message'];
        } else {
            $_SESSION['error'] = $result['message'];
        }
        header('Location: ?controller=rnd&action=lmrProcedures&folder_id=' . $folderId);
        exit;
    }

    public function lmrRename() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: ?controller=rnd&action=lmrProcedures'); exit; }
        $id = (int) ($_POST['doc_id'] ?? 0);
        $doc = $this->lmrModel->getDocument($id);
        $name = trim($_POST['original_name'] ?? '');
        if (!$doc) {
            $_SESSION['error'] = 'File not found.';
        } elseif ($name === '' || mb_strlen($name) > 255) {
            $_SESSION['error'] = 'File name is required (max 255 characters).';
        } else {
            $this->lmrModel->renameDocument($id, $name, trim($_POST['version'] ?? ''), trim($_POST['notes'] ?? ''));
            AuditModel::log($_SESSION['user_id'], 'UPDATE', 'rnd', "Renamed LMR procedure PDF #{$id}", ['original_name' => $doc['original_name']], ['original_name' => $name], 'lmr_document', $id);
            $_SESSION['success'] = 'File details updated.';
        }
        header('Location: ?controller=rnd&action=lmrProcedures&folder_id=' . ($doc['folder_id'] ?? 0));
        exit;
    }

    public function lmrDelete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: ?controller=rnd&action=lmrProcedures'); exit; }
        $id = (int) ($_POST['doc_id'] ?? 0);
        $doc = $this->lmrModel->getDocument($id);
        if (!$doc) {
            $_SESSION['error'] = 'File not found.';
        } else {
            $this->lmrModel->deleteDocument($id);
            AuditModel::log($_SESSION['user_id'], 'DELETE', 'rnd', 'Deleted LMR procedure PDF: ' . $doc['original_name'], $doc, null, 'lmr_document', $id);
            $_SESSION['success'] = 'File "' . $doc['original_name'] . '" deleted.';
        }
        header('Location: ?controller=rnd&action=lmrProcedures&folder_id=' . ($doc['folder_id'] ?? 0));
        exit;
    }

    public function lmrPublish() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: ?controller=rnd&action=lmrProcedures'); exit; }
        $id = (int) ($_POST['doc_id'] ?? 0);
        $publish = isset($_POST['publish']) && $_POST['publish'] === '1';
        $result = $this->lmrModel->setPublished($id, $publish);
        if ($result['ok']) {
            $doc = $result['doc'];
            AuditModel::log($_SESSION['user_id'], $publish ? 'PUBLISH' : 'UNPUBLISH', 'rnd', ($publish ? 'Published' : 'Unpublished') . ' LMR procedure PDF: ' . $doc['original_name'], ['is_published' => $publish ? 0 : 1], ['is_published' => $publish ? 1 : 0], 'lmr_document', $id);
            $_SESSION['success'] = $result['message'];
        } else {
            $_SESSION['error'] = $result['message'];
        }
        $folderId = $result['ok'] ? $result['doc']['folder_id'] : 0;
        header('Location: ?controller=rnd&action=lmrProcedures&folder_id=' . $folderId);
        exit;
    }

    public function lmrFile() {
        $id = (int) ($_GET['doc_id'] ?? 0);
        $mode = ($_GET['mode'] ?? 'download') === 'preview' ? 'inline' : 'attachment';
        $doc = $this->lmrModel->getDocument($id);
        if (!$doc) {
            $_SESSION['error'] = 'File not found.';
            header('Location: ?controller=rnd&action=lmrProcedures');
            exit;
        }
        $path = BASE_PATH . $doc['stored_path'];
        $real = realpath($path);
        $base = realpath(BASE_PATH . LmrProcedureModel::UPLOAD_DIR);
        if (!$real || !$base || strpos($real, $base) !== 0 || !is_file($real)) {
            $_SESSION['error'] = 'The file is missing on disk.';
            header('Location: ?controller=rnd&action=lmrProcedures&folder_id=' . $doc['folder_id']);
            exit;
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . $mode . '; filename="' . rawurlencode($doc['original_name']) . '"');
        header('Content-Length: ' . filesize($real));
        header('Cache-Control: private, max-age=0, must-revalidate');
        readfile($real);
        exit;
    }

    private function render($view, $data = []) {
        extract($data);
        ob_start();
        include __DIR__ . "/../views/{$view}.php";
        $content = ob_get_clean();
        include __DIR__ . "/../views/layouts/main.php";
    }

    // Renders a view owned by another module (e.g. the shared Item Master
    // List) inside the R&D layout.
    private function renderWarehouse($view, $data = []) {
        extract($data);
        ob_start();
        include BASE_PATH . "warehouse/views/{$view}.php";
        $content = ob_get_clean();
        include __DIR__ . "/../views/layouts/main.php";
    }

    // Same, for views owned by the admin module (e.g. Supplier Management).
    private function renderAdmin($view, $data = []) {
        extract($data);
        ob_start();
        include BASE_PATH . "admin/views/{$view}.php";
        $content = ob_get_clean();
        include __DIR__ . "/../views/layouts/main.php";
    }
}
