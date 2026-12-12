<?php
require_once __DIR__ . '/app/bootstrap.php';
require_role(['super_admin']);
verify_csrf();
ensure_default_plans();
$edit = null;
if (isset($_GET['edit'])) {
    $stmt = db()->prepare('SELECT * FROM plans WHERE id=?');
    $stmt->execute([(int)$_GET['edit']]);
    $edit = $stmt->fetch();
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        $action = $_POST['action'] ?? 'save';
        if ($action === 'delete') {
            $stmt = db()->prepare('UPDATE plans SET status="inactive" WHERE id=?');
            $stmt->execute([(int)$_POST['id']]);
            flash('success','Package deactivated.');
            redirect('plans.php');
        }
        $name = trim($_POST['name'] ?? '');
        if (!$name) throw new Exception('Package name required.');
        $price = (float)($_POST['monthly_price'] ?? 0);
        $yearlyPrice = (float)($_POST['yearly_price'] ?? 0);
        if ($yearlyPrice <= 0 && $price > 0) $yearlyPrice = $price * 10;
        $productLimit = max(1, (int)($_POST['product_limit'] ?? 1));
        $terminalLimit = max(1, (int)($_POST['terminal_limit'] ?? 1));
        $branchLimit = max(1, (int)($_POST['branch_limit'] ?? 1));
        $userLimit = $terminalLimit + 1;
        $features = trim($_POST['features'] ?? '');
        $status = $_POST['status'] ?? 'active';
        if (!in_array($status, ['active','inactive'], true)) $status='active';
        if (!empty($_POST['id'])) {
            $stmt = db()->prepare('UPDATE plans SET name=?, monthly_price=?, yearly_price=?, product_limit=?, terminal_limit=?, user_limit=?, branch_limit=?, features=?, status=? WHERE id=?');
            $stmt->execute([$name,$price,$yearlyPrice,$productLimit,$terminalLimit,$userLimit,$branchLimit,$features,$status,(int)$_POST['id']]);
            flash('success','Package updated.');
        } else {
            $stmt = db()->prepare('INSERT INTO plans (name,monthly_price,yearly_price,product_limit,terminal_limit,user_limit,branch_limit,features,status) VALUES (?,?,?,?,?,?,?,?,?)');
            $stmt->execute([$name,$price,$yearlyPrice,$productLimit,$terminalLimit,$userLimit,$branchLimit,$features,$status]);
            flash('success','Package added.');
        }
    } catch(Throwable $e) { flash('error',$e->getMessage()); }
    redirect('plans.php');
}
$plans = db()->query('SELECT * FROM plans ORDER BY status ASC, monthly_price ASC, id ASC')->fetchAll();
html_header('Plans');
?>
<div class="row g-4">
  <div class="col-lg-4"><div class="card"><div class="card-body">
    <h4><?= $edit ? 'Edit Package Plan' : 'Add Package Plan' ?></h4>
    <p class="text-muted small">এই package limit পরে client অনুযায়ী override করা যাবে।</p>
    <form method="post" class="row g-3"><?= csrf_field() ?>
      <input type="hidden" name="id" value="<?= e($edit['id'] ?? '') ?>">
      <div class="col-12"><label class="form-label">Package Name</label><input class="form-control" name="name" value="<?= e($edit['name'] ?? '') ?>" placeholder="Basic / Premium / Professional" required></div>
      <div class="col-md-6"><label class="form-label">Monthly Price</label><input class="form-control" type="number" name="monthly_price" value="<?= e($edit['monthly_price'] ?? 999) ?>"></div>
      <div class="col-md-6"><label class="form-label">Yearly Price</label><input class="form-control" type="number" name="yearly_price" value="<?= e($edit['yearly_price'] ?? (($edit['monthly_price'] ?? 999) * 10)) ?>"></div>
      <div class="col-md-6"><label class="form-label">Product Limit</label><input class="form-control" type="number" name="product_limit" value="<?= e($edit['product_limit'] ?? 5000) ?>"></div>
      <div class="col-md-6"><label class="form-label">Terminal Limit</label><input class="form-control" type="number" name="terminal_limit" value="<?= e($edit['terminal_limit'] ?? 1) ?>"></div>
      <div class="col-md-6"><label class="form-label">Outlet / Branch Limit</label><input class="form-control" type="number" name="branch_limit" value="<?= e($edit['branch_limit'] ?? 1) ?>"></div>
      <div class="col-md-6"><label class="form-label">Status</label><select class="form-select" name="status"><option value="active" <?= ($edit['status'] ?? 'active')==='active'?'selected':'' ?>>active</option><option value="inactive" <?= ($edit['status'] ?? '')==='inactive'?'selected':'' ?>>inactive</option></select></div>
      <div class="col-12"><label class="form-label">Features</label><textarea class="form-control" name="features" rows="4"><?= e($edit['features'] ?? '') ?></textarea></div>
      <div class="col-12"><button class="btn btn-dark w-100"><?= $edit ? 'Update Package' : 'Add Package' ?></button><?php if($edit): ?><a href="plans.php" class="btn btn-link w-100">Cancel edit</a><?php endif; ?></div>
    </form>
  </div></div></div>
  <div class="col-lg-8"><div class="card"><div class="card-body">
    <h4>Package Plans</h4>
    <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Name</th><th>Price</th><th>Limits</th><th>Features</th><th>Status</th><th></th></tr></thead><tbody>
      <?php foreach($plans as $p): ?>
        <tr>
          <td><b><?= e($p['name']) ?></b></td>
          <td><?= money($p['monthly_price']) ?>/month<br><small class="text-muted"><?= money($p['yearly_price'] ?? ((float)$p['monthly_price']*10)) ?>/year</small></td>
          <td><?= e(number_format((int)$p['product_limit'])) ?> products<br><?= e($p['terminal_limit']) ?> floors/counters · <?= e($p['branch_limit']) ?> outlet<?= (int)$p['branch_limit']>1?'s':'' ?></td>
          <td><small><?= nl2br(e($p['features'])) ?></small></td>
          <td><span class="badge text-bg-<?= $p['status']==='active'?'success':'secondary' ?>"><?= e($p['status']) ?></span></td>
          <td class="text-end"><a class="btn btn-sm btn-outline-dark" href="plans.php?edit=<?= e($p['id']) ?>">Edit</a><form method="post" class="d-inline" onsubmit="return confirm('Deactivate this package?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($p['id']) ?>"><button class="btn btn-sm btn-outline-danger">Disable</button></form></td>
        </tr>
      <?php endforeach; ?>
    </tbody></table></div>
  </div></div></div>
</div>
<?php html_footer(); ?>
