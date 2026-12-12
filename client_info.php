<?php
require_once __DIR__ . '/app/bootstrap.php';
$admin = require_role(['super_admin']);
verify_csrf();
ensure_default_plans();

$companyId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$stmt = db()->prepare('SELECT c.*, p.name AS plan_name FROM companies c LEFT JOIN plans p ON p.id=c.plan_id WHERE c.id=? LIMIT 1');
$stmt->execute([$companyId]);
$company = $stmt->fetch();
if (!$company) {
    html_header('Client Information');
    echo '<div class="alert alert-danger">Client not found.</div><a class="btn btn-outline-dark" href="companies.php">Back to Clients</a>';
    html_footer();
    exit;
}

$stmt = db()->prepare("SELECT * FROM users WHERE company_id=? AND role='owner' ORDER BY id ASC LIMIT 1");
$stmt->execute([$companyId]);
$owner = $stmt->fetch() ?: null;
$plans = db()->query('SELECT * FROM plans WHERE status="active" ORDER BY monthly_price ASC, id ASC')->fetchAll();

function client_stat(int $companyId, string $table, string $extra = ''): int {
    if (!table_exists($table)) return 0;
    $sql = "SELECT COUNT(*) FROM `$table` WHERE company_id=?" . $extra;
    $stmt = db()->prepare($sql);
    $stmt->execute([$companyId]);
    return (int)$stmt->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'update_info';
    try {
        if ($action === 'delete_client') {
            $confirm = trim($_POST['confirm_text'] ?? '');
            if ($confirm !== 'DELETE') throw new Exception('Type DELETE to confirm full client deletion.');
            $clientName = (string)$company['name'];
            delete_client_completely($companyId);
            flash('success', 'Client "' . $clientName . '" and all linked data deleted permanently.');
            redirect('companies.php');
        }

        $shopName = trim($_POST['shop_name'] ?? '');
        $shopPhone = trim($_POST['shop_phone'] ?? '');
        $shopAddress = trim($_POST['shop_address'] ?? '');
        $currency = trim($_POST['currency'] ?? '৳');
        $status = $_POST['status'] ?? 'active';
        $expiry = $_POST['subscription_expires_at'] ?: null;
        $billingCycle = ($_POST['subscription_billing_cycle'] ?? 'monthly') === 'yearly' ? 'yearly' : 'monthly';
        $planId = (int)($_POST['plan_id'] ?? 0) ?: null;
        $productLimitOverride = ($_POST['product_limit_override'] ?? '') !== '' ? (int)$_POST['product_limit_override'] : null;
        $terminalLimitOverride = ($_POST['terminal_limit_override'] ?? '') !== '' ? (int)$_POST['terminal_limit_override'] : null;
        $outletLimitOverride = ($_POST['outlet_limit_override'] ?? '') !== '' ? max(1,(int)$_POST['outlet_limit_override']) : null;
        $allowPointSystem = isset($_POST['allow_point_system']) ? 1 : 0;
        $ownerName = trim($_POST['owner_name'] ?? '');
        $ownerEmail = trim($_POST['owner_email'] ?? '');
        $ownerPhone = trim($_POST['owner_phone'] ?? '');
        $password = (string)($_POST['owner_password'] ?? '');
        if (!$shopName) throw new Exception('Shop/Client name is required.');
        if (!$ownerName || !$ownerEmail) throw new Exception('Owner name and email are required.');
        if (!in_array($status, ['active','suspended'], true)) $status = 'active';

        $ownerId = (int)($owner['id'] ?? 0);
        $stmt = db()->prepare('SELECT id FROM users WHERE email=? AND id<>? LIMIT 1');
        $stmt->execute([$ownerEmail, $ownerId]);
        if ($stmt->fetchColumn()) throw new Exception('This owner email is already used by another user.');
        if (!$owner && strlen($password) < 6) throw new Exception('New owner password must be at least 6 characters.');
        if ($password !== '' && strlen($password) < 6) throw new Exception('Password must be at least 6 characters.');

        db()->beginTransaction();
        $oldCompany = $company;
        $oldOwner = $owner ?: [];

        $stmt = db()->prepare('UPDATE companies SET name=?, phone=?, address=?, currency=?, status=?, subscription_expires_at=?, subscription_billing_cycle=?, plan_id=?, product_limit_override=?, terminal_limit_override=?, outlet_limit_override=?, allow_point_system=? WHERE id=?');
        $stmt->execute([$shopName, $shopPhone, $shopAddress, $currency ?: '৳', $status, $expiry, $billingCycle, $planId, $productLimitOverride, $terminalLimitOverride, $outletLimitOverride, $allowPointSystem, $companyId]);

        $note = 'Super Admin updated client information';
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'shop_name', $oldCompany['name'] ?? '', $shopName, $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'shop_phone', $oldCompany['phone'] ?? '', $shopPhone, $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'shop_address', $oldCompany['address'] ?? '', $shopAddress, $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'currency', $oldCompany['currency'] ?? '', $currency ?: '৳', $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'status', $oldCompany['status'] ?? '', $status, $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'subscription_expires_at', $oldCompany['subscription_expires_at'] ?? '', $expiry ?? '', $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'subscription_billing_cycle', $oldCompany['subscription_billing_cycle'] ?? 'monthly', $billingCycle, $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'plan_id', $oldCompany['plan_id'] ?? '', $planId ?? '', $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'product_limit_override', $oldCompany['product_limit_override'] ?? '', $productLimitOverride ?? '', $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'terminal_limit_override', $oldCompany['terminal_limit_override'] ?? '', $terminalLimitOverride ?? '', $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'outlet_limit_override', $oldCompany['outlet_limit_override'] ?? '', $outletLimitOverride ?? '', $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'allow_point_system', $oldCompany['allow_point_system'] ?? 1, $allowPointSystem, $note);

        if ($owner) {
            $sql = 'UPDATE users SET name=?, email=?, phone=?' . ($password !== '' ? ', password_hash=?' : '') . ' WHERE id=? AND company_id=? AND role="owner"';
            $params = [$ownerName, $ownerEmail, $ownerPhone];
            if ($password !== '') $params[] = password_hash($password, PASSWORD_BCRYPT);
            $params[] = $ownerId;
            $params[] = $companyId;
            db()->prepare($sql)->execute($params);
        } else {
            $hash = password_hash($password, PASSWORD_BCRYPT);
            $stmt = db()->prepare('INSERT INTO users (company_id,name,email,phone,password_hash,role,status) VALUES (?,?,?,?,?,?,?)');
            $stmt->execute([$companyId,$ownerName,$ownerEmail,$ownerPhone,$hash,'owner','active']);
            $ownerId = (int)db()->lastInsertId();
        }
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'owner_name', $oldOwner['name'] ?? '', $ownerName, $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'owner_email', $oldOwner['email'] ?? '', $ownerEmail, $note);
        log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'owner_phone', $oldOwner['phone'] ?? '', $ownerPhone, $note);
        if ($password !== '') log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'owner_password', '********', '********', 'Super Admin changed owner password');

        $outletSync = sync_company_outlets_to_plan($companyId);
        $sync = sync_company_terminals_to_plan($companyId);
        if (($outletSync['disabled'] ?? 0) || ($outletSync['enabled'] ?? 0)) {
            log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'outlet_auto_sync', '', 'Enabled '.($outletSync['enabled'] ?? 0).', disabled '.($outletSync['disabled'] ?? 0), 'Client info package/outlet limit changed');
        }
        if (($sync['disabled'] ?? 0) || ($sync['enabled'] ?? 0)) {
            log_client_change($companyId, $ownerId ?: null, (int)$admin['id'], 'terminal_auto_sync', '', 'Enabled '.($sync['enabled'] ?? 0).', disabled '.($sync['disabled'] ?? 0), 'Client info package/limit changed');
        }

        db()->commit();
        flash('success', 'Client information updated successfully. Old and new values are saved in Logs.');
        redirect('client_info.php?id=' . $companyId);
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('error', $e->getMessage());
        redirect('client_info.php?id=' . $companyId);
    }
}

// Refresh after possible update redirect.
$stmt = db()->prepare('SELECT c.*, p.name AS plan_name FROM companies c LEFT JOIN plans p ON p.id=c.plan_id WHERE c.id=? LIMIT 1');
$stmt->execute([$companyId]);
$company = $stmt->fetch();
$stmt = db()->prepare("SELECT * FROM users WHERE company_id=? AND role='owner' ORDER BY id ASC LIMIT 1");
$stmt->execute([$companyId]);
$owner = $stmt->fetch() ?: null;

$stats = [
    'products' => client_stat($companyId, 'products', " AND status='active'"),
    'customers' => client_stat($companyId, 'customers', " AND status='active'"),
    'sales' => client_stat($companyId, 'sales'),
    'outlets' => client_stat($companyId, 'outlets', " AND status='active'"),
    'terminals' => client_stat($companyId, 'terminals', " AND status='active'"),
    'staff' => client_stat($companyId, 'users', " AND role <> 'owner'"),
];

html_header('Client Information');
?>
<div class="mp-page-head mb-4">
  <div><h1>Client Information</h1><p>View and update this client/shop account information from Super Admin panel.</p></div>
  <div class="d-flex gap-2 flex-wrap">
    <a href="admin_outlets.php?company_id=<?= e($companyId) ?>" class="btn btn-primary"><i class="bi bi-diagram-3 me-1"></i>View All Outlets</a>
    <a href="client_logs.php?company_id=<?= e($companyId) ?>" class="btn btn-outline-primary"><i class="bi bi-clock-history me-1"></i>Logs</a>
    <a href="companies.php" class="btn btn-outline-dark"><i class="bi bi-arrow-left me-1"></i>Back to Clients</a>
  </div>
</div>

<div class="row g-3 mb-4">
  <div class="col-md"><div class="stat-card"><span class="stat-icon blue"><i class="bi bi-box-seam"></i></span><div><small>Products</small><h3><?= e($stats['products']) ?></h3></div></div></div>
  <div class="col-md"><div class="stat-card"><span class="stat-icon green"><i class="bi bi-people"></i></span><div><small>Customers</small><h3><?= e($stats['customers']) ?></h3></div></div></div>
  <div class="col-md"><div class="stat-card"><span class="stat-icon purple"><i class="bi bi-receipt"></i></span><div><small>Invoices</small><h3><?= e($stats['sales']) ?></h3></div></div></div>
  <div class="col-md"><div class="stat-card"><span class="stat-icon blue"><i class="bi bi-shop"></i></span><div><small>Outlets</small><h3><?= e($stats['outlets']) ?></h3></div></div></div>
  <div class="col-md"><div class="stat-card"><span class="stat-icon orange"><i class="bi bi-pc-display"></i></span><div><small>Terminals</small><h3><?= e($stats['terminals']) ?></h3></div></div></div>
  <div class="col-md"><div class="stat-card"><span class="stat-icon pink"><i class="bi bi-person-badge"></i></span><div><small>Staff</small><h3><?= e($stats['staff']) ?></h3></div></div></div>
</div>

<div class="row g-4">
  <div class="col-lg-8">
    <div class="card"><div class="card-body p-4">
      <h4 class="mb-1">Account & Shop Details</h4>
      <p class="text-muted small">Client call দিলে এখান থেকে owner/shop details update করতে পারবেন। সব change Logs-এ save হবে।</p>
      <form method="post" class="row g-3"><?= csrf_field() ?>
        <input type="hidden" name="action" value="update_info"><input type="hidden" name="id" value="<?= e($companyId) ?>">
        <div class="col-12"><h6 class="text-uppercase text-muted small mb-0">Shop Information</h6></div>
        <div class="col-md-6"><label class="form-label">Shop / Client Name *</label><input class="form-control" name="shop_name" value="<?= e($company['name'] ?? '') ?>" required></div>
        <div class="col-md-6"><label class="form-label">Shop Phone</label><input class="form-control" name="shop_phone" value="<?= e($company['phone'] ?? '') ?>"></div>
        <div class="col-md-6"><label class="form-label">Currency</label><input class="form-control" name="currency" value="<?= e($company['currency'] ?? '৳') ?>"></div>
        <div class="col-md-6"><label class="form-label">Status</label><select class="form-select" name="status"><option value="active" <?= ($company['status'] ?? '')==='active'?'selected':'' ?>>active</option><option value="suspended" <?= ($company['status'] ?? '')==='suspended'?'selected':'' ?>>suspended</option></select><small class="text-muted">Suspend করলে data delete হবে না, শুধু login/use বন্ধ হবে।</small></div>
        <div class="col-12"><label class="form-label">Shop Address</label><textarea class="form-control" name="shop_address" rows="3"><?= e($company['address'] ?? '') ?></textarea></div>

        <div class="col-12 pt-2"><h6 class="text-uppercase text-muted small mb-0">Owner Login Information</h6></div>
        <div class="col-md-4"><label class="form-label">Owner Name *</label><input class="form-control" name="owner_name" value="<?= e($owner['name'] ?? '') ?>" required></div>
        <div class="col-md-4"><label class="form-label">Owner Email *</label><input class="form-control" type="email" name="owner_email" value="<?= e($owner['email'] ?? '') ?>" required></div>
        <div class="col-md-4"><label class="form-label">Owner Phone</label><input class="form-control" name="owner_phone" value="<?= e($owner['phone'] ?? '') ?>"></div>
        <div class="col-md-6"><label class="form-label">New Password</label><input class="form-control" type="password" name="owner_password" placeholder="Leave blank to keep current password"></div>
        <div class="col-md-6"><label class="form-label">Subscription Expiry</label><input class="form-control" type="date" name="subscription_expires_at" value="<?= e($company['subscription_expires_at'] ?? '') ?>"></div>
        <div class="col-md-6"><label class="form-label">Billing Cycle</label><select class="form-select" name="subscription_billing_cycle"><option value="monthly" <?= ($company['subscription_billing_cycle'] ?? 'monthly')==='monthly'?'selected':'' ?>>monthly</option><option value="yearly" <?= ($company['subscription_billing_cycle'] ?? 'monthly')==='yearly'?'selected':'' ?>>yearly</option></select></div>

        <div class="col-12 pt-2"><h6 class="text-uppercase text-muted small mb-0">Package / Limit</h6></div>
        <div class="col-md-3"><label class="form-label">Package</label><select class="form-select" name="plan_id"><option value="">No package</option><?php foreach($plans as $p): ?><option value="<?= e($p['id']) ?>" <?= (int)($company['plan_id'] ?? 0)===(int)$p['id']?'selected':'' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label">Product Limit Override</label><input class="form-control" type="number" name="product_limit_override" value="<?= e($company['product_limit_override'] ?? '') ?>" placeholder="Use package default"></div>
        <div class="col-md-3"><label class="form-label">Terminal Limit Override</label><input class="form-control" type="number" name="terminal_limit_override" value="<?= e($company['terminal_limit_override'] ?? '') ?>" placeholder="Use package default"></div>
        <div class="col-md-3"><label class="form-label">Outlet Limit Override</label><input class="form-control" type="number" min="1" name="outlet_limit_override" value="<?= e($company['outlet_limit_override'] ?? '') ?>" placeholder="Use package default"></div>
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="allow_point_system" id="allowPointSystem" <?= (int)($company['allow_point_system'] ?? 1)===1?'checked':'' ?>><label class="form-check-label" for="allowPointSystem">Allow customer point system for this shop</label></div><small class="text-muted">OFF করলে owner settings/POS/customer/report কোথাও point option দেখাবে না।</small></div>
        <div class="col-12"><button class="btn btn-primary"><i class="bi bi-save me-1"></i>Save Client Information</button></div>
      </form>
    </div></div>
  </div>
  <div class="col-lg-4">
    <div class="card mb-4"><div class="card-body p-4">
      <h4>Current Account</h4>
      <div class="d-flex align-items-center gap-3 my-3"><div class="avatar-circle" style="width:54px;height:54px"><?= e(strtoupper(substr((string)($owner['name'] ?? $company['name']),0,1))) ?></div><div><b><?= e($company['name']) ?></b><br><small><?= e($owner['email'] ?? 'No owner email') ?></small></div></div>
      <div class="small text-muted">Package: <b><?= e($company['plan_name'] ?: 'No package') ?></b><br>Outlets: <b><?= e($stats['outlets']) ?></b> · Terminals: <b><?= e($stats['terminals']) ?></b><br>Status: <b><?= e($company['status']) ?></b><br>Expiry: <b><?= e($company['subscription_expires_at']) ?></b></div><a class="btn btn-outline-primary w-100 mt-3" href="admin_outlets.php?company_id=<?= e($companyId) ?>"><i class="bi bi-diagram-3 me-1"></i>Manage Client Outlets</a>
    </div></div>
    <div class="card border-danger"><div class="card-body p-4">
      <h4 class="text-danger">Delete Client Permanently</h4>
      <p class="text-muted small">এটা করলে client account, owner/staff, products, sales, customers, reports, subscription request, custom prices—সব permanently delete হবে। Suspend করলে data থাকে, কিন্তু Delete করলে আর থাকবে না।</p>
      <form method="post" onsubmit="return confirm('Permanent delete: this client and ALL data will be removed. This cannot be undone. Continue?')"><?= csrf_field() ?>
        <input type="hidden" name="action" value="delete_client"><input type="hidden" name="id" value="<?= e($companyId) ?>">
        <label class="form-label">Type DELETE to confirm</label>
        <input class="form-control mb-3" name="confirm_text" placeholder="DELETE" required>
        <button class="btn btn-outline-danger w-100"><i class="bi bi-trash me-1"></i>Delete Full Client Account</button>
      </form>
    </div></div>
  </div>
</div>
<?php html_footer(); ?>
