<?php
require_once __DIR__ . '/app/bootstrap.php';
require_role(['super_admin']);
$companyId = (int)($_GET['company_id'] ?? 0);
$stmt = db()->prepare('SELECT * FROM companies WHERE id=? LIMIT 1');
$stmt->execute([$companyId]);
$company = $stmt->fetch();
if (!$company) { html_header('Client Logs'); echo '<div class="alert alert-danger">Client not found.</div>'; html_footer(); exit; }
$stmt = db()->prepare('SELECT l.*, u.name AS user_name, u.email AS user_email, cb.name AS changed_by_name FROM client_change_logs l LEFT JOIN users u ON u.id=l.user_id LEFT JOIN users cb ON cb.id=l.changed_by_user_id WHERE l.company_id=? ORDER BY l.id DESC LIMIT 300');
$stmt->execute([$companyId]);
$logs = $stmt->fetchAll();
html_header('Client Logs');
?>
<div class="mp-page-head mb-4"><div><h1>Client Logs</h1><p><?= e($company['name']) ?> account/profile/subscription changes.</p></div><a href="companies.php" class="btn btn-outline-dark"><i class="bi bi-arrow-left me-1"></i> Back to Clients</a></div>
<div class="card"><div class="card-body p-4"><div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Date</th><th>Changed By</th><th>Field</th><th>Old Details</th><th>New Details</th><th>Note</th></tr></thead><tbody><?php foreach($logs as $l): ?><tr><td><?= e($l['created_at']) ?></td><td><b><?= e($l['changed_by_name'] ?: $l['user_name'] ?: 'System') ?></b><br><small><?= e($l['user_email'] ?? '') ?></small></td><td><span class="badge text-bg-dark"><?= e($l['field_name']) ?></span></td><td><code><?= e($l['old_value']) ?></code></td><td><code><?= e($l['new_value']) ?></code></td><td><?= e($l['note']) ?></td></tr><?php endforeach; if(!$logs): ?><tr><td colspan="6" class="text-center text-muted py-4">No logs found for this client.</td></tr><?php endif; ?></tbody></table></div></div></div>
<?php html_footer(); ?>
