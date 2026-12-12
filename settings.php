<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager']);
require_active_subscription();
verify_csrf();
$cid = (int)company_id();
$isOwner = (($user['role'] ?? '') === 'owner');
if (company_points_enabled($cid)) maybe_reset_points($cid);

$allowedSections = ['business','printer','invoice','tax','backup','security','integrations','system','points','data-reset'];
$section = (string)($_GET['section'] ?? $_POST['return_section'] ?? 'business');
if (!in_array($section,$allowedSections,true)) $section='business';

function setting_on(string $name): string { return isset($_POST[$name]) ? '1' : '0'; }
function setting_redirect(string $section): void { redirect('settings.php?section=' . urlencode($section)); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'business') {
            $name = trim((string)($_POST['business_name'] ?? ''));
            if ($name === '') throw new Exception('Business name is required.');
            $currencyCode = strtoupper(trim((string)($_POST['currency_code'] ?? 'BDT')));
            $currencyList = currency_catalog();
            if (!isset($currencyList[$currencyCode])) $currencyCode = 'BDT';
            $currency = currency_symbol_for($currencyCode);
            $timezone = trim((string)($_POST['timezone'] ?? 'Asia/Dhaka'));
            if (!in_array($timezone,timezone_identifiers_list(),true)) $timezone='Asia/Dhaka';
            $language = trim((string)($_POST['language'] ?? 'en'));
            if (!array_key_exists($language, supported_languages())) $language = 'en';
            $dateFormat = in_array(($_POST['date_format'] ?? 'd/m/Y'),['d/m/Y','m/d/Y','Y-m-d','d M Y'],true) ? $_POST['date_format'] : 'd/m/Y';
            $timeFormat = in_array(($_POST['time_format'] ?? '12'),['12','24'],true) ? $_POST['time_format'] : '12';
            $stmt = db()->prepare('SELECT logo FROM companies WHERE id=?'); $stmt->execute([$cid]); $oldLogo=(string)($stmt->fetchColumn() ?: '');
            $logo = $oldLogo;
            if (isset($_POST['remove_logo'])) $logo='';
            $uploaded = save_uploaded_company_logo('business_logo',$cid);
            if ($uploaded) $logo=$uploaded;
            db()->prepare('UPDATE companies SET name=?,phone=?,address=?,logo=?,currency=? WHERE id=?')->execute([
                $name, trim((string)($_POST['phone'] ?? '')), trim((string)($_POST['address'] ?? '')), $logo, $currency, $cid
            ]);
            save_company_prefs($cid,[
                'business_email'=>trim((string)($_POST['business_email'] ?? '')),
                'business_website'=>trim((string)($_POST['business_website'] ?? '')),
                'currency_code'=>$currencyCode,'timezone'=>$timezone,'language'=>$language,'date_format'=>$dateFormat,'time_format'=>$timeFormat
            ]);
            log_activity($cid,(int)$user['id'],'settings_business','Business settings updated.');
            flash('success','Business settings updated successfully.');
            setting_redirect('business');
        }
        if ($action === 'printer') {
            $type = in_array(($_POST['printer_type'] ?? 'thermal'),['thermal','a4'],true) ? $_POST['printer_type'] : 'thermal';
            $width = in_array(($_POST['receipt_width'] ?? '80mm'),['58mm','80mm','A4'],true) ? $_POST['receipt_width'] : '80mm';
            db()->prepare('UPDATE companies SET receipt_width=? WHERE id=?')->execute([$width,$cid]);
            save_company_prefs($cid,[
                'printer_type'=>$type,'thermal_printer_enabled'=>setting_on('thermal_printer_enabled'),'a4_printer_enabled'=>setting_on('a4_printer_enabled'),
                'auto_print'=>setting_on('auto_print'),'kitchen_printer'=>setting_on('kitchen_printer'),'cash_drawer'=>setting_on('cash_drawer')
            ]);
            log_activity($cid,(int)$user['id'],'settings_printer','Printer settings updated.');
            flash('success','Printer settings saved.'); setting_redirect('printer');
        }
        if ($action === 'invoice') {
            db()->prepare('UPDATE companies SET invoice_footer=? WHERE id=?')->execute([trim((string)($_POST['invoice_footer'] ?? '')),$cid]);
            save_company_prefs($cid,[
                'invoice_show_logo'=>setting_on('invoice_show_logo'),'invoice_show_name'=>setting_on('invoice_show_name'),
                'invoice_show_address'=>setting_on('invoice_show_address'),'invoice_qr_enabled'=>setting_on('invoice_qr_enabled'),
                'invoice_qr_content'=>in_array(($_POST['invoice_qr_content'] ?? 'invoice'),['invoice','website','custom'],true)?$_POST['invoice_qr_content']:'invoice',
                'invoice_qr_custom'=>trim((string)($_POST['invoice_qr_custom'] ?? ''))
            ]);
            log_activity($cid,(int)$user['id'],'settings_invoice','Invoice settings updated.');
            flash('success','Invoice settings saved.'); setting_redirect('invoice');
        }
        if ($action === 'tax') {
            $vat=max(0,min(100,(float)($_POST['vat_percent'] ?? 0)));
            $gst=max(0,min(100,(float)($_POST['gst_percent'] ?? 0)));
            $mode=in_array(($_POST['tax_mode'] ?? 'exclusive'),['inclusive','exclusive'],true)?$_POST['tax_mode']:'exclusive';
            save_company_prefs($cid,['vat_percent'=>$vat,'gst_percent'=>$gst,'multiple_tax'=>setting_on('multiple_tax'),'tax_mode'=>$mode]);
            log_activity($cid,(int)$user['id'],'settings_tax','Tax settings updated.');
            flash('success','Tax settings saved.'); setting_redirect('tax');
        }
        if ($action === 'backup_settings') {
            if (!$isOwner) throw new Exception('Only shop owner can change backup settings.');
            $frequency=in_array(($_POST['auto_backup_frequency'] ?? 'daily'),['daily','weekly','monthly'],true)?$_POST['auto_backup_frequency']:'daily';
            save_company_prefs($cid,['auto_backup'=>setting_on('auto_backup'),'auto_backup_frequency'=>$frequency]);
            log_activity($cid,(int)$user['id'],'settings_backup','Backup settings updated.');
            flash('success','Backup settings saved.'); setting_redirect('backup');
        }
        if ($action === 'security') {
            if (!$isOwner) throw new Exception('Only shop owner can change security settings.');
            $minutes=max(0,min(1440,(int)($_POST['auto_logout_minutes'] ?? 60)));
            $attempts=max(3,min(10,(int)($_POST['max_login_attempts'] ?? 5)));
            save_company_prefs($cid,['two_factor_enabled'=>setting_on('two_factor_enabled'),'auto_logout_minutes'=>$minutes,'max_login_attempts'=>$attempts]);
            $current=(string)($_POST['current_password'] ?? ''); $new=(string)($_POST['new_password'] ?? ''); $confirm=(string)($_POST['confirm_password'] ?? '');
            if ($current!=='' || $new!=='' || $confirm!=='') {
                if (!password_verify($current,(string)$user['password_hash'])) throw new Exception('Current password is incorrect.');
                if (strlen($new)<8) throw new Exception('New password must be at least 8 characters.');
                if ($new!==$confirm) throw new Exception('New password confirmation does not match.');
                db()->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([password_hash($new,PASSWORD_DEFAULT),(int)$user['id']]);
                log_client_change($cid,(int)$user['id'],(int)$user['id'],'owner_password','********','********','Owner changed password from Security Settings');
                log_activity($cid,(int)$user['id'],'password_change','Password changed from Security Settings.');
            }
            log_activity($cid,(int)$user['id'],'settings_security','Security settings updated.');
            flash('success','Security settings updated.'); setting_redirect('security');
        }
        if ($action === 'integrations') {
            if (!$isOwner) throw new Exception('Only shop owner can change integration settings.');
            $prefs = company_prefs($cid);
            $smtpPass=(string)($_POST['smtp_password'] ?? ''); if ($smtpPass==='') $smtpPass=(string)$prefs['smtp_password'];
            save_company_prefs($cid,[
                'barcode_scanner'=>setting_on('barcode_scanner'),'qr_scanner'=>setting_on('qr_scanner'),
                'payment_gateway'=>trim((string)($_POST['payment_gateway'] ?? 'none')),'payment_gateway_key'=>trim((string)($_POST['payment_gateway_key'] ?? '')),
                'payment_gateway_secret'=>trim((string)($_POST['payment_gateway_secret'] ?? '')),
                'sms_api_url'=>trim((string)($_POST['sms_api_url'] ?? '')),'sms_api_key'=>trim((string)($_POST['sms_api_key'] ?? '')),
                'whatsapp_api_url'=>trim((string)($_POST['whatsapp_api_url'] ?? '')),'whatsapp_api_token'=>trim((string)($_POST['whatsapp_api_token'] ?? '')),
                'whatsapp_phone_id'=>trim((string)($_POST['whatsapp_phone_id'] ?? '')),
                'smtp_host'=>trim((string)($_POST['smtp_host'] ?? '')),'smtp_port'=>max(1,(int)($_POST['smtp_port'] ?? 587)),
                'smtp_username'=>trim((string)($_POST['smtp_username'] ?? '')),'smtp_password'=>$smtpPass,
                'smtp_encryption'=>in_array(($_POST['smtp_encryption'] ?? 'tls'),['tls','ssl','none'],true)?$_POST['smtp_encryption']:'tls',
                'smtp_from_email'=>trim((string)($_POST['smtp_from_email'] ?? '')),'smtp_from_name'=>trim((string)($_POST['smtp_from_name'] ?? app_name()))
            ]);
            log_activity($cid,(int)$user['id'],'settings_integrations','API and integration settings updated.');
            flash('success','API & integration settings saved.'); setting_redirect('integrations');
        }
        if ($action === 'system') {
            if (!$isOwner) throw new Exception('Only shop owner can change system settings.');
            $color=trim((string)($_POST['primary_color'] ?? '#4f46e5')); if(!preg_match('/^#[0-9a-fA-F]{6}$/',$color)) $color='#4f46e5';
            $dashboard=in_array(($_POST['default_dashboard'] ?? 'dashboard.php'),['dashboard.php','pos.php','reports.php'],true)?$_POST['default_dashboard']:'dashboard.php';
            $decimals=max(0,min(4,(int)($_POST['decimal_points'] ?? 2)));
            db()->prepare('UPDATE companies SET primary_color=? WHERE id=?')->execute([$color,$cid]);
            save_company_prefs($cid,['dark_mode'=>setting_on('dark_mode'),'default_dashboard'=>$dashboard,'decimal_points'=>$decimals,'license_key'=>trim((string)($_POST['license_key'] ?? ''))]);
            log_activity($cid,(int)$user['id'],'settings_system','System settings updated.');
            flash('success','System settings saved.'); setting_redirect('system');
        }
        if ($action === 'clear_cache') {
            if (!$isOwner) throw new Exception('Only shop owner can clear cache.');
            $cacheDir=MATRIXPOS_ROOT.'/cache'; $deleted=0;
            if (is_dir($cacheDir)) foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cacheDir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $f){ if($f->isFile() && @unlink($f->getPathname()))$deleted++; }
            log_activity($cid,(int)$user['id'],'cache_clear','Application cache cleared.', ['files'=>$deleted]);
            flash('success','Application cache cleared. Press Ctrl + F5 once to refresh browser assets.'); setting_redirect('system');
        }
        if ($action === 'points') {
            if (!company_points_allowed($cid)) throw new Exception('Point system is disabled by Super Admin for this shop.');
            $enabled=isset($_POST['point_enabled'])?1:0; $amount=max(1,(float)($_POST['points_per_amount']??100)); $months=max(1,min(36,(int)($_POST['point_reset_months']??3)));
            $next=trim((string)($_POST['point_next_reset_at']??'')); if(!$next)$next=next_point_reset_date($months);
            db()->prepare('UPDATE companies SET point_enabled=?,points_per_amount=?,point_reset_months=?,point_next_reset_at=? WHERE id=?')->execute([$enabled,$amount,$months,$next,$cid]);
            log_activity($cid,(int)$user['id'],'settings_points','Customer point settings updated.');
            flash('success','Point settings updated.'); setting_redirect('points');
        }
        if ($action === 'reset_points') {
            if (!company_points_allowed($cid)) throw new Exception('Point system is disabled by Super Admin for this shop.');
            maybe_reset_points($cid,true); log_activity($cid,(int)$user['id'],'points_reset','All customer points reset.');
            flash('success','All customer points reset successfully.'); setting_redirect('points');
        }
        if ($action === 'reset_shop_data') {
            if (!$isOwner) throw new Exception('Only shop owner can reset shop data.');
            if (!shop_data_reset_enabled($cid)) throw new Exception('Shop data reset is not enabled.');
            $mode=$_POST['reset_mode']??'selected';
            if($mode==='full'){
                if(trim((string)($_POST['confirm_text']??''))!=='RESET')throw new Exception('Type RESET to confirm full shop reset.');
                $modules=['sales','purchases','expenses','customers','products','categories','suppliers','terminals','staff'];
                $message='Full shop data reset completed.';
            } else { $modules=$_POST['modules']??[]; if(!is_array($modules))$modules=[]; $message='Selected shop data reset completed.'; }
            $summary=reset_shop_data($cid,$modules); log_activity($cid,(int)$user['id'],'shop_data_reset',$message,$summary);
            flash('success',$message); setting_redirect('data-reset');
        }
    } catch(Throwable $e) {
        flash('error',$e->getMessage()); setting_redirect($section);
    }
}

$stmt=db()->prepare('SELECT * FROM companies WHERE id=?');$stmt->execute([$cid]);$c=$stmt->fetch();
$prefs=company_prefs($cid);
$currencyCatalog=currency_catalog();
$timezoneCatalog=timezone_catalog();
$languageCatalog=supported_languages();
$currentCurrencyInfo=currency_info((string)($prefs['currency_code']??'BDT'));
$currentTimezone=(string)($prefs['timezone']??'Asia/Dhaka');
$currentTimezoneLabel=$currentTimezone;
foreach($timezoneCatalog as $tzRow){if(($tzRow['id']??'')===$currentTimezone){$currentTimezoneLabel=(string)$tzRow['label'];break;}}
$stmt=db()->prepare('SELECT COUNT(*) total_customers,COALESCE(SUM(points_balance),0) total_points FROM customers WHERE company_id=? AND status="active"');$stmt->execute([$cid]);$pointStats=$stmt->fetch();
$dataResetEnabled=shop_data_reset_enabled($cid);$pointSystemAllowed=company_points_allowed($cid);
$sections=[
 'business'=>['Business Settings','bi-shop-window','Shop identity, contact details and regional preferences'],
 'printer'=>['Printer Settings','bi-printer','Receipt size, auto print and connected POS hardware'],
 'invoice'=>['Invoice Settings','bi-receipt-cutoff','Invoice branding, shop details and QR code options'],
 'tax'=>['Tax Settings','bi-percent','VAT, GST and inclusive or exclusive tax rules'],
 'backup'=>['Backup & Restore','bi-database-check','Download, restore and schedule business data backups'],
 'security'=>['Security Settings','bi-shield-lock','Password, 2FA, auto logout and account activity'],
 'integrations'=>['API & Integration','bi-plug','Scanners, payment gateways, SMS, WhatsApp and SMTP'],
 'system'=>['System Settings','bi-sliders','Theme, dashboard, decimal, cache, version and license']
];
if($pointSystemAllowed)$sections['points']=['Customer Points','bi-gift','Point earning, redemption and automatic reset controls'];
if($isOwner && $dataResetEnabled)$sections['data-reset']=['Shop Data Reset','bi-exclamation-triangle','Reset full shop data or only selected business modules'];
if(!isset($sections[$section]))$section='business';
html_header('Settings');
?>
<div class="mp-page-head mb-4"><div><h1>Settings</h1><p>Configure your business, printer, invoice, security, integrations and system preferences.</p></div><span class="badge text-bg-<?= ($c['status']??'active')==='active'?'success':'danger' ?>">Subscription: <?= e($c['subscription_expires_at'] ?: 'No expiry') ?></span></div>
<style>
/* Critical settings menu styles are kept here so the new layout appears immediately even when an old CSS file is cached. */
.settings-menu-wrap{margin-bottom:24px}
.settings-menu-head{display:flex;align-items:center;justify-content:space-between;gap:14px;margin-bottom:13px}
.settings-menu-head h5{margin:0;font-size:15px;font-weight:800;letter-spacing:-.02em}
.settings-menu-head span{font-size:12px;color:#667085}
.settings-menu-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:13px}
.settings-menu-card{position:relative;display:flex;align-items:center;gap:13px;min-height:92px;padding:16px;border:1px solid #e4e9f2;border-radius:18px;background:linear-gradient(180deg,#fff 0%,#fbfcff 100%);color:#344054;box-shadow:0 9px 24px rgba(16,24,40,.045);transition:transform .18s ease,border-color .18s ease,box-shadow .18s ease,background .18s ease;overflow:hidden}
.settings-menu-card:after{content:'';position:absolute;width:76px;height:76px;border-radius:50%;right:-38px;bottom:-42px;background:rgba(79,70,229,.045)}
.settings-menu-card:hover{color:#344054;transform:translateY(-2px);border-color:#cbd3ff;box-shadow:0 16px 34px rgba(79,70,229,.10)}
.settings-menu-card.active{color:#352a8f;border-color:#bfc5ff;background:linear-gradient(135deg,#f6f4ff 0%,#fbf9ff 55%,#f3f7ff 100%);box-shadow:0 16px 34px rgba(79,70,229,.13),inset 0 0 0 1px rgba(79,70,229,.04)}
.settings-menu-card.active:before{content:'';position:absolute;left:0;top:13px;bottom:13px;width:4px;border-radius:0 6px 6px 0;background:linear-gradient(180deg,#4f46e5,#8b5cf6)}
.settings-menu-icon{width:48px;height:48px;flex:0 0 48px;border-radius:15px;display:grid;place-items:center;font-size:20px;color:#4f46e5;background:linear-gradient(135deg,#eef2ff,#f3e8ff);border:1px solid #e2e5ff;box-shadow:0 8px 18px rgba(79,70,229,.10)}
.settings-menu-card:nth-child(2) .settings-menu-icon{color:#7c3aed;background:linear-gradient(135deg,#f5edff,#eee9ff)}
.settings-menu-card:nth-child(3) .settings-menu-icon{color:#0f9f6e;background:linear-gradient(135deg,#e9fff5,#e6faf4);border-color:#d4f3e7}
.settings-menu-card:nth-child(4) .settings-menu-icon{color:#f97316;background:linear-gradient(135deg,#fff4e8,#ffedd5);border-color:#ffe0bd}
.settings-menu-card:nth-child(5) .settings-menu-icon{color:#2563eb;background:linear-gradient(135deg,#eaf3ff,#edf6ff);border-color:#d7e9ff}
.settings-menu-card:nth-child(6) .settings-menu-icon{color:#e11d48;background:linear-gradient(135deg,#fff0f4,#ffe8ee);border-color:#ffd6e1}
.settings-menu-card:nth-child(7) .settings-menu-icon{color:#0891b2;background:linear-gradient(135deg,#e9fbff,#e6f8fb);border-color:#d2f0f5}
.settings-menu-card:nth-child(8) .settings-menu-icon{color:#8b5cf6;background:linear-gradient(135deg,#f4efff,#eee9ff);border-color:#e1d8ff}
.settings-menu-copy{min-width:0;position:relative;z-index:1}
.settings-menu-copy b{display:block;color:#101828;font-size:14px;font-weight:800;line-height:1.2;margin-bottom:5px}
.settings-menu-copy small{display:block;color:#667085;font-size:11.5px;line-height:1.35}
.settings-menu-card.active .settings-menu-copy b{color:#4338ca}
.settings-menu-arrow{position:relative;z-index:1;margin-left:auto;color:#98a2b3;font-size:13px;flex:0 0 auto}
.settings-menu-card.active .settings-menu-arrow{color:#4f46e5}
.settings-content{min-width:0}
@media(max-width:1350px){.settings-menu-grid{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:980px){.settings-menu-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:620px){.settings-menu-grid{grid-template-columns:1fr}.settings-menu-card{min-height:82px;padding:14px}.settings-menu-head{align-items:flex-start;flex-direction:column;gap:3px}}
</style>
<div class="settings-menu-wrap">
  <div class="settings-menu-head"><h5><i class="bi bi-grid-1x2 me-1"></i> Settings Categories</h5><span>Select a category to configure your POS</span></div>
  <nav class="settings-menu-grid" aria-label="Settings categories">
    <?php foreach($sections as $key=>$item): ?>
      <a class="settings-menu-card <?= $section===$key?'active':'' ?>" href="settings.php?section=<?= e($key) ?>">
        <span class="settings-menu-icon"><i class="bi <?= e($item[1]) ?>"></i></span>
        <span class="settings-menu-copy"><b><?= e(tr($item[0],$item[0])) ?></b><small><?= e(tr($item[2] ?? '',$item[2] ?? '')) ?></small></span>
        <i class="bi bi-chevron-right settings-menu-arrow"></i>
      </a>
    <?php endforeach; ?>
  </nav>
</div>
<section class="settings-content">

<?php if($section==='business'): ?>
<div class="settings-panel"><div class="settings-panel-head"><div><h3>Business Settings</h3><p>Information used across dashboard, invoices and reports.</p></div><span class="settings-icon blue"><i class="bi bi-shop-window"></i></span></div>
<form method="post" enctype="multipart/form-data" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="business"><input type="hidden" name="return_section" value="business">
<div class="col-md-8"><label class="form-label">Business Name</label><input class="form-control" name="business_name" value="<?= e($c['name']) ?>" required></div>
<div class="col-md-4"><label class="form-label">Logo</label><input class="form-control" type="file" name="business_logo" accept="image/*"></div>
<?php if(company_logo_url($c['logo']??'')): ?><div class="col-12"><div class="logo-preview"><img src="<?= e(company_logo_url($c['logo'])) ?>" alt="Logo"><label class="form-check"><input class="form-check-input" type="checkbox" name="remove_logo"> Remove current logo</label></div></div><?php endif; ?>
<div class="col-md-6"><label class="form-label">Address</label><textarea class="form-control" name="address" rows="3"><?= e($c['address']) ?></textarea></div>
<div class="col-md-6"><div class="row g-3"><div class="col-12"><label class="form-label">Phone</label><input class="form-control" name="phone" value="<?= e($c['phone']) ?>"></div><div class="col-12"><label class="form-label">Email</label><input class="form-control" type="email" name="business_email" value="<?= e($prefs['business_email']) ?>"></div></div></div>
<div class="col-md-6"><label class="form-label">Website</label><input class="form-control" name="business_website" value="<?= e($prefs['business_website']) ?>" placeholder="https://example.com"></div>
<div class="col-md-6"><label class="form-label">Currency</label>
  <div class="mp-search-select" data-search-select data-empty-text="<?= e(tr('No results found','No results found')) ?>">
    <input type="hidden" name="currency_code" value="<?= e($currentCurrencyInfo['code']) ?>" data-search-value>
    <div class="mp-search-select-control"><i class="bi bi-cash-coin"></i><input type="text" value="<?= e($currentCurrencyInfo['code'].' — '.$currentCurrencyInfo['name'].' ('.$currentCurrencyInfo['symbol'].')') ?>" placeholder="<?= e(tr('Search country, currency name or code...','Search country, currency name or code...')) ?>" autocomplete="off" data-search-input><i class="bi bi-chevron-down ms-auto"></i></div>
    <div class="mp-search-select-menu" data-search-menu>
      <?php foreach($currencyCatalog as $cur): $curLabel=$cur['code'].' — '.$cur['name'].' ('.$cur['symbol'].')'; ?>
        <button type="button" class="mp-search-option" data-value="<?= e($cur['code']) ?>" data-label="<?= e($curLabel) ?>" data-search="<?= e(strtolower($curLabel.' '.$cur['countries'])) ?>"><span><b><?= e($cur['code']) ?></b><em><?= e($cur['symbol']) ?></em></span><div><strong><?= e($cur['name']) ?></strong><small><?= e($cur['countries'] ?: 'International / regional currency') ?></small></div><i class="bi bi-check2"></i></button>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="form-text">Search by country, currency name, ISO code or symbol.</div>
</div>
<div class="col-md-6"><label class="form-label">Time Zone</label>
  <div class="mp-search-select" data-search-select data-empty-text="<?= e(tr('No results found','No results found')) ?>">
    <input type="hidden" name="timezone" value="<?= e($currentTimezone) ?>" data-search-value>
    <div class="mp-search-select-control"><i class="bi bi-globe2"></i><input type="text" value="<?= e($currentTimezoneLabel) ?>" placeholder="<?= e(tr('Search time zone, city or region...','Search time zone, city or region...')) ?>" autocomplete="off" data-search-input><i class="bi bi-chevron-down ms-auto"></i></div>
    <div class="mp-search-select-menu" data-search-menu>
      <?php foreach($timezoneCatalog as $tz): ?>
        <button type="button" class="mp-search-option timezone-option" data-value="<?= e($tz['id']) ?>" data-label="<?= e($tz['label']) ?>" data-search="<?= e($tz['search']) ?>"><span><i class="bi bi-clock"></i></span><div><strong><?= e($tz['id']) ?></strong><small><?= e(str_replace($tz['id'].' ','',$tz['label'])) ?></small></div><i class="bi bi-check2"></i></button>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="form-text">All PHP/IANA time zones are available and searchable.</div>
</div>
<div class="col-md-4"><label class="form-label">Language</label><select class="form-select" name="language"><?php foreach($languageCatalog as $code=>$langInfo): ?><option value="<?= e($code) ?>" <?= ($prefs['language']??'en')===$code?'selected':'' ?>><?= e($langInfo['native'].' — '.$langInfo['name']) ?></option><?php endforeach; ?></select><div class="form-text">Choose your interface language</div></div>
<div class="col-md-4"><label class="form-label">Date Format</label><select class="form-select" name="date_format"><?php foreach(['d/m/Y'=>'DD/MM/YYYY','m/d/Y'=>'MM/DD/YYYY','Y-m-d'=>'YYYY-MM-DD','d M Y'=>'DD Mon YYYY'] as $v=>$l): ?><option value="<?= e($v) ?>" <?= $prefs['date_format']===$v?'selected':'' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
<div class="col-md-4"><label class="form-label">Time Format</label><select class="form-select" name="time_format"><option value="12" <?= $prefs['time_format']==='12'?'selected':'' ?>>12 Hour</option><option value="24" <?= $prefs['time_format']==='24'?'selected':'' ?>>24 Hour</option></select></div>
<div class="col-12"><button class="btn btn-primary"><i class="bi bi-save me-1"></i> Save Business Settings</button></div></form></div>

<?php elseif($section==='printer'): ?>
<div class="settings-panel"><div class="settings-panel-head"><div><h3>Printer Settings</h3><p>Choose receipt format and connected POS hardware behavior.</p></div><span class="settings-icon purple"><i class="bi bi-printer"></i></span></div>
<form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="printer"><input type="hidden" name="return_section" value="printer">
<div class="col-md-6"><label class="form-label">Default Printer</label><select class="form-select" name="printer_type"><option value="thermal" <?= $prefs['printer_type']==='thermal'?'selected':'' ?>>Thermal Printer</option><option value="a4" <?= $prefs['printer_type']==='a4'?'selected':'' ?>>A4 Printer</option></select></div>
<div class="col-md-6"><label class="form-label">Receipt Size</label><select class="form-select" name="receipt_width"><option value="58mm" <?= ($c['receipt_width']??'')==='58mm'?'selected':'' ?>>58mm</option><option value="80mm" <?= ($c['receipt_width']??'80mm')==='80mm'?'selected':'' ?>>80mm</option><option value="A4" <?= ($c['receipt_width']??'')==='A4'?'selected':'' ?>>A4</option></select></div>
<?php $toggles=[['thermal_printer_enabled','Thermal Printer','Enable thermal receipt printing'],['a4_printer_enabled','A4 Printer','Enable A4 invoice printing'],['auto_print','Auto Print','Automatically open print dialog after a sale'],['kitchen_printer','Kitchen Printer','Enable kitchen order printer option'],['cash_drawer','Cash Drawer','Enable cash drawer integration option']]; foreach($toggles as $t): ?><div class="col-md-6"><label class="setting-toggle-card"><div><b><?= e($t[1]) ?></b><small><?= e($t[2]) ?></small></div><span class="form-check form-switch"><input class="form-check-input" type="checkbox" name="<?= e($t[0]) ?>" <?= $prefs[$t[0]]==='1'?'checked':'' ?>></span></label></div><?php endforeach; ?>
<div class="col-12"><div class="alert alert-light border mb-0"><i class="bi bi-info-circle me-1"></i> Printer/cash drawer hardware still needs its Windows driver or browser print setup.</div></div>
<div class="col-12"><button class="btn btn-primary"><i class="bi bi-save me-1"></i> Save Printer Settings</button></div></form></div>

<?php elseif($section==='invoice'): ?>
<div class="settings-panel"><div class="settings-panel-head"><div><h3>Invoice Settings</h3><p>Control the business identity and QR information printed on receipts.</p></div><span class="settings-icon green"><i class="bi bi-receipt-cutoff"></i></span></div>
<form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="invoice"><input type="hidden" name="return_section" value="invoice">
<?php foreach([['invoice_show_logo','Shop Logo','Show uploaded business logo'],['invoice_show_name','Shop Name','Show business name'],['invoice_show_address','Address','Show business address'],['invoice_qr_enabled','QR Code','Print a QR code at the bottom']] as $t): ?><div class="col-md-6"><label class="setting-toggle-card"><div><b><?= e($t[1]) ?></b><small><?= e($t[2]) ?></small></div><span class="form-check form-switch"><input class="form-check-input" type="checkbox" name="<?= e($t[0]) ?>" <?= $prefs[$t[0]]==='1'?'checked':'' ?>></span></label></div><?php endforeach; ?>
<div class="col-md-6"><label class="form-label">QR Code Content</label><select class="form-select" name="invoice_qr_content"><option value="invoice" <?= $prefs['invoice_qr_content']==='invoice'?'selected':'' ?>>Invoice Number</option><option value="website" <?= $prefs['invoice_qr_content']==='website'?'selected':'' ?>>Business Website</option><option value="custom" <?= $prefs['invoice_qr_content']==='custom'?'selected':'' ?>>Custom Text/Link</option></select></div>
<div class="col-md-6"><label class="form-label">Custom QR Text / Link</label><input class="form-control" name="invoice_qr_custom" value="<?= e(company_pref($cid,'invoice_qr_custom','')) ?>"></div>
<div class="col-12"><label class="form-label">Invoice Footer</label><input class="form-control" name="invoice_footer" value="<?= e($c['invoice_footer']) ?>" placeholder="Thank you for shopping with us"></div>
<div class="col-12"><button class="btn btn-primary"><i class="bi bi-save me-1"></i> Save Invoice Settings</button></div></form></div>

<?php elseif($section==='tax'): ?>
<div class="settings-panel"><div class="settings-panel-head"><div><h3>Tax Settings</h3><p>Keep VAT/GST rules ready for your billing configuration.</p></div><span class="settings-icon orange"><i class="bi bi-percent"></i></span></div>
<form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="tax"><input type="hidden" name="return_section" value="tax">
<div class="col-md-4"><label class="form-label">VAT %</label><input class="form-control" type="number" min="0" max="100" step="0.01" name="vat_percent" value="<?= e($prefs['vat_percent']) ?>"></div>
<div class="col-md-4"><label class="form-label">GST %</label><input class="form-control" type="number" min="0" max="100" step="0.01" name="gst_percent" value="<?= e($prefs['gst_percent']) ?>"></div>
<div class="col-md-4"><label class="form-label">Tax Calculation</label><select class="form-select" name="tax_mode"><option value="exclusive" <?= $prefs['tax_mode']==='exclusive'?'selected':'' ?>>Tax Exclusive</option><option value="inclusive" <?= $prefs['tax_mode']==='inclusive'?'selected':'' ?>>Tax Inclusive</option></select></div>
<div class="col-md-6"><label class="setting-toggle-card"><div><b>Multiple Tax</b><small>Use VAT and GST together</small></div><span class="form-check form-switch"><input class="form-check-input" type="checkbox" name="multiple_tax" <?= $prefs['multiple_tax']==='1'?'checked':'' ?>></span></label></div>
<div class="col-12"><div class="alert alert-warning mb-0"><b>Note:</b> These tax rules are saved centrally. Apply them to POS billing only after your local VAT/GST invoice requirement is finalized.</div></div>
<div class="col-12"><button class="btn btn-primary"><i class="bi bi-save me-1"></i> Save Tax Settings</button></div></form></div>

<?php elseif($section==='backup'): ?>
<div class="settings-panel"><div class="settings-panel-head"><div><h3>Backup & Restore</h3><p>Download a shop data backup and restore it when required.</p></div><span class="settings-icon blue"><i class="bi bi-database-check"></i></span></div>
<?php if(!$isOwner): ?><div class="alert alert-warning">Only Shop Owner can download or restore database backup.</div><?php else: ?>
<div class="row g-3 mb-4"><div class="col-md-6"><div class="backup-action-card"><span class="settings-icon green"><i class="bi bi-cloud-arrow-down"></i></span><div><h5>Database Backup</h5><p>Download this shop's business data and settings.</p><a class="btn btn-outline-primary" href="backup.php?action=download"><i class="bi bi-download me-1"></i> Download Backup</a></div></div></div><div class="col-md-6"><div class="backup-action-card"><span class="settings-icon orange"><i class="bi bi-cloud-arrow-up"></i></span><div><h5>Restore</h5><p>Upload a MatrixPOS backup file and restore shop data.</p><a class="btn btn-outline-dark" href="backup.php"><i class="bi bi-arrow-counterclockwise me-1"></i> Open Restore</a></div></div></div></div>
<form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="backup_settings"><input type="hidden" name="return_section" value="backup">
<div class="col-md-6"><label class="setting-toggle-card"><div><b>Auto Backup</b><small>Save the preferred automatic backup schedule</small></div><span class="form-check form-switch"><input class="form-check-input" type="checkbox" name="auto_backup" <?= $prefs['auto_backup']==='1'?'checked':'' ?>></span></label></div>
<div class="col-md-6"><label class="form-label">Auto Backup Frequency</label><select class="form-select" name="auto_backup_frequency"><option value="daily" <?= $prefs['auto_backup_frequency']==='daily'?'selected':'' ?>>Daily</option><option value="weekly" <?= $prefs['auto_backup_frequency']==='weekly'?'selected':'' ?>>Weekly</option><option value="monthly" <?= $prefs['auto_backup_frequency']==='monthly'?'selected':'' ?>>Monthly</option></select></div>
<div class="col-12"><div class="alert alert-light border"><i class="bi bi-clock-history me-1"></i> Automatic backup execution needs a hosting Cron Job. This page saves the schedule; manual backup works immediately.</div></div>
<div class="col-12"><button class="btn btn-primary">Save Backup Settings</button></div></form><?php endif; ?></div>

<?php elseif($section==='security'): ?>
<div class="settings-panel"><div class="settings-panel-head"><div><h3>Security Settings</h3><p>Protect account access and review important activity.</p></div><span class="settings-icon red"><i class="bi bi-shield-lock"></i></span></div>
<?php if(!$isOwner): ?><div class="alert alert-warning">Only Shop Owner can change shop-wide security settings.</div><?php else: ?>
<form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="security"><input type="hidden" name="return_section" value="security">
<div class="col-md-6"><label class="setting-toggle-card"><div><b>Two-Factor Authentication (2FA)</b><small>Email OTP will be required after password login</small></div><span class="form-check form-switch"><input class="form-check-input" type="checkbox" name="two_factor_enabled" <?= $prefs['two_factor_enabled']==='1'?'checked':'' ?>></span></label></div>
<div class="col-md-3"><label class="form-label">Auto Logout</label><select class="form-select" name="auto_logout_minutes"><?php foreach([0=>'Never',15=>'15 minutes',30=>'30 minutes',60=>'1 hour',120=>'2 hours'] as $v=>$l): ?><option value="<?= e($v) ?>" <?= (int)$prefs['auto_logout_minutes']===$v?'selected':'' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
<div class="col-md-3"><label class="form-label">Login Attempts</label><select class="form-select" name="max_login_attempts"><?php for($i=3;$i<=10;$i++): ?><option value="<?= $i ?>" <?= (int)$prefs['max_login_attempts']===$i?'selected':'' ?>><?= $i ?> attempts</option><?php endfor; ?></select></div>
<div class="col-12"><hr><h5>Change Password</h5></div>
<div class="col-md-4"><label class="form-label">Current Password</label><input class="form-control" type="password" name="current_password"></div><div class="col-md-4"><label class="form-label">New Password</label><input class="form-control" type="password" name="new_password" minlength="8"></div><div class="col-md-4"><label class="form-label">Confirm Password</label><input class="form-control" type="password" name="confirm_password" minlength="8"></div>
<div class="col-12 d-flex gap-2 flex-wrap"><button class="btn btn-primary"><i class="bi bi-shield-check me-1"></i> Save Security Settings</button><a class="btn btn-outline-dark" href="activity_log.php"><i class="bi bi-clock-history me-1"></i> Activity Log</a></div></form>
<div class="alert alert-light border mt-4 mb-0">2FA email delivery requires working server mail/SMTP. Test it before relying on it for live access.</div><?php endif; ?></div>

<?php elseif($section==='integrations'): ?>
<div class="settings-panel"><div class="settings-panel-head"><div><h3>API & Integration</h3><p>Store scanner, payment, messaging and SMTP connection details.</p></div><span class="settings-icon purple"><i class="bi bi-plug"></i></span></div>
<?php if(!$isOwner): ?><div class="alert alert-warning">Only Shop Owner can change integration credentials.</div><?php else: ?>
<form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="integrations"><input type="hidden" name="return_section" value="integrations">
<div class="col-md-6"><label class="setting-toggle-card"><div><b>Barcode Scanner</b><small>Enable barcode input workflow</small></div><span class="form-check form-switch"><input class="form-check-input" type="checkbox" name="barcode_scanner" <?= $prefs['barcode_scanner']==='1'?'checked':'' ?>></span></label></div><div class="col-md-6"><label class="setting-toggle-card"><div><b>QR Scanner</b><small>Enable QR input workflow</small></div><span class="form-check form-switch"><input class="form-check-input" type="checkbox" name="qr_scanner" <?= $prefs['qr_scanner']==='1'?'checked':'' ?>></span></label></div>
<div class="col-12"><h5 class="settings-subtitle">Payment Gateway</h5></div><div class="col-md-4"><label class="form-label">Gateway</label><select class="form-select" name="payment_gateway"><option value="none" <?= $prefs['payment_gateway']==='none'?'selected':'' ?>>None</option><option value="sslcommerz" <?= $prefs['payment_gateway']==='sslcommerz'?'selected':'' ?>>SSLCommerz</option><option value="bkash" <?= $prefs['payment_gateway']==='bkash'?'selected':'' ?>>bKash</option><option value="stripe" <?= $prefs['payment_gateway']==='stripe'?'selected':'' ?>>Stripe</option></select></div><div class="col-md-4"><label class="form-label">API Key / Store ID</label><input class="form-control" name="payment_gateway_key" value="<?= e($prefs['payment_gateway_key']) ?>"></div><div class="col-md-4"><label class="form-label">Secret</label><input class="form-control" type="password" name="payment_gateway_secret" value="<?= e($prefs['payment_gateway_secret']) ?>"></div>
<div class="col-12"><h5 class="settings-subtitle">SMS API</h5></div><div class="col-md-6"><label class="form-label">SMS API URL</label><input class="form-control" name="sms_api_url" value="<?= e($prefs['sms_api_url']) ?>"></div><div class="col-md-6"><label class="form-label">SMS API Key</label><input class="form-control" name="sms_api_key" value="<?= e($prefs['sms_api_key']) ?>"></div>
<div class="col-12"><h5 class="settings-subtitle">WhatsApp API</h5></div><div class="col-md-4"><label class="form-label">API URL</label><input class="form-control" name="whatsapp_api_url" value="<?= e($prefs['whatsapp_api_url']) ?>"></div><div class="col-md-4"><label class="form-label">Access Token</label><input class="form-control" type="password" name="whatsapp_api_token" value="<?= e($prefs['whatsapp_api_token']) ?>"></div><div class="col-md-4"><label class="form-label">Phone Number ID</label><input class="form-control" name="whatsapp_phone_id" value="<?= e($prefs['whatsapp_phone_id']) ?>"></div>
<div class="col-12"><h5 class="settings-subtitle">Email SMTP</h5></div><div class="col-md-4"><label class="form-label">SMTP Host</label><input class="form-control" name="smtp_host" value="<?= e($prefs['smtp_host']) ?>"></div><div class="col-md-2"><label class="form-label">Port</label><input class="form-control" type="number" name="smtp_port" value="<?= e($prefs['smtp_port']) ?>"></div><div class="col-md-2"><label class="form-label">Encryption</label><select class="form-select" name="smtp_encryption"><option value="tls" <?= $prefs['smtp_encryption']==='tls'?'selected':'' ?>>TLS</option><option value="ssl" <?= $prefs['smtp_encryption']==='ssl'?'selected':'' ?>>SSL</option><option value="none" <?= $prefs['smtp_encryption']==='none'?'selected':'' ?>>None</option></select></div><div class="col-md-4"><label class="form-label">SMTP Username</label><input class="form-control" name="smtp_username" value="<?= e($prefs['smtp_username']) ?>"></div><div class="col-md-4"><label class="form-label">SMTP Password</label><input class="form-control" type="password" name="smtp_password" placeholder="Leave blank to keep saved password"></div><div class="col-md-4"><label class="form-label">From Email</label><input class="form-control" type="email" name="smtp_from_email" value="<?= e($prefs['smtp_from_email']) ?>"></div><div class="col-md-4"><label class="form-label">From Name</label><input class="form-control" name="smtp_from_name" value="<?= e($prefs['smtp_from_name']) ?>"></div>
<div class="col-12"><div class="alert alert-light border mb-0">API credentials are saved for integration. Each provider still needs its own API request flow/webhook configuration before live transactions or messages can run.</div></div>
<div class="col-12"><button class="btn btn-primary"><i class="bi bi-save me-1"></i> Save Integrations</button></div></form><?php endif; ?></div>

<?php elseif($section==='system'): ?>
<div class="settings-panel"><div class="settings-panel-head"><div><h3>System Settings</h3><p>Personalize appearance and default application behavior.</p></div><span class="settings-icon orange"><i class="bi bi-sliders"></i></span></div>
<?php if(!$isOwner): ?><div class="alert alert-warning">Only Shop Owner can change system settings.</div><?php else: ?>
<form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="system"><input type="hidden" name="return_section" value="system">
<div class="col-md-6"><label class="setting-toggle-card"><div><b>Dark Mode</b><small>Use dark dashboard appearance</small></div><span class="form-check form-switch"><input class="form-check-input" type="checkbox" name="dark_mode" <?= $prefs['dark_mode']==='1'?'checked':'' ?>></span></label></div>
<div class="col-md-3"><label class="form-label">Theme Color</label><input class="form-control form-control-color w-100" type="color" name="primary_color" value="<?= e($c['primary_color']??'#4f46e5') ?>"></div><div class="col-md-3"><label class="form-label">Decimal Points</label><select class="form-select" name="decimal_points"><?php foreach([0,1,2,3,4] as $d): ?><option value="<?= $d ?>" <?= (int)$prefs['decimal_points']===$d?'selected':'' ?>><?= $d ?></option><?php endforeach; ?></select></div>
<div class="col-md-6"><label class="form-label">Default Dashboard</label><select class="form-select" name="default_dashboard"><option value="dashboard.php" <?= $prefs['default_dashboard']==='dashboard.php'?'selected':'' ?>>Dashboard Overview</option><option value="pos.php" <?= $prefs['default_dashboard']==='pos.php'?'selected':'' ?>>POS Sell</option><option value="reports.php" <?= $prefs['default_dashboard']==='reports.php'?'selected':'' ?>>Reports</option></select></div>
<div class="col-md-6"><label class="form-label">License Key</label><input class="form-control" name="license_key" value="<?= e($prefs['license_key']) ?>" placeholder="Enter license key"></div>
<div class="col-md-6"><label class="form-label">Version</label><input class="form-control" value="MatrixPOS <?= e($prefs['app_version']) ?>" readonly></div>
<div class="col-12 d-flex gap-2 flex-wrap"><button class="btn btn-primary"><i class="bi bi-save me-1"></i> Save System Settings</button></form><form method="post" onsubmit="return confirm('Clear application cache?')"><?= csrf_field() ?><input type="hidden" name="action" value="clear_cache"><input type="hidden" name="return_section" value="system"><button class="btn btn-outline-dark"><i class="bi bi-arrow-clockwise me-1"></i> Clear Cache</button></form></div><?php endif; ?></div>

<?php elseif($section==='points' && $pointSystemAllowed): ?>
<div class="settings-panel"><div class="settings-panel-head"><div><h3>Customer Point System</h3><p>Control point earning and automatic reset cycle.</p></div><span class="settings-icon purple"><i class="bi bi-gift"></i></span></div>
<div class="row g-3 mb-3"><div class="col-md-6"><div class="mini-stat"><div>Total Customers</div><b><?= e($pointStats['total_customers']??0) ?></b></div></div><div class="col-md-6"><div class="mini-stat"><div>Total Point Balance</div><b><?= e(number_format((float)($pointStats['total_points']??0),0)) ?></b></div></div></div>
<form method="post" class="row g-3"><?= csrf_field() ?><input type="hidden" name="action" value="points"><input type="hidden" name="return_section" value="points"><div class="col-12"><label class="setting-toggle-card"><div><b>Enable Point System</b><small>Customers can earn and redeem loyalty points</small></div><span class="form-check form-switch"><input class="form-check-input" type="checkbox" name="point_enabled" <?= (int)$c['point_enabled']===1?'checked':'' ?>></span></label></div><div class="col-md-6"><label class="form-label">1 Point For Every</label><input class="form-control" type="number" min="1" step="0.01" name="points_per_amount" value="<?= e($c['points_per_amount']) ?>"></div><div class="col-md-6"><label class="form-label">Auto Reset Every (Months)</label><input class="form-control" type="number" min="1" max="36" name="point_reset_months" value="<?= e($c['point_reset_months']) ?>"></div><div class="col-md-6"><label class="form-label">Last Reset</label><input class="form-control" value="<?= e($c['point_last_reset_at']?:'Never') ?>" readonly></div><div class="col-md-6"><label class="form-label">Next Reset Date</label><input class="form-control" type="date" name="point_next_reset_at" value="<?= e($c['point_next_reset_at']?:next_point_reset_date((int)$c['point_reset_months'])) ?>"></div><div class="col-12"><button class="btn btn-primary">Save Point Settings</button></div></form><hr><form method="post" onsubmit="return confirm('Reset all customer points now?')"><?= csrf_field() ?><input type="hidden" name="action" value="reset_points"><input type="hidden" name="return_section" value="points"><button class="btn btn-outline-danger">Reset All Points Now</button></form></div>

<?php elseif($section==='data-reset' && $isOwner && $dataResetEnabled): ?>
<div class="settings-panel border-danger-subtle"><div class="settings-panel-head"><div><h3 class="text-danger">Shop Data Reset</h3><p>Reset full shop data or selected modules. This action cannot be undone.</p></div><span class="settings-icon red"><i class="bi bi-exclamation-triangle"></i></span></div><div class="row g-3"><div class="col-lg-6"><div class="reset-box h-100"><h5>Reset Full Shop Data</h5><p class="text-muted">Sales, reports, customers, products, categories, purchases, expenses, suppliers, staff and terminals will be reset. Owner account, package and settings remain.</p><form method="post" onsubmit="return confirm('Full shop data reset করবেন?')"><?= csrf_field() ?><input type="hidden" name="action" value="reset_shop_data"><input type="hidden" name="return_section" value="data-reset"><input type="hidden" name="reset_mode" value="full"><label class="form-label text-danger">Type RESET to confirm</label><input class="form-control mb-2" name="confirm_text" required><button class="btn btn-danger w-100">Reset Full Shop Data</button></form></div></div><div class="col-lg-6"><div class="reset-box h-100"><h5>Reset Selected Data</h5><p class="text-muted">Select only the modules you want to remove.</p><form method="post" onsubmit="return confirm('Reset selected data?')"><?= csrf_field() ?><input type="hidden" name="action" value="reset_shop_data"><input type="hidden" name="return_section" value="data-reset"><input type="hidden" name="reset_mode" value="selected"><div class="row g-2 mb-3"><?php foreach(['sales'=>'Sales & Reports','purchases'=>'Purchases','expenses'=>'Expenses','customers'=>'Customers & Points','products'=>'Products & Inventory','categories'=>'Categories','suppliers'=>'Suppliers','terminals'=>'Terminals/Floors','staff'=>'Staff/Cashiers'] as $k=>$l): ?><div class="col-md-6"><label class="reset-check"><input type="checkbox" name="modules[]" value="<?= e($k) ?>"> <span><?= e($l) ?></span></label></div><?php endforeach; ?></div><button class="btn btn-outline-danger w-100">Reset Selected Data</button></form></div></div></div></div>
<?php endif; ?>

</section>
<script src="assets/js/search-select.js"></script>
<?php html_footer(); ?>
