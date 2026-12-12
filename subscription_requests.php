<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['super_admin']);
verify_csrf();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $id = (int)($_POST['id'] ?? 0);
        $action = $_POST['action'] ?? '';
        $stmt = db()->prepare('SELECT sr.*, p.name AS plan_name FROM subscription_requests sr LEFT JOIN plans p ON p.id=sr.requested_plan_id WHERE sr.id=? LIMIT 1');
        $stmt->execute([$id]);
        $r = $stmt->fetch();
        if (!$r) throw new Exception('Request not found.');
        if ($action === 'approve') {
            $months = $r['billing_cycle'] === 'yearly' ? 12 : 1;
            $expiry = date('Y-m-d', strtotime('+' . $months . ' month'));
            db()->beginTransaction();
            db()->prepare('UPDATE companies SET plan_id=?, subscription_expires_at=?, subscription_billing_cycle=?, status="active", product_limit_override=NULL, terminal_limit_override=NULL, outlet_limit_override=NULL WHERE id=?')->execute([(int)$r['requested_plan_id'], $expiry, $r['billing_cycle'], (int)$r['company_id']]);
            db()->prepare('UPDATE subscription_requests SET status="approved", decided_at=NOW(), decided_by=? WHERE id=?')->execute([(int)$user['id'], $id]);
            $outletSync = sync_company_outlets_to_plan((int)$r['company_id']);
            $sync = sync_company_terminals_to_plan((int)$r['company_id']);
            if (($outletSync['disabled'] ?? 0) || ($outletSync['enabled'] ?? 0)) {
                log_client_change((int)$r['company_id'], (int)$r['user_id'], (int)$user['id'], 'outlet_auto_sync', '', 'Enabled '.($outletSync['enabled'] ?? 0).', disabled '.($outletSync['disabled'] ?? 0), 'Subscription package approved');
            }
            if (($sync['disabled'] ?? 0) || ($sync['enabled'] ?? 0)) {
                log_client_change((int)$r['company_id'], (int)$r['user_id'], (int)$user['id'], 'terminal_auto_sync', '', 'Enabled '.($sync['enabled'] ?? 0).', disabled '.($sync['disabled'] ?? 0), 'Subscription package approved');
            }
            log_client_change((int)$r['company_id'], (int)$r['user_id'], (int)$user['id'], 'subscription_approved', 'pending', ($r['plan_name'] ?? 'Plan').' / '.$r['billing_cycle'].' / expiry '.$expiry, 'Super Admin approved subscription request');
            db()->commit();
            flash('success', 'Subscription request approved.');
        } elseif ($action === 'reject') {
            db()->prepare('UPDATE subscription_requests SET status="rejected", decided_at=NOW(), decided_by=? WHERE id=?')->execute([(int)$user['id'], $id]);
            log_client_change((int)$r['company_id'], (int)$r['user_id'], (int)$user['id'], 'subscription_rejected', 'pending', ($r['plan_name'] ?? 'Plan').' / '.$r['billing_cycle'], 'Super Admin rejected subscription request');
            flash('success', 'Subscription request rejected.');
        }
    } catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); flash('error', $e->getMessage()); }
    redirect('subscription_requests.php');
}
$rows = db()->query('SELECT sr.*, c.name AS company_name, u.name AS user_name, p.name AS plan_name FROM subscription_requests sr LEFT JOIN companies c ON c.id=sr.company_id LEFT JOIN users u ON u.id=sr.user_id LEFT JOIN plans p ON p.id=sr.requested_plan_id ORDER BY sr.id DESC')->fetchAll();
html_header('Subscription Requests');
?>
<div class="mp-page-head mb-4"><div><h1>Subscription Requests</h1><p>Client requested plan changes from subscription page.</p></div><a href="companies.php" class="btn btn-outline-dark"><i class="bi bi-buildings me-1"></i> Clients</a></div>
<div class="card"><div class="card-body p-4"><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Date</th><th>Client</th><th>Request Type</th><th>Requested Plan</th><th>Cycle</th><th>Price</th><th>Status</th><th>Action</th></tr></thead><tbody><?php foreach($rows as $r): ?><?php $isRenew = stripos((string)($r['note'] ?? ''), 'renew') !== false; ?><tr><td><?= e($r['created_at']) ?></td><td><b><?= e($r['company_name']) ?></b><br><small><?= e($r['user_name']) ?></small></td><td><span class="badge text-bg-<?= $isRenew ? 'info' : 'secondary' ?>"><?= $isRenew ? 'Renewal' : 'Plan Change' ?></span><br><small class="text-muted"><?= e($r['note'] ?? '') ?></small></td><td><?= e($r['plan_name']) ?></td><td><?= e($r['billing_cycle']) ?></td><td><?= money($r['requested_price']) ?></td><td><span class="badge text-bg-<?= $r['status']==='pending'?'warning':($r['status']==='approved'?'success':'danger') ?>"><?= e($r['status']) ?></span></td><td><?php if($r['status']==='pending'): ?><form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= e($r['id']) ?>"><input type="hidden" name="action" value="approve"><button class="btn btn-sm btn-outline-success">Approve</button></form> <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= e($r['id']) ?>"><input type="hidden" name="action" value="reject"><button class="btn btn-sm btn-outline-danger">Reject</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; if(!$rows): ?><tr><td colspan="8" class="text-center text-muted py-4">No subscription requests yet.</td></tr><?php endif; ?></tbody></table></div></div></div>
<?php html_footer(); ?>
