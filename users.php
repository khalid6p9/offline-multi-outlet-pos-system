<?php
require_once __DIR__ . '/app/bootstrap.php';
$user=require_role(['owner','manager','outlet_manager']);
require_active_subscription();verify_csrf();
$cid=(int)company_id();ensure_default_terminal($cid);
$outlets=active_outlets($cid,$user);$terminals=active_terminals($cid,null,$user);
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
  $action=$_POST['action']??'create';
  if($action==='status'){
   $id=(int)($_POST['id']??0);$status=($_POST['status']??'inactive')==='active'?'active':'inactive';$role=$_POST['role_current']??'';
   $stmt=db()->prepare('SELECT * FROM users WHERE id=? AND company_id=? AND role<>"owner"');$stmt->execute([$id,$cid]);$row=$stmt->fetch();if(!$row)throw new Exception('Staff not found.');
   if(($user['role']??'')==='outlet_manager' && (int)$row['outlet_id']!==(int)$user['outlet_id'])throw new Exception('You can manage only your outlet staff.');
   $outletId=(int)($_POST['outlet_id']??0);$terminalId=(int)($_POST['terminal_id']??0)?:null;
   if(($row['role']??'')==='manager'){$outletId=null;$terminalId=null;if(($user['role']??'')!=='owner')throw new Exception('Only owner can manage an all-outlet manager.');}
   elseif(($row['role']??'')==='outlet_manager'){$terminalId=null;if(!$outletId||!user_can_access_outlet($user,$outletId))throw new Exception('Select a valid outlet.');}
   else{
    if(!$terminalId||!user_can_access_terminal($user,$terminalId))throw new Exception('Cashier needs a valid counter.');
    $stmt=db()->prepare('SELECT outlet_id FROM terminals WHERE id=?');$stmt->execute([$terminalId]);$outletId=(int)$stmt->fetchColumn();
   }
   db()->prepare('UPDATE users SET status=?,outlet_id=?,terminal_id=? WHERE id=? AND company_id=? AND role<>"owner"')->execute([$status,$outletId,$terminalId,$id,$cid]);flash('success','Staff updated.');redirect('users.php');
  }
  $name=trim($_POST['name']??'');$email=trim($_POST['email']??'');$phone=trim($_POST['phone']??'');$pass=(string)($_POST['password']??'');$role=$_POST['role']??'cashier';
  if(($user['role']??'')==='outlet_manager')$role='cashier';
  if(!in_array($role,['manager','outlet_manager','cashier'],true))$role='cashier';
  if(!$name||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($pass)<6)throw new Exception('Name, valid email and minimum 6-character password required.');
  $outletId=(int)($_POST['outlet_id']??0);$terminalId=(int)($_POST['terminal_id']??0)?:null;
  if($role==='manager'){$outletId=null;$terminalId=null;if(($user['role']??'')!=='owner')throw new Exception('Only owner can create an all-outlet manager.');}
  elseif($role==='outlet_manager'){$terminalId=null;if(!$outletId||!user_can_access_outlet($user,$outletId))throw new Exception('Outlet Manager must be assigned to an outlet.');}
  else{
   if(!$terminalId||!user_can_access_terminal($user,$terminalId))throw new Exception('Cashier must be assigned to a floor/counter.');
   $stmt=db()->prepare('SELECT outlet_id FROM terminals WHERE id=?');$stmt->execute([$terminalId]);$outletId=(int)$stmt->fetchColumn();
  }
  db()->prepare('INSERT INTO users(company_id,name,email,phone,password_hash,role,status,outlet_id,terminal_id) VALUES(?,?,?,?,?,?,"active",?,?)')->execute([$cid,$name,$email,$phone,password_hash($pass,PASSWORD_BCRYPT),$role,$outletId?:null,$terminalId]);flash('success','Staff account created.');
 }catch(Throwable $e){flash('error',$e->getMessage());}
 redirect('users.php');
}
$scope='u.company_id=?';$params=[$cid];if(($user['role']??'')==='outlet_manager'){$scope.=' AND (u.outlet_id=? OR u.id=?)';$params[]=(int)$user['outlet_id'];$params[]=(int)$user['id'];}
$stmt=db()->prepare('SELECT u.*,o.name outlet_name,t.name terminal_name,t.location terminal_location FROM users u LEFT JOIN outlets o ON o.id=u.outlet_id LEFT JOIN terminals t ON t.id=u.terminal_id WHERE '.$scope.' ORDER BY FIELD(u.role,"owner","manager","outlet_manager","cashier"),u.id DESC');$stmt->execute($params);$rows=$stmt->fetchAll();
html_header('Staff'); ?>
<div class="mp-page-head"><div><h1>Staff & Access</h1><p>Company Manager সব outlet, Outlet Manager শুধু assigned outlet, Cashier শুধু assigned counter access করবে।</p></div><div class="d-flex gap-2"><?php if(in_array(($user['role']??''),['owner','manager'],true)): ?><a class="btn btn-outline-dark" href="outlets.php">Outlets</a><?php endif; ?><a class="btn btn-outline-dark" href="terminals.php">Counters</a></div></div>
<div class="row g-4"><div class="col-lg-4"><div class="mp-panel"><div class="mp-panel-head"><div><h3>Add Staff</h3><p>Role অনুযায়ী access automatically restrict হবে।</p></div><span class="mp-icon blue"><i class="bi bi-person-plus"></i></span></div><form method="post" class="row g-3"><?= csrf_field() ?><div class="col-12"><label class="form-label">Name *</label><input class="form-control" name="name" required></div><div class="col-12"><label class="form-label">Email *</label><input class="form-control" type="email" name="email" required></div><div class="col-md-6"><label class="form-label">Phone</label><input class="form-control" name="phone"></div><div class="col-md-6"><label class="form-label">Password *</label><input class="form-control" name="password" value="123456" required></div>
<div class="col-12"><label class="form-label">Role</label><select class="form-select" name="role" id="staffRole"><?php if(($user['role']??'')==='owner'): ?><option value="manager">Company Manager (All Outlets)</option><?php endif; ?><?php if(($user['role']??'')!=='outlet_manager'): ?><option value="outlet_manager">Outlet Manager</option><?php endif; ?><option value="cashier" selected>Cashier</option></select></div>
<div class="col-12" id="outletField"><label class="form-label">Assign Outlet</label><select class="form-select" name="outlet_id" id="outletSelect"><option value="">Select outlet</option><?php foreach($outlets as $o): ?><option value="<?= e($o['id']) ?>"><?= e($o['name']) ?></option><?php endforeach; ?></select></div>
<div class="col-12" id="terminalField"><label class="form-label">Assign Floor / Counter</label><select class="form-select" name="terminal_id" id="terminalSelect"><option value="">Select counter</option><?php foreach($terminals as $t): ?><option value="<?= e($t['id']) ?>" data-outlet="<?= e($t['outlet_id']) ?>"><?= e($t['outlet_name']?:'Main Outlet') ?> → <?= e($t['name']) ?></option><?php endforeach; ?></select></div><div class="col-12"><button class="btn btn-primary w-100">Create Staff Account</button></div></form></div></div>
<div class="col-lg-8"><div class="mp-panel"><div class="mp-panel-head"><div><h3>Staff List</h3><p>Outlet and terminal assignment can be changed without deleting account history.</p></div></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Staff</th><th>Role</th><th>Outlet</th><th>Counter</th><th>Status / Assignment</th></tr></thead><tbody><?php foreach($rows as $r): ?><tr><td><b><?= e($r['name']) ?></b><br><small><?= e($r['email']) ?></small></td><td><span class="badge text-bg-light"><?= e(str_replace('_',' ',$r['role'])) ?></span></td><td><?= e($r['outlet_name']?:($r['role']==='owner'||$r['role']==='manager'?'All outlets':'-')) ?></td><td><?= e($r['terminal_name']?:($r['role']==='cashier'?'-':'All counters in scope')) ?></td><td><?php if(!in_array($r['role'],['owner'],true) && !(($user['role']??'')==='outlet_manager'&&(int)$r['id']===(int)$user['id'])): ?><form method="post" class="d-flex gap-2 flex-wrap align-items-center"><?= csrf_field() ?><input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= e($r['id']) ?>"><input type="hidden" name="role_current" value="<?= e($r['role']) ?>"><select class="form-select form-select-sm" name="status" style="width:auto"><option value="active" <?= $r['status']==='active'?'selected':'' ?>>Active</option><option value="inactive" <?= $r['status']==='inactive'?'selected':'' ?>>Inactive</option></select><select class="form-select form-select-sm" name="outlet_id" style="width:auto"><option value="">Outlet</option><?php foreach($outlets as $o): ?><option value="<?= e($o['id']) ?>" <?= (int)$r['outlet_id']===(int)$o['id']?'selected':'' ?>><?= e($o['name']) ?></option><?php endforeach; ?></select><select class="form-select form-select-sm" name="terminal_id" style="width:auto"><option value="">No counter</option><?php foreach($terminals as $t): ?><option value="<?= e($t['id']) ?>" <?= (int)$r['terminal_id']===(int)$t['id']?'selected':'' ?>><?= e($t['outlet_name']) ?> → <?= e($t['name']) ?></option><?php endforeach; ?></select><button class="btn btn-sm btn-outline-dark">Save</button></form><?php else: ?><span class="badge <?= $r['status']==='active'?'text-bg-success':'text-bg-secondary' ?>"><?= e($r['status']) ?></span><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div></div></div></div>
<script>
const roleEl=document.getElementById('staffRole'),outletField=document.getElementById('outletField'),terminalField=document.getElementById('terminalField'),outletSelect=document.getElementById('outletSelect'),terminalSelect=document.getElementById('terminalSelect');
function syncRole(){const r=roleEl.value;outletField.style.display=r==='manager'?'none':'';terminalField.style.display=r==='cashier'?'':'none';}
function filterCounters(){const oid=outletSelect.value;[...terminalSelect.options].forEach((o,i)=>{if(i===0)return;o.hidden=!!oid&&o.dataset.outlet!==oid;});if(terminalSelect.selectedOptions[0]?.hidden)terminalSelect.value='';}
roleEl?.addEventListener('change',syncRole);outletSelect?.addEventListener('change',filterCounters);syncRole();filterCounters();
</script>
<?php html_footer(); ?>
