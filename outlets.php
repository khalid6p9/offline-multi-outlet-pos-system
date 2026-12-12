<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager']);
require_active_subscription();
verify_csrf();
$cid=(int)company_id();
ensure_default_outlet($cid);
$limits=company_limits($cid);
$edit=null;
if(isset($_GET['edit'])){
    $stmt=db()->prepare('SELECT * FROM outlets WHERE id=? AND company_id=?');$stmt->execute([(int)$_GET['edit'],$cid]);$edit=$stmt->fetch()?:null;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        $action=$_POST['action']??'save';
        if($action==='status'){
            $id=(int)($_POST['id']??0);$status=($_POST['status']??'inactive')==='active'?'active':'inactive';
            $stmt=db()->prepare('SELECT * FROM outlets WHERE id=? AND company_id=?');$stmt->execute([$id,$cid]);$row=$stmt->fetch();
            if(!$row) throw new Exception('Outlet not found.');
            if($status==='active' && $row['status']!=='active' && company_outlet_count($cid)>=max(1,(int)$limits['branch_limit'])) throw new Exception('Outlet limit reached. Super Admin থেকে outlet limit বাড়াতে হবে।');
            db()->beginTransaction();
            db()->prepare('UPDATE outlets SET status=?,auto_disabled_by_plan=0,updated_at=NOW() WHERE id=? AND company_id=?')->execute([$status,$id,$cid]);
            if($status==='inactive') {
                db()->prepare('UPDATE terminals SET status="inactive",auto_disabled_by_plan=1 WHERE outlet_id=? AND company_id=? AND status="active"')->execute([$id,$cid]);
            }
            db()->commit();
            // Respect both the outlet limit and the company-wide terminal limit.
            sync_company_outlets_to_plan($cid);
            sync_company_terminals_to_plan($cid);
            flash('success','Outlet status updated.');redirect('outlets.php');
        }
        $id=(int)($_POST['id']??0);$name=trim($_POST['name']??'');$code=trim($_POST['code']??'');$address=trim($_POST['address']??'');$phone=trim($_POST['phone']??'');$status=($_POST['status']??'active')==='inactive'?'inactive':'active';
        if($name==='') throw new Exception('Outlet name required.');
        if($code==='') $code='OUT-'.$cid.'-'.strtoupper(substr(preg_replace('/[^A-Za-z0-9]/','',$name),0,5)).'-'.random_int(100,999);
        if($id){
            $stmt=db()->prepare('SELECT status FROM outlets WHERE id=? AND company_id=?');$stmt->execute([$id,$cid]);$old=$stmt->fetchColumn();if($old===false) throw new Exception('Outlet not found.');
            if($status==='active' && $old!=='active' && company_outlet_count($cid)>=max(1,(int)$limits['branch_limit'])) throw new Exception('Outlet limit reached.');
            db()->prepare('UPDATE outlets SET name=?,code=?,address=?,phone=?,status=?,auto_disabled_by_plan=0,updated_at=NOW() WHERE id=? AND company_id=?')->execute([$name,$code,$address,$phone,$status,$id,$cid]);
            if($status==='inactive') db()->prepare('UPDATE terminals SET status="inactive",auto_disabled_by_plan=1 WHERE outlet_id=? AND company_id=? AND status="active"')->execute([$id,$cid]);
            sync_company_outlets_to_plan($cid);
            sync_company_terminals_to_plan($cid);
            flash('success','Outlet updated.');
        }else{
            if($status==='active') enforce_outlet_limit($cid);
            db()->prepare('INSERT INTO outlets(company_id,name,code,address,phone,status) VALUES(?,?,?,?,?,?)')->execute([$cid,$name,$code,$address,$phone,$status]);
            $oid=(int)db()->lastInsertId();
            $tcode='T-'.$cid.'-'.$oid.'-001';
            db()->prepare('INSERT INTO terminals(company_id,outlet_id,name,location,code,status) VALUES(?,?,?,?,?,?)')->execute([$cid,$oid,'Main Counter','Default counter',$tcode,$status]);
            sync_company_outlets_to_plan($cid);
            sync_company_terminals_to_plan($cid);
            flash('success','Outlet created with a default Main Counter.');
        }
    }catch(Throwable $e){if(db()->inTransaction())db()->rollBack();flash('error',$e->getMessage());}
    redirect('outlets.php');
}
$stmt=db()->prepare('SELECT o.*,
(SELECT COUNT(*) FROM terminals t WHERE t.outlet_id=o.id) terminals,
(SELECT COUNT(*) FROM terminals t WHERE t.outlet_id=o.id AND t.status="active") active_terminals,
(SELECT COUNT(*) FROM users u WHERE u.outlet_id=o.id AND u.role="outlet_manager" AND u.status="active") managers,
(SELECT COALESCE(SUM(s.total),0) FROM sales s JOIN terminals t ON t.id=s.terminal_id WHERE t.outlet_id=o.id AND DATE(s.created_at)=CURDATE()) today_sales
FROM outlets o WHERE o.company_id=? ORDER BY o.status ASC,o.id ASC');$stmt->execute([$cid]);$outlets=$stmt->fetchAll();
html_header('Outlets');
?>
<div class="mp-page-head"><div><h1>Outlets / Branches</h1><p>একটি company account থেকে সব branch, floor এবং counter control করুন।</p></div><div class="mp-chip"><i class="bi bi-buildings me-1"></i><?= company_outlet_count($cid) ?>/<?= e($limits['branch_limit']) ?> active outlets</div></div>
<div class="row g-4">
<div class="col-lg-4"><div class="mp-panel"><div class="mp-panel-head"><div><h3><?= $edit?'Edit Outlet':'Create New Outlet' ?></h3><p>প্রতিটি outlet-এর নিজস্ব floor/counter থাকবে।</p></div><span class="mp-icon blue"><i class="bi bi-building-add"></i></span></div>
<form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="id" value="<?= e($edit['id']??'') ?>">
<div class="col-12"><label class="form-label">Outlet Name *</label><input class="form-control" name="name" value="<?= e($edit['name']??'') ?>" placeholder="Rajbari Main Outlet" required></div>
<div class="col-md-6"><label class="form-label">Outlet Code</label><input class="form-control" name="code" value="<?= e($edit['code']??'') ?>" placeholder="Auto if blank"></div>
<div class="col-md-6"><label class="form-label">Status</label><select class="form-select" name="status"><option value="active" <?= ($edit['status']??'active')==='active'?'selected':'' ?>>Active</option><option value="inactive" <?= ($edit['status']??'')==='inactive'?'selected':'' ?>>Inactive</option></select></div>
<div class="col-12"><label class="form-label">Phone</label><input class="form-control" name="phone" value="<?= e($edit['phone']??'') ?>"></div>
<div class="col-12"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="3"><?= e($edit['address']??'') ?></textarea></div>
<div class="col-12"><button class="btn btn-primary w-100"><?= $edit?'Update Outlet':'Create Outlet' ?></button><?php if($edit): ?><a class="btn btn-link w-100" href="outlets.php">Cancel edit</a><?php endif; ?></div>
</form></div></div>
<div class="col-lg-8"><div class="mp-panel"><div class="mp-panel-head"><div><h3>Outlet Overview</h3><p>Outlet-wise counters, managers and today’s sales.</p></div><a class="btn btn-outline-dark" href="terminals.php">Manage Floors / Counters</a></div>
<div class="row g-3"><?php foreach($outlets as $o): ?><div class="col-xl-6"><div class="outlet-card h-100 <?= $o['status']!=='active'?'is-inactive':'' ?>"><div class="d-flex justify-content-between gap-2"><div><div class="d-flex align-items-center gap-2"><span class="mp-icon <?= $o['status']==='active'?'green':'red' ?>"><i class="bi bi-shop"></i></span><div><h4 class="mb-0"><?= e($o['name']) ?></h4><small><?= e($o['code']) ?></small></div></div></div><span class="badge <?= $o['status']==='active'?'text-bg-success':'text-bg-secondary' ?>"><?= e($o['status']) ?></span></div><p class="text-muted small mt-3 mb-3"><i class="bi bi-geo-alt me-1"></i><?= e($o['address']?:'No address') ?><?= $o['phone']?' · '.e($o['phone']):'' ?></p><div class="outlet-stats"><div><small>Today Sales</small><b><?= money($o['today_sales']) ?></b></div><div><small>Active Counters</small><b><?= e($o['active_terminals']) ?></b></div><div><small>Managers</small><b><?= e($o['managers']) ?></b></div></div><div class="d-flex gap-2 flex-wrap mt-3"><a class="btn btn-sm btn-outline-primary" href="terminals.php?outlet_id=<?= e($o['id']) ?>">Floors / Counters</a><a class="btn btn-sm btn-outline-dark" href="outlets.php?edit=<?= e($o['id']) ?>">Edit</a><form method="post" onsubmit="return confirm('Change outlet status?')"><?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= e($o['id']) ?>"><input type="hidden" name="status" value="<?= $o['status']==='active'?'inactive':'active' ?>"><button class="btn btn-sm btn-outline-<?= $o['status']==='active'?'danger':'success' ?>"><?= $o['status']==='active'?'Disable':'Activate' ?></button></form></div></div></div><?php endforeach; ?></div>
</div></div></div>
</div>
<div class="mp-panel mt-4">
  <div class="mp-panel-head"><div><h3>Role-based Access</h3><p>একই company account-এর মধ্যে প্রতিটি user শুধু তার প্রয়োজনীয় data দেখবে।</p></div><span class="mp-icon purple"><i class="bi bi-shield-check"></i></span></div>
  <div class="role-access-grid">
    <div class="role-access-card"><span class="mp-icon blue"><i class="bi bi-person-workspace"></i></span><b>Company Owner / Manager</b><small>সব outlet, floor, report, inventory ও staff দেখতে এবং control করতে পারবে।</small></div>
    <div class="role-access-card"><span class="mp-icon green"><i class="bi bi-shop-window"></i></span><b>Outlet Manager</b><small>শুধু assigned outlet-এর floor, inventory, sales, due, expense ও staff দেখবে।</small></div>
    <div class="role-access-card"><span class="mp-icon orange"><i class="bi bi-pc-display-horizontal"></i></span><b>Cashier</b><small>শুধু assigned floor/counter-এর POS, customer, sale ও low-stock data ব্যবহার করবে।</small></div>
  </div>
</div>
<?php html_footer(); ?>
