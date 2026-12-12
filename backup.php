<?php
require_once __DIR__ . '/app/bootstrap.php';
$user=require_role(['owner']);
require_active_subscription();
verify_csrf();
$cid=(int)company_id();

function backup_table_columns(string $table): array {
    $stmt=db()->query('SHOW COLUMNS FROM `'.str_replace('`','',$table).'`');
    return array_column($stmt->fetchAll(),'Field');
}
function backup_rows_direct(string $table,int $cid): array {
    if(!table_exists($table) || !column_exists($table,'company_id'))return [];
    $stmt=db()->prepare("SELECT * FROM `$table` WHERE company_id=?");$stmt->execute([$cid]);return $stmt->fetchAll();
}
function make_shop_backup(int $cid): array {
    $stmt=db()->prepare('SELECT * FROM companies WHERE id=? LIMIT 1');$stmt->execute([$cid]);$company=$stmt->fetch()?:[];
    $companySafe=[];foreach(['name','phone','address','logo','currency','invoice_footer','point_enabled','points_per_amount','point_reset_months','point_last_reset_at','point_next_reset_at','receipt_width','primary_color'] as $k)if(array_key_exists($k,$company))$companySafe[$k]=$company[$k];
    $data=['format'=>'matrixpos-shop-backup','version'=>3,'created_at'=>date('c'),'company_id'=>$cid,'company'=>$companySafe,'preferences'=>[],'tables'=>[]];
    if(table_exists('company_preferences')){$stmt=db()->prepare('SELECT setting_key,setting_value FROM company_preferences WHERE company_id=?');$stmt->execute([$cid]);$data['preferences']=$stmt->fetchAll();}
    foreach(['outlets','terminals','categories','products','customers','suppliers','expenses','purchases','sales','customer_points','due_payments'] as $t)$data['tables'][$t]=backup_rows_direct($t,$cid);
    if(table_exists('users')){$stmt=db()->prepare('SELECT * FROM users WHERE company_id=?');$stmt->execute([$cid]);$data['tables']['users']=$stmt->fetchAll();}
    $saleIds=array_map('intval',array_column($data['tables']['sales']??[],'id'));
    $purchaseIds=array_map('intval',array_column($data['tables']['purchases']??[],'id'));
    $data['tables']['sale_items']=[];$data['tables']['purchase_items']=[];
    if($saleIds && table_exists('sale_items')){$ph=implode(',',array_fill(0,count($saleIds),'?'));$stmt=db()->prepare("SELECT * FROM sale_items WHERE sale_id IN ($ph)");$stmt->execute($saleIds);$data['tables']['sale_items']=$stmt->fetchAll();}
    if($purchaseIds && table_exists('purchase_items')){$ph=implode(',',array_fill(0,count($purchaseIds),'?'));$stmt=db()->prepare("SELECT * FROM purchase_items WHERE purchase_id IN ($ph)");$stmt->execute($purchaseIds);$data['tables']['purchase_items']=$stmt->fetchAll();}
    return $data;
}
function insert_backup_row(string $table,array $row): void {
    $cols=backup_table_columns($table);$row=array_intersect_key($row,array_flip($cols));if(!$row)return;
    $names=array_keys($row);$sql='INSERT INTO `'.$table.'` (`'.implode('`,`',$names).'`) VALUES ('.implode(',',array_fill(0,count($names),'?')).')';
    db()->prepare($sql)->execute(array_values($row));
}
function save_server_backup_copy(int $cid,array $backup): string {
    $root=MATRIXPOS_ROOT.'/backups';if(!is_dir($root))@mkdir($root,0775,true);if(!is_file($root.'/.htaccess'))@file_put_contents($root.'/.htaccess',"Require all denied\nDeny from all\n");$dir=$root.'/'.$cid;if(!is_dir($dir))@mkdir($dir,0775,true);
    $file=$dir.'/matrixpos_before_restore_'.date('Ymd_His').'.json';@file_put_contents($file,json_encode($backup,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));return $file;
}

if(($_GET['action']??'')==='download'){
    $backup=make_shop_backup($cid);$filename='matrixpos_backup_'.$cid.'_'.date('Ymd_His').'.json';
    log_activity($cid,(int)$user['id'],'backup_download','Shop backup downloaded.');
    header('Content-Type: application/json; charset=utf-8');header('Content-Disposition: attachment; filename="'.$filename.'"');header('Cache-Control: no-store');
    echo json_encode($backup,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;
}

if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        if(($_POST['action']??'')!=='restore')throw new Exception('Invalid restore request.');
        if(trim((string)($_POST['confirm_text']??''))!=='RESTORE')throw new Exception('Type RESTORE to confirm.');
        if(empty($_FILES['backup_file']) || ($_FILES['backup_file']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new Exception('Please select a valid backup file.');
        if(($_FILES['backup_file']['size']??0)>25*1024*1024)throw new Exception('Backup file is too large. Maximum 25MB.');
        $raw=file_get_contents($_FILES['backup_file']['tmp_name']);$backup=json_decode((string)$raw,true);
        if(!is_array($backup) || ($backup['format']??'')!=='matrixpos-shop-backup' || empty($backup['tables']))throw new Exception('This is not a valid MatrixPOS shop backup.');
        if((int)($backup['company_id']??0)!==$cid)throw new Exception('This backup belongs to a different shop/client.');
        save_server_backup_copy($cid,make_shop_backup($cid));
        $tables=$backup['tables'];
        $currentOwnerId=(int)$user['id'];$backupOwnerId=0;
        foreach(($tables['users']??[]) as $r)if(($r['role']??'')==='owner'){$backupOwnerId=(int)$r['id'];break;}
        db()->beginTransaction();db()->exec('SET FOREIGN_KEY_CHECKS=0');
        try{
            if(table_exists('due_payments'))db()->prepare('DELETE FROM due_payments WHERE company_id=?')->execute([$cid]);
            if(table_exists('customer_points'))db()->prepare('DELETE FROM customer_points WHERE company_id=?')->execute([$cid]);
            if(table_exists('sale_items'))db()->prepare('DELETE si FROM sale_items si INNER JOIN sales s ON s.id=si.sale_id WHERE s.company_id=?')->execute([$cid]);
            if(table_exists('purchase_items'))db()->prepare('DELETE pi FROM purchase_items pi INNER JOIN purchases p ON p.id=pi.purchase_id WHERE p.company_id=?')->execute([$cid]);
            foreach(['sales','purchases','expenses','products','categories','customers','suppliers'] as $t)if(table_exists($t))db()->prepare("DELETE FROM `$t` WHERE company_id=?")->execute([$cid]);
            if(table_exists('users'))db()->prepare('DELETE FROM users WHERE company_id=? AND role<>"owner"')->execute([$cid]);
            if(table_exists('terminals'))db()->prepare('DELETE FROM terminals WHERE company_id=?')->execute([$cid]);
            if(table_exists('outlets'))db()->prepare('DELETE FROM outlets WHERE company_id=?')->execute([$cid]);
            foreach(['outlets','terminals','users','categories','products','customers','suppliers','expenses','purchases','sales','sale_items','purchase_items','customer_points','due_payments'] as $table){
                if(!table_exists($table))continue;
                foreach(($tables[$table]??[]) as $row){
                    if($table==='users' && ($row['role']??'')==='owner')continue;
                    if(array_key_exists('company_id',$row))$row['company_id']=$cid;
                    if($table==='sales' && $backupOwnerId>0 && (int)($row['user_id']??0)===$backupOwnerId)$row['user_id']=$currentOwnerId;
                    if($table==='due_payments' && $backupOwnerId>0 && (int)($row['received_by']??0)===$backupOwnerId)$row['received_by']=$currentOwnerId;
                    insert_backup_row($table,$row);
                }
            }
            $safe=$backup['company']??[];$allowed=['name','phone','address','logo','currency','invoice_footer','point_enabled','points_per_amount','point_reset_months','point_last_reset_at','point_next_reset_at','receipt_width','primary_color'];$sets=[];$vals=[];
            foreach($allowed as $k)if(array_key_exists($k,$safe) && column_exists('companies',$k)){$sets[]="`$k`=?";$vals[]=$safe[$k];}
            if($sets){$vals[]=$cid;db()->prepare('UPDATE companies SET '.implode(',',$sets).' WHERE id=?')->execute($vals);}
            if(table_exists('company_preferences')){db()->prepare('DELETE FROM company_preferences WHERE company_id=?')->execute([$cid]);foreach(($backup['preferences']??[]) as $pref)save_company_prefs($cid,[(string)$pref['setting_key']=>(string)($pref['setting_value']??'')]);}
            ensure_default_outlet($cid);ensure_default_terminal($cid);db()->exec('SET FOREIGN_KEY_CHECKS=1');db()->commit();
            log_activity($cid,$currentOwnerId,'backup_restore','Shop data restored from backup.');flash('success','Backup restored successfully. Please review products, terminals and reports.');redirect('backup.php');
        }catch(Throwable $e){db()->exec('SET FOREIGN_KEY_CHECKS=1');if(db()->inTransaction())db()->rollBack();throw $e;}
    }catch(Throwable $e){flash('error',$e->getMessage());redirect('backup.php');}
}

$backupDir=MATRIXPOS_ROOT.'/backups/'.$cid;$serverBackups=[];if(is_dir($backupDir)){foreach(glob($backupDir.'/*.json')?:[] as $f)$serverBackups[]=['name'=>basename($f),'size'=>filesize($f),'time'=>filemtime($f)];usort($serverBackups,fn($a,$b)=>$b['time']<=>$a['time']);$serverBackups=array_slice($serverBackups,0,10);}
html_header('Backup & Restore');
?>
<div class="mp-page-head mb-4"><div><h1>Backup & Restore</h1><p>Download a company-scoped backup or restore a previous MatrixPOS backup.</p></div><a class="btn btn-outline-dark" href="settings.php?section=backup"><i class="bi bi-arrow-left me-1"></i> Settings</a></div>
<div class="row g-4"><div class="col-lg-5"><div class="settings-panel"><div class="settings-panel-head"><div><h3>Download Backup</h3><p>Includes products, inventory, customers, sales, purchases, due, expenses, staff and settings.</p></div><span class="settings-icon green"><i class="bi bi-download"></i></span></div><a class="btn btn-primary w-100" href="backup.php?action=download"><i class="bi bi-cloud-arrow-down me-1"></i> Download Database Backup</a><div class="alert alert-light border mt-3 mb-0 small">Keep the JSON backup file private. It may contain customer information and staff password hashes.</div></div></div>
<div class="col-lg-7"><div class="settings-panel"><div class="settings-panel-head"><div><h3>Restore Backup</h3><p>Current business data will be replaced. Subscription, package and Super Admin controls are kept.</p></div><span class="settings-icon orange"><i class="bi bi-arrow-counterclockwise"></i></span></div><form method="post" enctype="multipart/form-data" onsubmit="return confirm('Restore this backup? Current shop data will be replaced.')"><?= csrf_field() ?><input type="hidden" name="action" value="restore"><div class="mb-3"><label class="form-label">MatrixPOS Backup File</label><input class="form-control" type="file" name="backup_file" accept="application/json,.json" required></div><div class="mb-3"><label class="form-label text-danger">Type RESTORE to confirm</label><input class="form-control" name="confirm_text" placeholder="RESTORE" required></div><button class="btn btn-danger"><i class="bi bi-cloud-arrow-up me-1"></i> Restore Database</button></form></div></div></div>
<?php if($serverBackups): ?><div class="mp-panel mt-4"><div class="mp-panel-head"><div><h3>Safety Copies</h3><p>Automatic server copies created immediately before a restore.</p></div></div><div class="table-responsive"><table class="table"><thead><tr><th>File</th><th>Date</th><th>Size</th></tr></thead><tbody><?php foreach($serverBackups as $b): ?><tr><td><?= e($b['name']) ?></td><td><?= e(date('Y-m-d H:i:s',$b['time'])) ?></td><td><?= e(number_format($b['size']/1024,1)) ?> KB</td></tr><?php endforeach; ?></tbody></table></div></div><?php endif; ?>
<?php html_footer(); ?>
