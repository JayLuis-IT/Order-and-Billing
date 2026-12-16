<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div>
        <h5 class="mb-1"><i class="bi bi-clipboard-data me-2 text-primary"></i>LMR Bulk</h5>
        <small class="text-muted">Released Bulk (SFG) LMRs — record the actual output quantity to post it to Bulk SOH.</small>
    </div>
    <ul class="nav nav-pills">
        <?php
        $tabs = [
            'pending'  => 'Pending QC' . ($pendingCount ? ' <span class="badge bg-danger ms-1">' . (int) $pendingCount . '</span>' : ''),
            'approved' => 'Approved',
            'rejected' => 'Rejected',
            'all'      => 'All',
        ];
        foreach ($tabs as $key => $label): ?>
            <li class="nav-item">
                <a class="nav-link <?= $status === $key ? 'active' : '' ?>" href="?controller=qc&action=lmrBulk&status=<?= $key ?>"><?= $label ?></a>
            </li>
        <?php endforeach; ?>
    </ul>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>LMR No.</th>
                        <th>Item</th>
                        <th>Lot Number</th>
                        <th class="text-end">Requested Qty</th>
                        <th class="text-end">Actual Qty</th>
                        <th>Customer</th>
                        <th>Status</th>
                        <th class="text-center">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($lots)): ?>
                        <tr><td colspan="8" class="text-center text-muted py-4">No bulk LMR lots here.</td></tr>
                    <?php else: ?>
                        <?php foreach ($lots as $lot): ?>
                            <?php
                            $badge = $lot['qc_status'] === 'approved' ? 'bg-success'
                                : ($lot['qc_status'] === 'rejected' ? 'bg-danger' : 'bg-warning text-dark');
                            $label = $lot['qc_status'] === 'approved' ? 'Approved'
                                : ($lot['qc_status'] === 'rejected' ? 'Rejected' : 'Pending QC');
                            ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($lot['lmr_number']) ?></strong><br>
                                    <small class="text-muted"><?= htmlspecialchars($lot['bom_code'] ?? '') ?></small></td>
                                <td><?= htmlspecialchars($lot['item_code'] ?? '') ?> <?= htmlspecialchars($lot['item_description'] ?? '') ?></td>
                                <td><?= htmlspecialchars($lot['lot_number']) ?></td>
                                <td class="text-end"><?= formatQty($lot['qty_requested']) ?> <?= htmlspecialchars($lot['uom'] ?? ($lot['item_uom'] ?? '')) ?></td>
                                <td class="text-end"><?= $lot['qty_actual'] !== null ? formatQty($lot['qty_actual']) : '—' ?></td>
                                <td><?= htmlspecialchars($lot['customer_name'] ?? '') ?></td>
                                <td><span class="badge <?= $badge ?>"><?= $label ?></span></td>
                                <td class="text-center">
                                    <?php if ($lot['qc_status'] === 'pending_qc'): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                            data-bs-toggle="modal" data-bs-target="#bulkQcModal"
                                            data-id="<?= (int) $lot['id'] ?>"
                                            data-lot="<?= htmlspecialchars($lot['lot_number']) ?>"
                                            data-lmr="<?= htmlspecialchars($lot['lmr_number']) ?>"
                                            data-qty="<?= htmlspecialchars($lot['qty_requested']) ?>"
                                            data-uom="<?= htmlspecialchars($lot['uom'] ?? ($lot['item_uom'] ?? '')) ?>">
                                            <i class="bi bi-check2-square me-1"></i>QC Check
                                        </button>
                                    <?php elseif ($lot['qc_status'] === 'rejected'): ?>
                                        <form method="POST" action="?controller=qc&action=reopenBulkLot" class="d-inline"
                                            onsubmit="return confirm('Re-open this bulk lot for re-inspection?');">
                                            <input type="hidden" name="bulk_lot_id" value="<?= (int) $lot['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-counterclockwise me-1"></i>Re-open</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-muted small">QC'd<?= !empty($lot['qc_user_name']) ? ' — ' . htmlspecialchars($lot['qc_user_name']) : '' ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Bulk QC check modal -->
<div class="modal fade" id="bulkQcModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="?controller=qc&action=saveBulkLotQc">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-clipboard-check me-2"></i>Bulk LMR QC Check</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="bulk_lot_id" id="bulkLotId">
                    <dl class="row mb-3">
                        <dt class="col-sm-5">LMR</dt><dd class="col-sm-7" id="bulkLmrLabel"></dd>
                        <dt class="col-sm-5">Lot Number</dt><dd class="col-sm-7" id="bulkLotLabel"></dd>
                        <dt class="col-sm-5">Requested Qty</dt><dd class="col-sm-7" id="bulkQtyRequested"></dd>
                    </dl>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Actual Output Quantity <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <input type="number" name="qty_actual" id="bulkQtyActual" class="form-control" min="0.0001" step="any" required>
                            <span class="input-group-text" id="bulkQtyUom"></span>
                        </div>
                        <small class="text-muted">Compounding / dispensing yield may differ from the requested quantity — enter the actual produced amount. On approval it is added to Bulk SOH for this lot and item.</small>
                    </div>
                    <div class="mb-2">
                        <label class="form-label fw-semibold">Remarks</label>
                        <textarea name="remarks" class="form-control" rows="2" placeholder="Optional — yield notes, deviations, etc."></textarea>
                    </div>
                </div>
                <div class="modal-footer justify-content-between">
                    <button type="submit" name="qc_action" value="reject" class="btn btn-outline-danger"
                        onclick="return confirm('Reject this bulk lot? No stock will be posted.');">
                        <i class="bi bi-x-circle me-1"></i>Reject
                    </button>
                    <button type="submit" name="qc_action" value="approve" class="btn btn-primary">
                        <i class="bi bi-check2-circle me-1"></i>Approve &amp; Post to Bulk SOH
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var modal = document.getElementById('bulkQcModal');
    modal.addEventListener('show.bs.modal', function (e) {
        var btn = e.relatedTarget;
        if (!btn) return;
        modal.querySelector('#bulkLotId').value = btn.dataset.id || '';
        modal.querySelector('#bulkLmrLabel').textContent = btn.dataset.lmr || '';
        modal.querySelector('#bulkLotLabel').textContent = btn.dataset.lot || '';
        modal.querySelector('#bulkQtyRequested').textContent = (btn.dataset.qty || '0') + ' ' + (btn.dataset.uom || '');
        modal.querySelector('#bulkQtyUom').textContent = btn.dataset.uom || '';
        var actual = modal.querySelector('#bulkQtyActual');
        actual.value = btn.dataset.qty || '';
    });
});
</script>
