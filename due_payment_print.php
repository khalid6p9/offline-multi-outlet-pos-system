<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager','cashier']);
require_active_subscription();
$cid = company_id();
if (!table_exists('due_payments')) {
    exit_with_layout('Due Payment Receipt', '<div class="alert alert-warning">Due payment system not ready. Please run <b>update_database.php</b> first.</div>');
}
$paymentNo = trim($_GET['no'] ?? '');
if ($paymentNo === '') exit_with_layout('Due Payment Receipt', '<div class="alert alert-danger">Invalid receipt.</div>');
$accessibleIds = user_accessible_terminal_ids($user);
$params = [$cid, $paymentNo];
$where = 'dp.company_id=? AND dp.payment_no=?';
if (!in_array(($user['role'] ?? ''), ['owner','manager'], true)) {
    if (!$accessibleIds) $where .= ' AND 1=0';
    else { $where .= ' AND dp.terminal_id IN (' . implode(',', array_fill(0,count($accessibleIds),'?')) . ')'; $params = array_merge($params,$accessibleIds); }
}
$stmt = db()->prepare('SELECT dp.*, c.name customer_name, c.phone customer_phone, c.address customer_address, s.invoice_no, t.name terminal_name, o.name outlet_name, u.name received_by_name FROM due_payments dp LEFT JOIN customers c ON c.id=dp.customer_id LEFT JOIN sales s ON s.id=dp.sale_id LEFT JOIN terminals t ON t.id=dp.terminal_id LEFT JOIN outlets o ON o.id=t.outlet_id LEFT JOIN users u ON u.id=dp.received_by WHERE '.$where.' ORDER BY dp.id ASC');
$stmt->execute($params);
$rows = $stmt->fetchAll();
if (!$rows) exit_with_layout('Due Payment Receipt', '<div class="alert alert-danger">Receipt not found or access denied.</div>');
$total = array_sum(array_map(fn($r)=>(float)$r['amount'], $rows));
$first = $rows[0];
html_header('Due Payment Receipt');
?>
<div class="d-flex justify-content-between align-items-center no-print mb-3">
  <div><h3>Due Payment Receipt</h3><div class="text-muted">Receipt No: <?= e($paymentNo) ?></div></div>
  <div class="d-flex gap-2"><button class="btn btn-dark" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print</button><a class="btn btn-outline-dark" href="due.php">Back to Due</a></div>
</div>
<div class="report-sheet" style="max-width:850px;margin:auto">
  <div class="report-header">
    <div><h2>Due Payment Receipt</h2><p><b><?= e($user['company_name'] ?? 'Shop') ?></b></p><p><?= e($user['shop_phone'] ?? '') ?></p><p><?= e($user['shop_address'] ?? '') ?></p></div>
    <div class="report-meta"><h4><?= money($total) ?></h4><p>Receipt: <?= e($paymentNo) ?></p><p>Date: <?= e($first['created_at']) ?></p></div>
  </div>
  <div class="report-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
    <div><span>Customer</span><b><?= e($first['customer_name']) ?></b><small><?= e($first['customer_phone']) ?></small></div>
    <div><span>Payment Method</span><b><?= e(strtoupper($first['payment_method'])) ?></b></div>
    <div><span>Received By</span><b><?= e($first['received_by_name'] ?: '-') ?></b></div>
  </div>
  <h5>Payment Allocation</h5>
  <table class="report-table"><thead><tr><th>Type / Invoice</th><th>Terminal</th><th>Note</th><th>Amount</th></tr></thead><tbody>
    <?php foreach($rows as $r): ?><tr><td><?= $r['invoice_no'] ? '<b>'.e($r['invoice_no']).'</b>' : '<b>Opening Due</b>' ?></td><td><?= e($r['terminal_name'] ? (($r['outlet_name'] ?: 'Main Outlet').' → '.$r['terminal_name']) : '-') ?></td><td><?= e($r['note']) ?></td><td><b><?= money($r['amount']) ?></b></td></tr><?php endforeach; ?>
    <tr><td colspan="3" class="text-end"><b>Total Received</b></td><td><b><?= money($total) ?></b></td></tr>
  </tbody></table>
  <div class="report-signatures"><div>Received By</div><div>Customer Signature</div><div>Owner</div></div>
</div>
<style>@media print{.no-print,.app-sidebar,.app-topbar{display:none!important}.app-content,.content-wrap{padding:0!important;max-width:none!important}.report-sheet{box-shadow:none!important;border:0!important}}</style>
<?php html_footer(); ?>
