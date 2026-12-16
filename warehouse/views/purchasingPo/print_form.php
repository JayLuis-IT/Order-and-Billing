<?php
/**
 * Data-only Purchase Order overlay — prints ONLY the fetched data, aligned
 * to the pre-printed Cianan Purchase Order hard copy (Image-2 template):
 * no logo, no borders, no labels, no Standard Instructions (those are on the
 * paper). Faint zone guides show on screen for alignment and are hidden in
 * @media print. Print with browser margins set to "None".
 *
 * Data: $lines, $first (getPoGroupForPrint), $supplierDetail (supplier
 * master by name), $poNumber, $groupId.
 *
 * Split POs (same item across several approved suppliers): the header lists
 * every supplier instead of only the first, and each line row carries its
 * supplier name above the description.
 */
$supplierNames = [];
foreach ($lines as $l) {
    $n = trim((string) ($l['supplier_name'] ?? ''));
    if ($n !== '' && !in_array($n, $supplierNames, true)) {
        $supplierNames[] = $n;
    }
}
$isMultiSupplier = count($supplierNames) > 1;
$supplierName = $isMultiSupplier ? implode(' / ', $supplierNames) : ($first['supplier_name'] ?? '');
$tin     = $isMultiSupplier ? '' : ($supplierDetail['tax_id_number'] ?? '');
$address = $isMultiSupplier ? '' : ($supplierDetail['address'] ?? '');
$terms   = $isMultiSupplier ? '' : ($supplierDetail['credit_term'] ?? '');
$orderDate   = !empty($first['order_date']) ? date('m/d/Y', strtotime($first['order_date'])) : '';
$refValue   = ($first['po_ref'] ?? '') !== '' ? $first['po_ref'] : $poNumber;
$dateRequired = !empty($first['expected_date']) ? date('m/d/Y', strtotime($first['expected_date'])) : '';
$notes   = (string) ($first['remarks'] ?? '');
$prepared = (string) ($first['created_by_name'] ?? '');
$total = 0.0;
foreach ($lines as $l) {
    $total += (float) $l['quantity'] * (float) $l['unit_cost'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title><?= htmlspecialchars($pageTitle ?? 'Purchase Order') ?></title>
<style>
    * { box-sizing: border-box; }
    body { margin: 0; background: #e5e7eb; font-family: Calibri, Arial, sans-serif; font-size: 12px; color: #000; }
    .toolbar { max-width: 8.5in; margin: 10px auto; display: flex; justify-content: flex-end; gap: 8px; padding: 10px 0; }
    .toolbar button {
        font: 600 13px Calibri, Arial, sans-serif; padding: 6px 16px; border: none;
        border-radius: 4px; cursor: pointer;
    }
    .btn-print { background: #2563eb; color: #fff; }
    .btn-back { background: #6b7280; color: #fff; }
    .page {
        position: relative; width: 8.5in; height: 11in; background: #fff;
        margin: 0 auto 20px; box-shadow: 0 2px 8px rgba(0,0,0,.2); overflow: hidden;
    }
    /* Screen-only alignment guides — hidden when printing. */
    .zone { position: absolute; outline: 1px dashed #d6dade; outline-offset: 3px; }
    .z-no       { top: 3.5%; right: 5%; width: 16%; text-align: center; font-size: 15px; font-weight: bold; }
    .z-sup      { top: 9%; left: 3.5%; width: 44%; line-height: 26px; }
    .z-sup .addr { white-space: pre-line; }
    .z-meta     { top: 9%; right: 4%; width: 38%; line-height: 26px; text-align: right; }
    .z-table    { top: 27%; left: 3.5%; width: 93%; }
    .z-dreq     { top: 76.5%; left: 3.5%; }
    .z-total    { top: 76.5%; right: 7%; font-weight: bold; font-size: 13px; }
    .z-notes    { top: 81%; left: 50%; width: 45%; }
    .z-prepared { top: 90.5%; left: 3.5%; font-weight: bold; }
    table.data { width: 100%; border-collapse: collapse; font-size: 11.5px; }
    table.data td { padding: 6px 6px; vertical-align: top; }
    table.data td.num { text-align: right; white-space: nowrap; }
    table.data td.c { text-align: center; }
    table.data td .sup { font-weight: 600; }
    @media print {
        body { background: #fff; }
        .toolbar { display: none; }
        .page { margin: 0; box-shadow: none; }
        .zone { outline: none !important; }
    }
</style>
</head>
<body>
<div class="toolbar">
    <button class="btn-back" onclick="history.back()">&#8592; Back</button>
    <button class="btn-print" onclick="window.print()">&#128424; Print</button>
</div>

<div class="page">
    <!-- № (top right) -->
    <div class="zone z-no"><?= htmlspecialchars($poNumber) ?></div>

    <!-- SUPPLIER / VENDOR · TIN · ADDRESS (values only — labels are on the paper) -->
    <div class="zone z-sup">
        <div><?= htmlspecialchars($supplierName) ?></div>
        <div><?= $isMultiSupplier ? 'Multiple suppliers — see line items' : htmlspecialchars($tin) ?></div>
        <div class="addr"><?= htmlspecialchars($address) ?></div>
    </div>

    <!-- DATE · PAYMENT TERMS · REFERENCE (right-aligned to their label rows) -->
    <div class="zone z-meta">
        <div><?= htmlspecialchars($orderDate) ?></div>
        <div><?= htmlspecialchars($terms) ?></div>
        <div><?= htmlspecialchars($refValue) ?></div>
    </div>

    <!-- Items: data rows only — column headers are pre-printed on the paper -->
    <div class="zone z-table">
        <table class="data">
            <colgroup>
                <col style="width:30%"><col style="width:16%"><col style="width:9%">
                <col style="width:8%"><col style="width:16%"><col style="width:21%">
            </colgroup>
            <tbody>
                <?php foreach ($lines as $l): ?>
                <tr>
                    <td><?php if ($isMultiSupplier): ?><div class="sup"><?= htmlspecialchars($l['supplier_name'] ?? '') ?></div><?php endif; ?><?= htmlspecialchars($l['item_description']) ?></td>
                    <td><?= htmlspecialchars($l['item_code'] ?? '') ?></td>
                    <td class="num"><?= number_format((float) $l['quantity'], 3) ?></td>
                    <td class="c"><?= htmlspecialchars($l['item_uom'] ?? '') ?></td>
                    <td class="num"><?= number_format((float) $l['unit_cost'], 2) ?></td>
                    <td class="num"><?= number_format((float) $l['quantity'] * (float) $l['unit_cost'], 2) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="zone z-dreq"><?= htmlspecialchars($dateRequired) ?></div>
    <div class="zone z-total"><?= number_format($total, 2) ?></div>
    <div class="zone z-notes"><?= htmlspecialchars($notes) ?></div>
    <div class="zone z-prepared"><?= htmlspecialchars($prepared) ?></div>
</div>
</body>
</html>
