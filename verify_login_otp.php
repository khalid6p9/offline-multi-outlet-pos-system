<?php
require_once __DIR__ . '/app/bootstrap.php';
if (current_user()) redirect('dashboard.php');
$uid=(int)($_SESSION['pending_2fa_user_id']??0);
if($uid<=0) redirect('login.php');
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    verify_csrf();
    $otp=preg_replace('/\D+/','',(string)($_POST['otp']??''));
    $stmt=db()->prepare('SELECT * FROM login_2fa_otps WHERE user_id=? AND used_at IS NULL AND expires_at>=NOW() ORDER BY id DESC LIMIT 1');$stmt->execute([$uid]);$row=$stmt->fetch();
    if(!$row || strlen($otp)!==6 || !hash_equals((string)$row['otp_hash'],hash('sha256',$otp))){$error='Invalid or expired OTP.';}
    else{
        db()->beginTransaction();
        try{
            db()->prepare('UPDATE login_2fa_otps SET used_at=NOW() WHERE id=?')->execute([(int)$row['id']]);
            $stmt=db()->prepare('SELECT * FROM users WHERE id=? AND status="active" LIMIT 1');$stmt->execute([$uid]);$user=$stmt->fetch();
            if(!$user)throw new Exception('Account is not active.');
            $_SESSION['user_id']=$uid;$_SESSION['last_activity']=time();
            $dest=(string)($_SESSION['pending_2fa_destination']??login_destination($user));
            unset($_SESSION['pending_2fa_user_id'],$_SESSION['pending_2fa_email'],$_SESSION['pending_2fa_destination'],$_SESSION['pending_2fa_dev_otp']);
            log_activity(!empty($user['company_id'])?(int)$user['company_id']:null,$uid,'login_2fa','User logged in with 2FA.');
            db()->commit();redirect($dest);
        }catch(Throwable $e){if(db()->inTransaction())db()->rollBack();$error=$e->getMessage();}
    }
}
$devOtp=(string)($_SESSION['pending_2fa_dev_otp']??'');
html_header('Verify Login OTP');
?>
<div class="row justify-content-center align-items-center" style="min-height:75vh"><div class="col-md-6 col-lg-4"><div class="card"><div class="card-body p-4 p-lg-5"><div class="settings-icon purple mb-3"><i class="bi bi-shield-check"></i></div><h3>Two-Factor Verification</h3><p class="text-muted">Enter the 6-digit OTP sent to your account email.</p><?php if($devOtp): ?><div class="alert alert-warning"><b>Local testing OTP:</b> <?= e($devOtp) ?></div><?php endif; ?><?php if($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?><form method="post"><?= csrf_field() ?><label class="form-label">6 Digit OTP</label><input class="form-control form-control-lg text-center" name="otp" maxlength="6" inputmode="numeric" required autofocus><button class="btn btn-primary w-100 mt-3">Verify & Login</button></form><div class="text-center mt-3"><a href="login.php" class="text-decoration-none">Back to login</a></div></div></div></div></div>
<?php html_footer(); ?>
