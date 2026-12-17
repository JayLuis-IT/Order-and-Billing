<div class="d-flex justify-content-between align-items-center mb-4">
    <form method="GET" class="d-flex align-items-end gap-2 flex-wrap">
        <input type="hidden" name="controller" value="rnd">
        <input type="hidden" name="action" value="bomCalculator">
        <div>
            <label class="form-label fw-bold mb-1">Select BOM</label>
            <select name="bom_id" class="form-select" style="min-width:340px" required id="calcBomSelect">
                <option value="">— Choose a BOM —</option>
                <?php foreach ($boms as $b): ?>
                <option value="<?= $b['id'] ?>" data-item-type="<?= htmlspecialchars($b['fg_item_type'] ?? 'FG') ?>" data-item-uom="<?= htmlspecialchars($b['fg_item_uom'] ?? '') ?>" data-std-qty="<?= htmlspecialchars($b['standard_batch_qty'] ?? '') ?>" <?= ($selectedBomId == $b['id']) ? 'selected' : '' ?>>
                    <?= htmlspecialchars(($b['bom_code'] ?? 'BOM') . ' — ' . $b['fg_name'] . ' (' . $b['fg_code'] . ')') ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="form-label fw-bold mb-1" id="targetQtyLabel"><span id="targetQtyLabelText">Target Qty</span></label>
            <input type="number" name="target_qty" class="form-control" style="width:180px"
                   min="0.01" step="any" required
                   value="<?= $targetQty !== null && $targetQty !== '' ? htmlspecialchars((string) $targetQty) : '' ?>">
        </div>
        <button type="submit" name="calculate" value="1" class="btn btn-primary">
            <i class="bi bi-calculator me-1"></i>Calculate
        </button>
    </form>
</div>

<!-- Shown when the selected BOM has no standard batch qty -->
<!-- NOTE: no data-bs-dismiss — Bootstrap's alert dismiss DELETES the node
     from the DOM, which would stop the notice from ever re-appearing. -->
<div class="alert alert-warning mb-3 d-none" id="noStdQtyNotice" role="alert">
    <i class="bi bi-exclamation-triangle me-1"></i>
    This BOM has no standard batch qty set. Enter a target quantity manually or set one in the BOM.
</div>

<?php if ($didCalculate && $calcHeader): ?>
<div class="card data-card mb-4">
    <div class="card-header"><i class="bi bi-info-circle me-2"></i>Calculation Basis</div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-3"><strong>BOM:</strong> <code><?= htmlspecialchars($calcHeader['bom_code']) ?></code></div>
            <div class="col-md-4"><strong>Finished Good:</strong> <?= htmlspecialchars($calcHeader['fg_name']) ?></div>
            <div class="col-md-2"><strong><?= (($calcHeader['fg_item_type'] ?? 'FG') === 'SFG') ? 'Qty (' . htmlspecialchars($calcHeader['fg_item_uom'] ?? 'UOM') . '):' : 'Target Qty:' ?></strong> <?= formatNum($calcHeader['target_qty']) ?> <?= ($calcHeader['fg_item_type'] ?? 'FG') === 'SFG' ? htmlspecialchars($calcHeader['fg_item_uom'] ?? 'Pcs') : 'Pcs' ?></div>
            <div class="col-md-3"><strong>Fill Volume:</strong> <?= formatNum($calcHeader['fill_volume']) ?> <?= htmlspecialchars($calcHeader['uom']) ?></div>
        </div>
        <div class="row mt-2">
            <div class="col-md-3"><strong>UOM Divisor:</strong> <?= formatNum($calcHeader['batch_unit_divisor']) ?></div>
            <?php if (!empty($calcHeader['is_legacy_formula'])): ?>
            <div class="col-md-3"><span class="badge bg-warning text-dark">Legacy formula</span></div>
            <?php endif; ?>
        </div>
        <div class="mt-2 text-muted small">
            RM/SFG: (Target &times; Fill Volume &divide; Divisor) &times; (Dosage&thinsp;/&thinsp;100) &times; (1 + Wastage&thinsp;/&thinsp;100)
            &nbsp;|&nbsp;
            PM: Target &times; Dosage &times; (1 + Wastage&thinsp;/&thinsp;100)
        </div>
    </div>
</div>

<?php if (empty($calcRows)): ?>
<div class="card data-card">
    <div class="card-body text-center py-5">
        <i class="bi bi-exclamation-circle" style="font-size:3rem; opacity:.3;"></i>
        <h5 class="mt-3">No BOM components found</h5>
        <p class="text-muted mb-0">This BOM has no components yet.</p>
    </div>
</div>
<?php else: ?>
<div class="card data-card mb-4">
    <div class="card-header">
        <i class="bi bi-list-check me-2"></i>
        <strong>Material Requirements — <?= htmlspecialchars($calcHeader['fg_code'] . ' - ' . $calcHeader['fg_name']) ?></strong>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-bordered mb-0">
            <thead>
                <tr>
                    <th>Item Code</th>
                    <th>Description</th>
                    <th>Category</th>
                    <th class="text-end">Dosage</th>
                    <th class="text-end">Wastage %</th>
                    <th class="text-end">Required Qty</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($calcRows as $row): ?>
                <tr>
                    <td><code><?= htmlspecialchars($row['item_code']) ?></code></td>
                    <td><?= htmlspecialchars($row['item_description']) ?></td>
                    <td><span class="badge bg-light text-dark border"><?= htmlspecialchars($row['item_type']) ?></span></td>
                    <td class="text-end"><?= formatNum($row['dosage_rate'], 4) ?><?= in_array($row['item_type'], ['RM', 'SFG']) ? '%' : '' ?></td>
                    <td class="text-end"><?= formatNum($row['wastage_allowance_pct']) ?>%</td>
                    <td class="text-end fw-bold"><?= formatNum($row['required_qty'], 4) ?> <?= htmlspecialchars($row['uom']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php elseif ($didCalculate): ?>
<div class="card data-card">
    <div class="card-body text-center py-5">
        <i class="bi bi-exclamation-circle" style="font-size:3rem; opacity:.3;"></i>
        <h5 class="mt-3">BOM not found</h5>
        <p class="text-muted mb-0">Select a valid BOM and enter a target quantity greater than 0.</p>
    </div>
</div>
<?php else: ?>
<div class="card data-card">
    <div class="card-body text-center py-5">
        <i class="bi bi-calculator" style="font-size:3rem; opacity:.3;"></i>
        <h5 class="mt-3">Select a BOM and enter Target Quantity to calculate material requirements.</h5>
        <p class="text-muted mb-0">Nothing is saved — this is a calculator only.</p>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var bomSelect = document.getElementById('calcBomSelect');
    var labelText = document.getElementById('targetQtyLabelText');
    var qtyInput = document.querySelector('input[name="target_qty"]');
    if (!bomSelect || !labelText) return;

    function applyLabel() {
        var opt = bomSelect.options[bomSelect.selectedIndex] || null;
        var type = opt && bomSelect.value ? (opt.getAttribute('data-item-type') || 'FG') : 'FG';
        var uom = opt ? (opt.getAttribute('data-item-uom') || '') : '';
        labelText.textContent = (type === 'SFG')
            ? (uom ? ('QTY(' + uom + ')') : 'QTY(UOM)')
            : 'Target Qty';
    }

    // Keep the target qty in sync with the selected BOM's standard batch qty
    // (empty if the BOM has none). Switching BOMs always replaces the value;
    // on first load only an empty field is prefilled.
    function stdQtyOfSelected() {
        var opt = bomSelect.options[bomSelect.selectedIndex] || null;
        return (opt && bomSelect.value) ? (opt.getAttribute('data-std-qty') || '') : '';
    }

    function applyStdQty() {
        if (qtyInput) qtyInput.value = stdQtyOfSelected();
    }

    var noStdNotice = document.getElementById('noStdQtyNotice');

    // Toggle the "no standard qty" notification for the selected BOM.
    function applyStdNotice() {
        if (!noStdNotice) return;
        var opt = bomSelect.options[bomSelect.selectedIndex] || null;
        var selected = !!(opt && bomSelect.value);
        var std = selected ? (opt.getAttribute('data-std-qty') || '') : '';
        noStdNotice.classList.add('d-none');
        if (selected && std === '') {
            noStdNotice.classList.remove('d-none');
        }
    }

    bomSelect.addEventListener('change', function () {
        applyStdQty();
        applyStdNotice();
        applyLabel();
    });
    // First load: prefill only when empty (GET target_qty wins).
    if (qtyInput && qtyInput.value === '') applyStdQty();
    applyStdNotice();
    applyLabel();
});
</script>
