<?php
if (file_exists(__DIR__ . '/config.php')) {
    require_once __DIR__ . '/app/bootstrap.php';
    html_header('Already installed');
    echo '<div class="card"><div class="card-body"><h3>MatrixPOS already installed</h3><p>Delete config.php only if you want to reinstall.</p><a href="login.php" class="btn btn-primary">Go to Login</a></div></div>';
    html_footer();
    exit;
}
$error = '';
$success = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $appName = trim($_POST['app_name'] ?? 'MatrixPOS Professional');
    $dbHost = trim($_POST['db_host'] ?? 'localhost');
    $dbName = trim($_POST['db_name'] ?? '');
    $dbUser = trim($_POST['db_user'] ?? '');
    $dbPass = (string)($_POST['db_pass'] ?? '');
    $adminName = trim($_POST['admin_name'] ?? 'Super Admin');
    $adminEmail = trim($_POST['admin_email'] ?? '');
    $adminPass = (string)($_POST['admin_pass'] ?? '');
    if (!$dbName || !$dbUser || !$adminEmail || strlen($adminPass) < 6) {
        $error = 'Please fill all required fields. Admin password minimum 6 characters.';
    } else {
        try {
            $pdo = new PDO('mysql:host=' . $dbHost . ';dbname=' . $dbName . ';charset=utf8mb4', $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $sql = file_get_contents(__DIR__ . '/schema.sql');
            $pdo->exec($sql);
            $hash = password_hash($adminPass, PASSWORD_BCRYPT);
            $stmt = $pdo->prepare('INSERT INTO users (company_id,name,email,password_hash,role,status) VALUES (NULL,?,?,?,?,?)');
            $stmt->execute([$adminName, $adminEmail, $hash, 'super_admin', 'active']);
            $config = "<?php\n";
            $config .= "define('APP_NAME', " . var_export($appName, true) . ");\n";
            $config .= "define('APP_TIMEZONE', 'Asia/Dhaka');\n";
            $config .= "define('DB_HOST', " . var_export($dbHost, true) . ");\n";
            $config .= "define('DB_NAME', " . var_export($dbName, true) . ");\n";
            $config .= "define('DB_USER', " . var_export($dbUser, true) . ");\n";
            $config .= "define('DB_PASS', " . var_export($dbPass, true) . ");\n";
            if (file_put_contents(__DIR__ . '/config.php', $config) === false) {
                throw new RuntimeException('Could not write config.php. Check folder permission.');
            }
            header('Location: login.php?installed=1');
            exit;
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    }
}
?><!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Install MatrixPOS</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link rel="stylesheet" href="assets/css/style.css"></head><body><main class="container py-5" style="max-width:900px"><div class="card"><div class="card-body p-4"><h2 class="mb-1">Install MatrixPOS Professional</h2><p class="text-muted">Beginner-friendly POS SaaS starter. Create a MySQL database first, then fill this form.</p><?php if($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?><form method="post" class="row g-3"><div class="col-md-6"><label class="form-label">App Name</label><input class="form-control" name="app_name" value="MatrixPOS Professional"></div><div class="col-md-6"><label class="form-label">DB Host</label><input class="form-control" name="db_host" value="localhost"></div><div class="col-md-4"><label class="form-label">DB Name *</label><input class="form-control" name="db_name" required></div><div class="col-md-4"><label class="form-label">DB User *</label><input class="form-control" name="db_user" required></div><div class="col-md-4"><label class="form-label">DB Password</label><input class="form-control" name="db_pass" type="password"></div><hr><div class="col-md-4"><label class="form-label">Super Admin Name</label><input class="form-control" name="admin_name" value="Super Admin"></div><div class="col-md-4"><label class="form-label">Super Admin Email *</label><input class="form-control" type="email" name="admin_email" required></div><div class="col-md-4"><label class="form-label">Super Admin Password *</label><input class="form-control" type="password" name="admin_pass" required></div><div class="col-12"><button class="btn btn-dark btn-lg">Install Now</button></div></form></div></div></main></body></html>
