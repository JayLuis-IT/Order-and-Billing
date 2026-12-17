<?php
/**
 * Create PO modal (Purchased Order — Procurement queue) — modeled on the
 * legacy Cianan Purchase Order form (Image 2), now SOURCE-FIRST:
 *   1. pick a Source Type — PRF (submitted/approved PRFs with approved
 *      supplier(s)) or MRP (System-Admin-approved runs)
 *   2. pick the Source → its requested items list (readonly, checkboxes)
 *   3. checked items become PO lines:
 *        PRF → per line a supplier <select> limited to the System-Admin-
 *              approved suppliers + an EDITABLE qty; "+ Split" adds another
 *              row for the same item so the qty can be divided across
 *              approved suppliers (splits must total the requested qty).
 *        MRP → readonly lines taking the manual header supplier.
 * POSTs into the existing Purchasing PO backend
 * (?controller=warehouse&action=createPurchasingPo) — same lines JSON shape
 * (one entry per split row), group lands pending WHSE Admin approval.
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
                                    <th style="min-width:190px">Supplier</th>
                                    <th style="min-width:220px">Particulars</th>
                                    <th style="min-width:120px">Item Code</th>
                                    <th style="width:100px">Qty</th>
                                    <th style="width:70px">UOM</th>
                                    <th style="width:130px">Unit Price</th>
                                    <th style="width:120px">Amount</th>
                                    <th style="width:110px"></th>
                                </tr>
                            </thead>
                            <tbody id="cpItemsBody">
                                <tr><td colspan="8" class="text-center text-muted small py-2">Select a source and items above.</td></tr>
                            </tbody>
                            <tfoot class="table-light">
                                <tr>
                                    <td colspan="7" class="text-end fw-semibold">TOTAL</td>
                                    <td class="text-end fw-semibold" id="cpTotal">0.00</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <div class="form-text">PRF lines are split across the System-Admin-approved suppliers: pick a supplier per row, divide the qty with <i class="bi bi-plus-square"></i> Split — the rows must total the requested qty. Unit Price follows the chosen supplier's approved price. Each supplier becomes a SEPARATE PO with its own PO number, printed sheet and approval; the POs are saved to the Purchasing PO module awaiting WHSE Admin approval.</div>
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
    // One entry per PO line row. PRF items may have SEVERAL rows (split
    // across approved suppliers): {itemIdx, item_id, code, name, uom,
    // prfQty, suppliers[], supplierId, supplierName, price, qty}.
    let linesState = [];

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

    // ── PO lines from checked source items ──
    function fmtQty(n) { return String(Math.round((Number(n) || 0) * 1000) / 1000); }

    function itemSplitSum(itemIdx) {
        let s = 0;
        linesState.forEach(function(l) { if (l.itemIdx === itemIdx) s += Number(l.qty) || 0; });
        return s;
    }
    function itemCount(itemIdx) {
        let n = 0;
        linesState.forEach(function(l) { if (l.itemIdx === itemIdx) n++; });
        return n;
    }

    function prfRow(idx, supplier, qty) {
        const it = sourceItems[idx];
        const sups = it.suppliers || [];
        const s = supplier || null;
        return {
            itemIdx: idx,
            item_id: it.item_id,
            code: it.code || '',
            name: it.name || '',
            uom: it.uom || '',
            prfQty: Number(it.qty) || 0,
            suppliers: sups,
            supplierId: s ? s.id : null,
            supplierName: s ? s.name : '',
            price: s ? Number(s.price) : null,
            qty: qty
        };
    }

    function buildLines() {
        const headerSupplier = supplierSel.value
            ? (supplierSel.options[supplierSel.selectedIndex].dataset.name || supplierSel.options[supplierSel.selectedIndex].textContent.trim())
            : '';
        const isPrf = sourceType() === 'prf';
        const prev = linesState;
        const prevMrpPrice = {};
        if (!isPrf) prev.forEach(function(l) { prevMrpPrice[l.itemIdx] = l.price; });
        linesState = [];
        sourceItems.forEach(function(it, idx) {
            if (!checkedIdx.has(idx) || !it.selectable) return;
            if (isPrf) {
                // Keep existing split rows (supplier + qty edits) for items
                // still ticked; new items start with one full-qty row.
                const existing = prev.filter(function(l) { return l.itemIdx === idx; });
                if (existing.length) {
                    linesState = linesState.concat(existing);
                } else {
                    const row = prfRow(idx, null, Number(it.qty) || 0);
                    const sups = it.suppliers || [];
                    if (sups.length) {
                        row.supplierId = sups[0].id;
                        row.supplierName = sups[0].name;
                        row.price = Number(sups[0].price);
                    }
                    linesState.push(row);
                }
            } else {
                const hasPrice = (it.price !== null && it.price !== undefined);
                linesState.push({
                    itemIdx: idx,
                    item_id: it.item_id,
                    code: it.code || '',
                    name: it.name || '',
                    uom: it.uom || '',
                    prfQty: null,
                    suppliers: [],
                    // Supplier-approved MRP lines carry their own approved
                    // supplier; zero-lacking runs fall back to the header one.
                    supplierId: it.supplier_id || null,
                    supplierName: it.supplier || headerSupplier,
                    price: (idx in prevMrpPrice) ? prevMrpPrice[idx] : (hasPrice ? Number(it.price) : null),
                    qty: Number(it.qty) || 0
                });
            }
        });
        renderLines();
        if (isPrf) updatePrfHeader();
        else updateMrpHeader();
        recalc();
    }

    // PRF header (Supplier / TIN / Address / Terms): follows the distinct
    // approved suppliers used across the split lines.
    function updatePrfHeader() {
        const ids = [];
        linesState.forEach(function(l) {
            if (l.supplierId !== null && l.supplierId !== undefined && ids.indexOf(l.supplierId) === -1) ids.push(l.supplierId);
        });
        if (ids.length === 1) {
            const sid = ids[0];
            const optExists = [...supplierSel.options].some(function(o) { return Number(o.value) === Number(sid); });
            if (optExists) supplierSel.value = String(sid);
            let sup = null;
            linesState.forEach(function(l) {
                if (Number(l.supplierId) === Number(sid)) {
                    (l.suppliers || []).forEach(function(s) { if (Number(s.id) === Number(sid)) sup = s; });
                }
            });
            document.getElementById('cpTin').value = (sup && sup.tax) || '';
            document.getElementById('cpAddress').value = (sup && sup.address) || '';
            document.getElementById('cpTerms').value = (sup && sup.terms) || '';
            supplierNote.textContent = 'Suppliers come from each item\u2019s approved quote.';
            if (optExists) fillSupplierDisplay();   // same dataset + supplierInfo refresh as a manual pick
        } else {
            supplierSel.value = '';
            clearSupplierDisplay();
            supplierNote.textContent = ids.length > 1
                ? 'Split PO — ' + ids.length + ' suppliers (see the Supplier column in line items).'
                : 'Suppliers come from each item\u2019s approved quote.';
        }
    }

    // MRP header (Supplier / TIN / Address / Terms): supplier-approved runs
    // lock the header select — fill it from the lines' approved supplier(s).
    //   1 distinct supplier → select it + fetch its details (TIN/Address/Terms)
    //   several             → blank + split note (each line shows its supplier)
    //   none (zero-lacking) → untouched; manual header-supplier mode applies
    function updateMrpHeader() {
        if (typeSel.value !== 'mrp') return;
        const ids = [];
        linesState.forEach(function(l) {
            if (l.supplierId !== null && l.supplierId !== undefined && ids.indexOf(l.supplierId) === -1) ids.push(l.supplierId);
        });
        if (ids.length === 1) {
            const sid = ids[0];
            const optExists = [...supplierSel.options].some(function(o) { return Number(o.value) === Number(sid); });
            if (optExists) {
                supplierSel.value = String(sid);
                fillSupplierDisplay();   // dataset fill + supplierInfo refresh
            }
            supplierNote.textContent = 'Suppliers were approved by the System Admin — shown per line.';
        } else if (ids.length > 1) {
            supplierSel.value = '';
            clearSupplierDisplay();
            supplierNote.textContent = 'Split PO — ' + ids.length + ' suppliers (see the Supplier column in line items).';
        }
    }

    function renderLines() {
        if (!linesState.length) {
            linesBody.innerHTML = '<tr><td colspan="8" class="text-center text-muted small py-2">Tick at least one requested item above.</td></tr>';
            recalc();
            return;
        }
        const isPrf = sourceType() === 'prf';
        linesBody.innerHTML = linesState.map(function(l, i) {
            const priceLocked = l.price !== null && l.price !== undefined && Number(l.price) > 0;
            let supCell;
            if (isPrf) {
                const opts = (l.suppliers || []).map(function(s) {
                    return '<option value="' + s.id + '"' + (Number(s.id) === Number(l.supplierId) ? ' selected' : '') + '>' +
                        esc(s.name) + ' — &#8369;' + Number(s.price).toFixed(2) + '</option>';
                }).join('');
                supCell = '<select class="form-select form-select-sm cp-line-supplier" data-i="' + i + '">' +
                    '<option value="">Select approved supplier&hellip;</option>' + opts + '</select>';
            } else {
                supCell = '<small>' + esc(l.supplierName || '—') + '</small>';
            }
            let qtyCell;
            if (isPrf) {
                const sum = itemSplitSum(l.itemIdx);
                const ok = Math.abs(sum - (l.prfQty || 0)) < 1e-6;
                qtyCell = '<input type="number" class="form-control form-control-sm cp-line-qty" data-i="' + i + '" min="0.01" step="any" value="' + (Number(l.qty) || 0) + '">' +
                    '<small class="d-block cp-line-rem ' + (ok ? 'text-muted' : 'text-danger') + '" data-i="' + i + '">' + fmtQty(sum) + '/' + fmtQty(l.prfQty || 0) + '</small>';
            } else {
                qtyCell = '<input type="number" class="form-control form-control-sm" value="' + l.qty + '" readonly>';
            }
            let actions = '';
            if (isPrf) {
                actions = '<button type="button" class="btn btn-sm btn-outline-secondary cp-split me-1" data-i="' + i + '" title="Split this qty across another approved supplier"><i class="bi bi-plus-square"></i> Split</button>';
                if (itemCount(l.itemIdx) > 1) {
                    actions += '<button type="button" class="btn btn-sm btn-outline-danger cp-unsplit" data-i="' + i + '" title="Remove this split row"><i class="bi bi-x-lg"></i></button>';
                }
            }
            const priceVal = (l.price !== null && l.price !== undefined && Number(l.price) > 0) ? Number(l.price).toFixed(2) : '';
            return '<tr>' +
                '<td>' + supCell + '</td>' +
                '<td><input type="text" class="form-control form-control-sm" value="' + esc(l.name) + '" readonly></td>' +
                '<td><small>' + esc(l.code || '—') + '</small></td>' +
                '<td>' + qtyCell + '</td>' +
                '<td>' + esc(l.uom || '—') + '</td>' +
                '<td><input type="number" class="form-control form-control-sm cp-line-price" data-i="' + i + '" step="0.01" min="0" value="' + priceVal + '" placeholder="0.00"' + (priceLocked ? ' readonly' : '') + '></td>' +
                '<td class="text-end cp-line-amount small" data-i="' + i + '">' + money((Number(l.qty) || 0) * (Number(l.price) || 0)) + '</td>' +
                '<td class="text-nowrap">' + actions + '</td>' +
                '</tr>';
        }).join('');
        recalc();
    }

    function refreshRemHints(itemIdx) {
        const sum = itemSplitSum(itemIdx);
        const prfQty = (linesState.find(function(l) { return l.itemIdx === itemIdx; }) || {}).prfQty || 0;
        const ok = Math.abs(sum - prfQty) < 1e-6;
        linesBody.querySelectorAll('.cp-line-rem').forEach(function(el) {
            const j = parseInt(el.getAttribute('data-i'), 10);
            const r = linesState[j];
            if (!r || r.itemIdx !== itemIdx) return;
            el.textContent = fmtQty(sum) + '/' + fmtQty(r.prfQty || 0);
            el.classList.toggle('text-danger', !ok);
            el.classList.toggle('text-muted', ok);
        });
    }

    function applyQty(inp) {
        const i = parseInt(inp.getAttribute('data-i'), 10);
        const row = linesState[i];
        if (!row) return;
        const v = parseFloat(inp.value);
        row.qty = isNaN(v) ? 0 : v;
        const amtCell = linesBody.querySelector('.cp-line-amount[data-i="' + i + '"]');
        if (amtCell) amtCell.textContent = money((Number(row.qty) || 0) * (Number(row.price) || 0));
        refreshRemHints(row.itemIdx);
        recalc();
    }

    linesBody.addEventListener('change', function(e) {
        const sup = e.target.closest('.cp-line-supplier');
        if (sup) {
            const i = parseInt(sup.getAttribute('data-i'), 10);
            const row = linesState[i];
            if (!row) return;
            const sid = parseInt(sup.value, 10);
            const s = (row.suppliers || []).find(function(x) { return Number(x.id) === sid; }) || null;
            row.supplierId = s ? s.id : null;
            row.supplierName = s ? s.name : '';
            row.price = s ? Number(s.price) : null;
            renderLines();
            updatePrfHeader();
            recalc();
            return;
        }
        const qty = e.target.closest('.cp-line-qty');
        if (qty) applyQty(qty);
    });

    linesBody.addEventListener('input', function(e) {
        const qty = e.target.closest('.cp-line-qty');
        if (qty) { applyQty(qty); return; }
        const inp = e.target.closest('.cp-line-price');
        if (!inp) return;
        const i = parseInt(inp.getAttribute('data-i'), 10);
        const v = parseFloat(inp.value);
        linesState[i].price = isNaN(v) ? 0 : v;
        const amtCell = linesBody.querySelector('.cp-line-amount[data-i="' + i + '"]');
        if (amtCell) amtCell.textContent = money((Number(linesState[i].qty) || 0) * linesState[i].price);
        recalc();
    });

    linesBody.addEventListener('click', function(e) {
        const split = e.target.closest('.cp-split');
        if (split) {
            const i = parseInt(split.getAttribute('data-i'), 10);
            const row = linesState[i];
            if (!row) return;
            // Divide THIS row's qty in half so the item total stays intact.
            const q = Number(row.qty) || 0;
            const take = Math.ceil(q / 2);
            row.qty = Math.round((q - take) * 1000) / 1000;
            const newRow = Object.assign({}, row, { qty: take, supplierId: null, supplierName: '', price: null });
            linesState.splice(i + 1, 0, newRow);
            renderLines();
            updatePrfHeader();
            recalc();
            return;
        }
        const un = e.target.closest('.cp-unsplit');
        if (un) {
            const i = parseInt(un.getAttribute('data-i'), 10);
            const row = linesState[i];
            if (!row || itemCount(row.itemIdx) <= 1) return;
            // Fold this row's qty back into the item's first row so the
            // total keeps matching the requested qty.
            const first = linesState.find(function(l, j) { return j !== i && l.itemIdx === row.itemIdx; });
            if (first) first.qty = Math.round(((Number(first.qty) || 0) + (Number(row.qty) || 0)) * 1000) / 1000;
            linesState.splice(i, 1);
            renderLines();
            updatePrfHeader();
            recalc();
        }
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
        linesBody.innerHTML = '<tr><td colspan="8" class="text-center text-muted small py-2">Select a source and items above.</td></tr>';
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
        linesBody.innerHTML = '<tr><td colspan="8" class="text-center text-muted small py-2">Select a source and items above.</td></tr>';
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

    // PRF: header supplier follows the source's approved quotes (per-line on
    // the table). MRP whose lines already carry their System-Admin-approved
    // supplier: same lock, each line shows its own supplier. Zero-lacking MRP
    // (no approved lines): header supplier stays manual and required.
    function resetSupplierMode() {
        const isPrf = typeSel.value === 'prf';
        const mrpApproved = !isPrf && typeSel.value === 'mrp'
            && sourceItems.length > 0
            && sourceItems.every(function(l) { return !!l.supplier; });
        const lock = isPrf || mrpApproved;
        supplierSel.disabled = lock;
        supplierNote.classList.toggle('d-none', !lock);
        if (lock) {
            supplierSel.value = '';
            supplierNote.textContent = mrpApproved
                ? 'Suppliers were approved by the System Admin — shown per line.'
                : 'Suppliers come from each item\u2019s approved quote.';
        }
    }

    modal.addEventListener('show.bs.modal', function() {
        sourceItems = [];
        checkedIdx = new Set();
        linesState = [];
        typeSel.value = '';
        document.getElementById('cpSourceRef').value = '';
        requestedWrap.classList.add('d-none');
        linesBody.innerHTML = '<tr><td colspan="8" class="text-center text-muted small py-2">Select a source and items above.</td></tr>';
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
        if (typeSel.value === 'mrp' && !supplierSel.disabled && !supplierSel.value) {
            e.preventDefault();
            Dlg.alert('Select a supplier for this MRP PO.');
            return;
        }
        if (!linesState.length) {
            e.preventDefault();
            Dlg.alert('Tick at least one requested item.');
            return;
        }
        const lines = [];
        if (typeSel.value === 'prf') {
            // PRF: every row needs an approved supplier + qty > 0, and each
            // item's split rows must total the requested qty exactly.
            let msg = null;
            const byItem = {};
            linesState.forEach(function(l) { (byItem[l.itemIdx] = byItem[l.itemIdx] || []).push(l); });
            Object.keys(byItem).forEach(function(k) {
                if (msg) return;
                const rows = byItem[k];
                const it = sourceItems[parseInt(k, 10)] || {};
                const label = it.code || it.name || 'Item';
                const total = Number(it.qty) || 0;
                let sum = 0;
                for (let r = 0; r < rows.length; r++) {
                    if (!rows[r].supplierId) { msg = label + ': choose an approved supplier for every row.'; return; }
                    if (!(Number(rows[r].qty) > 0)) { msg = label + ': every split row needs a qty greater than zero.'; return; }
                    sum += Number(rows[r].qty) || 0;
                }
                if (!msg && Math.abs(sum - total) > 1e-6) {
                    msg = label + ': split quantities total ' + fmtQty(sum) + ' of ' + fmtQty(total) + ' ' + (it.uom || '') +
                        ' — they must add up to the requested qty.';
                }
            });
            if (msg) {
                e.preventDefault();
                Dlg.alert(msg);
                return;
            }
            linesState.forEach(function(l) {
                lines.push({
                    supplier_name: l.supplierName,
                    item_id: l.item_id,
                    quantity: Number(l.qty),
                    unit_cost: Number(l.price) || 0
                });
            });
        } else {
            let missingSupplier = 0;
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
                Dlg.alert(missingSupplier + ' item(s) have no supplier — select a supplier in the PO header first.');
                return;
            }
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

    // ── Deep link: ?controller=pr&action=procurement&create_po=1
    //              &source_type=mrp&source_id=N ─────────────────────────────
    // Auto-opens this modal with Source Type + Source preselected (the MRP
    // Request page's "Create PO (N)" button links here). Registered after the
    // modal's own show-reset listener (registration order), then waits for
    // the async source list before selecting the source; the params are
    // stripped from the URL so a refresh does not reopen the modal.
    (function () {
        var params;
        try { params = new URLSearchParams(window.location.search); } catch (e) { return; }
        if (params.get('create_po') !== '1') return;
        var type = params.get('source_type');
        var sourceId = params.get('source_id') || '';
        if ((type !== 'prf' && type !== 'mrp') || !/^\d+$/.test(sourceId)) return;
        var url = new URL(window.location.href);
        url.searchParams.delete('create_po');
        url.searchParams.delete('source_type');
        url.searchParams.delete('source_id');
        window.history.replaceState({}, '', url.toString());
        modal.addEventListener('show.bs.modal', function onDeepShow() {
            modal.removeEventListener('show.bs.modal', onDeepShow);
            typeSel.value = type;
            typeSel.dispatchEvent(new Event('change'));
            var tries = 0;
            var timer = setInterval(function () {
                tries++;
                var opt = sourceSel.querySelector('option[value="' + sourceId + '"]');
                if (opt) {
                    clearInterval(timer);
                    if (sourceSel.disabled) return;   // user switched type meanwhile
                    sourceSel.value = sourceId;
                    sourceSel.dispatchEvent(new Event('change'));
                } else if (tries > 120) {
                    clearInterval(timer);             // source not offered (e.g. already ordered)
                }
            }, 50);
        });
        bootstrap.Modal.getOrCreateInstance(modal).show();
    })();
});
</script>
