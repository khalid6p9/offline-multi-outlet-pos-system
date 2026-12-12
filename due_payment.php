<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager','cashier']);
require_active_subscription();
verify_csrf();
$cid = (int)company_id();
ensure_default_terminal($cid);
if (!table_exists('due_payments')) exit_with_layout('Receive Due Payment','<div class="alert alert-warning">Due payment system not ready. Please run <b>update_database.php</b> first.</div>');

$role=(string)($user['role']??'cashier');
$isCompanyWide=in_array($role,['owner','manager'],true);
$outlets=active_outlets($cid,$user);
$requestedOutletId=(int)($_GET['outlet_id']??$_POST['outlet_id']??0);
$selectedOutletId=0;
if($isCompanyWide){if($requestedOutletId>0&&user_can_access_outlet($user,$requestedOutletId))$selectedOutletId=$requestedOutletId;}
else{$selectedOutletId=resolve_user_outlet_id($user,$requestedOutletId?:null);}
$terminals=active_terminals($cid,$selectedOutletId?:null,$user);
$accessibleIds=user_accessible_terminal_ids($user,$selectedOutletId?:null);
$terminalId=(int)($_GET['terminal_id']??$_POST['terminal_id']??0);
if($role==='cashier'&&!empty($user['terminal_id']))$terminalId=(int)$user['terminal_id'];
if($terminalId>0&&!in_array($terminalId,$accessibleIds,true))$terminalId=0;
$scopeIds=$terminalId>0?[$terminalId]:$accessibleIds;
$includeOpening=$isCompanyWide&&$selectedOutletId===0&&$terminalId===0;
$customerId=(int)($_GET['customer_id']??$_POST['customer_id']??0);

function due_scope_customer_totals(int $cid,int $customerId,array $terminalIds,bool $includeOpening):array{
    $ph=$terminalIds?implode(',',array_fill(0,count($terminalIds),'?')):'NULL';
    $opening=$includeOpening?'COALESCE(c.opening_due,0)':'0';
    $sql='SELECT c.*,'.$opening.' opening_due_visible,COALESCE(SUM(s.due),0) sales_due,('.$opening.'+COALESCE(SUM(s.due),0)) total_due,COUNT(s.id) due_invoice_count FROM customers c LEFT JOIN sales s ON s.customer_id=c.id AND s.company_id=c.company_id AND s.due>0 AND s.terminal_id IN ('.$ph.') WHERE c.company_id=? AND c.id=? AND c.status="active" GROUP BY c.id';
    $params=array_merge($terminalIds,[$cid,$customerId]);$stmt=db()->prepare($sql);$stmt->execute($params);return $stmt->fetch()?:[];
}
function due_scope_customer_options(int $cid,array $terminalIds,bool $includeOpening):array{
    $ph=$terminalIds?implode(',',array_fill(0,count($terminalIds),'?')):'NULL';
    $opening=$includeOpening?'COALESCE(c.opening_due,0)':'0';
    $sql='SELECT c.id,c.name,c.phone,'.$opening.' opening_due_visible,COALESCE(SUM(s.due),0) sales_due,('.$opening.'+COALESCE(SUM(s.due),0)) total_due FROM customers c LEFT JOIN sales s ON s.customer_id=c.id AND s.company_id=c.company_id AND s.due>0 AND s.terminal_id IN ('.$ph.') WHERE c.company_id=? AND c.status="active" GROUP BY c.id HAVING total_due>0 ORDER BY total_due DESC,c.name ASC LIMIT 500';
    $params=array_merge($terminalIds,[$cid]);$stmt=db()->prepare($sql);$stmt->execute($params);return $stmt->fetchAll();
}

if($_SERVER['REQUEST_METHOD']==='POST'&&($_POST['action']??'')==='receive_due'){
 try{
  $amount=round((float)($_POST['amount']??0),2);$method=trim((string)($_POST['payment_method']??'cash'))?:'cash';$note=trim((string)($_POST['note']??''));
  if($customerId<=0)throw new Exception('Customer select করুন।');if($amount<=0)throw new Exception('Payment amount 0 এর বেশি হতে হবে।');if(!$scopeIds&&!$includeOpening)throw new Exception('No accessible outlet/counter found.');
  $totals=due_scope_customer_totals($cid,$customerId,$scopeIds,$includeOpening);if(!$totals)throw new Exception('Customer not found.');$totalDue=round((float)$totals['total_due'],2);if($totalDue<=0)throw new Exception('এই scope-এ customer-এর due নেই।');if($amount>$totalDue)throw new Exception('Payment amount total due থেকে বেশি হতে পারবে না। Total due: '.money($totalDue));
  $paymentNo='DUE-'.date('ymdHis').'-'.random_int(100,999);db()->beginTransaction();$remaining=$amount;
  if($includeOpening){$stmt=db()->prepare('SELECT opening_due FROM customers WHERE id=? AND company_id=? FOR UPDATE');$stmt->execute([$customerId,$cid]);$openingDue=round((float)($stmt->fetchColumn()?:0),2);if($openingDue>0&&$remaining>0){$pay=min($openingDue,$remaining);db()->prepare('UPDATE customers SET opening_due=GREATEST(opening_due-?,0),updated_at=NOW() WHERE id=? AND company_id=?')->execute([$pay,$customerId,$cid]);db()->prepare('INSERT INTO due_payments(company_id,customer_id,sale_id,terminal_id,received_by,payment_no,amount,payment_method,note) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$cid,$customerId,null,null,(int)$user['id'],$paymentNo,$pay,$method,trim('Opening due payment. '.$note)]);$remaining=round($remaining-$pay,2);}}
  $ph=$scopeIds?implode(',',array_fill(0,count($scopeIds),'?')):'NULL';$saleSql='SELECT id,due,total,paid,points_discount,terminal_id FROM sales WHERE company_id=? AND customer_id=? AND due>0 AND terminal_id IN ('.$ph.') ORDER BY created_at ASC,id ASC FOR UPDATE';$saleParams=array_merge([$cid,$customerId],$scopeIds);$stmt=db()->prepare($saleSql);$stmt->execute($saleParams);
  foreach($stmt->fetchAll() as $sale){if($remaining<=0)break;$saleDue=round((float)$sale['due'],2);if($saleDue<=0)continue;$pay=min($saleDue,$remaining);$cashPayable=max((float)$sale['total']-(float)($sale['points_discount']??0),0);db()->prepare('UPDATE sales SET paid=LEAST(paid+?,?),due=GREATEST(due-?,0) WHERE id=? AND company_id=?')->execute([$pay,$cashPayable,$pay,(int)$sale['id'],$cid]);db()->prepare('INSERT INTO due_payments(company_id,customer_id,sale_id,terminal_id,received_by,payment_no,amount,payment_method,note) VALUES(?,?,?,?,?,?,?,?,?)')->execute([$cid,$customerId,(int)$sale['id'],(int)$sale['terminal_id'],(int)$user['id'],$paymentNo,$pay,$method,$note]);$remaining=round($remaining-$pay,2);}
  if($remaining>0.009)throw new Exception('Could not allocate full due payment. Please refresh and try again.');db()->commit();flash('success','Due payment received successfully. Receipt ready.');redirect('due_payment_print.php?no='.urlencode($paymentNo));
 }catch(Throwable $e){if(db()->inTransaction())db()->rollBack();flash('error',$e->getMessage());redirect('due_payment.php?customer_id='.$customerId.'&outlet_id='.$selectedOutletId.'&terminal_id='.$terminalId);}
}

$customer=$customerId>0?due_scope_customer_totals($cid,$customerId,$scopeIds,$includeOpening):[];
$options=due_scope_customer_options($cid,$scopeIds,$includeOpening);
$ph=$scopeIds?implode(',',array_fill(0,count($scopeIds),'?')):'NULL';
$recentWhere='dp.company_id=? AND dp.terminal_id IN ('.$ph.')';$recentParams=array_merge([$cid],$scopeIds);
if($includeOpening)$recentWhere='dp.company_id=? AND (dp.terminal_id IS NULL OR dp.terminal_id IN ('.$ph.'))';
$stmt=db()->prepare('SELECT dp.payment_no,SUM(dp.amount) amount,MAX(dp.created_at) created_at,c.name customer_name,c.phone customer_phone,u.name received_by_name FROM due_payments dp LEFT JOIN customers c ON c.id=dp.customer_id LEFT JOIN users u ON u.id=dp.received_by WHERE '.$recentWhere.' GROUP BY dp.payment_no,c.name,c.phone,u.name ORDER BY MAX(dp.created_at) DESC LIMIT 10');$stmt->execute($recentParams);$recentPayments=$stmt->fetchAll();
$selectedOutletName=$selectedOutletId?'Selected outlet':'All outlets';foreach($outlets as $o)if((int)$o['id']===$selectedOutletId)$selectedOutletName=$o['name'];$selectedTerminalName=$terminalId?'Selected counter':'All accessible counters';foreach($terminals as $t)if((int)$t['id']===$terminalId)$selectedTerminalName=$t['name'];
html_header('Receive Due Payment');
?>
<div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3"><div><h3 class="mb-1">Receive Due Payment</h3><div class="text-muted">Outlet/counter scope অনুযায়ী customer due collect ও receipt print করুন।</div></div><div class="d-flex gap-2"><a href="due.php?outlet_id=<?= e($selectedOutletId) ?>&terminal_id=<?= e($terminalId) ?>" class="btn btn-outline-dark"><i class="bi bi-receipt-cutoff me-1"></i>Due List</a><a href="customers.php" class="btn btn-outline-primary"><i class="bi bi-people me-1"></i>Customers</a></div></div>
<div class="outlet-scope-banner"><div><b><i class="bi bi-shop me-1"></i><?= e($selectedOutletName) ?></b><small><?= e($selectedTerminalName) ?><?= $includeOpening?' · Opening due included':'' ?></small></div><span class="outlet-badge"><i class="bi bi-shield-check"></i><?= e(ucwords(str_replace('_',' ',$role))) ?> access</span></div>
<div class="row g-3"><div class="col-lg-5"><div class="card"><div class="card-body"><h4 class="mb-3">Payment Entry</h4>
<form method="get" class="mb-3">
<?php if($isCompanyWide): ?><div class="mb-2"><label class="form-label">Outlet Scope</label><select class="form-select" name="outlet_id" onchange="this.form.terminal_id.value='';this.form.customer_id.value='';this.form.submit()"><option value="">All outlets + company opening due</option><?php foreach($outlets as $o): ?><option value="<?= e($o['id']) ?>" <?= $selectedOutletId===(int)$o['id']?'selected':'' ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></div><?php else: ?><input type="hidden" name="outlet_id" value="<?= e($selectedOutletId) ?>"><?php endif; ?>
<div class="mb-2"><label class="form-label">Floor / Counter Scope</label><?php if($role==='cashier'): ?><input type="hidden" name="terminal_id" value="<?= e($terminalId) ?>"><div class="form-control bg-light"><?= e($selectedTerminalName) ?></div><?php else: ?><select class="form-select" name="terminal_id" onchange="this.form.customer_id.value='';this.form.submit()"><option value="">All accessible counters</option><?php foreach($terminals as $t): ?><option value="<?= e($t['id']) ?>" <?= $terminalId===(int)$t['id']?'selected':'' ?>><?= e(($t['outlet_name']?:'Main Outlet').' → '.$t['name']) ?></option><?php endforeach; ?></select><?php endif; ?></div>
<label class="form-label">Customer</label><select class="form-select" name="customer_id" onchange="this.form.submit()"><option value="">Select due customer</option><?php foreach($options as $o): ?><option value="<?= e($o['id']) ?>" <?= $customerId===(int)$o['id']?'selected':'' ?>><?= e($o['name']) ?><?= $o['phone']?' - '.e($o['phone']):'' ?> (<?= money($o['total_due']) ?>)</option><?php endforeach; ?></select></form>
<?php if($customer): ?><div class="mini-stat mb-3"><div>Selected Customer</div><b><?= e($customer['name']) ?></b><br><small class="text-muted"><?= e($customer['phone']) ?></small></div><div class="row g-2 mb-3"><div class="col-4"><div class="mini-stat"><div>Total Due</div><b class="text-danger"><?= money($customer['total_due']) ?></b></div></div><div class="col-4"><div class="mini-stat"><div>Sales Due</div><b><?= money($customer['sales_due']) ?></b></div></div><div class="col-4"><div class="mini-stat"><div>Opening Due</div><b><?= money($customer['opening_due_visible']) ?></b></div></div></div>
<form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="receive_due"><input type="hidden" name="customer_id" value="<?= e($customerId) ?>"><input type="hidden" name="outlet_id" value="<?= e($selectedOutletId) ?>"><input type="hidden" name="terminal_id" value="<?= e($terminalId) ?>"><div class="mb-2"><label class="form-label">Payment Amount *</label><input class="form-control" type="number" step="0.01" min="0.01" max="<?= e($customer['total_due']) ?>" name="amount" placeholder="Due payment amount" required></div><div class="mb-2"><label class="form-label">Payment Method</label><select class="form-select" name="payment_method"><option value="cash">Cash</option><option value="bkash">bKash</option><option value="nagad">Nagad</option><option value="card">Card</option><option value="bank">Bank</option><option value="other">Other</option></select></div><div class="mb-3"><label class="form-label">Note</label><textarea class="form-control" name="note" placeholder="Optional note"></textarea></div><button class="btn btn-primary w-100"><i class="bi bi-cash-coin me-1"></i>Receive Due Payment</button></form>
<?php else: ?><div class="alert alert-info mb-0">এই outlet/counter scope-এ due আছে এমন customer select করুন।</div><?php endif; ?>
</div></div></div>
<div class="col-lg-7"><div class="card"><div class="card-body"><h4 class="mb-3">Recent Due Payments</h4><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Date</th><th>Receipt</th><th>Customer</th><th>Received By</th><th>Amount</th><th></th></tr></thead><tbody><?php foreach($recentPayments as $p): ?><tr><td><?= e($p['created_at']) ?></td><td><b><?= e($p['payment_no']) ?></b></td><td><?= e($p['customer_name']) ?><br><small class="text-muted"><?= e($p['customer_phone']) ?></small></td><td><?= e($p['received_by_name']?:'-') ?></td><td><b><?= money($p['amount']) ?></b></td><td><a class="btn btn-sm btn-outline-dark" href="due_payment_print.php?no=<?= urlencode($p['payment_no']) ?>">Print</a></td></tr><?php endforeach; ?><?php if(!$recentPayments): ?><tr><td colspan="6" class="text-center text-muted py-4">No due payment received in this scope.</td></tr><?php endif; ?></tbody></table></div></div></div></div></div>
<?php html_footer(); ?>
