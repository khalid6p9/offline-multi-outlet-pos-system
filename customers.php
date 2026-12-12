<?php
require_once __DIR__ . '/app/bootstrap.php';
require_role(['owner','manager','outlet_manager','cashier']);
require_active_subscription();
verify_csrf();
$cid = company_id();
$user = current_user();
$isOutletScoped = in_array(($user['role'] ?? ''), ['outlet_manager','cashier'], true);
$scopeTerminalIds = $isOutletScoped ? user_accessible_terminal_ids($user) : [];
$scopePlaceholders = $scopeTerminalIds ? implode(',', array_fill(0,count($scopeTerminalIds),'?')) : '';
if (company_points_enabled((int)$cid)) maybe_reset_points($cid);
$edit = null;
if (isset($_GET['edit'])) {
    $stmt = db()->prepare('SELECT * FROM customers WHERE id=? AND company_id=? AND status="active"');
    $stmt->execute([(int)$_GET['edit'], $cid]);
    $edit = $stmt->fetch();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'save';
    try {
        if ($action === 'delete') {
            if (!in_array(($user['role'] ?? ''), ['owner','manager'], true)) throw new Exception('Only Company Owner/Manager can delete a shared customer profile.');
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('Invalid customer.');
            $stmt = db()->prepare('UPDATE customers SET status="deleted", updated_at=NOW() WHERE id=? AND company_id=?');
            $stmt->execute([$id, $cid]);
            flash('success', 'Customer deleted from active list. Old invoices will stay saved.');
            redirect('customers.php');
        }
        $name = trim($_POST['name'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $openingDue = ($_POST['opening_due'] ?? '') === '' ? 0 : max(0, (float)($_POST['opening_due'] ?? 0));
        if (!$name) throw new Exception('Customer name required.');
        if (!empty($_POST['id'])) {
            if (($user['role'] ?? '') === 'cashier') throw new Exception('Cashier cannot edit a shared customer profile.');
            if ($isOutletScoped) {
                $stmtOld=db()->prepare('SELECT opening_due FROM customers WHERE id=? AND company_id=?');$stmtOld->execute([(int)$_POST['id'],$cid]);
                $openingDue=(float)($stmtOld->fetchColumn() ?: 0);
            }
            $stmt = db()->prepare('UPDATE customers SET name=?, phone=?, address=?, opening_due=?, updated_at=NOW() WHERE id=? AND company_id=? AND status="active"');
            $stmt->execute([$name, $phone, $address, $openingDue, (int)$_POST['id'], $cid]);
            flash('success', 'Customer updated.');
        } else {
            $stmt = db()->prepare('INSERT INTO customers (company_id,name,phone,address,opening_due,status) VALUES (?,?,?,?,?,"active")');
            $stmt->execute([$cid, $name, $phone, $address, $openingDue]);
            flash('success', 'Customer added.');
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('customers.php');
}
$q = trim($_GET['q'] ?? '');
if ($isOutletScoped) {
    if ($scopeTerminalIds) {
        $sql = 'SELECT cu.*, COALESCE((SELECT SUM(s.due) FROM sales s WHERE s.customer_id=cu.id AND s.company_id=cu.company_id AND s.terminal_id IN ('.$scopePlaceholders.')),0) total_due, (SELECT COUNT(*) FROM sales s2 WHERE s2.customer_id=cu.id AND s2.company_id=cu.company_id AND s2.terminal_id IN ('.$scopePlaceholders.')) sales_count, COALESCE((SELECT SUM(s3.total) FROM sales s3 WHERE s3.customer_id=cu.id AND s3.company_id=cu.company_id AND s3.terminal_id IN ('.$scopePlaceholders.')),0) scoped_lifetime FROM customers cu WHERE cu.company_id=? AND cu.status="active"';
        $params = array_merge($scopeTerminalIds,$scopeTerminalIds,$scopeTerminalIds,[$cid]);
    } else {
        $sql = 'SELECT cu.*, 0 total_due, 0 sales_count, 0 scoped_lifetime FROM customers cu WHERE cu.company_id=? AND cu.status="active"';
        $params = [$cid];
    }
} else {
    $sql = 'SELECT cu.*, (cu.opening_due + COALESCE((SELECT SUM(s.due) FROM sales s WHERE s.customer_id=cu.id AND s.company_id=cu.company_id),0)) total_due, (SELECT COUNT(*) FROM sales s2 WHERE s2.customer_id=cu.id AND s2.company_id=cu.company_id) sales_count, COALESCE(cu.lifetime_purchase_total,0) scoped_lifetime FROM customers cu WHERE cu.company_id=? AND cu.status="active"';
    $params = [$cid];
}
if ($q !== '') {
    $sql .= ' AND (cu.name LIKE ? OR cu.phone LIKE ? OR cu.address LIKE ?)';
    $params[] = "%$q%"; $params[] = "%$q%"; $params[] = "%$q%";
}
$sql .= ' ORDER BY cu.id DESC LIMIT 500';
$stmt = db()->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();
$settings = company_settings($cid);
$pointSystemEnabled = company_points_enabled((int)$cid);
html_header('Customers');
?>
<div class="page-title d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <div><h3 class="mb-1">Customers</h3><div class="text-muted">Customer profile/loyalty company-wide shared; due ও purchase হিসাব আপনার access scope অনুযায়ী দেখাবে।</div></div>
  <div class="d-flex gap-2 flex-wrap">
    <?php if(in_array(($user['role'] ?? ''), ['owner','manager'], true)): ?><a href="customer_export.php" class="btn btn-outline-success"><i class="bi bi-file-earmark-spreadsheet me-1"></i>Download Customer List</a><?php endif; ?>
    <a href="due.php" class="btn btn-outline-danger"><i class="bi bi-receipt-cutoff me-1"></i>Due Customer List</a>
    <a href="pos.php" class="btn btn-dark">Open POS</a>
  </div>
</div>
<div class="row g-4">
  <div class="col-lg-4">
    <div class="card"><div class="card-body">
      <h4><?= $edit ? 'Edit Customer' : 'Add Customer' ?></h4>
      <form method="post" class="row g-3">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= e($edit['id'] ?? '') ?>">
        <div class="col-12"><label class="form-label">Name *</label><input class="form-control" name="name" value="<?= e($edit['name'] ?? '') ?>" required></div>
        <div class="col-12"><label class="form-label">Phone</label><input class="form-control" name="phone" value="<?= e($edit['phone'] ?? '') ?>" placeholder="01XXXXXXXXX"></div>
        <div class="col-12"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="3"><?= e($edit['address'] ?? '') ?></textarea></div>
        <?php if(!$isOutletScoped): ?><div class="col-12"><label class="form-label">Opening Due</label><input class="form-control" type="number" step="0.01" name="opening_due" value="<?= $edit ? e($edit['opening_due']) : '' ?>" placeholder="Leave empty if no due"></div><?php else: ?><input type="hidden" name="opening_due" value="<?= e($edit['opening_due'] ?? 0) ?>"><?php endif; ?>
        <div class="col-12"><button class="btn btn-dark w-100"><?= $edit ? 'Update Customer' : 'Add Customer' ?></button><?php if($edit): ?><a href="customers.php" class="btn btn-link w-100">Cancel edit</a><?php endif; ?></div>
      </form>
    </div></div>
    <?php if($pointSystemEnabled): ?>
    <div class="card mt-3"><div class="card-body">
      <h6 class="mb-2">Point System</h6>
      <div class="small text-muted">Current rule: <?= (int)($settings['point_enabled'] ?? 1) === 1 ? 'Enabled' : 'Disabled' ?> · 1 point / <?= money($settings['points_per_amount'] ?? 100) ?> sale · reset every <?= e($settings['point_reset_months'] ?? 3) ?> month(s)</div>
      <a class="btn btn-sm btn-outline-dark mt-3" href="settings.php">Change Point Settings</a>
    </div></div>
    <?php endif; ?>
  </div>
  <div class="col-lg-8">
    <div class="card"><div class="card-body">
      <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div><h4 class="mb-0">Customer List</h4><small class="text-muted">Phone, name, address দিয়ে search করা যাবে। Details-এ full purchase history থাকবে।</small></div>
        <form class="d-flex gap-2" method="get"><input class="form-control" name="q" value="<?= e($q) ?>" placeholder="Search phone/name"><button class="btn btn-outline-dark">Search</button><?php if($q): ?><a class="btn btn-outline-secondary" href="customers.php">Clear</a><?php endif; ?></form>
      </div>
      <div class="table-responsive"><table class="table table-hover align-middle">
        <thead><tr><th>Customer</th><th>Total Due</th><?php if($pointSystemEnabled): ?><th>Points</th><?php endif; ?><th>Lifetime Purchase</th><th>Address</th><th class="text-end">Action</th></tr></thead>
        <tbody>
        <?php foreach($rows as $r): ?>
          <tr>
            <td><b><?= e($r['name']) ?></b><br><small class="text-muted"><?= e($r['phone']) ?> · <?= e($r['sales_count']) ?> sale(s)</small></td>
            <td><span class="fw-bold <?= $r['total_due'] > 0 ? 'text-danger':'' ?>"><?= money($r['total_due']) ?></span></td>
            <?php if($pointSystemEnabled): ?><td><span class="badge text-bg-warning text-dark"><?= e(number_format((float)$r['points_balance'], 0)) ?> pts</span></td><?php endif; ?>
            <td><b><?= money($r['scoped_lifetime'] ?? 0) ?></b><br><small class="text-muted"><?= $isOutletScoped ? 'Your outlet/counter scope' : 'Company lifetime total' ?></small></td>
            <td><?= e($r['address']) ?></td>
            <td class="text-end">
              <a class="btn btn-sm btn-outline-primary" href="customer_details.php?id=<?= e($r['id']) ?>">Details</a>
              <?php if((float)$r['total_due'] > 0): ?><a class="btn btn-sm btn-outline-success" href="due_payment.php?customer_id=<?= e($r['id']) ?>">Due Pay</a><?php endif; ?>
              <?php if(($user['role'] ?? '') !== 'cashier'): ?><a class="btn btn-sm btn-outline-dark" href="customers.php?edit=<?= e($r['id']) ?>">Edit</a><?php endif; ?>
              <?php if(in_array(($user['role'] ?? ''), ['owner','manager'], true)): ?><form method="post" class="d-inline" onsubmit="return confirm('Delete this shared customer profile from active list?')">
                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($r['id']) ?>">
                <button class="btn btn-sm btn-outline-danger">Delete</button>
              </form><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        <?php if(!$rows): ?><tr><td colspan="6" class="text-center text-muted py-4">No customer found.</td></tr><?php endif; ?>
        </tbody>
      </table></div>
    </div></div>
  </div>
</div>
<?php html_footer(); ?>
