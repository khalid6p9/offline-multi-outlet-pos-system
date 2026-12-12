<?php
require_once __DIR__.'/app/bootstrap.php';
require_role(['super_admin']);
$companyId=(int)($_GET['company_id']??0);
$companies=db()->query('SELECT id,name FROM companies ORDER BY name,id')->fetchAll();
$company=null;
if($companyId){$stmt=db()->prepare('SELECT c.*,p.name plan_name,p.branch_limit FROM companies c LEFT JOIN plans p ON p.id=c.plan_id WHERE c.id=?');$stmt->execute([$companyId]);$company=$stmt->fetch();if(!$company)exit_with_layout('Outlets','<div class="alert alert-danger">Client not found.</div>');}
$where=$companyId?' WHERE o.company_id=?':'';$params=$companyId?[$companyId]:[];
$sql='SELECT o.*,c.name company_name,c.outlet_limit_override,p.branch_limit,
 (SELECT COUNT(*) FROM terminals t WHERE t.outlet_id=o.id) terminal_count,
 (SELECT COUNT(*) FROM terminals t WHERE t.outlet_id=o.id AND t.status="active") active_terminal_count,
 (SELECT COUNT(*) FROM users u WHERE u.outlet_id=o.id AND u.role="outlet_manager") manager_count,
 (SELECT COALESCE(SUM(s.total),0) FROM sales s JOIN terminals t ON t.id=s.terminal_id WHERE t.outlet_id=o.id) all_sales,
 (SELECT COALESCE(SUM(s.total),0) FROM sales s JOIN terminals t ON t.id=s.terminal_id WHERE t.outlet_id=o.id AND DATE(s.created_at)=CURDATE()) today_sales
 FROM outlets o JOIN companies c ON c.id=o.company_id LEFT JOIN plans p ON p.id=c.plan_id'.$where.' ORDER BY c.name,o.status,o.id';
$stmt=db()->prepare($sql);$stmt->execute($params);$rows=$stmt->fetchAll();
$totalActive=count(array_filter($rows,fn($r)=>($r['status']??'')==='active'));
$totalCounters=array_sum(array_map(fn($r)=>(int)$r['active_terminal_count'],$rows));
$totalManagers=array_sum(array_map(fn($r)=>(int)$r['manager_count'],$rows));
$totalSales=array_sum(array_map(fn($r)=>(float)$r['all_sales'],$rows));
html_header('Outlets'); ?>
<div class="mp-page-head"><div><h1><?= $company?e($company['name']).' — ':'' ?>Outlets</h1><p>Super Admin overview of every client outlet, floor/counter, manager and sales.</p></div><div class="d-flex gap-2 flex-wrap"><?php if($company): ?><a class="btn btn-outline-primary" href="client_info.php?id=<?= e($companyId) ?>">Client Information</a><?php endif; ?><a class="btn btn-outline-dark" href="companies.php">Clients</a></div></div>
<div class="mp-panel mb-3"><form method="get" class="d-flex gap-2 align-items-end flex-wrap"><div><label class="form-label">Filter Client</label><select class="form-select outlet-switcher" name="company_id"><option value="">All clients</option><?php foreach($companies as $c): ?><option value="<?= e($c['id']) ?>" <?= $companyId===(int)$c['id']?'selected':'' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div><button class="btn btn-primary">Apply</button><a class="btn btn-outline-dark" href="admin_outlets.php">Reset</a></form></div>
<div class="mp-kpi-grid four"><div class="mp-kpi"><span class="mp-icon blue"><i class="bi bi-buildings"></i></span><div><small>Active Outlets</small><strong><?= e($totalActive) ?></strong><em><?= $company?'Selected client':'All clients' ?></em></div></div><div class="mp-kpi"><span class="mp-icon green"><i class="bi bi-pc-display"></i></span><div><small>Active Counters</small><strong><?= e($totalCounters) ?></strong><em>Across outlets</em></div></div><div class="mp-kpi"><span class="mp-icon purple"><i class="bi bi-person-badge"></i></span><div><small>Outlet Managers</small><strong><?= e($totalManagers) ?></strong><em>Assigned users</em></div></div><div class="mp-kpi"><span class="mp-icon orange"><i class="bi bi-cash-stack"></i></span><div><small>Processed Sales</small><strong><?= money($totalSales) ?></strong><em>All time</em></div></div></div>
<div class="row g-3"><?php foreach($rows as $r): $limit=(int)($r['outlet_limit_override']?:($r['branch_limit']?:1)); ?><div class="col-xl-4 col-lg-6"><div class="outlet-card <?= $r['status']!=='active'?'is-inactive':'' ?>"><div class="outlet-card-head"><div class="outlet-card-title"><span><i class="bi bi-shop"></i></span><div><h4><?= e($r['name']) ?></h4><p><?= e($r['company_name']) ?> · <?= e($r['code']?:'No code') ?></p></div></div><span class="badge <?= $r['status']==='active'?'text-bg-success':'text-bg-secondary' ?>"><?= e($r['status']) ?></span></div><div class="outlet-stats"><div><small>Today</small><b><?= money($r['today_sales']) ?></b></div><div><small>Counters</small><b><?= e($r['active_terminal_count']) ?>/<?= e($r['terminal_count']) ?></b></div><div><small>Managers</small><b><?= e($r['manager_count']) ?></b></div></div><div class="outlet-meta"><div><i class="bi bi-geo-alt"></i><?= e($r['address']?:'No address') ?></div><div><i class="bi bi-telephone"></i><?= e($r['phone']?:'No phone') ?></div><div><i class="bi bi-diagram-3"></i>Client outlet limit: <?= e($limit) ?></div></div><div class="outlet-actions"><a class="btn btn-sm btn-outline-primary" href="client_info.php?id=<?= e($r['company_id']) ?>">Client Info</a><a class="btn btn-sm btn-outline-dark" href="client_logs.php?company_id=<?= e($r['company_id']) ?>">Logs</a></div></div></div><?php endforeach; ?><?php if(!$rows): ?><div class="col-12"><div class="mp-panel text-center text-muted py-5">No outlet found.</div></div><?php endif; ?></div>
<?php html_footer(); ?>
