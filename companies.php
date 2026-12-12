<?php
require_once __DIR__ . '/app/bootstrap.php';
require_role(['super_admin']);
verify_csrf();
ensure_default_plans();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'create') {
            $name = trim($_POST['name'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $address = trim($_POST['address'] ?? '');
            $expires = $_POST['subscription_expires_at'] ?: null;
            $planId = (int)($_POST['plan_id'] ?? 0) ?: null;
            $productLimitOverride = ($_POST['product_limit_override'] ?? '') !== '' ? (int)$_POST['product_limit_override'] : null;
            $terminalLimitOverride = ($_POST['terminal_limit_override'] ?? '') !== '' ? (int)$_POST['terminal_limit_override'] : null;
            $outletLimitOverride = ($_POST['outlet_limit_override'] ?? '') !== '' ? max(1,(int)$_POST['outlet_limit_override']) : null;
            $allowDashboardReset = isset($_POST['allow_dashboard_sales_reset']) ? 1 : 0;
            $allowProductImages = isset($_POST['allow_product_images']) ? 1 : 0;
            $allowPointSystem = isset($_POST['allow_point_system']) ? 1 : 0;
            $allowShopDataReset = isset($_POST['allow_shop_data_reset']) ? 1 : 0;
            $allowOwnerAccountEdit = isset($_POST['allow_owner_account_edit']) ? 1 : 0;
            $ownerName = trim($_POST['owner_name'] ?? 'Owner');
            $ownerEmail = trim($_POST['owner_email'] ?? '');
            $ownerPass = (string)($_POST['owner_password'] ?? '');
            if (!$name || !$ownerEmail || strlen($ownerPass) < 6) throw new Exception('Client name, owner email and password are required.');
            db()->beginTransaction();
            $stmt = db()->prepare('INSERT INTO companies (name,phone,address,subscription_expires_at,subscription_billing_cycle,status,point_next_reset_at,plan_id,product_limit_override,terminal_limit_override,outlet_limit_override,allow_dashboard_sales_reset,allow_product_images,allow_point_system,allow_shop_data_reset,allow_owner_account_edit) VALUES (?,?,?,?,?,?,DATE_ADD(CURDATE(), INTERVAL 3 MONTH),?,?,?,?,?,?,?,?,?)');
            $stmt->execute([$name,$phone,$address,$expires,'monthly','active',$planId,$productLimitOverride,$terminalLimitOverride,$outletLimitOverride,$allowDashboardReset,$allowProductImages,$allowPointSystem,$allowShopDataReset,$allowOwnerAccountEdit]);
            $companyId = (int)db()->lastInsertId();
            $hash = password_hash($ownerPass, PASSWORD_BCRYPT);
            $stmt = db()->prepare('INSERT INTO users (company_id,name,email,phone,password_hash,role,status) VALUES (?,?,?,?,?,?,?)');
            $stmt->execute([$companyId,$ownerName,$ownerEmail,$phone,$hash,'owner','active']);
            ensure_default_terminal($companyId);
            $stmt = db()->prepare('SELECT id FROM terminals WHERE company_id=? AND status="active" ORDER BY id ASC LIMIT 1');
            $stmt->execute([$companyId]);
            $defaultTerminalId = (int)($stmt->fetchColumn() ?: 0);
            if ($defaultTerminalId) {
                $stmt = db()->prepare('INSERT INTO categories (company_id,terminal_id,name) VALUES (?,?,?)');
                $stmt->execute([$companyId,$defaultTerminalId,'General']);
            }
            sync_company_outlets_to_plan($companyId);
            sync_company_terminals_to_plan($companyId);
            db()->commit();
            flash('success','Client created successfully.');
        }
        if ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            $confirm = trim($_POST['confirm_text'] ?? '');
            $stmt = db()->prepare('SELECT name FROM companies WHERE id=? LIMIT 1');
            $stmt->execute([$id]);
            $clientName = (string)($stmt->fetchColumn() ?: '');
            if (!$clientName) throw new Exception('Client not found.');
            if ($confirm !== 'DELETE') throw new Exception('Type DELETE to confirm full client deletion.');
            $summary = delete_client_completely($id);
            flash('success','Client "' . $clientName . '" and all linked data deleted permanently.');
        }
        if ($action === 'update') {
            $id = (int)$_POST['id'];
            $planId = (int)($_POST['plan_id'] ?? 0) ?: null;
            $productLimitOverride = ($_POST['product_limit_override'] ?? '') !== '' ? (int)$_POST['product_limit_override'] : null;
            $terminalLimitOverride = ($_POST['terminal_limit_override'] ?? '') !== '' ? (int)$_POST['terminal_limit_override'] : null;
            $outletLimitOverride = ($_POST['outlet_limit_override'] ?? '') !== '' ? max(1,(int)$_POST['outlet_limit_override']) : null;
            $allowDashboardReset = isset($_POST['allow_dashboard_sales_reset']) ? 1 : 0;
            $allowProductImages = isset($_POST['allow_product_images']) ? 1 : 0;
            $allowPointSystem = isset($_POST['allow_point_system']) ? 1 : 0;
            $allowShopDataReset = isset($_POST['allow_shop_data_reset']) ? 1 : 0;
            $allowOwnerAccountEdit = isset($_POST['allow_owner_account_edit']) ? 1 : 0;
            $billingCycle = ($_POST['subscription_billing_cycle'] ?? 'monthly') === 'yearly' ? 'yearly' : 'monthly';
            $stmt = db()->prepare('UPDATE companies SET status=?, subscription_expires_at=?, subscription_billing_cycle=?, plan_id=?, product_limit_override=?, terminal_limit_override=?, outlet_limit_override=?, allow_dashboard_sales_reset=?, allow_product_images=?, allow_point_system=?, allow_shop_data_reset=?, allow_owner_account_edit=? WHERE id=?');
            $stmt->execute([$_POST['status'], $_POST['subscription_expires_at'] ?: null, $billingCycle, $planId, $productLimitOverride, $terminalLimitOverride, $outletLimitOverride, $allowDashboardReset, $allowProductImages, $allowPointSystem, $allowShopDataReset, $allowOwnerAccountEdit, $id]);
            $outletSync = sync_company_outlets_to_plan($id);
            $sync = sync_company_terminals_to_plan($id);
            if (($outletSync['disabled'] ?? 0) || ($outletSync['enabled'] ?? 0)) {
                log_client_change($id, null, (int)current_user()['id'], 'outlet_auto_sync', '', 'Enabled '.($outletSync['enabled'] ?? 0).', disabled '.($outletSync['disabled'] ?? 0), 'Package outlet limit changed');
            }
            if (($sync['disabled'] ?? 0) || ($sync['enabled'] ?? 0)) {
                log_client_change($id, null, (int)current_user()['id'], 'terminal_auto_sync', '', 'Enabled '.($sync['enabled'] ?? 0).', disabled '.($sync['disabled'] ?? 0), 'Package terminal limit changed');
            }
            flash('success','Client package/service updated. Outlets and terminals synced with package limits.');
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('error',$e->getMessage());
    }
    redirect('companies.php');
}
$plans = db()->query('SELECT * FROM plans WHERE status="active" ORDER BY monthly_price ASC, id ASC')->fetchAll();
$companies = db()->query('SELECT c.*, p.name AS plan_name, p.product_limit, p.terminal_limit, p.branch_limit,
    (SELECT COUNT(*) FROM users u WHERE u.company_id=c.id) users_count,
    (SELECT COUNT(*) FROM outlets o WHERE o.company_id=c.id AND o.status="active") outlet_count,
    (SELECT COUNT(*) FROM terminals t WHERE t.company_id=c.id AND t.status="active") terminal_count,
    (SELECT COUNT(*) FROM products pr WHERE pr.company_id=c.id AND pr.status="active") product_count
    FROM companies c LEFT JOIN plans p ON p.id=c.plan_id ORDER BY c.id DESC')->fetchAll();
html_header('Clients');
?>
<div class="row g-4">
  <div class="col-lg-4">
    <div class="card"><div class="card-body">
      <h4>Create New Client/Shop</h4>
      <p class="text-muted small mb-3">Client create করার সময় package select করুন। Product/terminal/outlet limit চাইলে override করতে পারবেন।</p>
      <form method="post" class="row g-3"><?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <div class="col-12"><label class="form-label">Shop/Client Name *</label><input class="form-control" name="name" required></div>
        <div class="col-12"><label class="form-label">Phone</label><input class="form-control" name="phone"></div>
        <div class="col-12"><label class="form-label">Address</label><textarea class="form-control" name="address"></textarea></div>
        <div class="col-md-6"><label class="form-label">Package</label><select class="form-select" name="plan_id"><?php foreach($plans as $p): ?><option value="<?= e($p['id']) ?>"><?= e($p['name']) ?> - <?= e($p['branch_limit']) ?> outlet / <?= e($p['terminal_limit']) ?> terminal / <?= e($p['product_limit']) ?> products</option><?php endforeach; ?></select></div>
        <div class="col-md-6"><label class="form-label">Subscription Expiry</label><input class="form-control" type="date" name="subscription_expires_at" value="<?= date('Y-m-d', strtotime('+15 days')) ?>"></div>
        <div class="col-md-6"><label class="form-label">Product Limit Override</label><input class="form-control" type="number" name="product_limit_override" placeholder="Default package limit"></div>
        <div class="col-md-6"><label class="form-label">Terminal Limit Override</label><input class="form-control" type="number" name="terminal_limit_override" placeholder="Default package limit"></div>
        <div class="col-md-6"><label class="form-label">Outlet Limit Override</label><input class="form-control" type="number" min="1" name="outlet_limit_override" placeholder="Default package branch limit"></div>
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="allow_dashboard_sales_reset" id="allowResetCreate"><label class="form-check-label" for="allowResetCreate">Allow Shop Owner dashboard sales reset button</label></div><small class="text-muted">Off থাকলে owner dashboard-এ reset button দেখা যাবে না।</small></div>
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="allow_product_images" id="allowImagesCreate" checked><label class="form-check-label" for="allowImagesCreate">Allow product picture upload</label></div><small class="text-muted">Off করলে client product add/edit করার সময় picture option পাবে না।</small></div>
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="allow_point_system" id="allowPointCreate" checked><label class="form-check-label" for="allowPointCreate">Allow customer point system</label></div><small class="text-muted">OFF করলে owner settings/POS/customer/report কোথাও point system দেখাবে না।</small></div>
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="allow_shop_data_reset" id="allowDataResetCreate"><label class="form-check-label" for="allowDataResetCreate">Allow full/selected shop data reset</label></div><small class="text-danger">ON করলে owner settings থেকে shop data reset করতে পারবে।</small></div>
        <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" name="allow_owner_account_edit" id="allowAccountEditCreate" checked><label class="form-check-label" for="allowAccountEditCreate">Allow owner manage account edit</label></div><small class="text-muted">ON থাকলে owner নিজের account/shop details update করতে পারবে।</small></div>
        <hr>
        <div class="col-12"><label class="form-label">Owner Name</label><input class="form-control" name="owner_name" value="Owner"></div>
        <div class="col-12"><label class="form-label">Owner Email *</label><input class="form-control" type="email" name="owner_email" required></div>
        <div class="col-12"><label class="form-label">Owner Password *</label><input class="form-control" type="text" name="owner_password" value="123456" required></div>
        <div class="col-12"><button class="btn btn-dark w-100">Create Client</button></div>
      </form>
    </div></div>
  </div>
  <div class="col-lg-8">
    <div class="card"><div class="card-body">
      <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2"><h4 class="mb-0">Clients & Services</h4><div class="d-flex gap-2"><a class="btn btn-sm btn-outline-dark" href="subscription_requests.php">Subscription Requests</a><a class="btn btn-sm btn-outline-dark" href="plans.php">Edit Packages</a></div></div>
      <div class="table-responsive"><table class="table table-hover align-middle">
        <thead><tr><th>ID</th><th>Client</th><th>Package/Usage</th><th>Status</th><th>Expiry</th><th>Update Service</th></tr></thead><tbody>
        <?php foreach($companies as $c): $prodLimit=(int)($c['product_limit_override'] ?: ($c['product_limit'] ?: 5000)); $termLimit=(int)($c['terminal_limit_override'] ?: ($c['terminal_limit'] ?: 1)); $outletLimit=(int)($c['outlet_limit_override'] ?: ($c['branch_limit'] ?: 1)); ?>
          <tr>
            <td><?= e($c['id']) ?></td>
            <td><b><?= e($c['name']) ?></b><br><small><?= e($c['phone']) ?></small></td>
            <td><span class="badge text-bg-dark"><?= e($c['plan_name'] ?: 'No package') ?></span><br><small>Products: <?= e($c['product_count']) ?>/<?= e($prodLimit) ?> · Outlets: <?= e($c['outlet_count']) ?>/<?= e($outletLimit) ?> · Terminals: <?= e($c['terminal_count']) ?>/<?= e($termLimit) ?></small><?php if($c['product_limit_override']||$c['terminal_limit_override']||$c['outlet_limit_override']): ?><br><small class="text-primary">Custom override active</small><?php endif; ?><br><small class="<?= (int)($c['allow_dashboard_sales_reset'] ?? 0)===1 ? 'text-success' : 'text-muted' ?>">Dashboard reset: <?= (int)($c['allow_dashboard_sales_reset'] ?? 0)===1 ? 'ON' : 'OFF' ?></small><br><small class="<?= (int)($c['allow_product_images'] ?? 1)===1 ? 'text-success' : 'text-muted' ?>">Product picture: <?= (int)($c['allow_product_images'] ?? 1)===1 ? 'ON' : 'OFF' ?></small><br><small class="<?= (int)($c['allow_point_system'] ?? 1)===1 ? 'text-success' : 'text-muted' ?>">Point system: <?= (int)($c['allow_point_system'] ?? 1)===1 ? 'ON' : 'OFF' ?></small><br><small class="<?= (int)($c['allow_shop_data_reset'] ?? 0)===1 ? 'text-danger' : 'text-muted' ?>">Shop data reset: <?= (int)($c['allow_shop_data_reset'] ?? 0)===1 ? 'ON' : 'OFF' ?></small><br><small class="<?= (int)($c['allow_owner_account_edit'] ?? 1)===1 ? 'text-success' : 'text-muted' ?>">Account edit: <?= (int)($c['allow_owner_account_edit'] ?? 1)===1 ? 'ON' : 'OFF' ?></small><br><div class="d-flex gap-1 flex-wrap mt-1">
                <a class="btn btn-sm btn-outline-dark" href="client_info.php?id=<?= e($c['id']) ?>"><i class="bi bi-person-vcard me-1"></i>Client Info</a>
                <a class="btn btn-sm btn-outline-primary" href="admin_outlets.php?company_id=<?= e($c['id']) ?>"><i class="bi bi-diagram-3 me-1"></i>Outlets</a>
                <a class="btn btn-sm btn-outline-primary" href="client_logs.php?company_id=<?= e($c['id']) ?>">Logs</a>
                <a class="btn btn-sm btn-outline-success" href="client_plan_prices.php?company_id=<?= e($c['id']) ?>">Custom Prices</a>
                <form method="post" class="d-inline" onsubmit="return confirm('This will permanently delete this client and ALL data. This cannot be undone. Continue?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($c['id']) ?>"><input type="hidden" name="confirm_text" value="DELETE"><button class="btn btn-sm btn-outline-danger" type="submit"><i class="bi bi-trash me-1"></i>Delete Client</button></form>
              </div></td>
            <td><span class="badge text-bg-<?= $c['status']==='active'?'success':'danger' ?>"><?= e($c['status']) ?></span></td>
            <td><?= e($c['subscription_expires_at']) ?></td>
            <td>
              <form method="post" class="row g-2" style="min-width:420px"><?= csrf_field() ?>
                <input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= e($c['id']) ?>">
                <div class="col-4"><select class="form-select form-select-sm" name="status"><option value="active" <?= $c['status']==='active'?'selected':'' ?>>active</option><option value="suspended" <?= $c['status']==='suspended'?'selected':'' ?>>suspended</option></select></div>
                <div class="col-4"><input type="date" class="form-control form-control-sm" name="subscription_expires_at" value="<?= e($c['subscription_expires_at']) ?>"></div>
                <div class="col-4"><select class="form-select form-select-sm" name="subscription_billing_cycle"><option value="monthly" <?= ($c['subscription_billing_cycle'] ?? 'monthly')==='monthly'?'selected':'' ?>>monthly</option><option value="yearly" <?= ($c['subscription_billing_cycle'] ?? 'monthly')==='yearly'?'selected':'' ?>>yearly</option></select></div>
                <div class="col-4"><select class="form-select form-select-sm" name="plan_id"><option value="">No package</option><?php foreach($plans as $p): ?><option value="<?= e($p['id']) ?>" <?= (int)$c['plan_id']===(int)$p['id']?'selected':'' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select></div>
                <div class="col-4"><input class="form-control form-control-sm" type="number" name="product_limit_override" value="<?= e($c['product_limit_override']) ?>" placeholder="Product override"></div>
                <div class="col-4"><input class="form-control form-control-sm" type="number" name="terminal_limit_override" value="<?= e($c['terminal_limit_override']) ?>" placeholder="Terminal override"></div>
                <div class="col-4"><input class="form-control form-control-sm" type="number" min="1" name="outlet_limit_override" value="<?= e($c['outlet_limit_override']) ?>" placeholder="Outlet override"></div>
                <div class="col-4"><div class="form-check form-switch small mt-1"><input class="form-check-input" type="checkbox" name="allow_dashboard_sales_reset" id="reset<?= e($c['id']) ?>" <?= (int)($c['allow_dashboard_sales_reset'] ?? 0)===1?'checked':'' ?>><label class="form-check-label" for="reset<?= e($c['id']) ?>">Reset ON</label></div></div>
                <div class="col-4"><div class="form-check form-switch small mt-1"><input class="form-check-input" type="checkbox" name="allow_product_images" id="images<?= e($c['id']) ?>" <?= (int)($c['allow_product_images'] ?? 1)===1?'checked':'' ?>><label class="form-check-label" for="images<?= e($c['id']) ?>">Picture ON</label></div></div>
                <div class="col-4"><div class="form-check form-switch small mt-1"><input class="form-check-input" type="checkbox" name="allow_point_system" id="pointsys<?= e($c['id']) ?>" <?= (int)($c['allow_point_system'] ?? 1)===1?'checked':'' ?>><label class="form-check-label" for="pointsys<?= e($c['id']) ?>">Point ON</label></div></div>
                <div class="col-4"><div class="form-check form-switch small mt-1"><input class="form-check-input" type="checkbox" name="allow_shop_data_reset" id="datareset<?= e($c['id']) ?>" <?= (int)($c['allow_shop_data_reset'] ?? 0)===1?'checked':'' ?>><label class="form-check-label" for="datareset<?= e($c['id']) ?>">Data Reset ON</label></div></div>
                <div class="col-4"><div class="form-check form-switch small mt-1"><input class="form-check-input" type="checkbox" name="allow_owner_account_edit" id="acctedit<?= e($c['id']) ?>" <?= (int)($c['allow_owner_account_edit'] ?? 1)===1?'checked':'' ?>><label class="form-check-label" for="acctedit<?= e($c['id']) ?>">Account Edit ON</label></div></div>
                <div class="col-4"><button class="btn btn-sm btn-outline-dark w-100">Save</button></div>
              </form>
            </td>
          </tr>
        <?php endforeach; ?></tbody></table></div>
    </div></div>
  </div>
</div>
<?php html_footer(); ?>
