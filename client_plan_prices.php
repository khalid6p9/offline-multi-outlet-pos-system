<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['super_admin']);
verify_csrf();
ensure_default_plans();
if (!table_exists('client_plan_prices')) run_auto_migrations();
$companyId = (int)($_GET['company_id'] ?? $_POST['company_id'] ?? 0);
$stmt = db()->prepare('SELECT * FROM companies WHERE id=? LIMIT 1');
$stmt->execute([$companyId]);
$company = $stmt->fetch();
if (!$company) {
    html_header('Client Custom Prices');
    echo '<div class="alert alert-danger">Client not found.</div><a class="btn btn-dark" href="companies.php">Back to Clients</a>';
    html_footer();
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        db()->beginTransaction();
        $plans = db()->query('SELECT * FROM plans WHERE status="active" ORDER BY monthly_price ASC, id ASC LIMIT 3')->fetchAll();
        foreach ($plans as $p) {
            $pid = (int)$p['id'];
            $enabled = isset($_POST['custom_enabled'][$pid]);
            $monthly = trim((string)($_POST['monthly_price'][$pid] ?? ''));
            $yearly = trim((string)($_POST['yearly_price'][$pid] ?? ''));
            $oldStmt = db()->prepare('SELECT * FROM client_plan_prices WHERE company_id=? AND plan_id=? LIMIT 1');
            $oldStmt->execute([$companyId, $pid]);
            $old = $oldStmt->fetch();
            $oldLabel = $old ? ('Monthly '.money($old['monthly_price']).' / Yearly '.money($old['yearly_price'])) : 'Default price';
            if (!$enabled) {
                if ($old) {
                    db()->prepare('DELETE FROM client_plan_prices WHERE company_id=? AND plan_id=?')->execute([$companyId, $pid]);
                    log_client_change($companyId, null, (int)$user['id'], 'custom_price_'.$p['name'], $oldLabel, 'Default price', 'Super Admin removed client-specific subscription price');
                }
                continue;
            }
            $m = $monthly === '' ? (float)$p['monthly_price'] : max(0, (float)$monthly);
            $y = $yearly === '' ? ($m * 10) : max(0, (float)$yearly);
            if ($m <= 0) throw new Exception('Monthly price must be greater than 0 for '.$p['name']);
            if ($y <= 0) $y = $m * 10;
            if ($old) {
                db()->prepare('UPDATE client_plan_prices SET monthly_price=?, yearly_price=?, updated_at=NOW() WHERE company_id=? AND plan_id=?')->execute([$m, $y, $companyId, $pid]);
            } else {
                db()->prepare('INSERT INTO client_plan_prices (company_id,plan_id,monthly_price,yearly_price,updated_at) VALUES (?,?,?,?,NOW())')->execute([$companyId, $pid, $m, $y]);
            }
            $newLabel = 'Monthly '.money($m).' / Yearly '.money($y);
            log_client_change($companyId, null, (int)$user['id'], 'custom_price_'.$p['name'], $oldLabel, $newLabel, 'Super Admin changed client-specific subscription price');
        }
        db()->commit();
        flash('success','Client custom subscription prices saved.');
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('error',$e->getMessage());
    }
    redirect('client_plan_prices.php?company_id='.$companyId);
}
$plans = active_subscription_plans($companyId);
html_header('Client Custom Prices');
?>
<div class="mp-page-head mb-4">
  <div><h1>Custom Subscription Prices</h1><p>Set subscription prices only for this client. Other clients will keep default plan prices.</p></div>
  <a class="btn btn-outline-dark" href="companies.php"><i class="bi bi-arrow-left me-1"></i> Back to Clients</a>
</div>
<div class="card mb-4"><div class="card-body p-4 d-flex justify-content-between align-items-center flex-wrap gap-3">
  <div><h3 class="mb-1"><?= e($company['name']) ?></h3><p class="text-muted mb-0">Current custom prices will show only on this shop owner's subscription page.</p></div>
  <a class="btn btn-outline-primary" href="client_logs.php?company_id=<?= e($companyId) ?>"><i class="bi bi-clock-history me-1"></i> View Logs</a>
</div></div>
<form method="post"><?= csrf_field() ?><input type="hidden" name="company_id" value="<?= e($companyId) ?>">
  <div class="subscription-grid mb-4">
    <?php foreach($plans as $p): $hasCustom=((float)($p['custom_monthly_price'] ?? 0)>0 || (float)($p['custom_yearly_price'] ?? 0)>0); $month=(float)($p['effective_monthly_price'] ?? $p['monthly_price']); $year=(float)($p['effective_yearly_price'] ?? ($month*10)); ?>
      <div class="sub-card <?= $hasCustom ? 'current' : '' ?>">
        <div class="sub-card-top"><h4><?= e($p['name']) ?> plan</h4><?php if($hasCustom): ?><span>Custom Active</span><?php endif; ?></div>
        <p class="text-muted small mb-3">Default: <?= money($p['monthly_price']) ?>/month · <?= money($p['yearly_price'] ?: ((float)$p['monthly_price']*10)) ?>/year</p>
        <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" id="custom<?= e($p['id']) ?>" name="custom_enabled[<?= e($p['id']) ?>]" <?= $hasCustom?'checked':'' ?>><label class="form-check-label" for="custom<?= e($p['id']) ?>">Enable custom price for this client</label></div>
        <div class="row g-3">
          <div class="col-md-6"><label class="form-label">Monthly Price</label><input class="form-control" type="number" step="0.01" name="monthly_price[<?= e($p['id']) ?>]" value="<?= e($month) ?>"></div>
          <div class="col-md-6"><label class="form-label">Yearly Price</label><input class="form-control" type="number" step="0.01" name="yearly_price[<?= e($p['id']) ?>]" value="<?= e($year) ?>"></div>
        </div>
        <ul class="sub-features mt-3">
          <li><i class="bi bi-check-circle-fill"></i> <?= e(number_format((int)$p['product_limit'])) ?> Products</li>
          <li><i class="bi bi-check-circle-fill"></i> <?= e($p['terminal_limit']) ?> Terminal<?= (int)$p['terminal_limit']>1?'s':'' ?></li>
        </ul>
      </div>
    <?php endforeach; ?>
  </div>
  <div class="card"><div class="card-body p-4 d-flex justify-content-between align-items-center flex-wrap gap-3"><div><h4 class="mb-1">Save client-specific prices</h4><p class="text-muted mb-0">Unchecked plans will use your main default package price.</p></div><button class="btn btn-dark px-4"><i class="bi bi-save me-1"></i> Save Custom Prices</button></div></div>
</form>
<?php html_footer(); ?>
