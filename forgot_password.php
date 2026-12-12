<?php
require_once __DIR__ . '/app/bootstrap.php';
if (current_user()) redirect('dashboard.php');

function is_local_dev_request(): bool {
    $host = $_SERVER['HTTP_HOST'] ?? '';
    return str_contains($host, 'localhost') || str_contains($host, '127.0.0.1') || str_contains($host, '::1');
}

function send_reset_otp_email(string $to, string $name, string $otp): bool {
    $subject = app_name() . ' password reset OTP';
    $body = "Hello " . $name . ",\n\n" .
        "Your " . app_name() . " password reset OTP is: " . $otp . "\n\n" .
        "This OTP will expire in 10 minutes. If you did not request this, please contact your POS provider immediately.\n\n" .
        "Regards,\n" . app_name();
    $from = defined('APP_EMAIL_FROM') ? APP_EMAIL_FROM : ('no-reply@' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $headers = "From: " . $from . "\r\n" .
               "Reply-To: " . $from . "\r\n" .
               "X-Mailer: PHP/" . phpversion();
    try {
        return @mail($to, $subject, $body, $headers);
    } catch (Throwable $e) {
        return false;
    }
}

$step = 'request';
$emailValue = '';
$devOtp = '';
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? 'request';

    if ($action === 'request') {
        $email = trim((string)($_POST['email'] ?? ''));
        $emailValue = $email;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            $stmt = db()->prepare('SELECT u.*, c.name AS company_name FROM users u LEFT JOIN companies c ON c.id=u.company_id WHERE u.email=? AND u.status="active" LIMIT 1');
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            // Keep the public message generic, but send OTP only when the email exists.
            if ($user) {
                $otp = (string)random_int(100000, 999999);
                $hash = hash('sha256', $otp);
                $ip = $_SERVER['REMOTE_ADDR'] ?? '';
                $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
                $stmt = db()->prepare('INSERT INTO password_reset_otps (user_id, email, otp_hash, expires_at, ip_address, user_agent) VALUES (?,?,?,?,?,?)');
                $stmt->execute([(int)$user['id'], $email, $hash, date('Y-m-d H:i:s', time() + 600), $ip, $ua]);
                $sent = send_reset_otp_email($email, (string)$user['name'], $otp);
                if (!$sent && is_local_dev_request()) {
                    $devOtp = $otp;
                }
            }
            $step = 'verify';
            $message = 'If this email is registered, an OTP has been sent. Enter the OTP and your new password.';
        }
    } elseif ($action === 'reset') {
        $email = trim((string)($_POST['email'] ?? ''));
        $emailValue = $email;
        $otp = preg_replace('/\D+/', '', (string)($_POST['otp'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $password2 = (string)($_POST['password_confirm'] ?? '');
        $step = 'verify';

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Invalid email address.';
        } elseif (strlen($otp) !== 6) {
            $error = 'OTP must be 6 digits.';
        } elseif (strlen($password) < 8) {
            $error = 'New password must be at least 8 characters.';
        } elseif ($password !== $password2) {
            $error = 'Password confirmation does not match.';
        } else {
            $stmt = db()->prepare('SELECT pr.*, u.name AS user_name, u.role, u.company_id FROM password_reset_otps pr INNER JOIN users u ON u.id=pr.user_id WHERE pr.email=? AND pr.used_at IS NULL AND pr.expires_at >= NOW() ORDER BY pr.id DESC LIMIT 1');
            $stmt->execute([$email]);
            $row = $stmt->fetch();
            if (!$row || !hash_equals((string)$row['otp_hash'], hash('sha256', $otp))) {
                $error = 'Invalid or expired OTP.';
            } else {
                db()->beginTransaction();
                try {
                    $stmt = db()->prepare('UPDATE users SET password_hash=? WHERE id=?');
                    $stmt->execute([password_hash($password, PASSWORD_DEFAULT), (int)$row['user_id']]);
                    $stmt = db()->prepare('UPDATE password_reset_otps SET used_at=NOW() WHERE id=?');
                    $stmt->execute([(int)$row['id']]);
                    if (!empty($row['company_id']) && ($row['role'] ?? '') !== 'super_admin') {
                        log_client_change((int)$row['company_id'], (int)$row['user_id'], null, 'password', '[hidden]', 'Password reset by email OTP', 'Owner/staff password changed from forgot password flow');
                    }
                    db()->commit();
                    flash('success', 'Password changed successfully. Please login with your new password.');
                    redirect('login.php');
                } catch (Throwable $e) {
                    if (db()->inTransaction()) db()->rollBack();
                    $error = 'Could not reset password: ' . $e->getMessage();
                }
            }
        }
    }
}

html_header('Forgot Password');
?>
<div class="row justify-content-center align-items-center" style="min-height:75vh">
  <div class="col-md-7 col-lg-5">
    <div class="card"><div class="card-body p-4 p-lg-5">
      <div class="mb-3">
        <div class="d-inline-flex align-items-center justify-content-center rounded-4 bg-primary-subtle text-primary mb-3" style="width:52px;height:52px"><i class="bi bi-shield-lock fs-4"></i></div>
        <h3 class="mb-1">Forgot Password</h3>
        <p class="text-muted mb-0">OTP will be sent to the email used for the shop owner/staff account.</p>
      </div>
      <?php if ($message): ?><div class="alert alert-success"><?= e($message) ?></div><?php endif; ?>
      <?php if ($devOtp): ?><div class="alert alert-warning"><b>Local testing OTP:</b> <?= e($devOtp) ?><br><small>On live hosting, configure mail so this OTP goes to the account email.</small></div><?php endif; ?>
      <?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

      <?php if ($step === 'request'): ?>
      <form method="post" class="mt-3">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="request">
        <div class="mb-3"><label class="form-label">Account Email</label><input class="form-control" type="email" name="email" value="<?= e($emailValue) ?>" placeholder="example@email.com" required autofocus></div>
        <button class="btn btn-primary w-100">Send OTP</button>
        <div class="text-center mt-3"><a href="login.php" class="text-decoration-none">Back to login</a></div>
      </form>
      <?php else: ?>
      <form method="post" class="mt-3">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="reset">
        <div class="mb-3"><label class="form-label">Account Email</label><input class="form-control" type="email" name="email" value="<?= e($emailValue) ?>" required></div>
        <div class="mb-3"><label class="form-label">6 Digit OTP</label><input class="form-control" type="text" name="otp" inputmode="numeric" maxlength="6" placeholder="123456" required autofocus></div>
        <div class="mb-3"><label class="form-label">New Password</label><input class="form-control" type="password" name="password" minlength="8" required></div>
        <div class="mb-3"><label class="form-label">Confirm New Password</label><input class="form-control" type="password" name="password_confirm" minlength="8" required></div>
        <button class="btn btn-primary w-100">Verify OTP & Change Password</button>
        <div class="d-flex justify-content-between mt-3"><a href="forgot_password.php" class="text-decoration-none">Send OTP again</a><a href="login.php" class="text-decoration-none">Back to login</a></div>
      </form>
      <?php endif; ?>
      <div class="alert alert-light border mt-4 small mb-0"><b>Note:</b> For local XAMPP testing, PHP email may not send unless SMTP/mail is configured. On live hosting, use your domain email or SMTP settings.</div>
    </div></div>
  </div>
</div>
<?php html_footer(); ?>
