<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager','cashier']);
require_active_subscription();
$cid = company_id();
ensure_default_terminal($cid);
$from = $_GET['from'] ?? date('Y-m-01');
$to = $_GET['to'] ?? date('Y-m-d');
$userTerminal = terminal_for_user($user);
$outlets=active_outlets($cid,$user);$requestedOutletId=(int)($_GET['outlet_id']??0);$selectedOutletId=0;
if(in_array(($user['role']??''),['outlet_manager','cashier'],true))$selectedOutletId=resolve_user_outlet_id($user,$requestedOutletId);
elseif($requestedOutletId&&user_can_access_outlet($user,$requestedOutletId))$selectedOutletId=$requestedOutletId;
$terminalId = $_GET['terminal_id'] ?? '';
$visibleTerminalIds=user_accessible_terminal_ids($user,$selectedOutletId?:null);
if($terminalId!==''&&!in_array((int)$terminalId,$visibleTerminalIds,true))$terminalId='';
$scopeIds=$terminalId!==''?[(int)$terminalId]:$visibleTerminalIds;
$where = 's.company_id=? AND DATE(s.created_at) BETWEEN ? AND ?';
$params = [$cid,$from,$to];
if($scopeIds){$where.=' AND s.terminal_id IN ('.implode(',',array_fill(0,count($scopeIds),'?')).')';$params=array_merge($params,$scopeIds);}else{$where.=' AND 1=0';}
$stmt = db()->prepare('SELECT s.*, c.name customer, u.name cashier, t.name terminal_name,o.name outlet_name FROM sales s LEFT JOIN customers c ON c.id=s.customer_id LEFT JOIN users u ON u.id=s.user_id LEFT JOIN terminals t ON t.id=s.terminal_id LEFT JOIN outlets o ON o.id=t.outlet_id WHERE ' . $where . ' ORDER BY s.id DESC LIMIT 500');
$stmt->execute($params); $rows = $stmt->fetchAll();
$terminals = active_terminals($cid,$selectedOutletId?:null,$user);
$canDeleteInvoice = ($user['role'] === 'owner');
html_header('Sales');
?>
<div class="card"><div class="card-body">
  <div class="d-flex justify-content-between flex-wrap gap-2 mb-3">
    <div>
      <h4 class="mb-0">Sales</h4>
      <small class="text-muted">Terminal/floor অনুযায়ী sale history. ভুল bill হলে শুধু Shop Owner invoice delete করতে পারবে।</small>
    </div>
    <form class="d-flex gap-2 flex-wrap">
      <input class="form-control" type="date" name="from" value="<?= e($from) ?>">
      <input class="form-control" type="date" name="to" value="<?= e($to) ?>">
      <?php if(in_array($user['role'],['owner','manager'],true) && count($outlets)>1): ?><select class="form-select" name="outlet_id" style="max-width:210px"><option value="">All outlets</option><?php foreach($outlets as $o): ?><option value="<?= e($o['id']) ?>" <?= $selectedOutletId===(int)$o['id']?'selected':'' ?>><?= e($o['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
      <?php if(!$userTerminal): ?>
        <select class="form-select" name="terminal_id" style="max-width:250px">
          <option value="">All terminals</option>
          <?php foreach($terminals as $t): ?><option value="<?= e($t['id']) ?>" <?= (string)$terminalId===(string)$t['id']?'selected':'' ?>><?= e(($t['outlet_name'] ? $t['outlet_name'].' → ' : '').$t['name']) ?></option><?php endforeach; ?>
        </select>
      <?php else: ?>
        <span class="badge text-bg-dark align-self-center">Terminal: <?= e($userTerminal['name']) ?></span>
      <?php endif; ?>
      <button class="btn btn-dark">Filter</button>
      <?php
        $reportParams = ['from'=>$from,'to'=>$to]; if($selectedOutletId) $reportParams['outlet_id']=$selectedOutletId;
        if($terminalId !== '') $reportParams['terminal_id'] = $terminalId;
        $todayParams = ['from'=>date('Y-m-d'),'to'=>date('Y-m-d')]; if($selectedOutletId) $todayParams['outlet_id']=$selectedOutletId;
        if($terminalId !== '') $todayParams['terminal_id'] = $terminalId;
      ?>
      <a class="btn btn-outline-primary" href="sales_report_print.php?<?= e(http_build_query($reportParams)) ?>" target="_blank"><i class="bi bi-printer"></i> Print/Download Report</a>
      <a class="btn btn-outline-secondary" href="sales.php?<?= e(http_build_query($todayParams)) ?>"><i class="bi bi-calendar-day"></i> Today</a>
    </form>
  </div>
  <div class="alert alert-info py-2 small"><b>Closing report:</b> Shop closing-এর সময় current filter অনুযায়ী <b>Print/Download Report</b> চাপলে floor/terminal sales summary, invoice list এবং product-wise details প্রিন্ট/CSV download করা যাবে। Cashier শুধু নিজের assigned terminal/floor report দেখতে পারবে; Shop Owner all terminal বা selected terminal report নিতে পারবে।</div>
  <?php if($canDeleteInvoice): ?>
    <div class="alert alert-warning py-2 small"><b>Owner permission:</b> Delete bill করলে product stock ফেরত যাবে, customer due/lifetime purchase/points adjust হবে, এবং invoice active sales/report থেকে remove হবে।</div>
  <?php endif; ?>
  <div class="table-responsive"><table class="table table-hover align-middle">
    <thead><tr><th>Date</th><th>Invoice</th><th>Terminal</th><th>Customer</th><th>Cashier</th><th>Total</th><th>Paid</th><th>Due</th><th class="text-end">Action</th></tr></thead>
    <tbody>
      <?php if(!$rows): ?><tr><td colspan="9" class="text-center text-muted py-4">No sales found.</td></tr><?php endif; ?>
      <?php foreach($rows as $r): ?>
        <tr>
          <td><?= e($r['created_at']) ?></td>
          <td><b><?= e($r['invoice_no']) ?></b></td>
          <td><?= e(($r['outlet_name'] ? $r['outlet_name'].' → ' : '').($r['terminal_name'] ?: 'N/A')) ?></td>
          <td><?= e($r['customer'] ?: 'Walk-in') ?></td>
          <td><?= e($r['cashier']) ?></td>
          <td><?= money($r['total']) ?></td>
          <td><?= money(sale_actual_paid_amount($r)) ?></td>
          <td><?= money($r['due']) ?></td>
          <td class="text-end">
            <a class="btn btn-sm btn-outline-dark" href="sale_print.php?id=<?= e($r['id']) ?>">Print</a>
            <?php if($canDeleteInvoice): ?>
              <form method="post" action="sale_delete.php" class="d-inline" onsubmit="return confirm('এই bill delete করবেন? Stock/customer due/points rollback হবে।');">
                <?= csrf_field() ?>
                <input type="hidden" name="sale_id" value="<?= e($r['id']) ?>">
                <input type="hidden" name="back" value="sales.php?from=<?= e($from) ?>&to=<?= e($to) ?>&terminal_id=<?= e($terminalId) ?>&outlet_id=<?= e($selectedOutletId) ?>">
                <input type="hidden" name="reason" value="Deleted from Sales page by owner">
                <button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash"></i> Delete</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table></div>
</div></div>
<?php html_footer(); ?>
