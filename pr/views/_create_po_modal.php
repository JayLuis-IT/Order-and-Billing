<?php
/**
 * Create PO modal (Purchased Order — Procurement queue) — modeled on the
 * legacy Cianan Purchase Order form (Image 2), now SOURCE-FIRST:
 *   1. pick a Source Type — PRF (submitted/approved PRFs with an approved
 *      supplier) or MRP (System-Admin-approved runs)
 *   2. pick the Source → its requested items list (readonly, checkboxes)
 *   3. checked items become READONLY PO lines with everything fetched
 *      (supplier, particulars, code, qty, UOM, unit price; price editable
 *      only when the source has none)
 * POSTs into the existing Purchasing PO backend
 * (?controller=warehouse&action=createPurchasingPo) — same lines JSON shape,
 * group lands pending WHSE Admin approval.
 */
$supRows = $suppliers ?? [];
?>
<div class="modal fade" id="createPoModal" tabindex="-1" aria-labelledby="createPoModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-fullscreen-sm-down modal-dialog-scrollable">
        <div class="modal-content">
            <form method="POST" action="?controller=warehouse&action=createPurchasingPo" id="createPoForm">
                <input type="hidden" name="lines" id="cpLines" value="">
                <input type="hidden" name="source_ref" id="cpSourceRef" value="">
                <input type="hidden" name="open_print" value="1">
                <div class="modal-header">
                    <h5 class="modal-title" id="createPoModalLabel"><i class="bi bi-cart-plus me-2"></i>Create Purchase Order</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">

                    <!-- 1. Source -->
                    <div class="row g-3 mb-3 border rounded p-2 bg-light">
                        <div class="col-md-4">
                            <label class="form-label">Source Type <span class="text-danger">*</span></label>
                            <select class="form-select" id="cpSourceType" required>
                                <option value="">Select type&hellip;</option>
                                <option value="prf">PRF (Purchase Request Form)</option>
                                <option value="mrp">MRP (System Admin approved)</option>
                            </select>
                        </div>
                        <div class="col-md-8">
                            <label class="form-label">Source <span class="text-danger">*</span></label>
                            <select class="form-select" id="cpSource" required disabled>
                                <option value="">Select source type first&hellip;</option>
                            </select>
                        </div>
                    </div>

                    <!-- 2. Requested items (readonly + multi-select) -->
                    <div id="cpRequestedWrap" class="d-none">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h6 class="mb-0"><i class="bi bi-list-check me-1"></i>Requested Items <span class="text-muted fw-normal small">(untick to exclude from the PO)</span></h6>
                        </div>
                        <div class="table-responsive mb-3">
                            <table class="table table-sm table-bordered align-middle mb-0">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width:40px"></th>
                                        <th style="min-width:130px">Item Code</th>
                                        <th>Description</th>
                                        <th style="width:80px">Qty</th>
                                        <th style="width:70px">UOM</th>
                                    </tr>
                                </thead>
                                <tbody id="cpRequestedBody">
                                    <tr><td colspan="5" class="text-center text-muted small py-2">Loading&hellip;</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- 3. PO header -->
                    <div class="row g-3 mb-3">
                        <div class="col-md-5">
                            <label class="form-label">Supplier / Vendor <span class="text-danger">*</span></label>
                            <select class="form-select" id="cpSupplier" name="supplier_id" required>
                                <option value="">Select supplier…</option>
                                <?php foreach ($supRows as $s): ?>
                                <option value="<?= (int) $s['supplier_id'] ?>"
                                        data-name="<?= htmlspecialchars($s['supplier_name']) ?>"
                                        data-tax="<?= htmlspecialchars($s['tax_id_number'] ?? '') ?>"
                                        data-address="<?= htmlspecialchars($s['address'] ?? '') ?>"
                                        data-terms="<?= htmlspecialchars($s['credit_term'] ?? '') ?>">
                                    <?= htmlspecialchars($s['supplier_name']) ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text d-none" id="cpSupplierNote">Suppliers come from each item's approved quote.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">PO No. / Reference</label>
                            <input type="text" class="form-control" name="po_ref" id="cpRef" maxlength="50" placeholder="e.g. PO-2026-001">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Date</label>
                            <input type="date" class="form-control" name="order_date" value="<?= htmlspecialchars(date('Y-m-d')) ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">TIN</label>
                            <input type="text" class="form-control" id="cpTin" readonly placeholder="—">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Address</label>
                            <input type="text" class="form-control" id="cpAddress" readonly placeholder="—">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Payment Terms</label>
                            <input type="text" class="form-control" id="cpTerms" readonly placeholder="—">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Date Required</label>
                            <input type="date" class="form-control" name="expected_date">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Deliver To</label>
                            <input type="text" class="form-control" readonly value="<?= htmlspecialchars(\App\Models\ProcurementPrModel::PO_SITES['001']['address']) ?>">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Deliver Notes</label>
                            <textarea class="form-control" name="remarks" rows="2" placeholder="Delivery instructions (optional)"></textarea>
                        </div>
                    </div>

                    <!-- 4. PO lines (source-driven, readonly) -->
                    <div class="d-flex justify-content-between align-items-center border-top pt-3 mb-2">
                        <h6 class="mb-0"><i class="bi bi-list-task me-1"></i>Line Items</h6>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th style="min-width:160px">Supplier</th>
                                    <th style="min-width:220px">Particulars</th>
                                    <th style="min-width:120px">Item Code</th>
                                    <th style="width:90px">Qty</th>
                                    <th style="width:70px">UOM</th>
                                    <th style="width:130px">Unit Price</th>
                                    <th style="width:120px">Amount</th>
                                </tr>
                            </thead>
                            <tbody id="cpItemsBody">
                                <tr><td colspan="7" class="text-center text-muted small py-2">Select a source and items above.</td></tr>
                            </tbody>
                            <tfoot class="table-light">
                                <tr>
                                    <td colspan="6" class="text-end fw-semibold">TOTAL</td>
                                    <td class="text-end fw-semibold" id="cpTotal">0.00</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <div class="form-text">Lines come from the selected source (readonly). Unit Price is editable only when the source has no price. The PO is saved to the Purchasing PO module awaiting WHSE Admin approval.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="cpSubmit"><i class="bi bi-printer me-1"></i> Create and Print</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const modal = document.getElementById('createPoModal');
    if (!modal) return;
    const form = document.getElementById('createPoForm');
    const linesBody = document.getElementById('cpItemsBody');
    const requestedBody = document.getElementById('cpRequestedBody');
    const requestedWrap = document.getElementById('cpRequestedWrap');
    const typeSel = document.getElementById('cpSourceType');
    const sourceSel = document.getElementById('cpSource');
    const supplierSel = document.getElementById('cpSupplier');
    const supplierNote = document.getElementById('cpSupplierNote');
    const linesInput = document.getElementById('cpLines');

    let sourceItems = [];   // fetched items of the chosen source
    let checkedIdx = new Set(); // indexes into sourceItems (selectable, pre-checked)
    let linesState = [];     // {item_id, code, name, qty, uom, price, supplierName}

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // ── Supplier display (TIN / Address / Payment Terms; readonly) ──
    function clearSupplierDisplay() {
        document.getElementById('cpTin').value = '';
        document.getElementById('cpAddress').value = '';
        document.getElementById('cpTerms').value = '';
    }
    function fillSupplierDisplay() {
        const opt = supplierSel.options[supplierSel.selectedIndex];
        const d = (opt && opt.dataset) ? opt.dataset : {};
        document.getElementById('cpTin').value = d.tax || '';
        document.getElementById('cpAddress').value = d.address || '';
        document.getElementById('cpTerms').value = d.terms || '';
        if (!supplierSel.value) return;
        const chosen = supplierSel.value;
        fetch('?controller=pr&action=supplierInfo&id=' + encodeURIComponent(chosen))
            .then(function(r) { return r.json(); })
            .then(function(info) {
                if (!info || !info.success || supplierSel.value !== chosen) return; // stale / switched
                document.getElementById('cpTin').value = info.tin || '';
                document.getElementById('cpAddress').value = info.address || '';
                document.getElementById('cpTerms').value = info.terms || '';
            })
            .catch(function() { /* keep the attribute-based values */ });
    }
    supplierSel.addEventListener('change', function() {
        fillSupplierDisplay();
        buildLines(); // MRP lines take the header supplier
    });

    // ── Amount / TOTAL ──
    function money(n) { return n > 0 ? n.toFixed(2) : ''; }
    function recalc() {
        let total = 0;
        linesState.forEach(function(l) {
            const amt = (Number(l.qty) || 0) * (Number(l.price) || 0);
            total += amt;
        });
        document.getElementById('cpTotal').textContent = total > 0 ? total.toFixed(2) : '0.00';
    }

    // ── Requested items (readonly checkboxes) ──
    function renderRequested() {
        requestedWrap.classList.remove('d-none');
        if (!sourceItems.length) {
            requestedBody.innerHTML = '<tr><td colspan="5" class="text-center text-muted small py-2">This source has no items.</td></tr>';
            return;
        }
        requestedBody.innerHTML = sourceItems.map(function(it, idx) {
            const checked = checkedIdx.has(idx) ? ' checked' : '';
            const disabled = it.selectable ? '' : ' disabled title="No master item — cannot be added to a PO"';
            return '<tr>' +
                '<td class="text-center"><input type="checkbox" class="form-check-input cp-pick" data-idx="' + idx + '"' + checked + disabled + '></td>' +
                '<td><small>' + esc(it.code || '—') + '</small></td>' +
                '<td>' + esc(it.name) + (it.selectable ? '' : ' <span class="text-danger small">(no master item)</span>') + '</td>' +
                '<td class="text-end">' + esc(it.qty) + '</td>' +
                '<td>' + esc(it.uom || '—') + '</td>' +
                '</tr>';
        }).join('');
    }
    requestedBody.addEventListener('change', function(e) {
        const cb = e.target.closest('.cp-pick');
        if (!cb) return;
        const idx = parseInt(cb.getAttribute('data-idx'), 10);
        if (cb.checked) checkedIdx.add(idx); else checkedIdx.delete(idx);
        buildLines();
    });

    // ── PO lines from checked source items (readonly source-only) ──
    function buildLines() {
        const headerSupplier = supplierSel.value
            ? (supplierSel.options[supplierSel.selectedIndex].dataset.name || supplierSel.options[supplierSel.selectedIndex].textContent.trim())
            : '';
        linesState = [];
        sourceItems.forEach(function(it, idx) {
            if (!checkedIdx.has(idx) || !it.selectable) return;
            linesState.push({
                item_id: it.item_id,
                code: it.code || '',
                name: it.name || '',
                qty: Number(it.qty) || 0,
                uom: it.uom || '',
                price: (it.price !== null && it.price !== undefined) ? Number(it.price) : null,
                supplierName: (sourceType() === 'prf') ? (it.supplier || '') : headerSupplier
            });
        });
        renderLines();
        // PRF: header Supplier + TIN/address/terms come straight from the
        // source's approved quote while all checked lines share one supplier.
        if (sourceType() === 'prf') {
            const checkedItems = sourceItems.filter(function(it, i) { return checkedIdx.has(i) && it.selectable; });
            const uniqueSupplierIds = [...new Set(checkedItems.map(function(it) { return it.supplier_id; })
                .filter(function(x) { return x !== null && x !== undefined; }))];
            if (uniqueSupplierIds.length === 1) {
                const sid = uniqueSupplierIds[0];
                const first = checkedItems.find(function(it) { return it.supplier_id === sid; }) || {};
                const optExists = [...supplierSel.options].some(function(o) { return Number(o.value) === Number(sid); });
                if (optExists) supplierSel.value = String(sid);
                document.getElementById('cpTin').value = first.supplier_tax || '';
                document.getElementById('cpAddress').value = first.supplier_address || '';
                document.getElementById('cpTerms').value = first.supplier_terms || '';
                supplierNote.textContent = 'Suppliers come from each item\u2019s approved quote.';
            } else {
                supplierSel.value = '';
                clearSupplierDisplay();
                supplierNote.textContent = uniqueSupplierIds.length > 1
                    ? 'Multiple suppliers on this PO — see the Supplier column in line items.'
                    : 'Suppliers come from each item\u2019s approved quote.';
            }
        }
        recalc();
    }

    function renderLines() {
        if (!linesState.length) {
            linesBody.innerHTML = '<tr><td colspan="7" class="text-center text-muted small py-2">Tick at least one requested item above.</td></tr>';
            recalc();
            return;
        }
        linesBody.innerHTML = linesState.map(function(l, i) {
            const priceLocked = l.price !== null && Number(l.price) > 0;
            return '<tr>' +
                '<td><small>' + esc(l.supplierName || '—') + '</small></td>' +
                '<td><input type="text" class="form-control form-control-sm" value="' + esc(l.name) + '" readonly></td>' +
                '<td><small>' + esc(l.code || '—') + '</small></td>' +
                '<td><input type="number" class="form-control form-control-sm" value="' + l.qty + '" readonly></td>' +
                '<td>' + esc(l.uom || '—') + '</td>' +
                '<td><input type="number" class="form-control form-control-sm cp-line-price" data-i="' + i + '" step="0.01" min="0" value="' + (priceLocked ? Number(l.price).toFixed(2) : '') + '" placeholder="0.00"' + (priceLocked ? ' readonly' : '') + '></td>' +
                '<td class="text-end cp-line-amount small" data-i="' + i + '">' + money((Number(l.qty) || 0) * (Number(l.price) || 0)) + '</td>' +
                '</tr>';
        }).join('');
        recalc();
    }
    linesBody.addEventListener('input', function(e) {
        const inp = e.target.closest('.cp-line-price');
        if (!inp) return;
        const i = parseInt(inp.getAttribute('data-i'), 10);
        const v = parseFloat(inp.value);
        linesState[i].price = isNaN(v) ? 0 : v;
        const amtCell = linesBody.querySelector('.cp-line-amount[data-i="' + i + '"]');
        if (amtCell) amtCell.textContent = money((Number(linesState[i].qty) || 0) * linesState[i].price);
        recalc();
    });

    function sourceType() { return typeSel.value; }

    // ── Source selection ──
    typeSel.addEventListener('change', function() {
        sourceSel.innerHTML = '<option value="">Loading sources…</option>';
        sourceSel.disabled = true;
        sourceItems = [];
        checkedIdx = new Set();
        linesState = [];
        requestedWrap.classList.add('d-none');
        linesBody.innerHTML = '<tr><td colspan="7" class="text-center text-muted small py-2">Select a source and items above.</td></tr>';
        recalc();
        clearSupplierDisplay();
        const t = typeSel.value;
        if (!t) {
            sourceSel.innerHTML = '<option value="">Select source type first…</option>';
            resetSupplierMode();
            return;
        }
        resetSupplierMode(); // PRF → header supplier follows the source; MRP → manual
        fetch('?controller=pr&action=poSourceData&type=' + encodeURIComponent(t))
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (typeSel.value !== t) return; // switched type meanwhile
                if (!data.success) { Dlg.alert(data.error || 'Failed to load sources.'); return; }
                sourceSel.innerHTML = '<option value="">Select source…</option>' +
                    (data.sources || []).map(function(s) {
                        return '<option value="' + s.id + '" data-code="' + esc(s.code || '') + '">' + esc(s.label) + '</option>';
                    }).join('');
                sourceSel.disabled = false;
            })
            .catch(function() { Dlg.alert('Failed to load sources.'); });
    });

    sourceSel.addEventListener('change', function() {
        sourceItems = [];
        checkedIdx = new Set();
        linesState = [];
        requestedWrap.classList.add('d-none');
        linesBody.innerHTML = '<tr><td colspan="7" class="text-center text-muted small py-2">Select a source and items above.</td></tr>';
        recalc();
        const t = typeSel.value;
        const id = sourceSel.value;
        if (!t || !id) return;
        fetch('?controller=pr&action=poSourceData&type=' + encodeURIComponent(t) + '&id=' + encodeURIComponent(id))
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (typeSel.value !== t || sourceSel.value !== id) return; // switched meanwhile
                if (!data.success) { Dlg.alert(data.error || 'Failed to load items.'); return; }
                sourceItems = data.items || [];
                checkedIdx = new Set();
                sourceItems.forEach(function(it, idx) { if (it.selectable) checkedIdx.add(idx); });
                renderRequested();
                resetSupplierMode();
                buildLines();
            })
            .catch(function() { Dlg.alert('Failed to load items.'); });
    });

    // PRF: header supplier follows the source's approved quotes (per-line on the table).
    // MRP: header supplier is manual and required (runs carry no supplier).
    function resetSupplierMode() {
        const isPrf = typeSel.value === 'prf';
        supplierSel.disabled = isPrf;
        supplierNote.classList.toggle('d-none', !isPrf);
        if (isPrf) {
            supplierSel.value = '';
        }
    }

    modal.addEventListener('show.bs.modal', function() {
        sourceItems = [];
        checkedIdx = new Set();
        linesState = [];
        typeSel.value = '';
        document.getElementById('cpSourceRef').value = '';
        requestedWrap.classList.add('d-none');
        linesBody.innerHTML = '<tr><td colspan="7" class="text-center text-muted small py-2">Select a source and items above.</td></tr>';
        sourceSel.innerHTML = '<option value="">Select source type first…</option>';
        sourceSel.disabled = true;
        resetSupplierMode();
        clearSupplierDisplay();
        recalc();
    });

    form.addEventListener('submit', function(e) {
        if (!typeSel.value) {
            e.preventDefault();
            Dlg.alert('Select a source type (PRF or MRP).');
            return;
        }
        if (!sourceSel.value) {
            e.preventDefault();
            Dlg.alert('Select a source.');
            return;
        }
        if (typeSel.value === 'mrp' && !supplierSel.value) {
            e.preventDefault();
            Dlg.alert('Select a supplier for this MRP PO.');
            return;
        }
        if (!linesState.length) {
            e.preventDefault();
            Dlg.alert('Tick at least one requested item.');
            return;
        }
        let missingSupplier = 0;
        const lines = [];
        linesState.forEach(function(l) {
            if (!l.supplierName) { missingSupplier++; return; }
            lines.push({
                supplier_name: l.supplierName,
                item_id: l.item_id,
                quantity: l.qty,
                unit_cost: Number(l.price) || 0
            });
        });
        if (missingSupplier) {
            e.preventDefault();
            Dlg.alert(missingSupplier + ' item(s) have no approved supplier — the System Admin must approve a supplier first.');
            return;
        }
        if (lines.length !== linesState.length) {
            e.preventDefault();
            Dlg.alert('Some lines are incomplete.');
            return;
        }
        var srcOpt = sourceSel.options[sourceSel.selectedIndex];
        document.getElementById('cpSourceRef').value = (srcOpt && srcOpt.dataset && srcOpt.dataset.code) || '';
        linesInput.value = JSON.stringify(lines);
    });
});
</script>
