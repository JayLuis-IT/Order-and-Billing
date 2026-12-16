<?php /* Shared table enhancement: MRP/transaction group separators.
   Auto-detects tables whose header has a REF / MRP / SOURCE column and inserts
   a separator row at each transaction-source boundary. NO pagination — every
   table renders all of its rows so no data is ever cut across pages. */ ?>
<style>
    /* Source (group) separator row: light blue band that stands out from
       Bootstrap's alternating row stripes. Bootstrap 5.3 paints cells from
       CSS variables (--bs-table-bg / -bg-type / -hover-bg), so overriding
       those vars on the row is the only reliable way to beat the zebra. */
    tr.row-group-sep {
        --bs-table-bg: #cfe4ff;
        --bs-table-bg-type: #cfe4ff;
        --bs-table-hover-bg: #cfe4ff;
        --bs-table-striped-bg: #cfe4ff;
        --bs-table-color-type: #1e3a5f;
        --bs-table-striped-color: #1e3a5f;
        --bs-table-hover-color: #1e3a5f;
    }
    tr.row-group-sep td {
        background: #cfe4ff !important;
        border-left: 3px solid #0d6efd;
        border-bottom: 1px solid #9ec1f0;
        font-size: .78rem;
        padding: .45rem .75rem;
        color: #1e3a5f;
        font-weight: 600;
        letter-spacing: .01em;
    }
    tr.row-group-sep td i { color: #0d6efd; }
    tr.row-group-sep td strong { color: #10457f; }
    tr.row-group-sep td .badge { vertical-align: middle; margin-right: .5rem; }
</style>
<script>
(function() {
    function findSourceCol(table) {
        var headRow = table.tHead && table.tHead.rows[0];
        if (!headRow) return -1;
        for (var i = 0; i < headRow.cells.length; i++) {
            var t = (headRow.cells[i].textContent || '').trim();
            if (/REF|MRP|SOURCE/i.test(t)) return i;
        }
        return -1;
    }

    function makeSep(key, table) {
        var sep = document.createElement('tr');
        sep.className = 'row-group-sep';
        var td = sep.insertCell(-1);
        // Span the widest row in the table so the highlight band covers the
        // full line even when data rows carry more cells than the header.
        var cols = table.tHead ? table.tHead.rows[0].cells.length : 0;
        Array.prototype.forEach.call(table.tBodies[0].rows, function(r) {
            if (r.cells.length > cols) cols = r.cells.length;
        });
        td.colSpan = cols || 1;
        td.innerHTML = '<i class="bi bi-diagram-3 me-1"></i>Source: <strong>' + key.replace(/</g, '&lt;') + '</strong>';
        // Pages can register per-source action buttons (e.g. View / Process
        // for a whole MRP group) in window.TABLE_GROUP_ACTIONS[sourceKey].
        var acts = (window.TABLE_GROUP_ACTIONS || {})[key];
        if (acts) {
            var wrap = document.createElement('span');
            wrap.className = 'float-end d-inline-flex gap-1';
            wrap.innerHTML = acts;
            td.appendChild(wrap);
        }
        return sep;
    }

    function groupKeyOf(text) {
        if (!text) return '';
        // Prefer the MRP reference (any of: MRP#2026-0001, MRP-#12, MRP RUN #3, MRP REF ...)
        var m = text.match(/MRP\s*[#-]\s*\S+/i) ||
                text.match(/MRP\s*(?:RUN|REF|\)?)\s*[#:-]?\s*\S+/i);
        if (m) return m[0].replace(/[^\w@#-]+$/, '').trim();
        // Placeholder for a blank PO REF — rows without a source get no separator
        // (instead of a noisy "Source: -" bar).
        if (text.replace(/\s+/g, '') === '-') return '';
        return text;
    }

    function enhanceTable(table) {
        var tbody = table.tBodies[0];
        if (!tbody) return;
        var srcCol = table.classList.contains('no-source-grouping') ? -1 : findSourceCol(table);
        var dataRows = Array.prototype.slice.call(tbody.rows).filter(function(r) {
            return r.cells.length > 1 && !r.querySelector('td[colspan]') && !r.classList.contains('row-group-sep');
        });
        if (dataRows.length <= 1) return;

        // Assign group keys from the source column (MRP ref wins over PO ref)
        dataRows.forEach(function(r) {
            r.__key = srcCol >= 0 && r.cells[srcCol]
                ? groupKeyOf((r.cells[srcCol].textContent || '').replace(/\s+/g, ' ').trim())
                : '';
        });

        // Static separators at every group boundary — all rows stay visible
        // (no pagination, no data ever cut across pages).
        if (srcCol >= 0 && dataRows.length >= 2) {
            var prevKey = null;
            dataRows.forEach(function(r) {
                if (r.__key && r.__key !== prevKey) {
                    r.parentNode.insertBefore(makeSep(r.__key, table), r);
                }
                prevKey = r.__key;
            });
        }
    }

    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.table-responsive > table').forEach(enhanceTable);
    });
})();
</script>
