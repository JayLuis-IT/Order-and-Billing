<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div class="alert alert-info py-2 small mb-0 flex-grow-1">
        <i class="bi bi-info-circle me-1"></i>
        <strong>PO transactions</strong> created from a <strong>PRF</strong> or <strong>MRP</strong> source — print any line, or open the attached signed source PRF. Quote &amp; approve PRFs on the Purchase Request Form page; approval flow (Pending WHSE → System Admin → Active → Received) is tracked on the Purchasing PO page.
    </div>
    <?php if ($canCreatePo ?? false): ?>
    <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createPoModal">
        <i class="bi bi-plus-circle me-1"></i> Create PO
    </button>
    <?php endif; ?>
</div>

<div class="card data-card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Source</th>
                        <th>PO #</th>
                        <th>Item Code</th>
                        <th>Item Description</th>
                        <th class="text-end">Qty</th>
                        <th>UOM</th>
                        <th>Supplier</th>
                        <th>Process By</th>
                        <th class="text-end">Action Button</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$poRows): ?>
                    <tr><td colspan="9" class="text-center text-muted py-4">No PO transactions yet — use Create PO.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($poRows as $po):
                        $sourceVal = (string) ($po['source_ref'] ?? '');
                        // PO number as printed on the sheet: the typed PO REF
                        // when set, else PO-<group id> (ungrouped rows fall
                        // back to their own line id, same as printPoForm).
                        $poNo = trim((string) ($po['po_ref'] ?? ''));
                        if ($poNo === '') {
                            $gid = (int) ($po['po_group_id'] ?? 0) ?: (int) $po['supplier_order_id'];
                            $poNo = 'PO-' . $gid;
                        }
                        $signedPath = trim((string) ($po['source_signed_path'] ?? ''));
                    ?>
                    <tr>
                        <td class="fw-semibold text-nowrap"><?= htmlspecialchars($sourceVal) ?></td>
                        <td class="fw-semibold text-nowrap"><?= htmlspecialchars($poNo) ?></td>
                        <td><code><?= htmlspecialchars($po['item_code']) ?></code></td>
                        <td><?= htmlspecialchars($po['item_description']) ?></td>
                        <td class="text-end"><?= formatQty($po['quantity']) ?></td>
                        <td><?= htmlspecialchars($po['item_uom'] ?? '') ?></td>
                        <td><?= htmlspecialchars($po['supplier_name']) ?></td>
                        <td><?= htmlspecialchars($po['created_by_login'] ?? '') ?></td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <a class="btn btn-sm btn-outline-primary tt" data-bs-placement="bottom" target="_blank"
                                   href="?controller=warehouse&action=printPoForm&id=<?= (int) $po['supplier_order_id'] ?>"
                                   title="Print PO" aria-label="Print PO">
                                    <i class="bi bi-printer"></i>
                                </a>
                                <?php if ($signedPath !== ''): ?>
                                <a class="btn btn-sm btn-outline-success tt" data-bs-placement="bottom" target="_blank"
                                   href="<?= URL_ROOT . htmlspecialchars($signedPath) ?>"
                                   title="Signed source PRF" aria-label="Signed source PRF">
                                    <i class="bi bi-paperclip"></i>
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php include __DIR__ . '/_prf_form.php'; ?>
<?php if ($canCreatePo ?? false): ?>
<?php include __DIR__ . '/_create_po_modal.php'; ?>
<?php endif; ?>
<?php require BASE_PATH . 'app/views/shared/table_enhancer.php'; ?>
