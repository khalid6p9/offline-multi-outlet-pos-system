<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager','cashier']);
require_active_subscription();
$cid = (int)company_id();
ensure_default_terminal($cid);

$role = (string)($user['role'] ?? 'cashier');
$isCompanyWide = in_array($role, ['owner','manager'], true);
$outlets = active_outlets($cid, $user);
$requestedOutletId = (int)($_GET['outlet_id'] ?? 0);
$selectedOutletId = 0;
if ($isCompanyWide) {
    if ($requestedOutletId > 0 && user_can_access_outlet($user, $requestedOutletId)) $selectedOutletId = $requestedOutletId;
} else {
    $selectedOutletId = resolve_user_outlet_id($user, $requestedOutletId ?: null);
}

$terminals = active_terminals($cid, $selectedOutletId ?: null, $user);
$accessibleTerminalIds = user_accessible_terminal_ids($user, $selectedOutletId ?: null);
$terminalId = (int)($_GET['terminal_id'] ?? 0);
if ($role === 'cashier' && !empty($user['terminal_id'])) $terminalId = (int)$user['terminal_id'];
if ($terminalId > 0 && !in_array($terminalId, $accessibleTerminalIds, true)) $terminalId = 0;
$scopeTerminalIds = $terminalId > 0 ? [$terminalId] : $accessibleTerminalIds;
$scopePlaceholders = $scopeTerminalIds ? implode(',', array_fill(0, count($scopeTerminalIds), '?')) : 'NULL';
$q = trim((string)($_GET['q'] ?? ''));
$includeOpeningDue = $isCompanyWide && $selectedOutletId === 0 && $terminalId === 0;
$openingDueExpr = $includeOpeningDue ? 'COALESCE(cu.opening_due,0)' : '0';

$join = 'LEFT JOIN sales s ON s.customer_id=cu.id AND s.company_id=cu.company_id AND s.due > 0 AND s.terminal_id IN (' . $scopePlaceholders . ')';
$params = $scopeTerminalIds;
$sql = 'SELECT cu.id, cu.name, cu.phone, cu.address, cu.opening_due, cu.points_balance, cu.lifetime_purchase_total,
        ' . $openingDueExpr . ' AS opening_due_visible,
        COALESCE(SUM(s.due),0) AS sales_due,
        (' . $openingDueExpr . ' + COALESCE(SUM(s.due),0)) AS total_due,
        COUNT(s.id) AS due_invoice_count,
        MAX(s.created_at) AS last_due_at
        FROM customers cu ' . $join . ' WHERE cu.company_id=? AND cu.status="active"';
$params[] = $cid;
if ($q !== '') {
    $sql .= ' AND (cu.name LIKE ? OR cu.phone LIKE ? OR cu.address LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like);
}
$sql .= ' GROUP BY cu.id, cu.name, cu.phone, cu.address, cu.opening_due, cu.points_balance, cu.lifetime_purchase_total
          HAVING total_due > 0 ORDER BY total_due DESC, last_due_at DESC LIMIT 500';
$stmt = db()->prepare($sql); $stmt->execute($params); $dueCustomers = $stmt->fetchAll();

$invoiceParams = [$cid];
$invoiceWhere = 's.company_id=? AND s.due > 0 AND s.terminal_id IN (' . $scopePlaceholders . ')';
$invoiceParams = array_merge($invoiceParams, $scopeTerminalIds);
if ($q !== '') {
    $invoiceWhere .= ' AND (c.name LIKE ? OR c.phone LIKE ? OR s.invoice_no LIKE ?)';
    $like = '%' . $q . '%'; array_push($invoiceParams, $like, $like, $like);
}
$invSql = 'SELECT s.*, c.name AS customer_name, c.phone AS customer_phone, t.name AS terminal_name, t.location AS terminal_location, o.name AS outlet_name, u.name AS cashier_name
           FROM sales s
           LEFT JOIN customers c ON c.id=s.customer_id
           LEFT JOIN terminals t ON t.id=s.terminal_id
           LEFT JOIN outlets o ON o.id=t.outlet_id
           LEFT JOIN users u ON u.id=s.user_id
           WHERE ' . $invoiceWhere . ' ORDER BY s.created_at DESC LIMIT 500';
$stmt = db()->prepare($invSql); $stmt->execute($invoiceParams); $dueInvoices = $stmt->fetchAll();

$recentDuePayments = [];
if (table_exists('due_payments')) {
    $paymentWhere = 'dp.company_id=? AND dp.terminal_id IN (' . $scopePlaceholders . ')';
    $paymentParams = array_merge([$cid], $scopeTerminalIds);
    // Company-level opening-due receipts are visible only in the all-outlet owner/manager view.
    if ($includeOpeningDue) {
        $paymentWhere = 'dp.company_id=? AND (dp.terminal_id IS NULL OR dp.terminal_id IN (' . $scopePlaceholders . '))';
    }
    if ($q !== '') {
        $paymentWhere .= ' AND (c.name LIKE ? OR c.phone LIKE ? OR dp.payment_no LIKE ? OR s.invoice_no LIKE ?)';
        $like = '%' . $q . '%'; array_push($paymentParams, $like, $like, $like, $like);
    }
    $stmt = db()->prepare('SELECT dp.payment_no, SUM(dp.amount) amount, MAX(dp.created_at) created_at, c.name AS customer_name, c.phone AS customer_phone, u.name AS received_by_name FROM due_payments dp LEFT JOIN customers c ON c.id=dp.customer_id LEFT JOIN sales s ON s.id=dp.sale_id LEFT JOIN users u ON u.id=dp.received_by WHERE '.$paymentWhere.' GROUP BY dp.payment_no, c.name, c.phone, u.name ORDER BY MAX(dp.created_at) DESC LIMIT 100');
    $stmt->execute($paymentParams); $recentDuePayments = $stmt->fetchAll();
}

$totalDue = array_sum(array_map(fn($r)=>(float)$r['total_due'], $dueCustomers));
$totalSalesDue = array_sum(array_map(fn($r)=>(float)$r['sales_due'], $dueCustomers));
$totalOpeningDue = array_sum(array_map(fn($r)=>(float)$r['opening_due_visible'], $dueCustomers));
$totalDueInvoices = array_sum(array_map(fn($r)=>(int)$r['due_invoice_count'], $dueCustomers));
$selectedOutletName = $selectedOutletId ? 'Selected outlet' : 'All outlets';
foreach ($outlets as $o) if ((int)$o['id'] === $selectedOutletId) $selectedOutletName = $o['name'];
$selectedTerminalName = $terminalId ? 'Selected terminal' : 'All accessible terminals';
foreach ($terminals as $t) if ((int)$t['id'] === $terminalId) $selectedTerminalName = $t['name'];

html_header('Due Customers');
?>
<div class="page-title d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3 no-print">
  <div><h3 class="mb-1">Due Customers</h3><div class="text-muted">Outlet এবং floor/counter অনুযায়ী customer due, invoice due এবং received payment দেখুন।</div></div>
  <div class="d-flex gap-2 flex-wrap"><a href="due_payment.php<?= $selectedOutletId?'?outlet_id='.e($selectedOutletId):'' ?>" class="btn btn-primary"><i class="bi bi-cash-coin me-1"></i>Receive Due Payment</a><button class="btn btn-outline-dark" onclick="window.print()"><i class="bi bi-printer me-1"></i>Print Due Report</button><a href="customers.php" class="btn btn-outline-primary"><i class="bi bi-people me-1"></i>Customers</a></div>
</div>
<div class="outlet-scope-banner no-print"><div><b><i class="bi bi-shop me-1"></i><?= e($selectedOutletName) ?></b><small><?= e($selectedTerminalName) ?> · <?= $includeOpeningDue ? 'Company opening due included' : 'Only outlet/counter sales due' ?></small></div><span class="outlet-badge"><i class="bi bi-shield-check"></i><?= e(ucwords(str_replace('_',' ',$role))) ?> access</span></div>
<div class="mp-panel mb-3 no-print"><form class="row g-2 align-items-end" method="get">
  <div class="col-xl-3 col-md-6"><label class="form-label">Search customer / phone / invoice</label><input class="form-control" name="q" value="<?= e($q) ?>" placeholder="Name, phone, invoice no"></div>
  <?php if($isCompanyWide): ?><div class="col-xl-3 col-md-6"><label class="form-label">Outlet</label><select class="form-select" name="outlet_id" onchange="this.form.terminal_id.value='';this.form.submit()"><option value="">All outlets</option><?php foreach($outlets as $o): ?><option value="<?= e($o['id']) ?>" <?= $selectedOutletId===(int)$o['id']?'selected':'' ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></div><?php else: ?><input type="hidden" name="outlet_id" value="<?= e($selectedOutletId) ?>"><?php endif; ?>
  <div class="col-xl-3 col-md-6"><label class="form-label">Floor / Counter</label><?php if($role==='cashier'): ?><input type="hidden" name="terminal_id" value="<?= e($terminalId) ?>"><div class="form-control bg-light"><?= e($selectedTerminalName) ?></div><?php else: ?><select class="form-select" name="terminal_id"><option value="">All accessible counters</option><?php foreach($terminals as $t): ?><option value="<?= e($t['id']) ?>" <?= $terminalId===(int)$t['id']?'selected':'' ?>><?= e(($t['outlet_name']?:'Main Outlet').' → '.$t['name']) ?></option><?php endforeach; ?></select><?php endif; ?></div>
  <div class="col-xl-3 col-md-6 d-flex gap-2"><button class="btn btn-primary flex-fill"><i class="bi bi-search me-1"></i>Apply</button><a class="btn btn-outline-secondary" href="due.php">Reset</a></div>
</form></div>
<div class="report-sheet due-report-sheet">
  <div class="report-header"><div><h2>Due Customer Report</h2><p><b><?= e($user['company_name'] ?? 'Shop') ?></b></p><p><?= e($selectedOutletName) ?> · <?= e($selectedTerminalName) ?></p></div><div class="report-meta"><h4><?= money($totalDue) ?></h4><p>Total due balance</p><p>Generated: <?= e(date('Y-m-d h:i A')) ?></p></div></div>
  <div class="report-grid report-summary-grid due-summary-grid"><div><span>Total Due</span><b><?= money($totalDue) ?></b></div><div><span>Sales Due</span><b><?= money($totalSalesDue) ?></b></div><div><span>Opening Due</span><b><?= money($totalOpeningDue) ?></b></div><div><span>Due Customers</span><b><?= e(count($dueCustomers)) ?></b></div><div><span>Due Invoices</span><b><?= e($totalDueInvoices) ?></b></div><div><span>Scope</span><b><?= e($selectedOutletName) ?></b></div></div>
  <h5>Due Customer List</h5><div class="table-responsive"><table class="report-table due-table"><thead><tr><th>Customer</th><th>Phone</th><th>Opening Due</th><th>Sales Due</th><th>Total Due</th><th>Due Invoices</th><th>Last Due Sale</th><th class="no-print">Action</th></tr></thead><tbody>
  <?php foreach($dueCustomers as $r): ?><tr><td><b><?= e($r['name']) ?></b><br><small><?= e($r['address']) ?></small></td><td><?= e($r['phone']) ?></td><td><?= money($r['opening_due_visible']) ?></td><td><?= money($r['sales_due']) ?></td><td><b class="text-danger"><?= money($r['total_due']) ?></b></td><td><?= e($r['due_invoice_count']) ?></td><td><?= e($r['last_due_at'] ?: '-') ?></td><td class="no-print"><div class="d-flex gap-1 flex-wrap"><a class="btn btn-sm btn-primary" href="due_payment.php?customer_id=<?= e($r['id']) ?>&outlet_id=<?= e($selectedOutletId) ?>&terminal_id=<?= e($terminalId) ?>">Receive</a><a class="btn btn-sm btn-outline-primary" href="customer_details.php?id=<?= e($r['id']) ?>">Details</a></div></td></tr><?php endforeach; ?><?php if(!$dueCustomers): ?><tr><td colspan="8" class="text-center text-muted py-4">No due customer found in this scope.</td></tr><?php endif; ?>
  </tbody></table></div>
  <h5>Due Invoice Details</h5><div class="table-responsive"><table class="report-table due-table"><thead><tr><th>Date</th><th>Invoice</th><th>Customer</th><th>Outlet / Counter</th><th>Cashier</th><th>Total</th><th>Paid</th><th>Due</th><th class="no-print">Action</th></tr></thead><tbody>
  <?php foreach($dueInvoices as $r): ?><tr><td><?= e($r['created_at']) ?></td><td><b><?= e($r['invoice_no']) ?></b></td><td><?= e($r['customer_name'] ?: 'Walk-in') ?><br><small><?= e($r['customer_phone']) ?></small></td><td><?= e(($r['outlet_name']?:'Main Outlet').' → '.($r['terminal_name']?:'N/A')) ?></td><td><?= e($r['cashier_name'] ?: '-') ?></td><td><?= money($r['total']) ?></td><td><?= money($r['paid']) ?></td><td><b class="text-danger"><?= money($r['due']) ?></b></td><td class="no-print"><div class="d-flex gap-1 flex-wrap"><?php if(!empty($r['customer_id'])): ?><a class="btn btn-sm btn-outline-success" href="due_payment.php?customer_id=<?= e($r['customer_id']) ?>&outlet_id=<?= e($selectedOutletId) ?>&terminal_id=<?= e($terminalId) ?>">Receive</a><?php endif; ?><a class="btn btn-sm btn-outline-dark" href="sale_print.php?id=<?= e($r['id']) ?>">Invoice</a></div></td></tr><?php endforeach; ?><?php if(!$dueInvoices): ?><tr><td colspan="9" class="text-center text-muted py-4">No due invoice found.</td></tr><?php endif; ?>
  </tbody></table></div>
  <h5>Recent Due Payments</h5><div class="table-responsive"><table class="report-table due-table"><thead><tr><th>Date</th><th>Receipt</th><th>Customer</th><th>Received By</th><th>Amount</th><th class="no-print">Action</th></tr></thead><tbody>
  <?php foreach($recentDuePayments as $p): ?><tr><td><?= e($p['created_at']) ?></td><td><b><?= e($p['payment_no']) ?></b></td><td><?= e($p['customer_name']) ?><br><small><?= e($p['customer_phone']) ?></small></td><td><?= e($p['received_by_name'] ?: '-') ?></td><td><b><?= money($p['amount']) ?></b></td><td class="no-print"><a class="btn btn-sm btn-outline-dark" href="due_payment_print.php?no=<?= urlencode($p['payment_no']) ?>">Receipt</a></td></tr><?php endforeach; ?><?php if(!$recentDuePayments): ?><tr><td colspan="6" class="text-center text-muted py-4">No due payment received yet.</td></tr><?php endif; ?>
  </tbody></table></div>
  <div class="report-signatures"><div>Prepared By</div><div>Cashier / Manager</div><div>Owner</div></div>
</div>
<style>.due-summary-grid{grid-template-columns:repeat(6,minmax(0,1fr))}.due-summary-grid b{font-size:clamp(15px,1.2vw,20px);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}.due-table small{color:#667085}.due-report-sheet .report-meta h4{color:#dc2626}@media(max-width:1100px){.due-summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}@media print{.no-print{display:none!important}.app-sidebar,.app-topbar{display:none!important}.app-main,.app-content,.content-wrap{padding:0!important;margin:0!important;max-width:none!important}.report-sheet{box-shadow:none!important;border:0!important;border-radius:0!important}.due-summary-grid{grid-template-columns:repeat(3,minmax(0,1fr))}.report-table th,.report-table td{font-size:11px;padding:6px}}</style>
<?php html_footer(); ?>
