<?php
namespace App\Models;

use App\Core\BaseModel;
use PDO;

class SupplierModel extends BaseModel {
    protected $table = 'suppliers';

    /** All editable supplier-master columns (legacy 3-tab Supplier Master). */
    public const FIELDS = [
        'supplier_code', 'supplier_name', 'short_name', 'city', 'province', 'country',
        'zip_code', 'fax', 'hold_code', 'pay_tolerance_days', 'payee_type',
        'vat_number', 'tax_id_number', 'branch_code', 'contact_position', 'business_style',
        'contact_person', 'phone', 'email', 'address',
        'currency', 'contractor_site', 'discount_1', 'discount_2', 'discount_3',
        'po_printing_export', 'export_path', 'ship_via', 'eob_point',
        'tax_code', 'wtax_code', 'tax_inclusive', 'subcontractor',
        'rating_flexibility', 'rating_technical',
        'supplier_type', 'attention_to', 'credit_term', 'alternate_payee',
        'credit_limit', 'payment_mode', 'credit_expiry', 'payor_bank', 'delivery_method',
    ];

    /** Normalize a payload into a complete, type-safe row (NOT NULL defaults
     *  applied; empty strings become NULL for nullable columns). */
    private function rowFrom(array $data): array
    {
        $row = [];
        foreach (self::FIELDS as $f) {
            $row[$f] = array_key_exists($f, $data) ? $data[$f] : null;
        }
        $row['supplier_code'] = (string) ($row['supplier_code'] ?? '');
        $row['supplier_name'] = (string) ($row['supplier_name'] ?? '');
        $row['currency'] = ($row['currency'] ?? '') !== '' ? $row['currency'] : 'PHILIPPINE PESO';
        $row['ship_via'] = ($row['ship_via'] ?? '') !== '' ? $row['ship_via'] : 'AIR';
        foreach (['discount_1', 'discount_2', 'discount_3', 'credit_limit'] as $n) {
            $row[$n] = is_numeric($row[$n]) ? (float) $row[$n] : 0.0;
        }
        foreach (['po_printing_export', 'tax_inclusive'] as $n) {
            $row[$n] = (int) !empty($row[$n]);
        }
        $row['subcontractor'] = ($row['subcontractor'] ?? '') === 'Yes' ? 'Yes' : 'No';
        foreach (['pay_tolerance_days', 'rating_flexibility', 'rating_technical'] as $n) {
            if ($row[$n] === '' || $row[$n] === null) {
                $row[$n] = null;
            }
        }
        if (($row['credit_expiry'] ?? '') === '' || $row['credit_expiry'] === null) {
            $row['credit_expiry'] = null;
        }
        return $row;
    }

    private function replaceBanks(\PDO $pdo, int $supplierId, array $banks): void
    {
        $pdo->prepare('DELETE FROM supplier_bank_accounts WHERE supplier_id = ?')
            ->execute([$supplierId]);
        $stmt = $pdo->prepare(
            'INSERT INTO supplier_bank_accounts (supplier_id, bank_name, account_number)
             VALUES (?, ?, ?)'
        );
        foreach ($banks as $b) {
            $stmt->execute([
                $supplierId,
                (string) $b['bank_name'],
                (string) $b['account_number'],
            ]);
        }
    }

    /** Parse the Supplier Master POST payload: [data, banks, error]. Shared by
     *  the Admin and R&D supplier forms so both save the full field set. */
    public static function inputFromPost(array $post): array
    {
        $textFields = [
            'supplier_code', 'supplier_name', 'short_name', 'city', 'province', 'country',
            'zip_code', 'fax', 'hold_code', 'payee_type', 'vat_number', 'tax_id_number',
            'branch_code', 'contact_position', 'business_style', 'contact_person', 'phone',
            'email', 'address', 'contractor_site', 'export_path', 'eob_point', 'tax_code',
            'wtax_code', 'supplier_type', 'attention_to', 'credit_term', 'alternate_payee',
            'payment_mode', 'payor_bank', 'delivery_method',
        ];
        $data = [];
        foreach ($textFields as $f) {
            $v = trim((string) ($post[$f] ?? ''));
            $data[$f] = $v === '' ? null : $v;
        }
        $data['supplier_code'] = trim((string) ($post['supplier_code'] ?? ''));
        $data['supplier_name'] = trim((string) ($post['supplier_name'] ?? ''));
        $data['currency'] = trim((string) ($post['currency'] ?? '')) ?: 'PHILIPPINE PESO';
        $data['ship_via'] = trim((string) ($post['ship_via'] ?? '')) ?: 'AIR';
        foreach (['discount_1', 'discount_2', 'discount_3'] as $f) {
            $v = trim((string) ($post[$f] ?? ''));
            $data[$f] = ($v !== '' && is_numeric($v)) ? (float) $v : 0;
        }
        $v = trim((string) ($post['credit_limit'] ?? ''));
        $data['credit_limit'] = ($v !== '' && is_numeric($v)) ? (float) $v : 0;
        $v = trim((string) ($post['pay_tolerance_days'] ?? ''));
        $data['pay_tolerance_days'] = ($v !== '' && is_numeric($v)) ? (int) $v : null;
        foreach (['rating_flexibility', 'rating_technical'] as $f) {
            $v = trim((string) ($post[$f] ?? ''));
            $data[$f] = ($v !== '' && is_numeric($v)) ? (float) $v : null;
        }
        $data['po_printing_export'] = !empty($post['po_printing_export']) ? 1 : 0;
        $data['tax_inclusive'] = !empty($post['tax_inclusive']) ? 1 : 0;
        $data['subcontractor'] = (($post['subcontractor'] ?? 'No') === 'Yes') ? 'Yes' : 'No';
        $exp = trim((string) ($post['credit_expiry'] ?? ''));
        $data['credit_expiry'] = ($exp !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $exp)) ? $exp : null;

        // Bank account rows (parallel arrays; empty rows ignored).
        $names = (array) ($post['bank_name'] ?? []);
        $numbers = (array) ($post['bank_number'] ?? []);
        $banks = [];
        foreach ($names as $i => $bn) {
            $bn = trim((string) $bn);
            $num = trim((string) ($numbers[$i] ?? ''));
            if ($bn === '' && $num === '') {
                continue;
            }
            if ($bn === '' || $num === '') {
                return [$data, [], 'Each bank row needs both a bank name and account number.'];
            }
            $banks[] = ['bank_name' => $bn, 'account_number' => $num];
        }
        return [$data, $banks, null];
    }

    public function getAll($activeOnly = true) {
        $sql = "SELECT * FROM {$this->table} WHERE `remove` = 0";
        if ($activeOnly) {
            $sql .= " AND status = 1";
        }
        $sql .= " ORDER BY status DESC, supplier_code ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getById($id) {
        $sql = "SELECT * FROM {$this->table} WHERE supplier_id = :id AND `remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['id' => $id]);
        return $stmt->fetch();
    }

    public function getByCode($code) {
        $sql = "SELECT * FROM {$this->table} WHERE supplier_code = :code AND `remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute(['code' => $code]);
        return $stmt->fetch();
    }

    /** Create supplier + bank rows in one transaction. Returns new id. */
    public function create(array $data, array $banks = []): int
    {
        $pdo = self::getConnection();
        $pdo->beginTransaction();
        try {
            $row = $this->rowFrom($data);
            $cols = implode(', ', self::FIELDS);
            $placeholders = ':' . implode(', :', self::FIELDS);
            $pdo->prepare("INSERT INTO {$this->table} ({$cols}) VALUES ({$placeholders})")
                ->execute($row);
            $id = (int) $pdo->lastInsertId();
            $this->replaceBanks($pdo, $id, $banks);
            $pdo->commit();
            return $id;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Update supplier + replace bank rows in one transaction. */
    public function update($id, array $data, array $banks = []): bool
    {
        $pdo = self::getConnection();
        $pdo->beginTransaction();
        try {
            $row = $this->rowFrom($data);
            $row['__id'] = (int) $id;
            $set = implode(', ', array_map(fn($f) => "{$f} = :{$f}", self::FIELDS));
            $pdo->prepare("UPDATE {$this->table} SET {$set} WHERE supplier_id = :__id AND `remove` = 0")
                ->execute($row);
            $this->replaceBanks($pdo, (int) $id, $banks);
            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Bank rows for many suppliers: [supplier_id => rows] (edit payload). */
    public function getBanksMap(array $supplierIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $supplierIds))));
        if (!$ids) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = self::getConnection()->prepare(
            "SELECT * FROM supplier_bank_accounts WHERE supplier_id IN ({$in}) ORDER BY id ASC"
        );
        $stmt->execute($ids);
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[(int) $row['supplier_id']][] = $row;
        }
        return $map;
    }

    public function toggleStatus($id) {
        $sql = "UPDATE {$this->table} SET status = NOT status WHERE supplier_id = :id AND `remove` = 0";
        $stmt = self::getConnection()->prepare($sql);
        return $stmt->execute(['id' => $id]);
    }

    public function getAllFiltered($filters = []) {
        $sql = "SELECT * FROM {$this->table} WHERE `remove` = 0";
        $params = [];

        if (!empty($filters['search'])) {
            $like = '%' . $filters['search'] . '%';
            $sql .= " AND (supplier_code LIKE :search1
                       OR supplier_name LIKE :search2
                       OR contact_person LIKE :search3
                       OR phone LIKE :search4
                       OR short_name LIKE :search5
                       OR city LIKE :search6
                       OR tax_id_number LIKE :search7
                       OR vat_number LIKE :search8)";
            $params['search1'] = $like;
            $params['search2'] = $like;
            $params['search3'] = $like;
            $params['search4'] = $like;
            $params['search5'] = $like;
            $params['search6'] = $like;
            $params['search7'] = $like;
            $params['search8'] = $like;
        }

        $sql .= " ORDER BY status DESC, supplier_code ASC";
        $stmt = self::getConnection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
}
