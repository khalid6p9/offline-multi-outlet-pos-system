<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager']);
verify_csrf();
$cid = (int)$user['company_id'];
$stmt = db()->prepare('SELECT c.*, p.name AS plan_name, p.monthly_price, p.yearly_price, p.product_limit, p.terminal_limit, p.user_limit, p.branch_limit, p.features FROM companies c LEFT JOIN plans p ON p.id=c.plan_id WHERE c.id=? LIMIT 1');
$stmt->execute([$cid]);
$company = $stmt->fetch();
$currentCycle = ($company['subscription_billing_cycle'] ?? 'monthly') === 'yearly' ? 'yearly' : 'monthly';
$plans = active_subscription_plans($cid);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!in_array($user['role'], ['owner','manager'], true)) throw new Exception('Only owner/manager can request subscription change.');
        $planId = (int)($_POST['plan_id'] ?? 0);
        $cycle = ($_POST['billing_cycle'] ?? 'monthly') === 'yearly' ? 'yearly' : 'monthly';
        $stmt = db()->prepare('SELECT * FROM plans WHERE id=? AND status="active" LIMIT 1');
        $stmt->execute([$planId]);
        $plan = $stmt->fetch();
        if (!$plan) throw new Exception('Selected package is not active.');
        if ((int)($company['plan_id'] ?? 0) === $planId && $cycle === $currentCycle) {
            throw new Exception('You are already using this package and billing cycle.');
        }
        $price = effective_plan_price($planId, $cid, $cycle);
        $stmt = db()->prepare('INSERT INTO subscription_requests (company_id,user_id,current_plan_id,requested_plan_id,billing_cycle,requested_price,status,note) VALUES (?,?,?,?,?,?,"pending",?)');
        $stmt->execute([$cid, (int)$user['id'], (int)($company['plan_id'] ?? 0) ?: null, $planId, $cycle, $price, trim($_POST['note'] ?? '')]);
        log_client_change($cid, (int)$user['id'], (int)$user['id'], 'subscription_request', ($company['plan_name'] ?? 'No package') . ' / ' . $currentCycle, $plan['name'].' / '.$cycle.' / '.money($price), 'Owner requested subscription change');
        flash('success', 'Subscription request sent to Super Admin.');
    } catch (Throwable $e) { flash('error', $e->getMessage()); }
    redirect('subscription.php');
}
$stmt = db()->prepare('SELECT sr.*, p.name AS plan_name FROM subscription_requests sr LEFT JOIN plans p ON p.id=sr.requested_plan_id WHERE sr.company_id=? ORDER BY sr.id DESC LIMIT 10');
$stmt->execute([$cid]);
$requests = $stmt->fetchAll();
html_header('Subscription');
?>
<div class="mp-page-head mb-4"><div><h1>Subscription</h1><p>Choose monthly or yearly package from active Super Admin plans.</p></div><a class="btn btn-outline-dark" href="account.php"><i class="bi bi-person me-1"></i> Manage Account</a></div>
<div class="subscription-hero mb-4">
  <div><h3><?= e($company['name']) ?></h3><p>Current package: <b><?= e($company['plan_name'] ?: 'No Package') ?></b> · Billing: <b><?= e(ucfirst($currentCycle)) ?></b> · Expiry: <?= e($company['subscription_expires_at'] ?: 'No expiry') ?></p></div>
  <div class="sub-toggle" role="group"><button type="button" class="active" data-cycle="monthly">Monthly</button><button type="button" data-cycle="yearly">Yearly</button></div>
</div>
<div class="subscription-grid mb-4">
<?php foreach($plans as $idx=>$p):
    $isCurrentPlan=(int)($company['plan_id'] ?? 0)===(int)$p['id'];
    $month=(float)($p['effective_monthly_price'] ?? $p['monthly_price']);
    $year=(float)($p['effective_yearly_price'] ?? ($p['yearly_price'] ?: ((float)$month*10)));
    $hasCustom=((float)($p['custom_monthly_price'] ?? 0)>0 || (float)($p['custom_yearly_price'] ?? 0)>0);
    $features = plan_feature_items((string)$p['features'], (int)$p['product_limit'], (int)$p['terminal_limit']);
    $cardCurrentInitial = $isCurrentPlan && $currentCycle === 'monthly';
?>
  <div class="sub-card <?= $cardCurrentInitial?'current':'' ?>" data-plan-id="<?= e($p['id']) ?>" data-is-current-plan="<?= $isCurrentPlan?'1':'0' ?>" data-current-cycle="<?= e($currentCycle) ?>">
    <div class="sub-card-top"><h4><?= e($p['name']) ?> plan</h4><span class="current-badge <?= $cardCurrentInitial?'':'d-none' ?>">Current</span><?php if($hasCustom): ?><span class="ms-1 text-bg-warning">Custom Price</span><?php endif; ?></div>
    <p class="text-muted small"><?= $idx===0?'Best for small shops.':($idx===1?'Best for growing businesses.':'Best for large multi-floor stores.') ?></p>
    <div class="sub-price"><b class="price-monthly"><?= money($month) ?></b><b class="price-yearly d-none"><?= money($year) ?></b><small class="price-monthly"> / month</small><small class="price-yearly d-none"> / year</small></div>
    <ul class="sub-features">
      <li><i class="bi bi-check-circle-fill"></i> <?= e(number_format((int)$p['product_limit'])) ?> Products</li>
      <li><i class="bi bi-check-circle-fill"></i> <?= e($p['terminal_limit']) ?> Floor/Counter<?= (int)$p['terminal_limit']>1?'s':'' ?></li>
      <li><i class="bi bi-check-circle-fill"></i> <?= e($p['branch_limit'] ?? 1) ?> Outlet<?= (int)($p['branch_limit'] ?? 1)>1?'s':'' ?></li>
      <li><i class="bi bi-check-circle-fill"></i> <?= e($p['user_limit']) ?> User quota</li>
      <?php foreach(array_slice($features,0,3) as $f): ?><li><i class="bi bi-check-circle-fill"></i> <?= e($f) ?></li><?php endforeach; ?>
    </ul>
    <form method="post" class="sub-request-form"><?= csrf_field() ?><input type="hidden" name="plan_id" value="<?= e($p['id']) ?>"><input type="hidden" name="billing_cycle" value="monthly"><input type="hidden" name="note" value="Requested from subscription page"><button class="btn btn-dark w-100" <?= $cardCurrentInitial?'disabled':'' ?>><?= $cardCurrentInitial?'Current Plan':'Request This Plan' ?></button></form>
  </div>
<?php endforeach; ?>
</div>
<div class="card"><div class="card-body p-4"><h4>Recent Requests</h4><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Date</th><th>Requested Plan</th><th>Cycle</th><th>Price</th><th>Status</th></tr></thead><tbody><?php foreach($requests as $r): ?><tr><td><?= e($r['created_at']) ?></td><td><?= e($r['plan_name']) ?></td><td><?= e($r['billing_cycle']) ?></td><td><?= money($r['requested_price']) ?></td><td><span class="badge text-bg-<?= $r['status']==='pending'?'warning':($r['status']==='approved'?'success':'danger') ?>"><?= e($r['status']) ?></span></td></tr><?php endforeach; if(!$requests): ?><tr><td colspan="5" class="text-center text-muted py-4">No subscription request yet.</td></tr><?php endif; ?></tbody></table></div></div></div>
<script>
function setBillingCycle(c){
  document.querySelectorAll('.sub-toggle button').forEach(b=>b.classList.toggle('active', b.dataset.cycle===c));
  document.querySelectorAll('.price-monthly').forEach(e=>e.classList.toggle('d-none',c!=='monthly'));
  document.querySelectorAll('.price-yearly').forEach(e=>e.classList.toggle('d-none',c!=='yearly'));
  document.querySelectorAll('.sub-request-form input[name="billing_cycle"]').forEach(i=>i.value=c);
  document.querySelectorAll('.sub-card').forEach(card=>{
    const isCurrent = card.dataset.isCurrentPlan === '1' && card.dataset.currentCycle === c;
    card.classList.toggle('current', isCurrent);
    const badge = card.querySelector('.current-badge');
    if (badge) badge.classList.toggle('d-none', !isCurrent);
    const btn = card.querySelector('.sub-request-form button');
    if (btn) { btn.disabled = isCurrent; btn.textContent = isCurrent ? 'Current Plan' : 'Request This Plan'; }
  });
}
document.querySelectorAll('.sub-toggle button').forEach(btn=>btn.addEventListener('click',()=>setBillingCycle(btn.dataset.cycle)));
setBillingCycle('<?= e($currentCycle) ?>');
</script>
<?php html_footer(); ?>
