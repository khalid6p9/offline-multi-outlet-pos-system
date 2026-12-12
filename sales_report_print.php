<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager','cashier']);
require_active_subscription();
$cid = (int)company_id();
ensure_default_terminal($cid);

$from = $_GET['from'] ?? date('Y-m-d');
$to = $_GET['to'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) $to = date('Y-m-d');
if (strtotime($from) > strtotime($to)) { $tmp = $from; $from = $to; $to = $tmp; }

$userTerminal = terminal_for_user($user);
$requestedOutletId=(int)($_GET['outlet_id']??0);$selectedOutletId=0;
if(in_array(($user['role']??''),['outlet_manager','cashier'],true))$selectedOutletId=resolve_user_outlet_id($user,$requestedOutletId);
elseif($requestedOutletId&&user_can_access_outlet($user,$requestedOutletId))$selectedOutletId=$requestedOutletId;
$requestedTerminalId = $_GET['terminal_id'] ?? '';
$visibleTerminalIds=user_accessible_terminal_ids($user,$selectedOutletId?:null);
$terminalId='';$terminalLabel=$selectedOutletId?'Selected outlet':'All outlets / terminals';
if($requestedTerminalId!==''&&in_array((int)$requestedTerminalId,$visibleTerminalIds,true)){
    $terminalId=(string)(int)$requestedTerminalId;
    $stmt=db()->prepare('SELECT t.name,t.location,o.name outlet_name FROM terminals t LEFT JOIN outlets o ON o.id=t.outlet_id WHERE t.id=? AND t.company_id=?');$stmt->execute([(int)$terminalId,$cid]);$t=$stmt->fetch();
    if($t)$terminalLabel=($t['outlet_name']?$t['outlet_name'].' → ':'').$t['name'].($t['location']?' - '.$t['location']:'');
}elseif($userTerminal){$terminalId=(string)$userTerminal['id'];$terminalLabel=(($userTerminal['outlet_name']??'')?$userTerminal['outlet_name'].' → ':'').$userTerminal['name'];}
$scopeIds=$terminalId!==''?[(int)$terminalId]:$visibleTerminalIds;
$where = 's.company_id=? AND DATE(s.created_at) BETWEEN ? AND ?';
$params = [$cid, $from, $to];
if($scopeIds){$where.=' AND s.terminal_id IN ('.implode(',',array_fill(0,count($scopeIds),'?')).')';$params=array_merge($params,$scopeIds);}else{$where.=' AND 1=0';}

$companyStmt = db()->prepare('SELECT * FROM companies WHERE id=? LIMIT 1');
$companyStmt->execute([$cid]);
$company = $companyStmt->fetch() ?: [];

$stmt = db()->prepare('SELECT s.*, c.name customer, c.phone customer_phone, u.name cashier, t.name terminal_name, t.location terminal_location,o.name outlet_name FROM sales s LEFT JOIN customers c ON c.id=s.customer_id LEFT JOIN users u ON u.id=s.user_id LEFT JOIN terminals t ON t.id=s.terminal_id LEFT JOIN outlets o ON o.id=t.outlet_id WHERE ' . $where . ' ORDER BY s.created_at ASC, s.id ASC');
$stmt->execute($params);
$sales = $stmt->fetchAll();
$saleIds = array_map(fn($r) => (int)$r['id'], $sales);

$summary = ['invoices'=>count($sales), 'subtotal'=>0, 'discount'=>0, 'total'=>0, 'paid'=>0, 'due'=>0, 'change_back'=>0, 'tendered'=>0];
$terminalSummary = [];
$paymentSummary = [];
foreach ($sales as $s) {
    $summary['subtotal'] += (float)$s['subtotal'];
    $summary['discount'] += (float)$s['discount'];
    $summary['total'] += (float)$s['total'];
    $actualPaid = sale_actual_paid_amount($s);
    $actualChange = sale_actual_change_amount($s);
    $summary['paid'] += $actualPaid;
    $summary['due'] += max(0, (float)$s['total'] - $actualPaid);
    $summary['change_back'] += $actualChange;
    $summary['tendered'] += isset($s['tendered_amount']) ? (float)$s['tendered_amount'] : (float)$s['paid'];
    $tname = (($s['outlet_name'] ?? '') ? $s['outlet_name'].' → ' : '') . ($s['terminal_name'] ?: 'N/A');
    if (!isset($terminalSummary[$tname])) $terminalSummary[$tname] = ['invoices'=>0,'total'=>0,'paid'=>0,'due'=>0];
    $terminalSummary[$tname]['invoices']++;
    $terminalSummary[$tname]['total'] += (float)$s['total'];
    $terminalSummary[$tname]['paid'] += $actualPaid;
    $terminalSummary[$tname]['due'] += max(0, (float)$s['total'] - $actualPaid);
    $pm = $s['payment_method'] ?: 'cash';
    if (!isset($paymentSummary[$pm])) $paymentSummary[$pm] = ['invoices'=>0,'amount'=>0];
    $paymentSummary[$pm]['invoices']++;
    $paymentSummary[$pm]['amount'] += (float)$s['total'];
}

$items = [];
$productSummary = [];
if ($saleIds) {
    $placeholders = implode(',', array_fill(0, count($saleIds), '?'));
    $stmt = db()->prepare('SELECT si.*, s.invoice_no, s.created_at, s.terminal_id, t.name terminal_name, o.name outlet_name, c.name category_name FROM sale_items si JOIN sales s ON s.id=si.sale_id LEFT JOIN products p ON p.id=si.product_id LEFT JOIN categories c ON c.id=p.category_id LEFT JOIN terminals t ON t.id=s.terminal_id LEFT JOIN outlets o ON o.id=t.outlet_id WHERE si.sale_id IN (' . $placeholders . ') ORDER BY s.created_at ASC, si.id ASC');
    $stmt->execute($saleIds);
    $items = $stmt->fetchAll();
    foreach ($items as $it) {
        $key = (int)$it['product_id'] . '|' . $it['product_name'];
        if (!isset($productSummary[$key])) {
            $productSummary[$key] = ['product_name'=>$it['product_name'], 'category'=>$it['category_name'] ?: '-', 'qty'=>0, 'total'=>0];
        }
        $productSummary[$key]['qty'] += (float)$it['qty'];
        $productSummary[$key]['total'] += (float)$it['total'];
    }
}

function report_csv_money($amount): string { return number_format((float)$amount, 2, '.', ''); }

if (($_GET['download'] ?? '') === 'csv') {
    $filename = 'sales-report-' . $from . '-to-' . $to . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Sales Closing Report']);
    fputcsv($out, ['Shop', $company['name'] ?? '']);
    fputcsv($out, ['Date From', $from, 'Date To', $to, 'Terminal/Floor', $terminalLabel]);
    fputcsv($out, []);
    fputcsv($out, ['Summary']);
    fputcsv($out, ['Invoices', 'Subtotal', 'Discount', 'Total Sales', 'Cash Received', 'Paid/Kept', 'Due', 'Change/Back']);
    fputcsv($out, [$summary['invoices'], report_csv_money($summary['subtotal']), report_csv_money($summary['discount']), report_csv_money($summary['total']), report_csv_money($summary['tendered']), report_csv_money($summary['paid']), report_csv_money($summary['due']), report_csv_money($summary['change_back'])]);
    fputcsv($out, []);
    fputcsv($out, ['Terminal/Floor Summary']);
    fputcsv($out, ['Terminal/Floor', 'Invoices', 'Total Sales', 'Paid', 'Due']);
    foreach ($terminalSummary as $name => $r) fputcsv($out, [$name, $r['invoices'], report_csv_money($r['total']), report_csv_money($r['paid']), report_csv_money($r['due'])]);
    fputcsv($out, []);
    fputcsv($out, ['Product Summary']);
    fputcsv($out, ['Product', 'Category', 'Qty Sold', 'Total Sales']);
    foreach ($productSummary as $r) fputcsv($out, [$r['product_name'], $r['category'], report_csv_money($r['qty']), report_csv_money($r['total'])]);
    fputcsv($out, []);
    fputcsv($out, ['Invoice List']);
    fputcsv($out, ['Date/Time', 'Invoice', 'Terminal/Floor', 'Cashier', 'Customer', 'Subtotal', 'Discount', 'Total', 'Cash Received', 'Paid/Kept', 'Due', 'Change/Back', 'Payment Method']);
    foreach ($sales as $s) fputcsv($out, [$s['created_at'], $s['invoice_no'], (($s['outlet_name'] ?? '') ? $s['outlet_name'].' → ' : '') . ($s['terminal_name'] ?: 'N/A'), $s['cashier'], $s['customer'] ?: 'Walk-in', report_csv_money($s['subtotal']), report_csv_money($s['discount']), report_csv_money($s['total']), report_csv_money($s['tendered_amount'] ?? $s['paid']), report_csv_money(sale_actual_paid_amount($s)), report_csv_money(max(0, (float)$s['total'] - sale_actual_paid_amount($s))), report_csv_money(sale_actual_change_amount($s)), $s['payment_method']]);
    fputcsv($out, []);
    fputcsv($out, ['Sold Item Details']);
    fputcsv($out, ['Date/Time', 'Invoice', 'Terminal/Floor', 'Product', 'Category', 'Qty', 'Unit Price', 'Line Total']);
    foreach ($items as $it) fputcsv($out, [$it['created_at'], $it['invoice_no'], (($it['outlet_name'] ?? '') ? $it['outlet_name'].' → ' : '') . ($it['terminal_name'] ?: 'N/A'), $it['product_name'], $it['category_name'] ?: '-', report_csv_money($it['qty']), report_csv_money($it['price']), report_csv_money($it['total'])]);
    fclose($out);
    exit;
}

$query = ['from'=>$from,'to'=>$to];
if ($terminalId !== '') $query['terminal_id'] = $terminalId; if($selectedOutletId) $query['outlet_id']=$selectedOutletId;
$csvQuery = $query + ['download'=>'csv'];
html_header('Sales Closing Report');
?>
<div class="no-print d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <div>
    <h3 class="mb-0">Sales Closing Report</h3>
    <small class="text-muted">Daily/custom sales invoice-style report. Print করলে PDF হিসেবেও save করতে পারবেন।</small>
  </div>
  <div class="d-flex gap-2 flex-wrap">
    <a class="btn btn-outline-dark" href="sales.php?<?= e(http_build_query($query)) ?>"><i class="bi bi-arrow-left"></i> Back to Sales</a>
    <a class="btn btn-outline-success" href="sales_report_print.php?<?= e(http_build_query($csvQuery)) ?>"><i class="bi bi-download"></i> Download CSV</a>
    <button class="btn btn-dark" onclick="window.print()"><i class="bi bi-printer"></i> Print / Save PDF</button>
  </div>
</div>
<div class="report-sheet">
  <div class="report-header">
    <div>
      <h2><?= e($company['name'] ?? app_name()) ?></h2>
      <p><?= e($company['address'] ?? '') ?></p>
      <p><?= e($company['phone'] ?? '') ?></p>
    </div>
    <div class="report-meta">
      <h4>Sales Closing Report</h4>
      <p><b>From:</b> <?= e($from) ?></p>
      <p><b>To:</b> <?= e($to) ?></p>
      <p><b>Terminal/Floor:</b> <?= e($terminalLabel) ?></p>
      <p><b>Generated by:</b> <?= e($user['name']) ?> (<?= e($user['role']) ?>)</p>
      <p><b>Generated at:</b> <?= e(date('Y-m-d H:i')) ?></p>
    </div>
  </div>

  <div class="report-grid report-summary-grid">
    <div><span>Invoices</span><b><?= e($summary['invoices']) ?></b></div>
    <div><span>Total Sales</span><b><?= money($summary['total']) ?></b></div>
    <div><span>Total Paid</span><b><?= money($summary['paid']) ?></b></div>
    <div><span>Total Due</span><b><?= money($summary['due']) ?></b></div>
    <div><span>Discount</span><b><?= money($summary['discount']) ?></b></div>
    <div><span>Change / Back</span><b><?= money($summary['change_back']) ?></b></div>
  </div>

  <h5>Terminal / Floor Summary</h5>
  <table class="report-table"><thead><tr><th>Terminal/Floor</th><th class="text-end">Invoices</th><th class="text-end">Total Sales</th><th class="text-end">Paid</th><th class="text-end">Due</th></tr></thead><tbody>
    <?php if(!$terminalSummary): ?><tr><td colspan="5" class="text-center text-muted">No sales found.</td></tr><?php endif; ?>
    <?php foreach($terminalSummary as $name => $r): ?><tr><td><?= e($name) ?></td><td class="text-end"><?= e($r['invoices']) ?></td><td class="text-end"><?= money($r['total']) ?></td><td class="text-end"><?= money($r['paid']) ?></td><td class="text-end"><?= money($r['due']) ?></td></tr><?php endforeach; ?>
  </tbody></table>

  <h5>Payment Method Summary</h5>
  <table class="report-table compact"><thead><tr><th>Payment Method</th><th class="text-end">Invoices</th><th class="text-end">Sales Amount</th></tr></thead><tbody>
    <?php if(!$paymentSummary): ?><tr><td colspan="3" class="text-center text-muted">No payment data.</td></tr><?php endif; ?>
    <?php foreach($paymentSummary as $name => $r): ?><tr><td><?= e(ucfirst($name)) ?></td><td class="text-end"><?= e($r['invoices']) ?></td><td class="text-end"><?= money($r['amount']) ?></td></tr><?php endforeach; ?>
  </tbody></table>

  <h5>Product-wise Sold Items</h5>
  <table class="report-table"><thead><tr><th>Product</th><th>Category</th><th class="text-end">Qty Sold</th><th class="text-end">Total Sales</th></tr></thead><tbody>
    <?php if(!$productSummary): ?><tr><td colspan="4" class="text-center text-muted">No item data.</td></tr><?php endif; ?>
    <?php foreach($productSummary as $r): ?><tr><td><?= e($r['product_name']) ?></td><td><?= e($r['category']) ?></td><td class="text-end"><?= e(rtrim(rtrim(number_format((float)$r['qty'],2,'.',''),'0'),'.')) ?></td><td class="text-end"><?= money($r['total']) ?></td></tr><?php endforeach; ?>
  </tbody></table>

  <h5>Invoice Details</h5>
  <table class="report-table"><thead><tr><th>Date/Time</th><th>Invoice</th><th>Terminal</th><th>Cashier</th><th>Customer</th><th class="text-end">Total</th><th class="text-end">Paid</th><th class="text-end">Due</th><th>Method</th></tr></thead><tbody>
    <?php if(!$sales): ?><tr><td colspan="9" class="text-center text-muted">No invoice found.</td></tr><?php endif; ?>
    <?php foreach($sales as $s): ?><tr><td><?= e($s['created_at']) ?></td><td><?= e($s['invoice_no']) ?></td><td><?= e((($s['outlet_name'] ?? '') ? $s['outlet_name'].' → ' : '').($s['terminal_name'] ?: 'N/A')) ?></td><td><?= e($s['cashier']) ?></td><td><?= e($s['customer'] ?: 'Walk-in') ?></td><td class="text-end"><?= money($s['total']) ?></td><td class="text-end"><?= money(sale_actual_paid_amount($s)) ?></td><td class="text-end"><?= money(max(0, (float)$s['total'] - sale_actual_paid_amount($s))) ?></td><td><?= e($s['payment_method']) ?></td></tr><?php endforeach; ?>
  </tbody></table>

  <div class="report-signatures">
    <div><span>Cashier Signature</span></div>
    <div><span>Manager / Owner Signature</span></div>
  </div>
</div>
<?php html_footer(); ?>
