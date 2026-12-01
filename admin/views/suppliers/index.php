<?php
$sup = htmlspecialchars($supController ?? 'admin'); ?>
<div class="d-flex justify-content-between mb-4">
    <div class="d-flex gap-2">
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#supplierModal"><i class="bi bi-plus-lg me-1"></i>Add Supplier</button>
    </div>
    <form method="GET" class="d-flex" style="width:25%">
        <input type="hidden" name="controller" value="<?= $sup ?>">
        <input type="hidden" name="action" value="suppliers">
        <input type="text" name="search" id="searchSupplier" class="form-control" placeholder="Search code, name, contact, tax id, city..." value="<?= htmlspecialchars($search ?? '') ?>">
    </form>
</div>

<div class="card data-card">
    <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead class="table-light">
                <tr>
                    <th>Code</th>
                    <th>Name</th>
                    <th>Contact Person</th>
                    <th>Phone</th>
                    <th>Email</th>
                    <th>Address</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th>Updated</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody id="supplierTableBody">
                <?php foreach (($suppliers ?? []) as $s): ?>
                <tr>
                    <td><strong class="text-primary"><?= htmlspecialchars($s['supplier_code']) ?></strong></td>
                    <td><?= htmlspecialchars($s['supplier_name']) ?></td>
                    <td><small><?= htmlspecialchars($s['contact_person'] ?? '-') ?></small></td>
                    <td><small><?= htmlspecialchars($s['phone'] ?? '-') ?></small></td>
                    <td><small><?= htmlspecialchars($s['email'] ?? '-') ?></small></td>
                    <td><small><?= htmlspecialchars($s['address'] ?? '-') ?></small></td>
                    <td><span class="badge bg-<?= $s['status'] ? 'success' : 'secondary' ?>"><?= $s['status'] ? 'Active' : 'Inactive' ?></span></td>
                    <td><?= date('Y-m-d', strtotime($s['date_created'])) ?></td>
                    <td><?= date('Y-m-d H:i', strtotime($s['last_update'])) ?></td>
                    <td class="text-end">
                        <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#supplierModal"
                                data-json="<?= htmlspecialchars(json_encode($s), ENT_QUOTES, 'UTF-8', true) ?>"><i class="bi bi-pencil"></i></button>
                        <a href="?controller=<?= $sup ?>&action=supplierToggleStatus&id=<?= (int)$s['supplier_id'] ?>&search=<?= urlencode($search ?? '') ?>&page=<?= (int)($page ?? 1) ?>"
                           class="btn btn-sm btn-warning" data-confirm="Toggle status of <?= htmlspecialchars($s['supplier_code']) ?>?" title="Toggle status"><i class="bi bi-toggle-on"></i></a>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($suppliers)): ?>
                <tr><td colspan="10" class="text-center text-muted py-4">No suppliers found</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if (($totalPages ?? 1) > 1): ?>
<?php $pages = \App\Helpers\Pagination::getPageRange($page, $totalPages); ?>
<nav>
    <ul class="pagination justify-content-center mt-4">
        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
            <a class="page-link" href="?controller=<?= $sup ?>&action=suppliers&page=<?= $page - 1 ?>&search=<?= urlencode($search ?? '') ?>">&laquo; Prev</a>
        </li>
        <?php foreach ($pages as $p): ?>
            <?php if ($p === '...'): ?>
            <li class="page-item disabled"><span class="page-link">...</span></li>
            <?php else: ?>
            <li class="page-item <?= $p == $page ? 'active' : '' ?>">
                <a class="page-link" href="?controller=<?= $sup ?>&action=suppliers&page=<?= $p ?>&search=<?= urlencode($search ?? '') ?>"><?= $p ?></a>
            </li>
            <?php endif; ?>
        <?php endforeach; ?>
        <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
            <a class="page-link" href="?controller=<?= $sup ?>&action=suppliers&page=<?= $page + 1 ?>&search=<?= urlencode($search ?? '') ?>">Next &raquo;</a>
        </li>
    </ul>
</nav>
<?php endif; ?>

<!-- SUPPLIER MASTER MODAL (Add + Edit, 3 tabs) -->
<div class="modal fade" id="supplierModal" tabindex="-1" aria-labelledby="supModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-fullscreen-sm-down modal-dialog-scrollable">
        <div class="modal-content">
            <form method="POST" action="?controller=<?= $sup ?>&action=supplierCreate&search=<?= urlencode($search ?? '') ?>&page=<?= (int)($page ?? 1) ?>" id="supplierForm">
                <input type="hidden" name="supplier_id" id="sup_supplier_id" value="">
                <div class="modal-header">
                    <h5 class="modal-title" id="supModalTitle"><i class="bi bi-truck me-2"></i>Add Supplier</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <ul class="nav nav-tabs mb-3" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link active" type="button" data-bs-toggle="tab" data-bs-target="#supTabGeneral" aria-controls="supTabGeneral">General</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" type="button" data-bs-toggle="tab" data-bs-target="#supTabAp" aria-controls="supTabAp">Accounts Payable</button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" type="button" data-bs-toggle="tab" data-bs-target="#supTabPurchasing" aria-controls="supTabPurchasing">Purchasing</button>
                        </li>
                    </ul>
                    <div class="tab-content">

                        <!-- ═══ General ═══ -->
                        <div class="tab-pane fade show active" id="supTabGeneral" role="tabpanel">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label">Supplier <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" name="supplier_code" maxlength="50" placeholder="e.g. SUPPLIER-006" required>
                                </div>
                                <div class="col-md-8">
                                    <label class="form-label">Supplier Name <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" name="supplier_name" maxlength="255" required>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Short Name</label>
                                    <input type="text" class="form-control" name="short_name" maxlength="50">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Contact Person</label>
                                    <input type="text" class="form-control" name="contact_person" maxlength="100">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Contact Position</label>
                                    <input type="text" class="form-control" name="contact_position" maxlength="100">
                                </div>
                                <div class="col-12">
                                    <label class="form-label">Address</label>
                                    <textarea class="form-control" name="address" rows="4"></textarea>
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">City</label>
                                    <input type="text" class="form-control" name="city" maxlength="100">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Province/State</label>
                                    <input type="text" class="form-control" name="province" maxlength="100">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Country</label>
                                    <input type="text" class="form-control" name="country" maxlength="100" placeholder="e.g. Philippines">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Zip Code</label>
                                    <input type="text" class="form-control" name="zip_code" maxlength="20">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Telephone</label>
                                    <input type="text" class="form-control" name="phone" maxlength="50">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Faxphone</label>
                                    <input type="text" class="form-control" name="fax" maxlength="50">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">E-Mail Address</label>
                                    <input type="email" class="form-control" name="email" maxlength="100">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Business Style</label>
                                    <input type="text" class="form-control" name="business_style" maxlength="100">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Hold Code</label>
                                    <input type="text" class="form-control" name="hold_code" maxlength="50" placeholder="(None)">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Pay Tolerance Day/s</label>
                                    <input type="number" class="form-control" name="pay_tolerance_days" min="0" step="1">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Payee Type</label>
                                    <input type="text" class="form-control" name="payee_type" maxlength="50">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label">Branch Code</label>
                                    <input type="text" class="form-control" name="branch_code" maxlength="30">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">VAT Number</label>
                                    <input type="text" class="form-control" name="vat_number" maxlength="50">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Tax ID Number</label>
                                    <input type="text" class="form-control" name="tax_id_number" maxlength="50">
                                </div>
                            </div>
                        </div>

                        <!-- ═══ Accounts Payable ═══ -->
                        <div class="tab-pane fade" id="supTabAp" role="tabpanel">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label">Supplier Type</label>
                                    <input type="text" class="form-control" name="supplier_type" maxlength="100" placeholder="e.g. Employee">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Attention To</label>
                                    <input type="text" class="form-control" name="attention_to" maxlength="100">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Alternate Payee</label>
                                    <input type="text" class="form-control" name="alternate_payee" maxlength="100">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Credit Term</label>
                                    <input type="text" class="form-control" name="credit_term" maxlength="50" placeholder="e.g. 120 DAYS">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Credit Limit (PHP)</label>
                                    <input type="number" class="form-control" name="credit_limit" step="0.01" min="0" value="0">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Credit Expiry</label>
                                    <input type="date" class="form-control" name="credit_expiry">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Payment Mode</label>
                                    <input type="text" class="form-control" name="payment_mode" maxlength="50" placeholder="e.g. Cash">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Payor Bank</label>
                                    <input type="text" class="form-control" name="payor_bank" maxlength="100" placeholder="(None)">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Delivery Method</label>
                                    <input type="text" class="form-control" name="delivery_method" maxlength="100">
                                </div>
                                <div class="col-12 border-top pt-3">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <h6 class="mb-0"><i class="bi bi-bank me-1"></i>Bank Accounts</h6>
                                        <button type="button" class="btn btn-sm btn-outline-primary" id="supAddBank"><i class="bi bi-plus-lg me-1"></i> Add Bank</button>
                                    </div>
                                    <div class="table-responsive">
                                        <table class="table table-sm table-bordered align-middle mb-0">
                                            <thead class="table-light">
                                                <tr><th style="min-width:240px">Bank Name</th><th style="min-width:200px">Bank Account Number</th><th style="width:50px"></th></tr>
                                            </thead>
                                            <tbody id="supBanksBody"></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- ═══ Purchasing ═══ -->
                        <div class="tab-pane fade" id="supTabPurchasing" role="tabpanel">
                            <div class="row g-3">
                                <div class="col-md-4">
                                    <label class="form-label">Currency</label>
                                    <input type="text" class="form-control" name="currency" maxlength="50" value="PHILIPPINE PESO">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Contractor Site</label>
                                    <input type="text" class="form-control" name="contractor_site" maxlength="100">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Ship Via</label>
                                    <input type="text" class="form-control" name="ship_via" maxlength="50" value="AIR">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Discount % 1</label>
                                    <input type="number" class="form-control" name="discount_1" step="0.0001" min="0" value="0">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Discount % 2</label>
                                    <input type="number" class="form-control" name="discount_2" step="0.0001" min="0" value="0">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Discount % 3</label>
                                    <input type="number" class="form-control" name="discount_3" step="0.0001" min="0" value="0">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Tax Code</label>
                                    <input type="text" class="form-control" name="tax_code" maxlength="50" placeholder="(None)">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">WTAX Code</label>
                                    <input type="text" class="form-control" name="wtax_code" maxlength="50" placeholder="(None)">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Subcontractor</label>
                                    <select class="form-select" name="subcontractor">
                                        <option value="No" selected>No</option>
                                        <option value="Yes">Yes</option>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <div class="form-check mt-4">
                                        <input class="form-check-input" type="checkbox" name="po_printing_export" id="supPoPrinting">
                                        <label class="form-check-label" for="supPoPrinting">PO Printing Export</label>
                                    </div>
                                </div>
                                <div class="col-md-8">
                                    <label class="form-label">Export Path</label>
                                    <input type="text" class="form-control" name="export_path" maxlength="255">
                                </div>
                                <div class="col-md-4">
                                    <div class="form-check mt-4">
                                        <input class="form-check-input" type="checkbox" name="tax_inclusive" id="supTaxInclusive">
                                        <label class="form-check-label" for="supTaxInclusive">Tax Inclusive</label>
                                    </div>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Supplier Rating — Flexibility</label>
                                    <input type="number" class="form-control" name="rating_flexibility" step="0.01" min="0" max="100">
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label">Supplier Rating — Technical Ability</label>
                                    <input type="number" class="form-control" name="rating_technical" step="0.01" min="0" max="100">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="supSaveBtn"><i class="bi bi-check-lg me-1"></i> Save</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function() {
    const modalEl = document.getElementById('supplierModal');
    if (!modalEl) return;
    const form = document.getElementById('supplierForm');
    const CREATE_ACTION = form.getAttribute('action');
    const UPDATE_ACTION = <?= json_encode(
        '?controller=' . $sup . '&action=supplierUpdate&search=' . urlencode($search ?? '') . '&page=' . (int) ($page ?? 1)
    ) ?>;
    const banksBody = document.getElementById('supBanksBody');
    const addBankBtn = document.getElementById('supAddBank');
    const titleEl = document.getElementById('supModalTitle');
    const idInput = document.getElementById('sup_supplier_id');
    const saveBtn = document.getElementById('supSaveBtn');

    function bankRow(bankName, accountNumber) {
        const tr = document.createElement('tr');
        tr.innerHTML =
            '<td><input type="text" class="form-control form-control-sm" name="bank_name[]" maxlength="150" value="' + esc(bankName) + '"></td>' +
            '<td><input type="text" class="form-control form-control-sm" name="bank_number[]" maxlength="50" value="' + esc(accountNumber) + '"></td>' +
            '<td class="text-center"><button type="button" class="btn btn-sm btn-outline-danger sup-del-bank" title="Remove"><i class="bi bi-x"></i></button></td>';
        return tr;
    }

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function renderBanks(rows) {
        banksBody.innerHTML = '';
        (rows && rows.length ? rows : [null]).forEach(function(r) {
            banksBody.appendChild(bankRow(r ? r.bank_name : '', r ? r.account_number : ''));
        });
    }

    addBankBtn.addEventListener('click', function() {
        banksBody.appendChild(bankRow('', ''));
        const inputs = banksBody.querySelectorAll('input[name="bank_name[]"]');
        if (inputs.length) inputs[inputs.length - 1].focus();
    });

    banksBody.addEventListener('click', function(e) {
        const del = e.target.closest('.sup-del-bank');
        if (del) del.closest('tr').remove();
    });

    modalEl.addEventListener('show.bs.modal', function(event) {
        const btn = event.relatedTarget;
        const json = btn ? btn.getAttribute('data-json') : null;
        const isEdit = !!json;

        form.reset();
        idInput.value = '';
        form.action = isEdit ? UPDATE_ACTION : CREATE_ACTION;
        titleEl.innerHTML = isEdit
            ? '<i class="bi bi-pencil me-2"></i>Edit Supplier'
            : '<i class="bi bi-truck me-2"></i>Add Supplier';
        saveBtn.innerHTML = isEdit
            ? '<i class="bi bi-check-lg me-1"></i> Update'
            : '<i class="bi bi-check-lg me-1"></i> Save';

        if (!isEdit) {
            renderBanks([]); // one empty draft row
            return;
        }

        const row = JSON.parse(json);
        Object.keys(row).forEach(function(k) {
            const el = form.elements.namedItem(k);
            if (!el) return;
            if (el.type === 'checkbox') {
                el.checked = row[k] === true || Number(row[k]) === 1;
            } else {
                el.value = row[k] == null ? '' : row[k];
            }
        });
        renderBanks(row.banks || []);
    });

    // Every bank row needs both fields (empty rows are ignored server-side).
    form.addEventListener('submit', function(e) {
        let halfFilled = false;
        banksBody.querySelectorAll('tr').forEach(function(tr) {
            const name = (tr.querySelector('input[name="bank_name[]"]').value || '').trim();
            const acct = (tr.querySelector('input[name="bank_number[]"]').value || '').trim();
            if ((name === '') !== (acct === '')) halfFilled = true;
        });
        if (halfFilled) {
            e.preventDefault();
            Dlg.alert('Each bank row needs both a bank name and account number.');
        }
    });
})();
</script>
