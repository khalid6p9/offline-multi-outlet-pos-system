<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager']);
require_active_subscription();
$cid = (int)company_id();
$id = (int)($_GET['id'] ?? 0);

$stmt = db()->prepare('SELECT p.*, o.name outlet_name, s.name supplier_name, s.phone supplier_phone, s.address supplier_address, co.name company_name, co.phone company_phone, co.address company_address, co.currency company_currency
    FROM purchases p
    LEFT JOIN outlets o ON o.id=p.outlet_id
    LEFT JOIN suppliers s ON s.id=p.supplier_id
    JOIN companies co ON co.id=p.company_id
    WHERE p.id=? AND p.company_id=? LIMIT 1');
$stmt->execute([$id, $cid]);
$purchase = $stmt->fetch();
if (!$purchase) exit_with_layout('Purchase Not Found', '<div class="alert alert-danger">Purchase / stock-in invoice not found.</div>');

$stmt = db()->prepare('SELECT pi.*, pr.name product_name, pr.barcode, pr.sku, pr.unit, c.name category_name, t.id terminal_id, t.name terminal_name, t.location terminal_location, o.name item_outlet_name
    FROM purchase_items pi
    JOIN products pr ON pr.id=pi.product_id
    LEFT JOIN categories c ON c.id=pr.category_id
    LEFT JOIN terminals t ON t.id=pr.terminal_id
    LEFT JOIN outlets o ON o.id=t.outlet_id
    WHERE pi.purchase_id=?
    ORDER BY pi.id ASC');
$stmt->execute([$id]);
$items = $stmt->fetchAll();

foreach ($items as $it) {
    if (!user_can_access_terminal($user, (int)$it['terminal_id'])) {
        http_response_code(403);
        exit_with_layout('Access denied', '<div class="alert alert-danger">You do not have access to this floor/terminal purchase invoice.</div>');
    }
}

$due = max(0, (float)$purchase['total'] - (float)$purchase['paid']);
html_header('Stock-In Invoice');
?>
<div class="no-print d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <div>
    <h3 class="mb-0">Stock-In Invoice Details</h3>
    <small class="text-muted">Supplier purchase / inventory stock-in printable invoice.</small>
  </div>
  <div class="d-flex gap-2 flex-wrap">
    <a href="purchases.php" class="btn btn-outline-dark"><i class="bi bi-arrow-left"></i> Back to Purchase</a>
    <button class="btn btn-dark" onclick="window.print()"><i class="bi bi-printer"></i> Print / Save PDF</button>
  </div>
</div>

<div class="report-sheet">
  <div class="report-header">
    <div>
      <h2><?= e($purchase['company_name'] ?? app_name()) ?></h2>
      <p><?= e($purchase['company_address'] ?? '') ?></p>
      <p><?= e($purchase['company_phone'] ?? '') ?></p>
    </div>
    <div class="report-meta">
      <h4>Stock-In Invoice</h4>
      <p><b>Record #:</b> <?= (int)$purchase['id'] ?></p>
      <p><b>Supplier Invoice:</b> <?= e($purchase['invoice_no'] ?: '-') ?></p>
      <p><b>Date:</b> <?= e(date('Y-m-d H:i', strtotime($purchase['created_at']))) ?></p>
      <p><b>Printed by:</b> <?= e($user['name']) ?> (<?= e($user['role']) ?>)</p>
    </div>
  </div>

  <div class="report-grid report-summary-grid">
    <div><span>Outlet</span><b><?= e($purchase['outlet_name'] ?: 'Main Outlet') ?></b></div><div><span>Supplier</span><b><?= e($purchase['supplier_name'] ?: 'Not selected') ?></b></div>
    <div><span>Total Stock-In</span><b><?= money($purchase['total']) ?></b></div>
    <div><span>Paid</span><b><?= money($purchase['paid']) ?></b></div>
    <div><span>Due</span><b><?= money($due) ?></b></div>
    <div><span>Items</span><b><?= count($items) ?></b></div>
    <div><span>Status</span><b><?= $due > 0 ? 'Partial' : 'Paid' ?></b></div>
  </div>

  <?php if($purchase['supplier_name'] || $purchase['supplier_phone'] || $purchase['supplier_address']): ?>
  <h5>Supplier Information</h5>
  <table class="report-table compact">
    <tbody>
      <tr><th>Name</th><td><?= e($purchase['supplier_name'] ?: '-') ?></td></tr>
      <tr><th>Phone</th><td><?= e($purchase['supplier_phone'] ?: '-') ?></td></tr>
      <tr><th>Address</th><td><?= e($purchase['supplier_address'] ?: '-') ?></td></tr>
    </tbody>
  </table>
  <?php endif; ?>

  <h5>Stock-In Product Details</h5>
  <table class="report-table">
    <thead>
      <tr><th>#</th><th>Product</th><th>Barcode/SKU</th><th>Floor</th><th>Category</th><th class="text-end">Qty</th><th class="text-end">Unit Price</th><th class="text-end">Total</th></tr>
    </thead>
    <tbody>
      <?php foreach($items as $i => $it): ?>
      <tr>
        <td><?= $i + 1 ?></td>
        <td><b><?= e($it['product_name']) ?></b><br><small><?= e($it['unit'] ?: 'pcs') ?></small></td>
        <td><?= e($it['barcode'] ?: '-') ?><br><small><?= e($it['sku'] ?: '') ?></small></td>
        <td><?= e(($it['item_outlet_name'] ?: 'Main Outlet').' → '.($it['terminal_name'] ?: '-')) ?><?= $it['terminal_location'] ? '<br><small>'.e($it['terminal_location']).'</small>' : '' ?></td>
        <td><?= e($it['category_name'] ?: '-') ?></td>
        <td class="text-end"><?= e(rtrim(rtrim((string)$it['qty'], '0'), '.')) ?></td>
        <td class="text-end"><?= money($it['price']) ?></td>
        <td class="text-end"><?= money($it['total']) ?></td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>

  <h5>Payment Summary</h5>
  <table class="report-table compact">
    <tbody>
      <tr><th>Total Amount</th><td class="text-end"><b><?= money($purchase['total']) ?></b></td></tr>
      <tr><th>Paid Amount</th><td class="text-end"><b><?= money($purchase['paid']) ?></b></td></tr>
      <tr><th>Due Amount</th><td class="text-end"><b><?= money($due) ?></b></td></tr>
      <?php if(trim((string)$purchase['note']) !== ''): ?><tr><th>Note</th><td><?= nl2br(e($purchase['note'])) ?></td></tr><?php endif; ?>
    </tbody>
  </table>

  <div class="report-signatures">
    <div>Prepared By</div>
    <div>Checked By</div>
    <div>Supplier / Receiver</div>
  </div>
</div>
<?php html_footer(); ?>
