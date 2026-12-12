<?php
require_once __DIR__ . '/app/bootstrap.php';
if (current_user()) redirect('dashboard.php');
$error = '';
if (isset($_GET['installed'])) $installed = true;
if (isset($_GET['timeout'])) $timeoutMessage = true;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''),0,80);
    $stmt = db()->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    $maxAttempts = $user && !empty($user['company_id']) ? max(3,min(10,(int)company_pref((int)$user['company_id'],'max_login_attempts','5'))) : 5;
    if (login_attempt_locked($email,$ip,$maxAttempts,15)) {
        $error = 'Too many failed login attempts. Please wait 15 minutes or reset your password.';
    } elseif ($user && password_verify($password, (string)$user['password_hash']) && $user['status'] === 'active') {
        clear_login_attempts($email,$ip);
        $twoFactor = (($user['role'] ?? '') !== 'super_admin' && !empty($user['company_id']) && pref_bool((int)$user['company_id'],'two_factor_enabled',false));
        if ($twoFactor) {
            $otp=(string)random_int(100000,999999);
            db()->prepare('INSERT INTO login_2fa_otps (user_id,otp_hash,expires_at) VALUES (?,?,?)')->execute([(int)$user['id'],hash('sha256',$otp),date('Y-m-d H:i:s',time()+600)]);
            $_SESSION['pending_2fa_user_id']=(int)$user['id'];
            $_SESSION['pending_2fa_email']=$email;
            $_SESSION['pending_2fa_destination']=login_destination($user);
            $body="Hello {$user['name']},\n\nYour ".app_name()." login OTP is: {$otp}\n\nThis OTP expires in 10 minutes.\n\nIf this was not you, contact your POS provider.";
            $sent=send_simple_email($email,app_name().' login OTP',$body,(int)$user['company_id']);
            if(!$sent && is_local_request()) $_SESSION['pending_2fa_dev_otp']=$otp;
            log_activity((int)$user['company_id'],(int)$user['id'],'2fa_requested','Login OTP requested.');
            redirect('verify_login_otp.php');
        }
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['last_activity']=time();
        record_login_attempt($email,$ip,true);
        log_activity(!empty($user['company_id'])?(int)$user['company_id']:null,(int)$user['id'],'login','User logged in successfully.');
        redirect(login_destination($user));
    } else {
        record_login_attempt($email,$ip,false);
        $error = 'Invalid email or password.';
    }
}
html_header('Login');
?>
<div class="row justify-content-center align-items-center" style="min-height:75vh">
  <div class="col-md-5 col-lg-4">
    <div class="card"><div class="card-body p-4">
      <h3 class="fw-bold mb-1"><?= e(app_name()) ?></h3>
      <p class="text-muted">Login to your POS panel</p>
      <?php if (!empty($installed)): ?><div class="alert alert-success">Installed successfully. Login with your Super Admin account.</div><?php endif; ?>
      <?php if (!empty($timeoutMessage)): ?><div class="alert alert-warning">You were logged out automatically because the session was inactive.</div><?php endif; ?>
      <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
      <form method="post">
        <?= csrf_field() ?>
        <div class="mb-3"><label class="form-label">Email</label><input class="form-control" type="email" name="email" required autofocus></div>
        <div class="mb-2"><label class="form-label">Password</label><input class="form-control" type="password" name="password" required></div>
        <div class="d-flex justify-content-end mb-3"><a class="small text-decoration-none" href="forgot_password.php">Forgot password?</a></div>
        <button class="btn btn-dark w-100">Login</button>
      </form>
    </div></div>
  </div>
</div>
<?php html_footer(); ?>
