<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_login();
verify_csrf();
if (($user['role'] ?? '') === 'super_admin') {
    $company = null;
} else {
    $cid = (int)$user['company_id'];
    $stmt = db()->prepare('SELECT * FROM companies WHERE id=? LIMIT 1');
    $stmt->execute([$cid]);
    $company = $stmt->fetch();
}
$role=(string)($user['role'] ?? '');
$isCompanyAccountManager=in_array($role,['owner','manager'],true);
$canEditCompany=$isCompanyAccountManager && owner_account_edit_enabled((int)($user['company_id'] ?? 0));
$canEditPersonal=($role==='super_admin') || in_array($role,['outlet_manager','cashier'],true) || $canEditCompany;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$canEditPersonal) throw new Exception('Manage account edit is disabled for this shop. Contact Super Admin.');
        $name = trim($_POST['name'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $shopName = trim($_POST['shop_name'] ?? '');
        $shopPhone = trim($_POST['shop_phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        if (!$name || !$email) throw new Exception('Name and email are required.');
        $stmt = db()->prepare('SELECT id FROM users WHERE email=? AND id<>? LIMIT 1');
        $stmt->execute([$email, (int)$user['id']]);
        if ($stmt->fetchColumn()) throw new Exception('This email is already used by another user.');
        db()->beginTransaction();
        $oldUser = $user;
        if ($company && $canEditCompany) {
            $oldCompany = $company;
            db()->prepare('UPDATE companies SET name=?, phone=?, address=? WHERE id=?')->execute([$shopName ?: $oldCompany['name'], $shopPhone, $address, (int)$company['id']]);
            log_client_change((int)$company['id'], (int)$user['id'], (int)$user['id'], 'shop_name', $oldCompany['name'] ?? '', $shopName ?: $oldCompany['name'], 'Owner updated account details');
            log_client_change((int)$company['id'], (int)$user['id'], (int)$user['id'], 'shop_phone', $oldCompany['phone'] ?? '', $shopPhone, 'Owner updated account details');
            log_client_change((int)$company['id'], (int)$user['id'], (int)$user['id'], 'shop_address', $oldCompany['address'] ?? '', $address, 'Owner updated account details');
        }
        $sql = 'UPDATE users SET name=?, email=?, phone=?' . ($password !== '' ? ', password_hash=?' : '') . ' WHERE id=?';
        $params = [$name, $email, $phone];
        if ($password !== '') {
            if (strlen($password) < 6) throw new Exception('Password must be at least 6 characters.');
            $params[] = password_hash($password, PASSWORD_BCRYPT);
        }
        $params[] = (int)$user['id'];
        db()->prepare($sql)->execute($params);
        if ($company) {
            $prefix=$isCompanyAccountManager?'owner':'staff';$note=$isCompanyAccountManager?'Owner/Manager updated account details':'Staff updated personal account details';
            log_client_change((int)$company['id'], (int)$user['id'], (int)$user['id'], $prefix.'_name', $oldUser['name'] ?? '', $name, $note);
            log_client_change((int)$company['id'], (int)$user['id'], (int)$user['id'], $prefix.'_email', $oldUser['email'] ?? '', $email, $note);
            log_client_change((int)$company['id'], (int)$user['id'], (int)$user['id'], $prefix.'_phone', $oldUser['phone'] ?? '', $phone, $note);
            if ($password !== '') log_client_change((int)$company['id'], (int)$user['id'], (int)$user['id'], $prefix.'_password', '********', '********', $note);
        }
        db()->commit();
        flash('success', 'Account details updated successfully. Super Admin can see the change log.');
        redirect('account.php');
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('error', $e->getMessage());
        redirect('account.php');
    }
}

html_header('Manage Account');
?>
<div class="mp-page-head mb-4">
  <div><h1>Manage Account</h1><p><?= $isCompanyAccountManager?'Update owner/manager profile and company information.':'Update your personal profile and password.' ?></p></div>
  <a class="btn btn-outline-dark" href="dashboard.php"><i class="bi bi-arrow-left me-1"></i> Back to Dashboard</a>
</div>
<div class="row g-4">
  <div class="col-lg-8">
    <div class="card"><div class="card-body p-4">
      <div class="d-flex align-items-center gap-3 mb-4">
        <div class="avatar-circle" style="width:64px;height:64px;font-size:24px"><?= e(strtoupper(substr((string)$user['name'],0,1))) ?></div>
        <div><h4 class="mb-1"><?= e($user['name']) ?></h4><div class="text-muted"><?= e($user['email']) ?> · <?= e($user['role']) ?></div></div>
      </div>
      <?php if(!$canEditPersonal): ?><div class="alert alert-warning">Super Admin এই shop-এর Manage Account edit option OFF করে রেখেছে।</div><?php endif; ?>
      <form method="post" class="row g-3"><?= csrf_field() ?>
        <div class="col-md-6"><label class="form-label"><?= $isCompanyAccountManager?'Owner / Manager Name':'Your Name' ?></label><input class="form-control" name="name" value="<?= e($user['name']) ?>" <?= !$canEditPersonal?'readonly':'' ?> required></div>
        <div class="col-md-6"><label class="form-label"><?= $isCompanyAccountManager?'Owner / Manager Email':'Your Email' ?></label><input class="form-control" type="email" name="email" value="<?= e($user['email']) ?>" <?= !$canEditPersonal?'readonly':'' ?> required></div>
        <div class="col-md-6"><label class="form-label"><?= $isCompanyAccountManager?'Owner / Manager Phone':'Your Phone' ?></label><input class="form-control" name="phone" value="<?= e($user['phone'] ?? '') ?>" <?= !$canEditPersonal?'readonly':'' ?>></div>
        <div class="col-md-6"><label class="form-label">New Password</label><input class="form-control" type="password" name="password" placeholder="Leave blank to keep current" <?= !$canEditPersonal?'readonly':'' ?>></div>
        <?php if($company && $isCompanyAccountManager): ?>
        <div class="col-md-6"><label class="form-label">Shop Name</label><input class="form-control" name="shop_name" value="<?= e($company['name']) ?>" <?= !$canEditCompany?'readonly':'' ?>></div>
        <div class="col-md-6"><label class="form-label">Shop Number</label><input class="form-control" name="shop_phone" value="<?= e($company['phone']) ?>" <?= !$canEditCompany?'readonly':'' ?>></div>
        <div class="col-12"><label class="form-label">Shop Address</label><textarea class="form-control" name="address" rows="3" <?= !$canEditCompany?'readonly':'' ?>><?= e($company['address']) ?></textarea></div>
        <?php endif; ?>
        <div class="col-12"><button class="btn btn-dark" <?= !$canEditPersonal?'disabled':'' ?>><i class="bi bi-save me-1"></i> Save Changes</button></div>
      </form>
    </div></div>
  </div>
  <div class="col-lg-4">
    <div class="card"><div class="card-body p-4">
      <h4>Important</h4>
      <p class="text-muted">Owner কোনো details change করলে Super Admin notification/logs-এ দেখতে পারবে। আগের value এবং নতুন value দুটোই save থাকবে।</p>
      <?php if($company && $isCompanyAccountManager): ?><a href="subscription.php" class="btn btn-primary w-100"><i class="bi bi-credit-card me-1"></i> View Subscription</a><?php endif; ?>
    </div></div>
  </div>
</div>
<?php html_footer(); ?>
