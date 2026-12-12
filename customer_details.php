<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager','cashier']);
require_active_subscription();
verify_csrf();
$cid = company_id();
if (company_points_enabled((int)$cid)) maybe_reset_points($cid);
$pointSystemEnabled = company_points_enabled((int)$cid);
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
if ($id <= 0) exit_with_layout('Customer Details', '<div class="alert alert-danger">Invalid customer.</div>');

$role=(string)($user['role']??'cashier');
$isCompanyWide=in_array($role,['owner','manager'],true);
$scopeTerminalIds=user_accessible_terminal_ids($user);
$scopeSql=$scopeTerminalIds?' AND terminal_id IN ('.implode(',',array_fill(0,count($scopeTerminalIds),'?')).')':' AND 1=0';
$scopeParams=$scopeTerminalIds;
$scopeOutletId=$isCompanyWide?0:resolve_user_outlet_id($user);

$stmt = db()->prepare('SELECT * FROM customers WHERE id=? AND company_id=? AND status="active" LIMIT 1');
$stmt->execute([$id, $cid]);
$customer = $stmt->fetch();
if (!$customer) exit_with_layout('Customer Details', '<div class="alert alert-danger">Customer not found.</div>');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (($user['role'] ?? '') !== 'owner') {
            throw new Exception('Only shop owner can reset/delete customer data.');
        }
        $action = $_POST['action'] ?? '';
        if ($action === 'clear_customer_data') {
            db()->beginTransaction();
            // Keep sales/invoices in business reports, but detach them from this customer so reports/stock are not damaged.
            db()->prepare('UPDATE sales SET customer_id=NULL WHERE customer_id=? AND company_id=?')->execute([$id, $cid]);
            if (table_exists('due_payments')) db()->prepare('DELETE FROM due_payments WHERE customer_id=? AND company_id=?')->execute([$id, $cid]);
            db()->prepare('DELETE FROM customer_points WHERE customer_id=? AND company_id=?')->execute([$id, $cid]);
            db()->prepare('UPDATE customers SET opening_due=0, points_balance=0, lifetime_purchase_total=0, updated_at=NOW() WHERE id=? AND company_id=?')->execute([$id, $cid]);
            db()->commit();
            flash('success', 'Customer linked history cleared. Invoices remain in sales reports as walk-in records.');
        } else {
            throw new Exception('Invalid action.');
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('error', $e->getMessage());
    }
    redirect('customer_details.php?id=' . $id);
}

$salesFilter=$isCompanyWide?'':$scopeSql;
$salesParams=array_merge([$id,$cid],$isCompanyWide?[]:$scopeParams);
$stmt = db()->prepare('SELECT COALESCE(SUM(due),0) FROM sales WHERE customer_id=? AND company_id=?'.$salesFilter);
$stmt->execute($salesParams);
$salesDue = (float)$stmt->fetchColumn();
$totalDue = ($isCompanyWide?(float)$customer['opening_due']:0) + $salesDue;

$stmt = db()->prepare('SELECT COUNT(*), COALESCE(SUM(total),0), COALESCE(SUM(paid),0), COALESCE(SUM(due),0), COALESCE(SUM(points_earned),0), MAX(created_at) FROM sales WHERE customer_id=? AND company_id=?'.$salesFilter);
$stmt->execute($salesParams);
$summary = $stmt->fetch(PDO::FETCH_NUM) ?: [0,0,0,0,0,null];
$visibleLifetime=$isCompanyWide?(float)($customer['lifetime_purchase_total']??0):(float)($summary[1]??0);

$stmt = db()->prepare('SELECT s.*, u.name cashier, t.name terminal_name, o.name outlet_name FROM sales s LEFT JOIN users u ON u.id=s.user_id LEFT JOIN terminals t ON t.id=s.terminal_id LEFT JOIN outlets o ON o.id=t.outlet_id WHERE s.customer_id=? AND s.company_id=?'.$salesFilter.' ORDER BY s.id DESC LIMIT 300');
$stmt->execute($salesParams);
$sales = $stmt->fetchAll();

$pointFilter='';$pointParams=[$id,$cid];
if(!$isCompanyWide){$pointFilter=$scopeTerminalIds?' AND s.terminal_id IN ('.implode(',',array_fill(0,count($scopeTerminalIds),'?')).')':' AND 1=0';$pointParams=array_merge($pointParams,$scopeTerminalIds);}
$stmt = db()->prepare('SELECT cp.*, s.invoice_no FROM customer_points cp LEFT JOIN sales s ON s.id=cp.sale_id WHERE cp.customer_id=? AND cp.company_id=?'.$pointFilter.' ORDER BY cp.id DESC LIMIT 100');
$stmt->execute($pointParams);
$points = $stmt->fetchAll();
if (table_exists('due_payments')) {
    $dpFilter='';$dpParams=[$id,$cid];
    if(!$isCompanyWide){$dpFilter=$scopeTerminalIds?' AND dp.terminal_id IN ('.implode(',',array_fill(0,count($scopeTerminalIds),'?')).')':' AND 1=0';$dpParams=array_merge($dpParams,$scopeTerminalIds);}
    $stmt = db()->prepare('SELECT dp.payment_no, SUM(dp.amount) amount, MAX(dp.created_at) created_at, dp.payment_method, u.name received_by_name FROM due_payments dp LEFT JOIN users u ON u.id=dp.received_by WHERE dp.customer_id=? AND dp.company_id=?'.$dpFilter.' GROUP BY dp.payment_no, dp.payment_method, u.name ORDER BY MAX(dp.created_at) DESC LIMIT 100');
    $stmt->execute($dpParams);
    $duePayments = $stmt->fetchAll();
} else { $duePayments = []; }


html_header('Customer Details');
?>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <div>
    <h3 class="mb-1">Customer Details</h3>
    <div class="text-muted">Full customer purchase history, lifetime purchase and due.</div>
  </div>
  <div class="d-flex gap-2 flex-wrap"><a href="due_payment.php?customer_id=<?= e($id) ?>&outlet_id=<?= e($scopeOutletId) ?>" class="btn btn-primary"><i class="bi bi-cash-coin me-1"></i>Receive Due</a><a href="customers.php" class="btn btn-outline-dark">Back to Customers</a></div>
</div>

<div class="row g-3 mb-3">
  <div class="col-lg-3 col-md-6"><div class="card h-100"><div class="card-body"><div class="text-muted small">Customer</div><h5><?= e($customer['name']) ?></h5><div><?= e($customer['phone']) ?></div><small class="text-muted"><?= e($customer['address']) ?></small></div></div></div>
  <div class="col-lg-3 col-md-6"><div class="card h-100"><div class="card-body"><div class="text-muted small">Lifetime Purchase</div><h4><?= money($visibleLifetime) ?></h4><small class="text-muted"><?= $isCompanyWide?'Company lifetime total':'Your outlet/counter sales only' ?></small></div></div></div>
  <div class="col-lg-2 col-md-6"><div class="card h-100"><div class="card-body"><div class="text-muted small">Total Due</div><h4 class="<?= $totalDue > 0 ? 'text-danger' : '' ?>"><?= money($totalDue) ?></h4><small class="text-muted"><?= $isCompanyWide?'Opening + sale due':'Accessible outlet/counter sale due' ?></small></div></div></div>
  <?php if($pointSystemEnabled): ?><div class="col-lg-2 col-md-6"><div class="card h-100"><div class="card-body"><div class="text-muted small">Points</div><h4><?= e(number_format((float)$customer['points_balance'], 0)) ?> pts</h4><small class="text-muted">Current balance</small></div></div></div><?php endif; ?>
  <div class="col-lg-2 col-md-6"><div class="card h-100"><div class="card-body"><div class="text-muted small">Sale Count</div><h4><?= e((int)$summary[0]) ?></h4><small class="text-muted">Last: <?= e($summary[5] ?: 'N/A') ?></small></div></div></div>
</div>

<?php if (($user['role'] ?? '') === 'owner'): ?>
<div class="card border-danger mb-3"><div class="card-body">
  <h5 class="text-danger">Owner Only Controls</h5>
  <p class="text-muted mb-3">Cashier/manager এই action করতে পারবে না। Sales invoices/report নষ্ট না করার জন্য full clear করলে invoice থাকবে, শুধু customer-এর সাথে link clear হবে।</p>
  <form method="post" class="d-inline" onsubmit="return confirm('Clear this customer linked data? Due, points, lifetime purchase and customer-linked sales history will be detached. Invoices remain in sales reports. Continue?')">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= e($id) ?>"><input type="hidden" name="action" value="clear_customer_data">
    <button class="btn btn-danger">Clear Customer Data</button>
  </form>
</div></div>
<?php endif; ?>

<div class="row g-3">
  <div class="col-lg-8">
    <div class="card"><div class="card-body">
      <h4 class="mb-3">Shopping / Invoice History</h4>
      <div class="table-responsive"><table class="table table-hover align-middle">
        <thead><tr><th>Date</th><th>Invoice</th><th>Terminal</th><th>Cashier</th><th>Total</th><th>Paid</th><th>Due</th><?php if($pointSystemEnabled): ?><th>Points</th><?php endif; ?><th></th></tr></thead>
        <tbody>
        <?php foreach($sales as $s): ?>
          <tr>
            <td><?= e($s['created_at']) ?></td>
            <td><b><?= e($s['invoice_no']) ?></b></td>
            <td><?= e(($s['outlet_name'] ?: 'Main Outlet').' → '.($s['terminal_name'] ?: 'N/A')) ?></td>
            <td><?= e($s['cashier'] ?: 'N/A') ?></td>
            <td><?= money($s['total']) ?></td>
            <td><?= money($s['paid']) ?></td>
            <td><?= money($s['due']) ?></td>
            <?php if($pointSystemEnabled): ?><td><?= e(number_format((float)$s['points_earned'],0)) ?></td><?php endif; ?>
            <td><a class="btn btn-sm btn-outline-dark" href="sale_print.php?id=<?= e($s['id']) ?>">Invoice</a></td>
          </tr>
        <?php endforeach; ?>
        <?php if(!$sales): ?><tr><td colspan="9" class="text-center text-muted py-4">No shopping history found.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div></div>
    <div class="card mt-3"><div class="card-body">
      <h4 class="mb-3">Due Payment History</h4>
      <div class="table-responsive"><table class="table table-hover align-middle">
        <thead><tr><th>Date</th><th>Receipt</th><th>Method</th><th>Received By</th><th>Amount</th><th></th></tr></thead>
        <tbody>
        <?php foreach($duePayments as $dp): ?>
          <tr><td><?= e($dp['created_at']) ?></td><td><b><?= e($dp['payment_no']) ?></b></td><td><?= e(strtoupper($dp['payment_method'])) ?></td><td><?= e($dp['received_by_name'] ?: '-') ?></td><td><b><?= money($dp['amount']) ?></b></td><td><a class="btn btn-sm btn-outline-dark" href="due_payment_print.php?no=<?= urlencode($dp['payment_no']) ?>">Receipt</a></td></tr>
        <?php endforeach; ?>
        <?php if(!$duePayments): ?><tr><td colspan="6" class="text-center text-muted py-4">No due payment history.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div></div>
  </div>
  <?php if($pointSystemEnabled): ?>
  <div class="col-lg-4">
    <div class="card"><div class="card-body">
      <h4 class="mb-3">Point History</h4>
      <div class="table-responsive"><table class="table table-sm align-middle">
        <thead><tr><th>Date</th><th>Type</th><th>Invoice</th><th>Points</th><th>Balance</th></tr></thead>
        <tbody>
        <?php foreach($points as $pt): ?>
          <tr><td><?= e($pt['created_at']) ?></td><td><?= e($pt['type']) ?></td><td><?= e($pt['invoice_no'] ?: '-') ?></td><td><?= e(number_format((float)$pt['points'],0)) ?></td><td><?= e(number_format((float)$pt['balance_after'],0)) ?></td></tr>
        <?php endforeach; ?>
        <?php if(!$points): ?><tr><td colspan="5" class="text-center text-muted py-4">No point history.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div></div>
  </div>
  <?php endif; ?>
</div>
<?php html_footer(); ?>
