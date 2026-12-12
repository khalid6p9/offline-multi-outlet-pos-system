<?php
require_once __DIR__ . '/app/bootstrap.php';
$user=require_role(['owner']);
require_active_subscription();
$cid=(int)company_id();
$from=trim((string)($_GET['from']??date('Y-m-d',strtotime('-30 days'))));
$to=trim((string)($_GET['to']??date('Y-m-d')));
$q=trim((string)($_GET['q']??''));
$sql='SELECT a.*,u.name user_name,u.email user_email FROM activity_logs a LEFT JOIN users u ON u.id=a.user_id WHERE a.company_id=? AND DATE(a.created_at) BETWEEN ? AND ?';
$params=[$cid,$from,$to];
if($q!==''){$sql.=' AND (a.action LIKE ? OR a.description LIKE ? OR u.name LIKE ? OR u.email LIKE ?)';for($i=0;$i<4;$i++)$params[]='%'.$q.'%';}
$sql.=' ORDER BY a.id DESC LIMIT 500';
$stmt=db()->prepare($sql);$stmt->execute($params);$rows=$stmt->fetchAll();
html_header('Activity Log');
?>
<div class="mp-page-head mb-4"><div><h1>Activity Log</h1><p>Login, settings, security, backup and important shop actions.</p></div><a class="btn btn-outline-dark" href="settings.php?section=security"><i class="bi bi-arrow-left me-1"></i> Security Settings</a></div>
<div class="mp-panel mb-3"><form class="mp-filter-row"><input class="form-control" type="date" name="from" value="<?= e($from) ?>"><input class="form-control" type="date" name="to" value="<?= e($to) ?>"><input class="form-control" name="q" value="<?= e($q) ?>" placeholder="Search action, user or details"><button class="btn btn-primary">Apply Filter</button><a class="btn btn-outline-dark" href="activity_log.php">Reset</a></form></div>
<div class="mp-panel"><div class="mp-panel-head"><div><h3>Recent Activity</h3><p><?= e(count($rows)) ?> record(s) found.</p></div></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Date & Time</th><th>User</th><th>Action</th><th>Description</th><th>IP</th></tr></thead><tbody><?php foreach($rows as $r): ?><tr><td><?= e($r['created_at']) ?></td><td><b><?= e($r['user_name']?:'System') ?></b><br><small class="text-muted"><?= e($r['user_email']??'') ?></small></td><td><span class="badge text-bg-secondary"><?= e(str_replace('_',' ',(string)$r['action'])) ?></span></td><td><?= e($r['description']??'') ?></td><td><small><?= e($r['ip_address']??'') ?></small></td></tr><?php endforeach; ?><?php if(!$rows): ?><tr><td colspan="5" class="text-center text-muted py-5">No activity found in this period.</td></tr><?php endif; ?></tbody></table></div></div>
<?php html_footer(); ?>
