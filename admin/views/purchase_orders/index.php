<h4><i class="bi bi-cart3 me-2"></i>Customer PO</h4>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <div class="d-flex gap-2 flex-wrap">
        <select id="filterCustomer" class="form-select form-select-sm filter-select" style="width:200px">
            <option value="">All Customers</option>
            <?php foreach (($allCustomers ?? []) as $c): ?>
                <option value="<?= htmlspecialchars($c) ?>" <?= ($filterCustomer ?? '') === $c ? 'selected' : '' ?>><?= htmlspecialchars($c) ?></option>
            <?php endforeach; ?>
        </select>
        <select id="filterItem" class="form-select form-select-sm filter-select" style="width:200px">
            <option value="">All Items</option>
        </select>
        <input type="date" id="filterDate" class="form-control form-control-sm" style="width:160px" title="Filter by PO Date" value="<?= htmlspecialchars($filterDate ?? '') ?>">
        <select class="form-select form-select-sm filter-select" style="width:180px" onchange="location.href='?controller=admin&action=purchaseOrders&delivery_status=' + encodeURIComponent(this.value)">
            <option value="">All POs</option>
            <option value="open" <?= ($filterDeliveryStatus ?? '') === 'open' ? 'selected' : '' ?>>Open POs</option>
            <option value="closed" <?= ($filterDeliveryStatus ?? '') === 'closed' ? 'selected' : '' ?>>Closed POs</option>
        </select>
        <a href="?controller=admin&action=purchaseOrders" class="btn btn-sm btn-outline-secondary"><i class="bi bi-x-circle me-1"></i>Clear</a>
    </div>
    <div class="search-box" style="width: 300px;">
        <form method="GET" class="d-flex align-items-center">
            <input type="hidden" name="controller" value="admin">
            <input type="hidden" name="action" value="purchaseOrders">
            <input type="hidden" name="filter_customer" value="<?= htmlspecialchars($filterCustomer ?? '') ?>">
            <input type="hidden" name="filter_item" value="<?= htmlspecialchars($filterItem ?? '') ?>">
            <input type="hidden" name="filter_date" value="<?= htmlspecialchars($filterDate ?? '') ?>">
            <i class="bi bi-search"></i>
            <input type="text" name="search" id="searchPO" class="form-control" placeholder="Search PO..." value="<?= htmlspecialchars($search ?? '') ?>">
        </form>
    </div>
</div>

<div class="card data-card">
    <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead>
                <tr>
<th class="sortable" data-sort="po_number">PO Number <i class="bi bi-chevron-expand"></i></th>
<th class="sortable" data-sort="po_date">PO Date <i class="bi bi-chevron-expand"></i></th>
<th class="sortable" data-sort="customer">Customer <i class="bi bi-chevron-expand"></i></th>
<th>Item</th>
                       <th>Delivery Progress</th>
<th class="text-center">Status</th>
<th class="text-center action-col">Actions</th>
                </tr>
            </thead>
            <tbody id="poTableBody">
                <?php foreach ($allPOs as $po):
                    $items = $po_items_map[$po['po_id']] ?? [];
                    usort($items, function($a, $b) {
                        $aClosed = !empty($a['manually_closed']) || (intval($a['delivered_quantity'] ?? 0) >= intval($a['quantity'] ?? 0) && intval($a['quantity'] ?? 0) > 0);
                        $bClosed = !empty($b['manually_closed']) || (intval($b['delivered_quantity'] ?? 0) >= intval($b['quantity'] ?? 0) && intval($b['quantity'] ?? 0) > 0);
                        if ($aClosed !== $bClosed) return $aClosed ? 1 : -1;
                        $aPct = intval($a['quantity'] ?? 0) > 0 ? intval($a['delivered_quantity'] ?? 0) / intval($a['quantity']) : 0;
                        $bPct = intval($b['quantity'] ?? 0) > 0 ? intval($b['delivered_quantity'] ?? 0) / intval($b['quantity']) : 0;
                        return $bPct <=> $aPct;
                    });
                ?>
                <tr>
                    <td><strong class="text-primary"><?= htmlspecialchars($po['customer_po_number']) ?></strong></td>
                    <td><?= date('Y-m-d', strtotime($po['customer_po_date'])) ?></td>
                    <td><?= htmlspecialchars($po['customer_name'] ?? '-') ?></td>
                    <td>
                        <?php if (!empty($items)): ?>
                            <?php foreach ($items as $idx => $item): ?>
                                <?= $idx > 0 ? '<hr class="my-1 border-secondary">' : '' ?>
                                <div class="d-flex align-items-center" style="min-height: 20px;">
                                    <small><?= htmlspecialchars($item['item_description'] ?? '-') ?></small>
                                </div>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <small class="text-muted">-</small>
                        <?php endif; ?>
                    </td>
                        <td>
                            <?php if (!empty($items)): ?>
                                <?php foreach ($items as $idx => $item):
                                    $itemQty = intval($item['quantity'] ?? 0);
                                    $itemDelivered = intval($item['delivered_quantity'] ?? 0);
                                    $itemPercent = $itemQty > 0 ? min(100, round(($itemDelivered / $itemQty) * 100)) : 0;
                                    $poManuallyClosed = !empty($po['manually_closed']);
                                    $itemManuallyClosed = !empty($item['manually_closed']);
                                    $itemFullyDelivered = $itemDelivered >= $itemQty && $itemQty > 0;
                                    $itemClosed = $poManuallyClosed || $itemManuallyClosed || $itemFullyDelivered;
                                    $statusLabel = $itemClosed ? 'Closed' : 'Open';
                                    $statusClass = $itemClosed ? 'bg-success' : 'bg-primary';
                                    $progressTitle = 'Delivered ' . $itemDelivered . ' of ' . $itemQty . ' pcs';
                                    if (!$itemClosed && $itemDelivered > 0) {
                                        $progressTitle .= ' — Partial (' . ($itemQty - $itemDelivered) . ' left)';
                                    }
                                    $barFull = ($poManuallyClosed || $itemManuallyClosed);
                                    $barPercent = $barFull ? 100 : $itemPercent;
                                 ?>
                                    <?= $idx > 0 ? '<hr class="my-1 border-secondary">' : '' ?>
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="progress flex-shrink-0" style="height:10px; width:130px;" title="<?= htmlspecialchars($progressTitle) ?>"><div class="progress-bar <?= ($barFull || $itemFullyDelivered) ? 'bg-success' : 'bg-warning' ?>" style="width:<?= $barPercent ?>%"></div></div>
                                        <small class="text-nowrap text-end flex-grow-1"><?= number_format($itemDelivered) ?>/<?= number_format($itemQty) ?> pcs</small>
                                    </div>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <small class="text-muted">-</small>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <?php
                                $poClosed = !empty($po['manually_closed']) || (!empty($items) && count(array_filter($items, function($it) {
                                    return empty($it['manually_closed']) && !(intval($it['delivered_quantity'] ?? 0) >= intval($it['quantity'] ?? 0) && intval($it['quantity'] ?? 0) > 0);
                                })) === 0);
                                $statusLabel = $poClosed ? 'Closed' : 'Open';
                                $statusClass = $poClosed ? 'bg-success' : 'bg-primary';
                            ?>
                            <span class="badge <?= $statusClass ?> text-nowrap"><?= $statusLabel ?></span>
                        </td>
                    <td class="text-center action-col">
                        <button type="button" class="btn btn-sm btn-outline-primary view-po-btn" data-po-id="<?= $po['po_id'] ?>">
                            <i class="bi bi-eye"></i>
                        </button>
                        <?php if (($_SESSION['department'] ?? '') === 'admin'): ?>
                        <button type="button" class="btn btn-sm btn-success edit-po-btn" data-po-id="<?= $po['po_id'] ?>" title="Edit PO">
                            <i class="bi bi-pencil"></i>
                        </button>
                        <a href="?controller=admin&action=deletePO&id=<?= $po['po_id'] ?>" class="btn btn-sm btn-danger" title="Delete PO" onclick="return confirm('Delete this PO? This cannot be undone if the PO has no deliveries or production records.')">
                            <i class="bi bi-trash"></i>
                        </a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <?php if (empty($allPOs)): ?>
                    <tr><td colspan="7" class="text-center text-muted py-4">No purchase orders found</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($totalPages > 1): ?>
<?php $pages = \App\Helpers\Pagination::getPageRange($page, $totalPages); ?>
<?php $paginationParams = http_build_query(array_filter(['controller'=>'admin','action'=>'purchaseOrders','search'=>$search??'','filter_customer'=>$filterCustomer??'','filter_item'=>$filterItem??'','filter_date'=>$filterDate??''])); ?>
<?php $paginationBase = '?' . $paginationParams . (strpos($paginationParams, '&') !== false ? '&' : '') . 'page='; ?>
<nav>
    <ul class="pagination justify-content-center mt-4">
        <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
            <a class="page-link" href="<?= $paginationBase ?><?= $page - 1 ?>">&laquo; Prev</a>
        </li>
        <?php foreach ($pages as $p): ?>
            <?php if ($p === '...'): ?>
            <li class="page-item disabled"><span class="page-link">...</span></li>
            <?php else: ?>
            <li class="page-item <?= $p == $page ? 'active' : '' ?>">
                <a class="page-link" href="<?= $paginationBase ?><?= $p ?>"><?= $p ?></a>
            </li>
            <?php endif; ?>
        <?php endforeach; ?>
        <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
            <a class="page-link" href="<?= $paginationBase ?><?= $page + 1 ?>">Next &raquo;</a>
        </li>
    </ul>
</nav>
<?php endif; ?>

<div class="modal fade" id="viewPOModal">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-eye me-2"></i>PO Details - <span id="viewPONumber"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row mb-4">
                    <div class="col-md-3">
                        <p class="mb-1"><strong>Customer Code:</strong></p>
                        <p class="text-muted" id="viewCustomerCode">-</p>
                    </div>
                    <div class="col-md-3">
                        <p class="mb-1"><strong>Customer Name:</strong></p>
                        <p class="text-muted" id="viewCustomerName">-</p>
                    </div>
                    <div class="col-md-3">
                        <p class="mb-1"><strong>Customer TIN:</strong></p>
                        <p class="text-muted" id="viewCustomerTin">-</p>
                    </div>
                    <div class="col-md-3">
                        <p class="mb-1"><strong>Terms:</strong></p>
                        <p class="text-muted" id="viewCustomerTerms">-</p>
                    </div>
                </div>
                <h5 class="mb-3">Items</h5>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Item Code</th>
                                <th>Description</th>
                                <th>UOM</th>
                                <th>Quantity</th>
                                <th>Progress</th>
                                <th class="text-end">Remaining</th>
                                <th>Status</th>
                                <th class="text-center">Action</th>
                            </tr>
                        </thead>
                        <tbody id="viewPOItems">
                        </tbody>
                    </table>
                </div>

                <hr>
                <h5 class="mb-3">Lot Tracker</h5>
                <div class="row mb-3 align-items-center">
                    <div class="col-md-4">
                        <label for="lotTrackerItem" class="form-label fw-bold">Select Item</label>
                        <select id="lotTrackerItem" class="form-select form-select-sm filter-select">
                            <option value="">-- Select Item --</option>
                        </select>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0" id="lotTrackerTable">
                        <thead>
                            <tr>
                                <th>Lot No.</th>
                                <th class="text-end">Qty Delivered</th>
                            </tr>
                        </thead>
                        <tbody id="lotTrackerBody">
                            <tr><td colspan="2" class="text-center text-muted py-3">Select an item to view lots</td></tr>
                        </tbody>
                        <tfoot id="lotTrackerFoot" style="display:none;">
                            <tr class="table-light fw-bold">
                                <td>Total</td>
                                <td class="text-end" id="lotTrackerTotal">0</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                <button type="button" class="btn btn-danger" id="closePOBtn" style="display:none;">
                    <i class="bi bi-x-octagon me-1"></i>Close PO
                </button>
                <button type="button" class="btn btn-secondary" id="reopenPOBtn" style="display:none;">
                    <i class="bi bi-arrow-counterclockwise me-1"></i>Reopen PO
                </button>
            </div>
        </div>
    </div>
</div>

<?php if (($_SESSION['department'] ?? '') === 'admin'): ?>
<div class="modal fade" id="editPOModal">
    <div class="modal-dialog modal-xl modal-fullscreen-sm-down">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-pencil me-2"></i>Edit PO - <span id="editPONumber"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <form method="POST" action="?controller=warehouse&action=editPO" id="editPOForm">
                <input type="hidden" name="po_id" id="editPoId">
                <div class="modal-body">
                    <div class="row g-2 mb-3">
                        <div class="col-md-3">
                            <label class="form-label">Customer Code</label>
                            <input type="text" id="editCustomerCode" class="form-control" readonly>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Customer Name</label>
                            <input type="text" id="editCustomerName" class="form-control" readonly>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">PO Number</label>
                            <input type="text" name="customer_po_number" id="editPONumDisplay" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">Customer TIN</label>
                            <input type="text" id="editCustomerTin" class="form-control" readonly>
                        </div>
                    </div>
                    <div class="row g-2 mb-4">
                        <div class="col-md-4">
                            <label class="form-label">Customer PO Date</label>
                            <input type="date" name="customer_po_date" id="editPODate" class="form-control" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Production Process</label>
                            <select name="production_type" id="editProductionType" class="form-select" required>
                                <option value="normal">Normal Production</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Terms</label>
                            <div class="input-group">
                                <input type="text" id="editCustomerTerms" class="form-control" readonly>
                                <span class="input-group-text">days</span>
                            </div>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">Items</label>
                        <div id="editItemsContainer"></div>
                        <button type="button" class="btn btn-outline-primary btn-sm mt-2" id="editAddItemBtn"><i class="bi bi-plus"></i> Add Item</button>
                    </div>
                    <input type="hidden" name="items_json" id="editItemsJson">
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-save me-2"></i>Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="editPreviewModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-eye me-2"></i>Confirm Edit PO</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted mb-3">Please review the PO changes before saving.</p>
                <table class="table table-bordered mb-3">
                    <tr><th style="width:35%">Customer</th><td id="prevECustomer"></td></tr>
                    <tr><th>Customer Code</th><td id="prevECustomerCode"></td></tr>
                    <tr><th>Customer TIN</th><td id="prevECustomerTin"></td></tr>
                    <tr><th>PO Number</th><td id="prevEPONumber"></td></tr>
                    <tr><th>PO Date</th><td id="prevEPODate"></td></tr>
                    <tr><th>Terms</th><td id="prevETerms"></td></tr>
                    <tr><th>Production Type</th><td id="prevEProdType"></td></tr>
                </table>
                <strong>Items:</strong>
                <div id="prevEItems"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><i class="bi bi-x-lg me-1"></i>Cancel</button>
                <button type="button" class="btn btn-primary" id="confirmEditBtn"><i class="bi bi-check-lg me-1"></i>Confirm & Save</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var _currentPOItems = [];

    function loadLots(poiId) {
        var tbody = document.getElementById('lotTrackerBody');
        var foot = document.getElementById('lotTrackerFoot');
        var totalEl = document.getElementById('lotTrackerTotal');
        if (!poiId) {
            tbody.innerHTML = '<tr><td colspan="2" class="text-center text-muted py-3">Select an item to view lots</td></tr>';
            foot.style.display = 'none';
            return;
        }
        tbody.innerHTML = '<tr><td colspan="2" class="text-center text-muted py-3">Loading...</td></tr>';
        foot.style.display = 'none';
        fetch('?controller=admin&action=getLotsByPOItem&poi_id=' + poiId + '&_t=' + Date.now())
            .then(function(r) { return r.json(); })
            .then(function(lots) {
                tbody.innerHTML = '';
                if (lots && lots.length > 0) {
                    var total = 0;
                    lots.forEach(function(lot) {
                        var qty = parseInt(lot.quantity_delivered || lot.quantity_produced) || 0;
                        total += qty;
                        tbody.innerHTML += '<tr>' +
                            '<td><strong>' + (lot.lot_number || '-') + '</strong></td>' +
                            '<td class="text-end">' + qty.toLocaleString() + '</td>' +
                            '</tr>';
                    });
                    totalEl.textContent = total.toLocaleString();
                    foot.style.display = '';
                } else {
                    tbody.innerHTML = '<tr><td colspan="2" class="text-center text-muted py-3">No lots created</td></tr>';
                    foot.style.display = 'none';
                }
            })
            .catch(function() {
                tbody.innerHTML = '<tr><td colspan="2" class="text-center text-danger py-3">Failed to load lots</td></tr>';
                foot.style.display = 'none';
            });
    }

    document.querySelectorAll('.view-po-btn').forEach(function(btn) {
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            const poId = this.getAttribute('data-po-id');
            fetch('?controller=warehouse&action=getPODetails&id=' + poId)
                .then(function(response) { return response.json(); })
                .then(function(data) {
                    const po = data.po;
                    const items = data.po_items;
                    _currentPOItems = items || [];

                    document.getElementById('viewPONumber').textContent = po.customer_po_number || '-';
                    document.getElementById('viewCustomerCode').textContent = po.customer_code || '-';
                    document.getElementById('viewCustomerName').textContent = po.customer_name || '-';
                    document.getElementById('viewCustomerTin').textContent = po.customer_tin || '-';
                    document.getElementById('viewCustomerTerms').textContent = (po.customer_terms || 0) + ' days';

                    var tbody = document.getElementById('viewPOItems');
                    tbody.innerHTML = '';
                    if (items && items.length > 0) {
                        var sortedItems = items.slice().sort(function(a, b) {
                            var aClosed = parseInt(a.manually_closed) === 1 || (parseInt(a.quantity) > 0 && parseInt(a.delivered_quantity) >= parseInt(a.quantity));
                            var bClosed = parseInt(b.manually_closed) === 1 || (parseInt(b.quantity) > 0 && parseInt(b.delivered_quantity) >= parseInt(b.quantity));
                            if (aClosed !== bClosed) return aClosed ? 1 : -1;
                            var aPct = parseInt(a.quantity) > 0 ? parseInt(a.delivered_quantity) / parseInt(a.quantity) : 0;
                            var bPct = parseInt(b.quantity) > 0 ? parseInt(b.delivered_quantity) / parseInt(b.quantity) : 0;
                            return bPct - aPct;
                        });
                        sortedItems.forEach(function(item) {
                            var qty = item.quantity || 0;
                            var itemDelivered = item.delivered_quantity || 0;
                            var itemPercent = qty > 0 ? Math.min(100, Math.round((itemDelivered / qty) * 100)) : 0;
                            var itemManuallyClosed = parseInt(item.manually_closed) === 1;
                            var itemFullyDelivered = qty > 0 && itemDelivered >= qty;
                            var barFull = itemManuallyClosed || itemFullyDelivered;
                            var barClass = barFull ? 'bg-success' : 'bg-warning';
                            var barWidth = barFull ? 100 : Math.min(itemPercent, 100);
                            var statusLabel, statusClass, actionBtn;
                            if (itemManuallyClosed) {
                                statusLabel = 'Closed';
                                statusClass = 'bg-success';
                                actionBtn = '<button type="button" class="btn btn-sm btn-outline-secondary close-item-btn" data-action="reopenPOItem" data-poi-id="' + item.poi_id + '" title="Reopen item"><i class="bi bi-arrow-counterclockwise"></i></button>';
                            } else if (itemFullyDelivered) {
                                statusLabel = 'Closed';
                                statusClass = 'bg-success';
                                actionBtn = '<span class="text-muted">—</span>';
                            } else {
                                statusLabel = 'Open';
                                statusClass = 'bg-primary';
                                actionBtn = '<button type="button" class="btn btn-sm btn-outline-danger close-item-btn" data-action="closePOItem" data-poi-id="' + item.poi_id + '" title="Close item"><i class="bi bi-x-octagon"></i></button>';
                            }
                            var remaining = Math.max(0, qty - itemDelivered);
                            tbody.innerHTML += '<tr>' +
                                '<td>' + (item.item_code || '-') + '</td>' +
                                '<td>' + (item.item_description || '-') + '</td>' +
                                '<td>' + (item.item_uom || '-') + '</td>' +
                                '<td>' + qty + '</td>' +
                                '<td>' +
                                    '<div class="d-flex align-items-center">' +
                                        '<div class="progress flex-grow-1 me-2" style="height: 14px; width: 80px;">' +
                                            '<div class="progress-bar ' + barClass + '" style="width: ' + barWidth + '%"></div>' +
                                        '</div>' +
                                        '<small class="text-muted">' + itemDelivered + '/' + qty + ' pcs</small>' +
                                    '</div>' +
                                '</td>' +
                                '<td class="text-end">' + remaining.toLocaleString() + ' pcs</td>' +
                                '<td><span class="badge ' + statusClass + ' text-nowrap">' + statusLabel + '</span></td>' +
                                '<td class="text-center">' + actionBtn + '</td>' +
                                '</tr>';
                        });
                    } else {
                        tbody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-3">No items found</td></tr>';
                    }

                    var lotSelect = document.getElementById('lotTrackerItem');
                    lotSelect.innerHTML = '<option value="">-- Select Item --</option>';
                    if (items && items.length > 0) {
                        items.forEach(function(item) {
                            lotSelect.innerHTML += '<option value="' + item.poi_id + '">' +
                                (item.item_code || '') + ' - ' + (item.item_description || '-') +
                                '</option>';
                        });
                    }

                    document.getElementById('lotTrackerBody').innerHTML = '<tr><td colspan="2" class="text-center text-muted py-3">Select an item to view lots</td></tr>';
                    document.getElementById('lotTrackerFoot').style.display = 'none';

                    var closeBtn = document.getElementById('closePOBtn');
                    var reopenBtn = document.getElementById('reopenPOBtn');
                    closeBtn.setAttribute('data-po-id', poId);
                    reopenBtn.setAttribute('data-po-id', poId);
                    var manuallyClosed = parseInt(po.manually_closed) === 1;
                    closeBtn.style.display = manuallyClosed ? 'none' : '';
                    reopenBtn.style.display = manuallyClosed ? '' : 'none';

                    var modal = new bootstrap.Modal(document.getElementById('viewPOModal'));
                    modal.show();
                })
                .catch(function(error) {
                    Dlg.alert('Failed to load PO details: ' + error.message);
                });
        });
    });

    document.getElementById('lotTrackerItem').addEventListener('change', function() {
        loadLots(this.value);
    });

    function submitPOAction(action, id, field) {
        var body = new FormData();
        body.append(field || 'po_id', id);
        fetch('?controller=admin&action=' + action, { method: 'POST', body: body })
            .then(function(r) { return r.text(); })
            .then(function() { window.location.reload(); })
            .catch(function() { alert('Request failed. Please try again.'); });
    }

    document.getElementById('closePOBtn').addEventListener('click', function() {
        var poId = this.getAttribute('data-po-id');
        if (confirm('Close this PO? It will no longer appear in the Delivery Receipt flow. You can reopen it later from this modal.')) {
            submitPOAction('closePO', poId);
        }
    });

    document.getElementById('reopenPOBtn').addEventListener('click', function() {
        var poId = this.getAttribute('data-po-id');
        if (confirm('Reopen this PO? It will become available in the Delivery Receipt flow again.')) {
            submitPOAction('reopenPO', poId);
        }
    });

    document.getElementById('viewPOItems').addEventListener('click', function(e) {
        var btn = e.target.closest('.close-item-btn');
        if (!btn) return;
        var action = btn.getAttribute('data-action');
        var poiId = btn.getAttribute('data-poi-id');
        if (action === 'reopenPOItem') {
            if (confirm('Reopen this item? It will become available in the Delivery Receipt flow again.')) {
                submitPOAction('reopenPOItem', poiId, 'poi_id');
            }
        } else {
            if (confirm('Close this item? It will no longer be available for delivery. You can reopen it later.')) {
                submitPOAction('closePOItem', poiId, 'poi_id');
            }
        }
    });
});

/* ============================================================
   EDIT PO (admin only)
   ============================================================ */
<?php if (($_SESSION['department'] ?? '') === 'admin'): ?>
function makeSearchable(row) {
    const wrap = row.querySelector('.searchable-wrap');
    if (!wrap) return;
    const select = row.querySelector('.item-select');
    const input = wrap.querySelector('.searchable-input');
    const list = wrap.querySelector('.searchable-list');

    function rebuildList() {
        list.innerHTML = '';
        Array.from(select.options).forEach(function(opt) {
            var li = document.createElement('li');
            li.textContent = opt.textContent;
            li.dataset.value = opt.value;
            if (opt.disabled) li.classList.add('disabled');
            if (opt.value === select.value) li.classList.add('active');
            if (!opt.value) li.style.display = 'none';
            list.appendChild(li);
        });
    }

    rebuildList();

    input.value = select.options[select.selectedIndex] && select.value ? select.options[select.selectedIndex].textContent : '';

    input.addEventListener('focus', function() {
        rebuildList();
        list.classList.add('show');
    });

    input.addEventListener('input', function() {
        var term = this.value.toLowerCase();
        var found = false;
        list.querySelectorAll('li').forEach(function(li) {
            if (!li.dataset.value) { li.style.display = 'none'; return; }
            var match = li.textContent.toLowerCase().indexOf(term) > -1;
            li.style.display = match ? '' : 'none';
            if (match) found = true;
        });
        if (!found && term) {
            list.innerHTML = '<li class="no-results">No items found</li>';
            list.classList.add('show');
        } else if (!term) {
            rebuildList();
            list.classList.add('show');
        }
    });

    list.addEventListener('mousedown', function(e) {
        var li = e.target.closest('li');
        if (!li || li.classList.contains('no-results') || li.classList.contains('disabled')) return;
        select.value = li.dataset.value;
        input.value = li.textContent;
        list.classList.remove('show');
        select.dispatchEvent(new Event('change'));
    });

    input.addEventListener('blur', function() {
        setTimeout(function() { list.classList.remove('show'); }, 150);
    });

    wrap._rebuild = rebuildList;
}

function refreshSearchables() {
    document.querySelectorAll('.item-row').forEach(function(row) {
        var wrap = row.querySelector('.searchable-wrap');
        if (wrap && wrap._rebuild) wrap._rebuild();
    });
}

var editCustomerId = null;

function buildEditItemRow(poiId, itemId, itemCode, itemDesc, itemUom, qty, unitPrice, deliveredQty, allItems, usedIds) {
    var row = document.createElement('div');
    row.className = 'row g-2 mb-2 item-row align-items-end';
    row.dataset.poiId = poiId || '';
    row.dataset.itemId = itemId || '';
    row.dataset.originalQty = qty || '';

    var isExisting = !!poiId;
    var hasDeliveries = parseInt(deliveredQty || 0) > 0;
    usedIds = usedIds || [];

    var selectHtml = '<select name="item_id[]" class="form-select item-select d-none" required>';
    selectHtml += '<option value="">Select Item</option>';
    if (allItems) {
        allItems.forEach(function(it) {
            var sel = it.item_id == itemId ? ' selected' : '';
            var dis = (!isExisting && it.item_id != itemId && usedIds.indexOf(String(it.item_id)) > -1) ? ' disabled' : '';
            selectHtml += '<option value="' + it.item_id + '" data-code="' + (it.item_code || '') + '" data-description="' + (it.item_description || '') + '" data-uom="' + (it.item_uom || '') + '" data-price="' + (it.item_amount || 0) + '"' + sel + dis + '>' + it.item_code + ' - ' + it.item_description + '</option>';
        });
    }
    selectHtml += '</select>';

    var itemFieldHtml =
        '<label class="form-label">Item</label>' +
        selectHtml +
        '<div class="searchable-wrap">' +
            '<input type="text" class="form-control searchable-input" placeholder="Type to search item..." autocomplete="off">' +
            '<i class="bi bi-chevron-down searchable-arrow"></i>' +
            '<ul class="searchable-list"></ul>' +
        '</div>';

    var canRemove = !isExisting || !hasDeliveries;

    row.innerHTML =
        '<input type="hidden" name="poi_id[]" class="edit-poi-id" value="' + (poiId || '') + '">' +
        '<div class="col-md-3">' + itemFieldHtml + '</div>' +
        '<div class="col-md-2">' +
            '<label class="form-label">Code</label>' +
            '<input type="text" class="form-control item-code" readonly value="' + (itemCode || '') + '">' +
        '</div>' +
        '<div class="col-md-3">' +
            '<label class="form-label">Description</label>' +
            '<input type="text" class="form-control item-description" readonly value="' + (itemDesc || '') + '">' +
        '</div>' +
        '<div class="col-md-1">' +
            '<label class="form-label">UOM</label>' +
            '<input type="text" name="uom[]" class="form-control item-uom" readonly value="' + (itemUom || 'PCS') + '">' +
        '</div>' +
        '<div class="col-md-2">' +
            '<label class="form-label">Qty</label>' +
            '<input type="number" name="quantity[]" class="form-control" min="1" placeholder="Qty" value="' + (qty || '') + '" required>' +
        '</div>' +
        (canRemove
            ? '<div class="col-md-1 text-end"><button type="button" class="btn btn-outline-danger btn-sm remove-item mt-4" title="Remove item"><i class="bi bi-trash"></i></button></div>'
            : '<div class="col-md-1 text-end"><small class="text-muted mt-4 d-inline-block" title="Item has deliveries and cannot be removed">Delivered</small></div>'
        ) +
        '<input type="hidden" name="unit_price[]" class="unit-price" value="' + (unitPrice || 0) + '">';

    return row;
}

function setupEditItemRow(row) {
    var select = row.querySelector('.item-select');
    var codeInput = row.querySelector('.item-code');
    var descInput = row.querySelector('.item-description');
    var uomInput = row.querySelector('.item-uom');
    var priceInput = row.querySelector('.unit-price');

    select.addEventListener('change', function() {
        var selected = this.options[this.selectedIndex];
        codeInput.value = selected.dataset.code || '';
        descInput.value = selected.dataset.description || '';
        uomInput.value = selected.dataset.uom || 'PCS';
        priceInput.value = selected.dataset.price || '';
    });

    var removeButton = row.querySelector('.remove-item');
    if (removeButton) {
        removeButton.addEventListener('click', function() {
            var rows = document.querySelectorAll('#editItemsContainer .item-row');
            if (rows.length > 1) {
                row.remove();
                updateEditRemoveButtons();
            }
        });
    }

    makeSearchable(row);
}

function updateEditRemoveButtons() {
    var rows = document.querySelectorAll('#editItemsContainer .item-row');
    rows.forEach(function(row) {
        var btn = row.querySelector('.remove-item');
        if (!btn) return;
        btn.style.display = rows.length > 1 ? 'inline-flex' : 'none';
        btn.disabled = rows.length <= 1;
    });
}

document.querySelectorAll('.edit-po-btn').forEach(function(btn) {
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var poId = this.dataset.poId;

        fetch('?controller=warehouse&action=getPODetails&id=' + poId)
            .then(function(r) { return r.json(); })
            .then(function(data) {
                var po = data.po;
                var poItems = data.po_items;

                document.getElementById('editPoId').value = po.po_id;
                document.getElementById('editPONumber').textContent = po.customer_po_number || '';
                document.getElementById('editPONumDisplay').value = po.customer_po_number || '';
                document.getElementById('editCustomerCode').value = po.customer_code || '';
                document.getElementById('editCustomerName').value = po.customer_name || '';
                document.getElementById('editCustomerTin').value = po.customer_tin || '';
                document.getElementById('editPODate').value = po.customer_po_date || '';
                document.getElementById('editProductionType').value = po.production_type || 'normal';
                document.getElementById('editCustomerTerms').value = (po.customer_terms || 0) + ' days';
                editCustomerId = po.customer_id;

                fetch('?controller=warehouse&action=getItemsByCustomer&customer_id=' + po.customer_id)
                    .then(function(r2) { return r2.json(); })
                    .then(function(allItems) {
                        var container = document.getElementById('editItemsContainer');
                        container.innerHTML = '';

                        if (poItems && poItems.length > 0) {
                            poItems.forEach(function(item) {
                                var row = buildEditItemRow(
                                    item.poi_id, item.item_id,
                                    item.item_code, item.item_description,
                                    item.item_uom, item.quantity, item.unit_price,
                                    item.delivered_quantity,
                                    allItems
                                );
                                container.appendChild(row);
                                setupEditItemRow(row);
                            });
                        }

                        updateEditRemoveButtons();
                        refreshSearchables();

                        var modal = new bootstrap.Modal(document.getElementById('editPOModal'));
                        modal.show();
                    });
            })
            .catch(function() {
                alert('Failed to load PO details');
            });
    });
});

document.getElementById('editAddItemBtn').addEventListener('click', function() {
    fetch('?controller=warehouse&action=getItemsByCustomer&customer_id=' + editCustomerId)
        .then(function(r) { return r.json(); })
        .then(function(allItems) {
            var usedIds = [];
            document.querySelectorAll('#editItemsContainer .item-row').forEach(function(r) {
                var v = r.querySelector('.item-select').value;
                if (v) usedIds.push(v);
            });
            var container = document.getElementById('editItemsContainer');
            var row = buildEditItemRow('', '', '', '', '', '', 0, 0, allItems, usedIds);
            container.appendChild(row);
            setupEditItemRow(row);
            updateEditRemoveButtons();
            refreshSearchables();
        });
});

document.getElementById('editPOModal').addEventListener('hidden.bs.modal', function() {
    document.getElementById('editItemsContainer').innerHTML = '';
    document.getElementById('editItemsJson').value = '';
    window._editFormConfirmed = false;
});

document.getElementById('editPOForm').addEventListener('submit', function(e) {
    if (window._editFormConfirmed) return;
    e.preventDefault();

    var poDate = document.getElementById('editPODate').value;
    if (!poDate) { alert('Please enter a PO date.'); return; }

    var items = [];
    document.querySelectorAll('#editItemsContainer .item-row').forEach(function(row) {
        var itemId = row.querySelector('.item-select').value;
        var quantity = row.querySelector('[name="quantity[]"]').value;
        var unitPrice = row.querySelector('.unit-price').value;
        var uom = row.querySelector('[name="uom[]"]').value;
        var poiId = row.querySelector('.edit-poi-id').value;
        if (itemId && quantity) {
            items.push({
                poi_id: poiId || null,
                item_id: itemId,
                quantity: quantity,
                unit_price: unitPrice,
                uom: uom
            });
        }
    });

    if (items.length === 0) { alert('Please add at least one item.'); return; }

    document.getElementById('editItemsJson').value = JSON.stringify(items);

    var customerName = document.getElementById('editCustomerName').value || '-';
    var customerCode = document.getElementById('editCustomerCode').value || '-';
    var customerTin = document.getElementById('editCustomerTin').value || '-';
    var poNumber = document.getElementById('editPONumDisplay').value || '-';
    var terms = document.getElementById('editCustomerTerms').value || '-';
    var prodType = document.getElementById('editProductionType').value;

    document.getElementById('prevECustomer').textContent = customerName;
    document.getElementById('prevECustomerCode').textContent = customerCode;
    document.getElementById('prevECustomerTin').textContent = customerTin;
    document.getElementById('prevEPONumber').textContent = poNumber;
    document.getElementById('prevEPODate').textContent = poDate;
    document.getElementById('prevETerms').textContent = terms;
    document.getElementById('prevEProdType').textContent = prodType === 'advance' ? 'Advance' : 'Normal';

    var itemsHtml = '<table class="table table-sm table-bordered mb-0"><thead><tr><th>Item Code</th><th>Description</th><th>UOM</th><th>Qty</th><th>Status</th></tr></thead><tbody>';
    document.querySelectorAll('#editItemsContainer .item-row').forEach(function(row) {
        var itemId = row.querySelector('.item-select').value;
        var quantity = row.querySelector('[name="quantity[]"]').value;
        var poiId = row.querySelector('.edit-poi-id').value;
        var code = row.querySelector('.item-code') ? row.querySelector('.item-code').value : '';
        var desc = row.querySelector('.item-description') ? row.querySelector('.item-description').value : '';
        var uom = row.querySelector('[name="uom[]"]') ? row.querySelector('[name="uom[]"]').value : 'PCS';
        if (!itemId || !quantity) return;
        var origQty = row.dataset.originalQty || '';
        var isNew = !poiId;
        var isChanged = poiId && origQty !== '' && String(quantity) !== String(origQty);
        var badge;
        if (isNew) {
            badge = '<span class="badge bg-success">NEW</span>';
        } else if (isChanged) {
            badge = '<span class="badge bg-warning text-dark">UPDATE</span>';
        } else {
            badge = '<span class="badge bg-secondary">EXISTING</span>';
        }
        itemsHtml += '<tr><td>' + (code || '-') + '</td><td>' + (desc || '-') + '</td><td>' + (uom || 'PCS') + '</td><td>' + quantity + '</td><td>' + badge + '</td></tr>';
    });
    itemsHtml += '</tbody></table>';
    document.getElementById('prevEItems').innerHTML = itemsHtml;

    new bootstrap.Modal(document.getElementById('editPreviewModal')).show();
});

window._editFormConfirmed = false;

document.getElementById('confirmEditBtn').addEventListener('click', function() {
    bootstrap.Modal.getInstance(document.getElementById('editPreviewModal')).hide();
    window._editFormConfirmed = true;
    document.getElementById('editPOForm').submit();
});
<?php endif; ?>

var _searchTimer;
document.getElementById('searchPO').addEventListener('input', function() {
    clearTimeout(_searchTimer);
    var form = this.closest('form');
    _searchTimer = setTimeout(function() { form.submit(); }, 500);
});

(function() {
    var s = document.getElementById('searchPO');
    if (s && s.value) { s.focus(); s.setSelectionRange(s.value.length, s.value.length); }
})();

function applyServerFilters() {
    var params = new URLSearchParams();
    params.set('controller', 'admin');
    params.set('action', 'purchaseOrders');
    var s = document.getElementById('searchPO');
    if (s && s.value) params.set('search', s.value);
    var c = document.getElementById('filterCustomer');
    if (c && c.value) params.set('filter_customer', c.value);
    var i = document.getElementById('filterItem');
    if (i && i.value) params.set('filter_item', i.value);
    var d = document.getElementById('filterDate');
    if (d && d.value) params.set('filter_date', d.value);
    window.location.href = '?' + params.toString();
}

function populateItemFilter() {
    const items = new Set();
    document.querySelectorAll('#poTableBody tr').forEach(row => {
        if (row.querySelector('td[colspan]')) return;
        const itemCell = row.cells[3];
        if (itemCell) {
            itemCell.querySelectorAll('small').forEach(s => {
                const t = s.textContent.trim();
                if (t && t !== '-') items.add(t);
            });
        }
    });
    const itemSel = document.getElementById('filterItem');
    items.forEach(i => { const o = document.createElement('option'); o.value = i; o.textContent = i; itemSel.appendChild(o); });
    var currentFilterItem = '<?= addslashes($filterItem ?? '') ?>';
    if (currentFilterItem && itemSel) { for (var j = 0; j < itemSel.options.length; j++) { if (itemSel.options[j].value === currentFilterItem) { itemSel.selectedIndex = j; break; } } }
}

document.getElementById('filterCustomer').addEventListener('change', applyServerFilters);
document.getElementById('filterItem').addEventListener('change', applyServerFilters);
document.getElementById('filterDate').addEventListener('change', applyServerFilters);

document.addEventListener('DOMContentLoaded', populateItemFilter);

document.querySelectorAll('.sortable').forEach(th => {
    th.addEventListener('click', function() {
        const table = this.closest('table');
        const tbody = table.querySelector('tbody');
        const rows = Array.from(tbody.querySelectorAll('tr'));
        const col = this.cellIndex;
        const asc = !this.classList.contains('asc');
        
        table.querySelectorAll('.sortable').forEach(h => {
            h.classList.remove('asc', 'desc');
            h.querySelector('i').className = 'bi bi-chevron-expand';
        });
        
        this.classList.add(asc ? 'asc' : 'desc');
        this.querySelector('i').className = asc ? 'bi bi-chevron-up' : 'bi bi-chevron-down';
        
        rows.sort((a, b) => {
            let aVal = a.cells[col].textContent.trim();
            let bVal = b.cells[col].textContent.trim();
            if (!isNaN(aVal) && !isNaN(bVal)) {
                aVal = parseFloat(aVal);
                bVal = parseFloat(bVal);
            }
            return asc ? aVal.localeCompare(bVal, undefined, {numeric: true}) : bVal.localeCompare(aVal, undefined, {numeric: true});
        });
        
        rows.forEach(row => tbody.appendChild(row));
    });
});
</script>