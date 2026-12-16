<?php
/**
 * System Admin supplier-approval modal (procurement queue, For Approval rows).
 * Per line item the admin picks ONE OR MORE quoted suppliers (checkboxes),
 * each with an optional remark; submitting flags the chosen quotes
 * (purchase_request_suppliers.is_approved + approval_remark) and moves the
 * request for_approval -> submitted (requestor prints, signs, approves).
 *
 * Included by index.php. Trigger carries data-json = the row's
 * approval payload from PrController::buildApprovalData():
 *   [{pri_id, item_name, qty, uom, quotes:[{id, supplier_name, price}]}, …]
 */
?>
<div class="modal fade" id="supplierApprovalModal" tabindex="-1" aria-labelledby="saModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <form method="POST" action="?controller=pr&action=approveSuppliers" id="supplierApprovalForm">
                <input type="hidden" name="prf_id" id="saPrfId" value="">
                <div class="modal-header">
                    <h5 class="modal-title" id="saModalLabel"><i class="bi bi-check2-circle me-2"></i>Approve Suppliers <span class="text-muted fw-normal" id="saTitleNumber"></span></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <!-- Identity strip (from the trigger's data-*) -->
                    <div class="row g-2 mb-3 border rounded p-2 bg-light">
                        <div class="col-md-3"><span class="text-muted small">PRF Number</span><div class="fw-semibold" id="saPrfNumber">&mdash;</div></div>
                        <div class="col-md-3"><span class="text-muted small">Date</span><div class="fw-semibold" id="saDate">&mdash;</div></div>
                        <div class="col-md-3"><span class="text-muted small">Department</span><div class="fw-semibold" id="saDepartment">&mdash;</div></div>
                        <div class="col-md-3"><span class="text-muted small">Requested by</span><div class="fw-semibold" id="saRequestor">&mdash;</div></div>
                        <div class="col-md-6"><span class="text-muted small">Purpose / Project</span><div class="fw-semibold" id="saPurpose">&mdash;</div></div>
                        <div class="col-md-3"><span class="text-muted small">Priority</span><div class="fw-semibold" id="saPriority">&mdash;</div></div>
                        <div class="col-md-3"><span class="text-muted small">Status</span><div><span class="badge bg-primary">For Approval</span></div></div>
                    </div>

                    <div class="mb-2">
                        <h6 class="mb-0"><i class="bi bi-cart-check me-1"></i>Choose one or more suppliers per requested item <span class="text-danger">*</span></h6>
                    </div>
                    <div id="saItemsBody">
                        <div class="text-muted small py-2">Loading&hellip;</div>
                    </div>
                    <div class="form-text">Each chosen supplier is marked &check; Approved with its remark on the printed PRF; the request then returns to the requestor to print, sign and approve.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="saSubmitBtn"><i class="bi bi-check2-circle me-1"></i> Approve Selected</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const modalEl = document.getElementById('supplierApprovalModal');
    if (!modalEl) return;
    const form = document.getElementById('supplierApprovalForm');
    const itemsBody = document.getElementById('saItemsBody');

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function(c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function renderGroups(rows) {
        if (!rows || !rows.length) {
            itemsBody.innerHTML = '<div class="alert alert-warning py-2 small mb-0"><i class="bi bi-exclamation-triangle me-1"></i>No line items found for this request.</div>';
            return;
        }
        itemsBody.innerHTML = rows.map(function(it, idx) {
            let quotesHtml;
            if (!it.quotes || !it.quotes.length) {
                quotesHtml = '<div class="text-danger small"><i class="bi bi-exclamation-triangle me-1"></i>No supplier quotes — ask Procurement to quote this item first.</div>';
            } else {
                quotesHtml = it.quotes.map(function(q) {
                    return '<div class="border-start border-3 ps-2 mb-2">' +
                        '<div class="form-check">' +
                            '<input class="form-check-input sa-check" type="checkbox" name="approved_quote_id[]" value="' + q.id + '" id="sa_q_' + q.id + '" data-remark-id="sa_r_' + q.id + '">' +
                            '<label class="form-check-label" for="sa_q_' + q.id + '">' +
                                '<strong>' + esc(q.supplier_name) + '</strong> &mdash; &#8369;' + Number(q.price).toFixed(2) +
                            '</label>' +
                        '</div>' +
                        '<input type="text" class="form-control form-control-sm ms-4 sa-remark" id="sa_r_' + q.id + '" name="approved_remark[' + q.id + ']" maxlength="500" placeholder="Remark (optional)" disabled>' +
                    '</div>';
                }).join('');
            }
            return '<div class="border rounded p-2 mb-2" data-pri="' + it.pri_id + '" data-quotes="' + ((it.quotes && it.quotes.length) || 0) + '">' +
                '<div class="fw-semibold mb-1">' + (idx + 1) + '. ' + esc(it.item_name) +
                    ' <span class="text-muted fw-normal">(' + esc(it.qty) + ' ' + esc(it.uom || '') + ')</span></div>' +
                quotesHtml +
                '</div>';
        }).join('');
    }

    modalEl.addEventListener('show.bs.modal', function(event) {
        const btn = event.relatedTarget;
        if (!btn) return;
        document.getElementById('saPrfId').value = btn.getAttribute('data-pr-id') || '';
        document.getElementById('saPrfNumber').textContent = btn.getAttribute('data-pr-number') || '—';
        document.getElementById('saTitleNumber').textContent = btn.getAttribute('data-pr-number') ? '— ' + btn.getAttribute('data-pr-number') : '';
        document.getElementById('saDate').textContent = btn.getAttribute('data-date') || '—';
        document.getElementById('saDepartment').textContent = btn.getAttribute('data-department') || '—';
        document.getElementById('saPurpose').textContent = btn.getAttribute('data-purpose') || '—';
        document.getElementById('saPriority').textContent = btn.getAttribute('data-priority') || '—';
        document.getElementById('saRequestor').textContent = btn.getAttribute('data-requestor') || '—';

        let rows = [];
        try { rows = JSON.parse(btn.getAttribute('data-json') || '[]'); } catch (e) { rows = []; }
        renderGroups(rows);
    });

    // Enable a supplier's remark field only while its checkbox is ticked.
    itemsBody.addEventListener('change', function(e) {
        if (!e.target.classList || !e.target.classList.contains('sa-check')) return;
        const rm = document.getElementById(e.target.getAttribute('data-remark-id') || '');
        if (!rm) return;
        rm.disabled = !e.target.checked;
        if (!e.target.checked) rm.value = '';
    });

    form.addEventListener('submit', function(e) {
        const groups = itemsBody.querySelectorAll('[data-pri]');
        if (!groups.length) {
            e.preventDefault();
            Dlg.alert('No line items to approve.');
            return;
        }
        let unquoted = 0;
        let unselected = 0;
        groups.forEach(function(g) {
            if (g.getAttribute('data-quotes') === '0') { unquoted++; return; }
            if (!g.querySelector('.sa-check:checked')) { unselected++; return; }
        });
        if (unquoted > 0) {
            e.preventDefault();
            Dlg.alert(unquoted + ' item(s) have no supplier quotes — ask Procurement to quote them first.');
            return;
        }
        if (unselected > 0) {
            e.preventDefault();
            Dlg.alert('Select at least one supplier for every requested item (' + unselected + ' item(s) missing a choice).');
            return;
        }
        // Checkboxes post approved_quote_id[] / approved_remark[id] natively.
    });
});
</script>
