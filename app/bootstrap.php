<?php
// MatrixPOS Starter - Bootstrap
// This file loads configuration, database connection, auth helpers and layout helpers.

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

define('MATRIXPOS_ROOT', dirname(__DIR__));

$configPath = MATRIXPOS_ROOT . '/config.php';
if (!file_exists($configPath)) {
    $current = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if ($current !== 'install.php') {
        header('Location: install.php');
        exit;
    }
    return;
}

require_once $configPath;
require_once __DIR__ . '/i18n.php';

date_default_timezone_set(defined('APP_TIMEZONE') ? APP_TIMEZONE : 'Asia/Dhaka');

function app_name(): string {
    return defined('APP_NAME') ? APP_NAME : 'MatrixPOS';
}

function base_url(string $path = ''): string {
    $base = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
    if ($base === '/' || $base === '\\') $base = '';
    return $base . '/' . ltrim($path, '/');
}

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function e($value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function currency_catalog(): array {
    static $catalog = null;
    if ($catalog === null) {
        $file = __DIR__ . '/currencies.php';
        $catalog = is_file($file) ? (require $file) : [];
    }
    return is_array($catalog) ? $catalog : [];
}

function currency_info(string $code): array {
    $code = strtoupper(trim($code));
    $catalog = currency_catalog();
    return $catalog[$code] ?? ['code'=>$code ?: 'BDT','name'=>$code ?: 'Bangladeshi Taka','symbol'=>$code ?: '৳','countries'=>''];
}

function currency_symbol_for(string $code): string {
    $info = currency_info($code);
    return (string)($info['symbol'] ?? $code);
}

function timezone_catalog(): array {
    static $rows = null;
    if ($rows !== null) return $rows;
    $rows = [];
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    foreach (timezone_identifiers_list() as $zone) {
        try {
            $tz = new DateTimeZone($zone);
            $offset = $tz->getOffset($now);
            $sign = $offset >= 0 ? '+' : '-';
            $abs = abs($offset);
            $offsetText = sprintf('UTC%s%02d:%02d', $sign, intdiv($abs,3600), intdiv($abs%3600,60));
            $city = str_replace('_',' ', preg_replace('#^.*/#','',$zone));
            $rows[] = ['id'=>$zone,'label'=>$zone . ' (' . $offsetText . ')','search'=>strtolower($zone . ' ' . $city . ' ' . $offsetText)];
        } catch (Throwable $e) {}
    }
    return $rows;
}

function current_currency(): string {
    $u = current_user();
    if ($u && !empty($u['company_currency'])) return (string)$u['company_currency'];
    return '৳';
}

function money($amount, ?string $currency = null): string {
    $symbol = $currency ?? current_currency();
    $decimals = 2;
    $u = current_user();
    if ($u && !empty($u['company_id'])) $decimals = max(0,min(4,(int)company_pref((int)$u['company_id'],'decimal_points','2')));
    return $symbol . number_format((float)$amount, $decimals);
}

function redirect(string $path): void {
    header('Location: ' . $path);
    exit;
}

function flash(string $type, string $message): void {
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function show_flash(): void {
    if (empty($_SESSION['flash'])) return;
    foreach ($_SESSION['flash'] as $f) {
        $type = $f['type'] === 'error' ? 'danger' : $f['type'];
        echo '<div class="alert alert-' . e($type) . ' alert-dismissible fade show" role="alert">' . e($f['message']) . '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
    }
    unset($_SESSION['flash']);
}

function csrf_token(): string {
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $ok = isset($_POST['csrf']) && hash_equals($_SESSION['_csrf'] ?? '', $_POST['csrf']);
        if (!$ok) {
            http_response_code(419);
            exit('Security token mismatch. Please go back and refresh the page.');
        }
    }
}

function current_user(): ?array {
    if (empty($_SESSION['user_id'])) return null;
    static $user = null;
    if ($user !== null) return $user;
    $hasOutlets = table_exists('outlets') && column_exists('users','outlet_id');
    $outletSelect = $hasOutlets ? ', o.name AS outlet_name, o.code AS outlet_code' : ', NULL AS outlet_name, NULL AS outlet_code';
    $outletJoin = $hasOutlets ? ' LEFT JOIN outlets o ON o.id=u.outlet_id' : '';
    $stmt = db()->prepare('SELECT u.*, c.name AS company_name, c.status AS company_status, c.subscription_expires_at, c.subscription_billing_cycle, c.currency AS company_currency, c.plan_id, c.product_limit_override, c.terminal_limit_override, c.allow_dashboard_sales_reset, c.dashboard_sales_reset_at, c.allow_product_images, c.allow_point_system, c.point_enabled, c.allow_shop_data_reset, c.name AS shop_name, c.phone AS shop_phone, c.address AS shop_address' . $outletSelect . ' FROM users u LEFT JOIN companies c ON c.id = u.company_id' . $outletJoin . ' WHERE u.id = ? LIMIT 1');
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch() ?: null;
    return $user;
}

function require_login(): array {
    $user = current_user();
    if (!$user) redirect('login.php');
    if (($user['status'] ?? 'active') !== 'active') {
        session_destroy();
        exit('Your user account is inactive. Contact admin.');
    }
    if (($user['role'] ?? '') !== 'super_admin' && !empty($user['company_id'])) {
        $cid = (int)$user['company_id'];
        $tz = (string)company_pref($cid,'timezone','Asia/Dhaka');
        if (in_array($tz, timezone_identifiers_list(), true)) date_default_timezone_set($tz);
        $minutes = max(0,(int)company_pref($cid,'auto_logout_minutes','60'));
        if ($minutes > 0 && !empty($_SESSION['last_activity']) && (time()-(int)$_SESSION['last_activity']) > ($minutes*60)) {
            log_activity($cid,(int)$user['id'],'auto_logout','Session expired after inactivity.');
            session_unset(); session_destroy();
            header('Location: login.php?timeout=1'); exit;
        }
    }
    $_SESSION['last_activity'] = time();
    return $user;
}

function is_super_admin(): bool {
    $u = current_user();
    return $u && $u['role'] === 'super_admin';
}

function company_id(): ?int {
    $u = current_user();
    return $u && $u['company_id'] ? (int)$u['company_id'] : null;
}

function require_role(array $roles): array {
    $user = require_login();
    if (!in_array($user['role'], $roles, true)) {
        http_response_code(403);
        exit('Access denied.');
    }
    return $user;
}

function send_subscription_renewal_request(array $u, string $source = 'dashboard'): void {
    if (($u['role'] ?? '') !== 'owner') {
        throw new Exception('Only shop owner can send subscription renewal request.');
    }
    $cidRenew = (int)($u['company_id'] ?? 0);
    if (!$cidRenew || empty($u['plan_id'])) {
        throw new Exception('No active package found for renewal.');
    }
    if (!table_exists('subscription_requests')) {
        throw new Exception('Subscription request table is not ready. Run update_database.php first.');
    }
    $cycleRenew = (($u['subscription_billing_cycle'] ?? 'monthly') === 'yearly') ? 'yearly' : 'monthly';
    $planIdRenew = (int)$u['plan_id'];
    $stmt = db()->prepare('SELECT id FROM subscription_requests WHERE company_id=? AND requested_plan_id=? AND billing_cycle=? AND status="pending" AND note LIKE "%renew%" LIMIT 1');
    $stmt->execute([$cidRenew, $planIdRenew, $cycleRenew]);
    if ($stmt->fetchColumn()) {
        throw new Exception('Renewal request already pending. Super Admin will review it soon.');
    }
    $priceRenew = effective_plan_price($planIdRenew, $cidRenew, $cycleRenew);
    $noteRenew = ($source === 'expired' ? 'Renew request after subscription expired. ' : 'Renew request before expiry. ') . 'Current expiry: ' . ($u['subscription_expires_at'] ?? 'No expiry');
    $stmt = db()->prepare('INSERT INTO subscription_requests (company_id,user_id,current_plan_id,requested_plan_id,billing_cycle,requested_price,status,note) VALUES (?,?,?,?,?,?,"pending",?)');
    $stmt->execute([$cidRenew, (int)$u['id'], $planIdRenew, $planIdRenew, $cycleRenew, $priceRenew, $noteRenew]);
    log_client_change($cidRenew, (int)$u['id'], (int)$u['id'], 'subscription_renew_request', (string)($u['subscription_expires_at'] ?? ''), 'Requested renewal - ' . $cycleRenew . ' / ' . money($priceRenew), 'Shop owner requested renewal from ' . $source);
}

function pending_renewal_request_exists(array $u): bool {
    $cid = (int)($u['company_id'] ?? 0);
    $planId = (int)($u['plan_id'] ?? 0);
    if (!$cid || !$planId || !table_exists('subscription_requests')) return false;
    $cycle = (($u['subscription_billing_cycle'] ?? 'monthly') === 'yearly') ? 'yearly' : 'monthly';
    $stmt = db()->prepare('SELECT id FROM subscription_requests WHERE company_id=? AND requested_plan_id=? AND billing_cycle=? AND status="pending" AND note LIKE "%renew%" LIMIT 1');
    $stmt->execute([$cid, $planId, $cycle]);
    return (bool)$stmt->fetchColumn();
}

function expired_subscription_html(array $u, ?string $expires): string {
    $pending = pending_renewal_request_exists($u);
    $isOwner = (($u['role'] ?? '') === 'owner');
    $html = '<div class="card shadow-sm"><div class="card-body p-4">';
    $html .= '<div class="d-flex align-items-start justify-content-between flex-wrap gap-3">';
    $html .= '<div><h3 class="mb-2"><i class="bi bi-exclamation-triangle text-danger me-2"></i>Subscription Expired</h3>';
    $html .= '<p class="mb-1">Your subscription expired on <b>' . e($expires) . '</b>.</p>';
    $html .= '<p class="text-muted mb-0">Renew request পাঠালে Super Admin approve করলে POS আবার active হয়ে যাবে।</p></div>';
    if ($isOwner) {
        if ($pending) {
            $html .= '<span class="btn btn-outline-success disabled"><i class="bi bi-hourglass-split me-1"></i> Renewal Request Pending</span>';
        } else {
            $html .= '<form method="post" class="m-0">' . csrf_field() . '<input type="hidden" name="action" value="subscription_renew_request"><button class="btn btn-primary"><i class="bi bi-arrow-repeat me-1"></i> Renew Now</button></form>';
        }
    }
    $html .= '</div>';
    if (!$isOwner) {
        $html .= '<div class="alert alert-warning mt-4 mb-0">Please ask the Shop Owner to send a renewal request.</div>';
    } elseif ($pending) {
        $html .= '<div class="alert alert-info mt-4 mb-0">আপনার renewal request already Super Admin panel-এ pending আছে। Approve হলে account আবার চালু হবে।</div>';
    }
    $html .= '</div></div>';
    return $html;
}

function require_active_subscription(): void {
    $u = current_user();
    if (!$u || $u['role'] === 'super_admin') return;
    if (($u['company_status'] ?? '') !== 'active') {
        exit_with_layout('Account suspended', '<div class="card"><div class="card-body"><h3>Account Suspended</h3><p>Your shop account is not active. Please contact your POS provider.</p></div></div>');
    }
    $expires = $u['subscription_expires_at'] ?? null;
    if ($expires && strtotime($expires) < strtotime(date('Y-m-d'))) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'subscription_renew_request') {
            try {
                verify_csrf();
                send_subscription_renewal_request($u, 'expired');
                flash('success', 'Renewal request sent to Super Admin. Approve হলে আপনার POS আবার চালু হবে।');
            } catch (Throwable $e) {
                flash('error', $e->getMessage());
            }
        }
        exit_with_layout('Subscription expired', expired_subscription_html($u, $expires));
    }
}

function company_where_sql(string $alias = ''): string {
    $prefix = $alias ? $alias . '.' : '';
    return $prefix . 'company_id = ' . (int)company_id();
}

function next_invoice_no(int $companyId): string {
    $prefix = 'INV-' . date('ymd') . '-';
    $stmt = db()->prepare('SELECT COUNT(*) + 1 AS next_no FROM sales WHERE company_id = ? AND DATE(created_at) = CURDATE()');
    $stmt->execute([$companyId]);
    $n = (int)($stmt->fetch()['next_no'] ?? 1);
    return $prefix . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
}

function nav_icon(string $label): string {
    $icons = [
        'Dashboard' => 'bi-speedometer2',
        'POS Sell' => 'bi-cart3',
        'Products' => 'bi-box-seam',
        'Categories' => 'bi-tags',
        'Customers' => 'bi-people',
        'Due' => 'bi-receipt-cutoff',
        'Purchase' => 'bi-download',
        'Sales' => 'bi-graph-up-arrow',
        'Expenses' => 'bi-wallet2',
        'Reports' => 'bi-pie-chart',
        'Outlets' => 'bi-buildings',
        'Terminals' => 'bi-pc-display',
        'Staff' => 'bi-person-badge',
        'Settings' => 'bi-gear',
        'Clients' => 'bi-buildings',
        'Plans' => 'bi-layers',
    ];
    return $icons[$label] ?? 'bi-circle';
}

function mp_notifications(array $u): array {
    $items = [];
    try {
        if (($u['role'] ?? '') === 'super_admin') {
            if (table_exists('companies')) {
                $expired = (int)(db()->query("SELECT COUNT(*) FROM companies WHERE subscription_expires_at IS NOT NULL AND subscription_expires_at < CURDATE()")->fetchColumn() ?: 0);
                $suspended = (int)(db()->query("SELECT COUNT(*) FROM companies WHERE status='suspended'")->fetchColumn() ?: 0);
                $clients = (int)(db()->query("SELECT COUNT(*) FROM companies")->fetchColumn() ?: 0);
                if ($expired > 0) $items[] = ['type'=>'danger','icon'=>'bi-exclamation-triangle','title'=>'Expired subscriptions','body'=>$expired.' client(s) need renewal.','href'=>'companies.php'];
                if ($suspended > 0) $items[] = ['type'=>'warning','icon'=>'bi-pause-circle','title'=>'Suspended clients','body'=>$suspended.' account(s) are currently suspended.','href'=>'companies.php'];
                if (table_exists('client_change_logs')) {
                    $pwdLogs = (int)(db()->query("SELECT COUNT(*) FROM client_change_logs WHERE field_name='password' AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn() ?: 0);
                    if ($pwdLogs > 0) $items[] = ['type'=>'warning','icon'=>'bi-key','title'=>'Password changed','body'=>$pwdLogs.' account password reset/change event(s).','href'=>'companies.php'];
                    $newLogs = (int)(db()->query("SELECT COUNT(*) FROM client_change_logs WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetchColumn() ?: 0);
                    if ($newLogs > 0) $items[] = ['type'=>'info','icon'=>'bi-clock-history','title'=>'Client account changes','body'=>$newLogs.' change log(s) in last 7 days.','href'=>'companies.php'];
                }
                if (table_exists('subscription_requests')) {
                    $reqs = (int)(db()->query("SELECT COUNT(*) FROM subscription_requests WHERE status='pending'")->fetchColumn() ?: 0);
                    if ($reqs > 0) $items[] = ['type'=>'warning','icon'=>'bi-card-checklist','title'=>'Subscription requests','body'=>$reqs.' pending plan request(s).','href'=>'subscription_requests.php'];
                }
                $items[] = ['type'=>'info','icon'=>'bi-buildings','title'=>'Total clients','body'=>$clients.' shop account(s) in your agency panel.','href'=>'companies.php'];
            }
        } else {
            $cid = (int)($u['company_id'] ?? 0);
            if ($cid > 0) {
                if (table_exists('products')) {
                    $lowSql = 'SELECT COUNT(*) FROM products WHERE company_id=? AND status="active" AND ' . low_stock_sql();
                    $lowParams = [$cid];
                    if (in_array(($u['role'] ?? ''), ['outlet_manager','cashier'], true)) {
                        $scopeIds = user_accessible_terminal_ids($u);
                        if ($scopeIds) {
                            $lowSql .= ' AND terminal_id IN (' . implode(',', array_fill(0,count($scopeIds),'?')) . ')';
                            $lowParams = array_merge($lowParams,$scopeIds);
                        } else {
                            $lowSql .= ' AND 1=0';
                        }
                    }
                    $stmt = db()->prepare($lowSql);
                    $stmt->execute($lowParams);
                    $low = (int)$stmt->fetchColumn();
                    if ($low > 0) $items[] = ['type'=>'danger','icon'=>'bi-box-seam','title'=>'Low stock alert','body'=>$low.' product(s) are at or below alert quantity.','href'=>'low_stock.php'];
                }
                if (!table_exists('due_payments')) {
            db()->exec("CREATE TABLE due_payments (
                id INT AUTO_INCREMENT PRIMARY KEY,
                company_id INT NOT NULL,
                customer_id INT NOT NULL,
                sale_id INT NULL,
                terminal_id INT NULL,
                received_by INT NULL,
                payment_no VARCHAR(80) NOT NULL,
                amount DECIMAL(12,2) NOT NULL,
                payment_method VARCHAR(40) DEFAULT 'cash',
                note TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_due_payments_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
                CONSTRAINT fk_due_payments_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
                CONSTRAINT fk_due_payments_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE SET NULL,
                CONSTRAINT fk_due_payments_terminal FOREIGN KEY (terminal_id) REFERENCES terminals(id) ON DELETE SET NULL,
                CONSTRAINT fk_due_payments_user FOREIGN KEY (received_by) REFERENCES users(id) ON DELETE SET NULL,
                INDEX idx_due_payments_company_date (company_id, created_at),
                INDEX idx_due_payments_customer (customer_id),
                INDEX idx_due_payments_payment_no (payment_no),
                INDEX idx_due_payments_terminal (terminal_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (table_exists('sales')) {
                    $dueSql = 'SELECT COUNT(*) c, COALESCE(SUM(due),0) amount FROM sales WHERE company_id=? AND due > 0';
                    $dueParams = [$cid];
                    if (in_array(($u['role'] ?? ''), ['outlet_manager','cashier'], true)) {
                        $scopeIds = user_accessible_terminal_ids($u);
                        if ($scopeIds) {
                            $dueSql .= ' AND terminal_id IN (' . implode(',', array_fill(0,count($scopeIds),'?')) . ')';
                            $dueParams = array_merge($dueParams,$scopeIds);
                        } else {
                            $dueSql .= ' AND 1=0';
                        }
                    }
                    $stmt = db()->prepare($dueSql);
                    $stmt->execute($dueParams);
                    $due = $stmt->fetch() ?: ['c'=>0,'amount'=>0];
                    if ((int)$due['c'] > 0) $items[] = ['type'=>'warning','icon'=>'bi-receipt','title'=>'Due sales pending','body'=>(int)$due['c'].' invoice(s), '.money($due['amount']).' due.','href'=>'due.php'];
                }
                if (($u['role'] ?? '') === 'owner' && !empty($u['subscription_expires_at'])) {
                    $days = (int)floor((strtotime($u['subscription_expires_at']) - strtotime(date('Y-m-d'))) / 86400);
                    if ($days <= 3) $items[] = ['type'=>$days < 0 ? 'danger' : 'warning','icon'=>'bi-calendar2-event','title'=>'Renew subscription','body'=>$days < 0 ? 'Subscription expired. Renew request can be sent from dashboard.' : 'Subscription expires in '.$days.' day(s). Renew from dashboard.','href'=>'dashboard.php'];
                }
                if (table_exists('products') && table_exists('plans')) {
                    $limits = company_limits($cid);
                    $productCount = company_product_count($cid);
                    if (!empty($limits['product_limit']) && $productCount >= ((int)$limits['product_limit'] * 0.9)) {
                        $items[] = ['type'=>'info','icon'=>'bi-layers','title'=>'Product limit usage','body'=>$productCount.' / '.$limits['product_limit'].' products used.','href'=>'products.php'];
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // Keep header safe even if database is being installed/updated.
    }
    if (!$items) $items[] = ['type'=>'success','icon'=>'bi-check2-circle','title'=>'All clear','body'=>'No important notification right now.','href'=>'dashboard.php'];
    return array_slice($items, 0, 6);
}

function html_header(string $title = ''): void {
    $u = current_user();
    $fullTitle = $title ? $title . ' - ' . app_name() : app_name();
    $lang = 'en'; $theme = '#4f46e5'; $dark = false;
    if ($u && !empty($u['company_id'])) {
        $cidHeader = (int)$u['company_id'];
        $lang = (string)company_pref($cidHeader,'language','en');
        if (!array_key_exists($lang, supported_languages())) $lang='en';
        $stmtTheme = db()->prepare('SELECT primary_color FROM companies WHERE id=? LIMIT 1');
        $stmtTheme->execute([$cidHeader]);
        $savedTheme = (string)($stmtTheme->fetchColumn() ?: '#4f46e5');
        if (preg_match('/^#[0-9a-fA-F]{6}$/',$savedTheme)) $theme=$savedTheme;
        $dark = pref_bool($cidHeader,'dark_mode',false);
    }
    $translatedTitle = $title ? tr($title, $title) . ' - ' . app_name() : app_name();
    $dir = (supported_languages()[$lang]['dir'] ?? 'ltr');
    $uiTranslations = current_ui_translations();
    echo '<!doctype html><html lang="' . e($lang) . '" dir="' . e($dir) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . e($translatedTitle) . '</title>';
    echo '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">';
    echo '<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">';
    echo '<link rel="stylesheet" href="assets/css/style.css"><link rel="manifest" href="manifest.json"><meta name="theme-color" content="' . e($theme) . '"><style>:root{--primary:' . e($theme) . ';}</style>';
    echo '<script>window.MATRIXPOS_LANG=' . json_encode($lang, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) . ';window.MATRIXPOS_I18N=' . json_encode($uiTranslations, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) . ';</script>';
    echo '</head><body class="' . ($dark?'mp-dark-mode':'') . '" data-language="' . e($lang) . '">';
    if ($u) {
        $notifs = mp_notifications($u);
        $notifCount = count(array_filter($notifs, fn($n) => ($n['title'] ?? '') !== 'All clear'));
        echo '<div class="app-shell"><aside class="app-sidebar"><div class="brand-wrap"><a class="brand" href="dashboard.php"><span class="brand-mark"><i class="bi bi-hexagon-fill"></i></span><span><b>' . e(app_name()) . '</b><small>Professional</small></span></a></div><nav class="side-nav">';
        if ($u['role'] === 'super_admin') {
            nav_item('dashboard.php', 'Dashboard'); nav_item('companies.php', 'Clients'); nav_item('admin_outlets.php', 'Outlets'); nav_item('plans.php', 'Plans'); nav_item('reports.php', 'Reports');
        } else {
            nav_item('dashboard.php', 'Dashboard');
            nav_item('pos.php', 'POS Sell');
            if (in_array($u['role'], ['owner','manager','outlet_manager'], true)) {
                nav_item('products.php', 'Products'); nav_item('categories.php', 'Categories'); nav_item('customers.php', 'Customers'); nav_item('due.php', 'Due');
                echo '<div class="side-divider"></div>';
                nav_item('purchases.php', 'Purchase'); nav_item('sales.php', 'Sales'); nav_item('expenses.php', 'Expenses'); nav_item('reports.php', 'Reports');
                echo '<div class="side-divider"></div>';
                if (in_array($u['role'], ['owner','manager'], true)) nav_item('outlets.php', 'Outlets');
                nav_item('terminals.php', 'Terminals'); nav_item('users.php', 'Staff');
                if (in_array($u['role'], ['owner','manager'], true)) nav_item('settings.php', 'Settings');
            } else {
                nav_item('customers.php', 'Customers'); nav_item('due.php', 'Due'); nav_item('sales.php', 'Sales');
            }
        }
        $promoHref = in_array(($u['role'] ?? ''), ['owner','manager','super_admin'], true) ? 'settings.php' : 'dashboard.php';
        echo '</nav><div class="sidebar-promo"><div class="rocket"><i class="bi bi-rocket-takeoff"></i></div><b>' . e(tr('Pro features unlocked')) . '</b><p>' . e(tr('You are using premium MatrixPOS features.')) . '</p><a class="btn btn-primary btn-sm w-100" href="' . e($promoHref) . '">' . e(tr('Explore Features')) . '</a></div></aside>';
        echo '<div class="app-main"><header class="app-topbar">';
        echo '<div class="global-search-wrap"><form class="global-search" id="globalSearchForm" action="global_search.php" method="get" autocomplete="off"><i class="bi bi-search"></i><input id="globalSearchInput" name="q" type="search" placeholder="' . e(tr('Search products, customers, invoices...')) . '" aria-label="Search"></form><div id="globalSearchResults" class="global-search-results" aria-live="polite"></div></div>';
        echo '<div class="topbar-right"><div class="dropdown"><button class="icon-btn" id="notifDropdown" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"><i class="bi bi-bell"></i>' . ($notifCount ? '<span>' . e($notifCount) . '</span>' : '') . '</button><div class="dropdown-menu dropdown-menu-end notif-menu" aria-labelledby="notifDropdown"><div class="notif-head"><b>' . e(tr('Notifications')) . '</b><a href="notifications.php">' . e(tr('View All Notifications')) . '</a></div>';
        foreach ($notifs as $n) {
            $type = e($n['type'] ?? 'info');
            echo '<a class="notif-item ' . $type . '" href="' . e($n['href'] ?? 'dashboard.php') . '"><span><i class="bi ' . e($n['icon'] ?? 'bi-bell') . '"></i></span><div><b>' . e($n['title'] ?? 'Notification') . '</b><small>' . e($n['body'] ?? '') . '</small></div></a>';
        }
        $roleLabel = ucwords(str_replace('_',' ',(string)($u['role'] ?? 'user')));
        if (in_array(($u['role'] ?? ''), ['outlet_manager','cashier'], true) && !empty($u['outlet_name'])) $roleLabel .= ' · ' . $u['outlet_name'];
        echo '</div></div><div class="dropdown"><button class="user-chip user-chip-btn" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"><div class="avatar-circle">' . e(strtoupper(substr((string)($u['name'] ?? 'U'), 0, 1))) . '</div><div><b>' . e($u['name']) . '</b><small>' . e($roleLabel) . '</small></div><i class="bi bi-chevron-down ms-1"></i></button><div class="dropdown-menu dropdown-menu-end account-menu"><div class="account-menu-head"><div class="avatar-circle">' . e(strtoupper(substr((string)($u['name'] ?? 'U'), 0, 1))) . '</div><div><b>' . e($u['name']) . '</b><small>' . e($u['email'] ?? '') . '</small></div></div><a class="dropdown-item" href="account.php"><i class="bi bi-person-gear me-2"></i>' . e(tr('Manage Account')) . '</a>' . (($u['role'] ?? '') === 'super_admin' ? '<a class="dropdown-item" href="plans.php"><i class="bi bi-layers me-2"></i>' . e(tr('Packages')) . '</a>' : (in_array(($u['role'] ?? ''), ['owner','manager'], true) ? '<a class="dropdown-item" href="subscription.php"><i class="bi bi-credit-card me-2"></i>' . e(tr('Subscription')) . '</a>' : '')) . '<div class="dropdown-divider"></div><a class="dropdown-item text-danger" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>' . e(tr('Logout')) . '</a></div></div></div></header><main class="app-content"><div class="content-wrap">';
    } else {
        echo '<main class="container-fluid py-4"><div class="content-wrap">';
    }
    show_flash();
}

function nav_item(string $href, string $label): void {
    $active = basename($_SERVER['SCRIPT_NAME'] ?? '') === $href ? ' active' : '';
    echo '<a class="side-link' . $active . '" href="' . e($href) . '"><i class="bi ' . e(nav_icon($label)) . '"></i><span>' . e(tr($label, $label)) . '</span></a>';
}

function html_footer(): void {
    $u = current_user();
    if ($u) {
        echo '</div></main></div></div><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="assets/js/app.js"></script><script src="assets/js/i18n.js"></script></body></html>';
    } else {
        echo '</div></main><script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="assets/js/app.js"></script><script src="assets/js/i18n.js"></script></body></html>';
    }
}

function exit_with_layout(string $title, string $html): void {
    html_header($title);
    echo $html;
    html_footer();
    exit;
}

function can_manage_shop(): bool {
    $u = current_user();
    return $u && in_array($u['role'], ['owner', 'manager', 'outlet_manager'], true);
}


function table_exists(string $table): bool {
    $stmt = db()->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $stmt->execute([$table]);
    return (int)$stmt->fetchColumn() > 0;
}

function column_exists(string $table, string $column): bool {
    $stmt = db()->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}


function ensure_default_plans(): void {
    if (!table_exists('plans')) return;
    if (!column_exists('plans', 'terminal_limit')) {
        try { db()->exec("ALTER TABLE plans ADD terminal_limit INT NOT NULL DEFAULT 1 AFTER product_limit"); } catch (Throwable $e) {}
    }
    if (!column_exists('plans', 'yearly_price')) {
        try { db()->exec("ALTER TABLE plans ADD yearly_price DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER monthly_price"); } catch (Throwable $e) {}
    }
    // Important: do NOT overwrite existing plans here.
    // Super Admin may customize package prices/features from Plans page.
    // This function only inserts missing default plans during first install/update.
    $defaults = [
        ['Basic', 999, 9990, 5000, 1, 1, '1 outlet, 1 floor/counter, manage up to 5,000 products, sales, stock, invoice, customer due'],
        ['Premium', 1999, 19990, 50000, 3, 3, '3 outlets, 3 floors/counters, manage up to 50,000 products, barcode/QR scan, reports, purchase, customer points'],
        ['Professional', 3999, 39990, 100000, 5, 5, '5 outlets, 5 floors/counters, manage up to 100,000 products, multi-user, advanced report, loyalty points, priority support'],
    ];
    foreach ($defaults as $p) {
        $stmt = db()->prepare('SELECT id FROM plans WHERE name=? LIMIT 1');
        $stmt->execute([$p[0]]);
        $id = $stmt->fetchColumn();
        if (!$id) {
            $stmt = db()->prepare('INSERT INTO plans (name,monthly_price,yearly_price,product_limit,terminal_limit,user_limit,branch_limit,features,status) VALUES (?,?,?,?,?,?,?,?,"active")');
            $stmt->execute([$p[0], $p[1], $p[2], $p[3], $p[4], $p[4] + 1, $p[5], $p[6]]);
        }
    }
    try { db()->exec("UPDATE plans SET status='inactive' WHERE name IN ('Starter','Business')"); } catch (Throwable $e) {}
}

function company_limits(int $companyId): array {
    $stmt = db()->prepare('SELECT c.plan_id, c.product_limit_override, c.terminal_limit_override, c.outlet_limit_override, p.name AS plan_name, p.product_limit, p.terminal_limit, p.user_limit, p.branch_limit, p.features FROM companies c LEFT JOIN plans p ON p.id=c.plan_id WHERE c.id=? LIMIT 1');
    $stmt->execute([$companyId]);
    $row = $stmt->fetch() ?: [];
    return [
        'plan_id' => (int)($row['plan_id'] ?? 0),
        'plan_name' => $row['plan_name'] ?: 'Basic',
        'product_limit' => (int)($row['product_limit_override'] ?: ($row['product_limit'] ?? 5000)),
        'terminal_limit' => (int)($row['terminal_limit_override'] ?: ($row['terminal_limit'] ?? 1)),
        'user_limit' => (int)($row['user_limit'] ?? 2),
        'branch_limit' => (int)($row['outlet_limit_override'] ?: ($row['branch_limit'] ?? 1)),
        'features' => (string)($row['features'] ?? ''),
    ];
}


function clean_stale_company_limit_overrides(): void {
    // If a client changed package, old product/terminal overrides can keep showing the previous package limits.
    // This cleanup clears overrides that exactly match a DIFFERENT active package's default limits.
    if (!table_exists('companies') || !table_exists('plans')) return;
    if (!column_exists('companies', 'product_limit_override') || !column_exists('companies', 'terminal_limit_override')) return;
    try {
        $plans = db()->query('SELECT id, product_limit, terminal_limit FROM plans')->fetchAll();
        $byPair = [];
        foreach ($plans as $p) {
            $byPair[((int)$p['product_limit']).'|'.((int)$p['terminal_limit'])] = (int)$p['id'];
        }
        $rows = db()->query('SELECT id, plan_id, product_limit_override, terminal_limit_override FROM companies WHERE product_limit_override IS NOT NULL OR terminal_limit_override IS NOT NULL')->fetchAll();
        foreach ($rows as $c) {
            $po = (int)($c['product_limit_override'] ?? 0);
            $to = (int)($c['terminal_limit_override'] ?? 0);
            if ($po <= 0 && $to <= 0) continue;
            $key = $po.'|'.$to;
            if (isset($byPair[$key]) && (int)$c['plan_id'] !== $byPair[$key]) {
                db()->prepare('UPDATE companies SET product_limit_override=NULL, terminal_limit_override=NULL WHERE id=?')->execute([(int)$c['id']]);
            }
        }
    } catch (Throwable $e) {}
}

function sync_company_terminals_to_plan(int $companyId): array {
    // Preserve terminal/floor records while enforcing the package terminal limit.
    // A terminal inside an inactive outlet is never reactivated until that outlet is active again.
    $summary = ['disabled' => 0, 'enabled' => 0, 'limit' => 0];
    if ($companyId <= 0 || !table_exists('terminals')) return $summary;
    if (!column_exists('terminals', 'auto_disabled_by_plan')) {
        try { db()->exec("ALTER TABLE terminals ADD auto_disabled_by_plan TINYINT(1) NOT NULL DEFAULT 0 AFTER status"); } catch (Throwable $e) {}
    }
    ensure_default_terminal($companyId);
    $limits = company_limits($companyId);
    $limit = max(1, (int)($limits['terminal_limit'] ?? 1));
    $summary['limit'] = $limit;

    $outletJoin = table_exists('outlets') && column_exists('terminals','outlet_id')
        ? ' LEFT JOIN outlets o ON o.id=t.outlet_id '
        : '';
    $activeOutletCondition = $outletJoin !== '' ? ' AND (t.outlet_id IS NULL OR o.status="active")' : '';

    $stmt = db()->prepare('SELECT COUNT(*) FROM terminals t' . $outletJoin . ' WHERE t.company_id=? AND t.status="active"' . $activeOutletCondition);
    $stmt->execute([$companyId]);
    $activeCount = (int)$stmt->fetchColumn();

    if ($activeCount < $limit) {
        $need = $limit - $activeCount;
        $sql = 'SELECT t.id FROM terminals t' . $outletJoin . ' WHERE t.company_id=? AND t.status="inactive" AND t.auto_disabled_by_plan=1' . $activeOutletCondition . ' ORDER BY t.id ASC LIMIT ' . (int)$need;
        $stmt = db()->prepare($sql);
        $stmt->execute([$companyId]);
        foreach (array_map('intval', array_column($stmt->fetchAll(), 'id')) as $tid) {
            db()->prepare('UPDATE terminals SET status="active", auto_disabled_by_plan=0 WHERE id=? AND company_id=?')->execute([$tid, $companyId]);
            $summary['enabled']++;
        }
    }

    $sql = 'SELECT t.id FROM terminals t' . $outletJoin . ' WHERE t.company_id=? AND t.status="active"' . $activeOutletCondition . ' ORDER BY t.id ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute([$companyId]);
    $activeIds = array_map('intval', array_column($stmt->fetchAll(), 'id'));
    if (count($activeIds) > $limit) {
        foreach (array_slice($activeIds, $limit) as $tid) {
            db()->prepare('UPDATE terminals SET status="inactive", auto_disabled_by_plan=1 WHERE id=? AND company_id=?')->execute([$tid, $companyId]);
            $summary['disabled']++;
        }
    }
    return $summary;
}

function ensure_default_outlet(int $companyId): int {
    if ($companyId <= 0 || !table_exists('outlets')) return 0;
    $stmt = db()->prepare('SELECT id FROM outlets WHERE company_id=? ORDER BY id ASC LIMIT 1');
    $stmt->execute([$companyId]);
    $id = (int)($stmt->fetchColumn() ?: 0);
    if ($id > 0) return $id;
    $code = 'OUT-' . $companyId . '-001';
    $stmt = db()->prepare('INSERT INTO outlets (company_id,name,code,address,phone,status) SELECT id,?,?,?,?,"active" FROM companies WHERE id=?');
    $stmt->execute(['Main Outlet',$code,'','',$companyId]);
    return (int)db()->lastInsertId();
}

function company_outlet_count(int $companyId, bool $activeOnly = true): int {
    if (!table_exists('outlets')) return 0;
    $sql = 'SELECT COUNT(*) FROM outlets WHERE company_id=?' . ($activeOnly ? ' AND status="active"' : '');
    $stmt = db()->prepare($sql); $stmt->execute([$companyId]);
    return (int)$stmt->fetchColumn();
}

function outlet_for_user(array $user): ?array {
    if (empty($user['company_id']) || empty($user['outlet_id']) || !table_exists('outlets')) return null;
    $stmt = db()->prepare('SELECT * FROM outlets WHERE id=? AND company_id=? AND status="active" LIMIT 1');
    $stmt->execute([(int)$user['outlet_id'], (int)$user['company_id']]);
    return $stmt->fetch() ?: null;
}

function active_outlets(int $companyId, ?array $scopeUser = null): array {
    if (!table_exists('outlets')) return [];
    $scopeUser = $scopeUser ?? current_user();
    $sql = 'SELECT * FROM outlets WHERE company_id=? AND status="active"';
    $params = [$companyId];
    if ($scopeUser && (int)($scopeUser['company_id'] ?? 0) === $companyId && ($scopeUser['role'] ?? '') === 'outlet_manager' && !empty($scopeUser['outlet_id'])) {
        $sql .= ' AND id=?'; $params[] = (int)$scopeUser['outlet_id'];
    }
    $sql .= ' ORDER BY name,id';
    $stmt = db()->prepare($sql); $stmt->execute($params);
    return $stmt->fetchAll();
}

function user_accessible_outlet_ids(array $user): array {
    $cid = (int)($user['company_id'] ?? 0);
    if (!$cid) return [];
    if (($user['role'] ?? '') === 'outlet_manager' && !empty($user['outlet_id'])) {
        $stmt=db()->prepare('SELECT id FROM outlets WHERE id=? AND company_id=? AND status="active" LIMIT 1');
        $stmt->execute([(int)$user['outlet_id'],$cid]);
        $oid=(int)($stmt->fetchColumn() ?: 0); return $oid ? [$oid] : [];
    }
    if (($user['role'] ?? '') === 'cashier' && !empty($user['terminal_id'])) {
        $stmt = db()->prepare('SELECT t.outlet_id FROM terminals t LEFT JOIN outlets o ON o.id=t.outlet_id WHERE t.id=? AND t.company_id=? AND t.status="active" AND (t.outlet_id IS NULL OR o.status="active") LIMIT 1');
        $stmt->execute([(int)$user['terminal_id'],$cid]);
        $oid=(int)($stmt->fetchColumn() ?: 0); return $oid ? [$oid] : [];
    }
    return array_map('intval', array_column(active_outlets($cid, ['company_id'=>$cid,'role'=>'owner']), 'id'));
}

function user_can_access_outlet(array $user, int $outletId): bool {
    if ($outletId <= 0) return false;
    return in_array($outletId, user_accessible_outlet_ids($user), true);
}

function resolve_user_outlet_id(array $user, $requestedOutletId = null): int {
    $cid=(int)($user['company_id'] ?? 0);
    ensure_default_outlet($cid);
    $ids=user_accessible_outlet_ids($user);
    $requested=(int)($requestedOutletId ?: 0);
    if ($requested > 0 && in_array($requested,$ids,true)) return $requested;
    return (int)($ids[0] ?? 0);
}

function user_accessible_terminal_ids(array $user, ?int $requestedOutletId = null): array {
    $cid=(int)($user['company_id'] ?? 0); if(!$cid || !table_exists('terminals')) return [];
    if (($user['role'] ?? '') === 'cashier' && !empty($user['terminal_id'])) {
        $stmt=db()->prepare('SELECT t.id FROM terminals t LEFT JOIN outlets o ON o.id=t.outlet_id WHERE t.id=? AND t.company_id=? AND t.status="active" AND (t.outlet_id IS NULL OR o.status="active") LIMIT 1');
        $stmt->execute([(int)$user['terminal_id'],$cid]);
        $tid=(int)($stmt->fetchColumn() ?: 0); return $tid ? [$tid] : [];
    }
    $sql='SELECT t.id FROM terminals t LEFT JOIN outlets o ON o.id=t.outlet_id WHERE t.company_id=? AND t.status="active" AND (t.outlet_id IS NULL OR o.status="active")'; $params=[$cid];
    if (($user['role'] ?? '') === 'outlet_manager' && !empty($user['outlet_id'])) { $sql.=' AND t.outlet_id=?'; $params[]=(int)$user['outlet_id']; }
    elseif ($requestedOutletId && user_can_access_outlet($user,$requestedOutletId)) { $sql.=' AND t.outlet_id=?'; $params[]=$requestedOutletId; }
    $sql.=' ORDER BY t.id'; $stmt=db()->prepare($sql);$stmt->execute($params);
    return array_map('intval',array_column($stmt->fetchAll(),'id'));
}

function terminal_scope_sql(array $user, string $alias='s', ?int $requestedOutletId=null): array {
    $ids=user_accessible_terminal_ids($user,$requestedOutletId);
    if (!$ids) return [' AND 1=0',[]];
    $prefix=$alias!==''?$alias.'.':'';
    return [' AND '.$prefix.'terminal_id IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids];
}

function enforce_outlet_limit(int $companyId): void {
    $limits=company_limits($companyId);
    if (company_outlet_count($companyId) >= max(1,(int)$limits['branch_limit'])) {
        throw new Exception('Outlet limit reached for this package. Contact Super Admin to increase outlet/branch limit.');
    }
}

function sync_company_outlets_to_plan(int $companyId): array {
    // Downgrade keeps outlet data but disables extra outlets. Upgrade restores only outlets
    // that were automatically disabled by the package limit.
    $summary=['enabled'=>0,'disabled'=>0,'limit'=>0];
    if(!table_exists('outlets')) return $summary;
    ensure_default_outlet($companyId);
    $limit=max(1,(int)(company_limits($companyId)['branch_limit'] ?? 1));
    $summary['limit']=$limit;

    $stmt=db()->prepare('SELECT id,status,auto_disabled_by_plan FROM outlets WHERE company_id=? ORDER BY id ASC');
    $stmt->execute([$companyId]);
    $rows=$stmt->fetchAll();

    $activeKept=0;
    foreach($rows as $r){
        $id=(int)$r['id'];
        $status=(string)($r['status'] ?? 'inactive');
        $auto=(int)($r['auto_disabled_by_plan'] ?? 0)===1;
        if($activeKept < $limit){
            if($status==='active') {
                $activeKept++;
            } elseif($auto) {
                db()->prepare('UPDATE outlets SET status="active",auto_disabled_by_plan=0,updated_at=NOW() WHERE id=? AND company_id=?')->execute([$id,$companyId]);
                $activeKept++;
                $summary['enabled']++;
            }
            // Manually disabled outlets stay disabled.
            continue;
        }
        if($status==='active'){
            db()->prepare('UPDATE outlets SET status="inactive",auto_disabled_by_plan=1,updated_at=NOW() WHERE id=? AND company_id=?')->execute([$id,$companyId]);
            if(table_exists('terminals')) db()->prepare('UPDATE terminals SET status="inactive",auto_disabled_by_plan=1 WHERE outlet_id=? AND company_id=? AND status="active"')->execute([$id,$companyId]);
            $summary['disabled']++;
        }
    }
    return $summary;
}

function company_product_count(int $companyId): int {
    $stmt = db()->prepare('SELECT COUNT(*) FROM products WHERE company_id=? AND status="active"');
    $stmt->execute([$companyId]);
    return (int)$stmt->fetchColumn();
}

function company_terminal_count(int $companyId): int {
    if (!table_exists('terminals')) return 0;
    $stmt = db()->prepare('SELECT COUNT(*) FROM terminals WHERE company_id=? AND status="active"');
    $stmt->execute([$companyId]);
    return (int)$stmt->fetchColumn();
}

function active_terminals(int $companyId, ?int $outletId = null, ?array $scopeUser = null): array {
    if (!table_exists('terminals')) return [];
    $scopeUser = $scopeUser ?? current_user();
    $sql = 'SELECT t.*, o.name AS outlet_name, o.code AS outlet_code FROM terminals t LEFT JOIN outlets o ON o.id=t.outlet_id WHERE t.company_id=? AND t.status="active"';
    $params = [$companyId];
    if ($scopeUser && (int)($scopeUser['company_id'] ?? 0) === $companyId) {
        if (($scopeUser['role'] ?? '') === 'cashier' && !empty($scopeUser['terminal_id'])) { $sql .= ' AND t.id=?'; $params[]=(int)$scopeUser['terminal_id']; }
        elseif (($scopeUser['role'] ?? '') === 'outlet_manager' && !empty($scopeUser['outlet_id'])) { $sql .= ' AND t.outlet_id=?'; $params[]=(int)$scopeUser['outlet_id']; }
        elseif ($outletId && user_can_access_outlet($scopeUser,$outletId)) { $sql .= ' AND t.outlet_id=?'; $params[]=$outletId; }
    } elseif ($outletId) { $sql .= ' AND t.outlet_id=?'; $params[]=$outletId; }
    $sql .= ' ORDER BY COALESCE(o.name,""), t.id ASC';
    $stmt = db()->prepare($sql); $stmt->execute($params);
    return $stmt->fetchAll();
}
function ensure_default_terminal(int $companyId): void {
    if (!table_exists('terminals')) return;
    $outletId = ensure_default_outlet($companyId);
    $stmt = db()->prepare('SELECT COUNT(*) FROM terminals WHERE company_id=?');
    $stmt->execute([$companyId]);
    if ((int)$stmt->fetchColumn() === 0) {
        $code = 'T-' . $companyId . '-001';
        $stmt = db()->prepare('INSERT INTO terminals (company_id,outlet_id,name,location,code,status) VALUES (?,?,?,?,?,"active")');
        $stmt->execute([$companyId,$outletId,'Main Counter','Default floor/counter',$code]);
    } elseif ($outletId && column_exists('terminals','outlet_id')) {
        db()->prepare('UPDATE terminals SET outlet_id=? WHERE company_id=? AND outlet_id IS NULL')->execute([$outletId,$companyId]);
    }
}
function terminal_for_user(array $user): ?array {
    if (empty($user['company_id']) || empty($user['terminal_id']) || !table_exists('terminals')) return null;
    $stmt = db()->prepare('SELECT t.*,o.name outlet_name FROM terminals t LEFT JOIN outlets o ON o.id=t.outlet_id WHERE t.id=? AND t.company_id=? AND t.status="active" LIMIT 1');
    $stmt->execute([(int)$user['terminal_id'], (int)$user['company_id']]);
    return $stmt->fetch() ?: null;
}

function resolve_sale_terminal_id(array $user, int $companyId, $postedTerminalId = null): int {
    ensure_default_terminal($companyId);
    $assigned = terminal_for_user($user);
    if ($assigned) return (int)$assigned['id'];

    $terminalId = (int)($postedTerminalId ?: 0);
    if ($terminalId <= 0) {
        $terminals = active_terminals($companyId, null, $user);
        if (!$terminals) throw new Exception('No active terminal found. Create a terminal first.');
        return (int)$terminals[0]['id'];
    }
    if (!user_can_access_terminal($user,$terminalId)) throw new Exception('Selected terminal is outside your outlet/access scope.');
    return $terminalId;
}

function terminal_filter_for_user(array $user, string $alias = 's'): array {
    return terminal_scope_sql($user,$alias,null);
}

function product_terminal_ids_for_user(array $user): array {
    $companyId = (int)($user['company_id'] ?? 0);
    if (!$companyId) return [];
    ensure_default_terminal($companyId);
    return user_accessible_terminal_ids($user);
}
function user_can_access_terminal(array $user, int $terminalId): bool {
    if ($terminalId <= 0) return false;
    return in_array($terminalId,user_accessible_terminal_ids($user),true);
}
function default_product_terminal_id(array $user): int {
    $ids = product_terminal_ids_for_user($user);
    return (int)($ids[0] ?? 0);
}

function enforce_product_limit(int $companyId): void {
    $limits = company_limits($companyId);
    if (company_product_count($companyId) >= $limits['product_limit']) {
        throw new Exception('Product limit reached for this package. Contact Super Admin to increase product limit.');
    }
}

function enforce_terminal_limit(int $companyId): void {
    $limits = company_limits($companyId);
    if (company_terminal_count($companyId) >= $limits['terminal_limit']) {
        throw new Exception('Terminal limit reached for this package. Contact Super Admin to increase terminal limit.');
    }
}



function company_pref(int $companyId, string $key, $default = null) {
    static $cache = [];
    if ($companyId <= 0) return $default;
    if (!isset($cache[$companyId])) {
        $cache[$companyId] = [];
        try {
            if (table_exists('company_preferences')) {
                $stmt = db()->prepare('SELECT setting_key, setting_value FROM company_preferences WHERE company_id=?');
                $stmt->execute([$companyId]);
                foreach ($stmt->fetchAll() as $row) $cache[$companyId][(string)$row['setting_key']] = $row['setting_value'];
            }
        } catch (Throwable $e) {}
    }
    return array_key_exists($key, $cache[$companyId]) ? $cache[$companyId][$key] : $default;
}

function company_prefs(int $companyId): array {
    company_pref($companyId, '__warm__', null);
    $defaults = [
        'business_email'=>'','business_website'=>'','currency_code'=>'BDT','timezone'=>'Asia/Dhaka','language'=>'en','date_format'=>'d/m/Y','time_format'=>'12',
        'printer_type'=>'thermal','thermal_printer_enabled'=>'1','a4_printer_enabled'=>'1','auto_print'=>'0','kitchen_printer'=>'0','cash_drawer'=>'0',
        'invoice_show_logo'=>'1','invoice_show_name'=>'1','invoice_show_address'=>'1','invoice_qr_enabled'=>'0','invoice_qr_content'=>'invoice',
        'vat_percent'=>'0','gst_percent'=>'0','multiple_tax'=>'0','tax_mode'=>'exclusive',
        'auto_backup'=>'0','auto_backup_frequency'=>'daily','two_factor_enabled'=>'0','auto_logout_minutes'=>'60','max_login_attempts'=>'5',
        'barcode_scanner'=>'1','qr_scanner'=>'1','payment_gateway'=>'none','payment_gateway_key'=>'','payment_gateway_secret'=>'',
        'sms_api_url'=>'','sms_api_key'=>'','whatsapp_api_url'=>'','whatsapp_api_token'=>'','whatsapp_phone_id'=>'',
        'smtp_host'=>'','smtp_port'=>'587','smtp_username'=>'','smtp_password'=>'','smtp_encryption'=>'tls','smtp_from_email'=>'','smtp_from_name'=>'MatrixPOS',
        'dark_mode'=>'0','default_dashboard'=>'dashboard.php','decimal_points'=>'2','license_key'=>'','app_version'=>'1.0.0'
    ];
    foreach ($defaults as $k=>$v) $defaults[$k] = company_pref($companyId, $k, $v);
    return $defaults;
}

function save_company_prefs(int $companyId, array $values): void {
    if ($companyId <= 0) throw new Exception('Invalid company.');
    if (!table_exists('company_preferences')) throw new Exception('Settings table is not ready. Run update_database.php first.');
    $stmt = db()->prepare('INSERT INTO company_preferences (company_id,setting_key,setting_value,updated_at) VALUES (?,?,?,NOW()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()');
    foreach ($values as $key=>$value) {
        if (!preg_match('/^[a-z0-9_]{1,80}$/', (string)$key)) continue;
        if (is_bool($value)) $value = $value ? '1' : '0';
        if (is_array($value)) $value = json_encode($value, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        $stmt->execute([$companyId, (string)$key, (string)$value]);
    }
}

function pref_bool(int $companyId, string $key, bool $default=false): bool {
    $v = company_pref($companyId, $key, $default ? '1' : '0');
    return in_array(strtolower((string)$v), ['1','true','yes','on'], true);
}

function company_logo_url(?string $path): string {
    $path = trim((string)$path);
    if ($path !== '' && is_file(MATRIXPOS_ROOT . '/' . ltrim($path,'/'))) return base_url($path);
    return '';
}

function save_uploaded_company_logo(string $field, int $companyId): ?string {
    if (empty($_FILES[$field]) || !is_array($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    $file = $_FILES[$field];
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) throw new Exception('Logo upload failed.');
    if (($file['size'] ?? 0) > 2 * 1024 * 1024) throw new Exception('Logo maximum size is 2MB.');
    $tmp = $file['tmp_name'] ?? '';
    $info = @getimagesize($tmp);
    if (!$info) throw new Exception('Please upload a valid logo image.');
    $extMap = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif'];
    $mime = $info['mime'] ?? '';
    if (!isset($extMap[$mime])) throw new Exception('Only JPG, PNG, WEBP or GIF logo is allowed.');
    $dir = MATRIXPOS_ROOT . '/uploads/company/' . $companyId;
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) throw new Exception('Could not create logo folder.');
    $name = 'logo_' . date('YmdHis') . '_' . bin2hex(random_bytes(3)) . '.' . $extMap[$mime];
    $dest = $dir . '/' . $name;
    if (!move_uploaded_file($tmp, $dest)) throw new Exception('Could not save logo. Check folder permission.');
    return 'uploads/company/' . $companyId . '/' . $name;
}

function log_activity(?int $companyId, ?int $userId, string $action, string $description='', array $meta=[]): void {
    try {
        if (!table_exists('activity_logs')) return;
        $stmt = db()->prepare('INSERT INTO activity_logs (company_id,user_id,action,description,ip_address,user_agent,meta_json) VALUES (?,?,?,?,?,?,?)');
        $stmt->execute([$companyId ?: null,$userId ?: null,substr($action,0,100),substr($description,0,500),substr((string)($_SERVER['REMOTE_ADDR'] ?? ''),0,80),substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''),0,255),$meta ? json_encode($meta,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) : null]);
    } catch (Throwable $e) {}
}

function send_simple_email(string $to, string $subject, string $body, ?int $companyId=null): bool {
    $from = $companyId ? trim((string)company_pref($companyId,'smtp_from_email','')) : '';
    if ($from === '') $from = defined('APP_EMAIL_FROM') ? APP_EMAIL_FROM : ('no-reply@' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $fromName = $companyId ? trim((string)company_pref($companyId,'smtp_from_name',app_name())) : app_name();
    $headers = 'From: ' . $fromName . ' <' . $from . ">\r\n" . 'Reply-To: ' . $from . "\r\n" . 'Content-Type: text/plain; charset=UTF-8';
    try { return @mail($to, $subject, $body, $headers); } catch (Throwable $e) { return false; }
}

function is_local_request(): bool {
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    return str_contains($host,'localhost') || str_contains($host,'127.0.0.1') || str_contains($host,'::1');
}

function login_attempt_locked(string $email, string $ip, int $maxAttempts=5, int $minutes=15): bool {
    if (!table_exists('login_attempts')) return false;
    $minutes = max(1,min(1440,$minutes));
    $stmt = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE email=? AND ip_address=? AND success=0 AND created_at >= DATE_SUB(NOW(), INTERVAL ' . $minutes . ' MINUTE)');
    $stmt->execute([$email,$ip]);
    return (int)$stmt->fetchColumn() >= max(1,$maxAttempts);
}

function record_login_attempt(string $email, string $ip, bool $success): void {
    try {
        if (!table_exists('login_attempts')) return;
        db()->prepare('INSERT INTO login_attempts (email,ip_address,success,user_agent) VALUES (?,?,?,?)')->execute([$email,$ip,$success?1:0,substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''),0,255)]);
    } catch (Throwable $e) {}
}

function clear_login_attempts(string $email, string $ip): void {
    try { if (table_exists('login_attempts')) db()->prepare('DELETE FROM login_attempts WHERE email=? AND ip_address=?')->execute([$email,$ip]); } catch (Throwable $e) {}
}

function login_destination(array $user): string {
    if (($user['role'] ?? '') === 'super_admin') return 'dashboard.php';
    $dest = (string)company_pref((int)($user['company_id'] ?? 0),'default_dashboard','dashboard.php');
    $allowed = ['dashboard.php','pos.php','reports.php'];
    if (!in_array($dest,$allowed,true)) $dest='dashboard.php';
    if (($user['role'] ?? '') === 'cashier' && $dest === 'reports.php') $dest='dashboard.php';
    return $dest;
}

function run_auto_migrations(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {

        if (!table_exists('company_preferences') && table_exists('companies')) {
            db()->exec("CREATE TABLE company_preferences (
                company_id INT NOT NULL,
                setting_key VARCHAR(80) NOT NULL,
                setting_value LONGTEXT NULL,
                updated_at DATETIME NULL,
                PRIMARY KEY (company_id, setting_key),
                CONSTRAINT fk_company_preferences_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (!table_exists('activity_logs')) {
            db()->exec("CREATE TABLE activity_logs (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                company_id INT NULL,
                user_id INT NULL,
                action VARCHAR(100) NOT NULL,
                description VARCHAR(500) NULL,
                ip_address VARCHAR(80) NULL,
                user_agent VARCHAR(255) NULL,
                meta_json LONGTEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_activity_company_date (company_id, created_at),
                INDEX idx_activity_user_date (user_id, created_at),
                CONSTRAINT fk_activity_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
                CONSTRAINT fk_activity_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (!table_exists('login_attempts')) {
            db()->exec("CREATE TABLE login_attempts (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                email VARCHAR(150) NOT NULL,
                ip_address VARCHAR(80) NOT NULL,
                success TINYINT(1) NOT NULL DEFAULT 0,
                user_agent VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_login_attempt_email_ip (email, ip_address, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (!table_exists('login_2fa_otps')) {
            db()->exec("CREATE TABLE login_2fa_otps (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                otp_hash VARCHAR(128) NOT NULL,
                expires_at DATETIME NOT NULL,
                used_at DATETIME NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_login_2fa_user (user_id, expires_at, used_at),
                CONSTRAINT fk_login_2fa_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (!table_exists('outlets') && table_exists('companies')) {
            db()->exec("CREATE TABLE outlets (
                id INT AUTO_INCREMENT PRIMARY KEY,
                company_id INT NOT NULL,
                name VARCHAR(150) NOT NULL,
                code VARCHAR(80) NULL,
                address TEXT NULL,
                phone VARCHAR(50) NULL,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                auto_disabled_by_plan TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL,
                INDEX idx_outlets_company (company_id,status),
                UNIQUE KEY uniq_outlet_company_code (company_id,code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (table_exists('outlets') && !column_exists('outlets','auto_disabled_by_plan')) {
            db()->exec("ALTER TABLE outlets ADD auto_disabled_by_plan TINYINT(1) NOT NULL DEFAULT 0 AFTER status");
        }
        if (table_exists('outlets') && !column_exists('outlets','updated_at')) {
            db()->exec("ALTER TABLE outlets ADD updated_at TIMESTAMP NULL DEFAULT NULL AFTER created_at");
        }
        if (table_exists('outlets') && table_exists('companies')) {
            foreach (db()->query('SELECT id,name,address,phone FROM companies')->fetchAll() as $co) {
                $stmt=db()->prepare('SELECT id FROM outlets WHERE company_id=? ORDER BY id LIMIT 1');$stmt->execute([(int)$co['id']]);
                if(!(int)($stmt->fetchColumn()?:0)) {
                    $stmt=db()->prepare('INSERT INTO outlets(company_id,name,code,address,phone,status) VALUES(?,?,?,?,?,"active")');
                    $stmt->execute([(int)$co['id'],'Main Outlet','OUT-'.(int)$co['id'].'-001',(string)($co['address']??''),(string)($co['phone']??'')]);
                }
            }
        }
        if (!table_exists('terminals') && table_exists('companies')) {
            db()->exec("CREATE TABLE terminals (
                id INT AUTO_INCREMENT PRIMARY KEY,
                company_id INT NOT NULL,
                outlet_id INT NULL,
                name VARCHAR(120) NOT NULL,
                location VARCHAR(160) NULL,
                code VARCHAR(80) NULL,
                status ENUM('active','inactive') NOT NULL DEFAULT 'active',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_terminals_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
                INDEX idx_terminals_company (company_id, status),
                UNIQUE KEY uniq_terminal_company_code (company_id, code)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (table_exists('terminals') && !column_exists('terminals','outlet_id')) {
            db()->exec("ALTER TABLE terminals ADD outlet_id INT NULL AFTER company_id");
            try { db()->exec("ALTER TABLE terminals ADD INDEX idx_terminals_outlet (company_id,outlet_id,status)"); } catch(Throwable $e) {}
        }
        if (table_exists('users')) {
            try { db()->exec("ALTER TABLE users MODIFY role ENUM('super_admin','owner','manager','outlet_manager','cashier') NOT NULL DEFAULT 'cashier'"); } catch(Throwable $e) {}
            if (!column_exists('users','outlet_id')) { db()->exec("ALTER TABLE users ADD outlet_id INT NULL AFTER status"); try { db()->exec("ALTER TABLE users ADD INDEX idx_users_outlet (company_id,outlet_id,role)"); } catch(Throwable $e) {} }
        }
        if (table_exists('terminals') && !column_exists('terminals', 'auto_disabled_by_plan')) {
            db()->exec("ALTER TABLE terminals ADD auto_disabled_by_plan TINYINT(1) NOT NULL DEFAULT 0 AFTER status");
            try { db()->exec("ALTER TABLE terminals ADD INDEX idx_terminals_plan_auto (company_id, auto_disabled_by_plan, status)"); } catch (Throwable $e) {}
        }
        if (table_exists('users') && table_exists('terminals') && !column_exists('users', 'terminal_id')) {
            db()->exec("ALTER TABLE users ADD terminal_id INT NULL AFTER status");
            try { db()->exec("ALTER TABLE users ADD INDEX idx_users_terminal (terminal_id)"); } catch (Throwable $e) {}
        }
        if (table_exists('expenses') && !column_exists('expenses','outlet_id')) { db()->exec("ALTER TABLE expenses ADD outlet_id INT NULL AFTER company_id"); try { db()->exec("ALTER TABLE expenses ADD INDEX idx_expenses_outlet_date (company_id,outlet_id,expense_date)"); } catch(Throwable $e) {} }
        if (table_exists('purchases') && !column_exists('purchases','outlet_id')) { db()->exec("ALTER TABLE purchases ADD outlet_id INT NULL AFTER company_id"); try { db()->exec("ALTER TABLE purchases ADD INDEX idx_purchases_outlet_date (company_id,outlet_id,created_at)"); } catch(Throwable $e) {} }
        if (table_exists('sales') && table_exists('terminals') && !column_exists('sales', 'terminal_id')) {
            db()->exec("ALTER TABLE sales ADD terminal_id INT NULL AFTER user_id");
            try { db()->exec("ALTER TABLE sales ADD INDEX idx_sales_terminal (terminal_id)"); } catch (Throwable $e) {}
        }
        if (table_exists('companies')) {
            $companyColumns = [
                'point_enabled' => "ALTER TABLE companies ADD point_enabled TINYINT(1) NOT NULL DEFAULT 1 AFTER invoice_footer",
                'points_per_amount' => "ALTER TABLE companies ADD points_per_amount DECIMAL(12,2) NOT NULL DEFAULT 100 AFTER point_enabled",
                'point_reset_months' => "ALTER TABLE companies ADD point_reset_months INT NOT NULL DEFAULT 3 AFTER points_per_amount",
                'point_last_reset_at' => "ALTER TABLE companies ADD point_last_reset_at DATE NULL AFTER point_reset_months",
                'point_next_reset_at' => "ALTER TABLE companies ADD point_next_reset_at DATE NULL AFTER point_last_reset_at",
                'receipt_width' => "ALTER TABLE companies ADD receipt_width VARCHAR(20) NOT NULL DEFAULT '80mm' AFTER point_next_reset_at",
                'primary_color' => "ALTER TABLE companies ADD primary_color VARCHAR(20) NOT NULL DEFAULT '#111827' AFTER receipt_width",
                'plan_id' => "ALTER TABLE companies ADD plan_id INT NULL AFTER created_at",
                'product_limit_override' => "ALTER TABLE companies ADD product_limit_override INT NULL AFTER plan_id",
                'terminal_limit_override' => "ALTER TABLE companies ADD terminal_limit_override INT NULL AFTER product_limit_override",
                'outlet_limit_override' => "ALTER TABLE companies ADD outlet_limit_override INT NULL AFTER terminal_limit_override",
                'allow_dashboard_sales_reset' => "ALTER TABLE companies ADD allow_dashboard_sales_reset TINYINT(1) NOT NULL DEFAULT 0 AFTER terminal_limit_override",
                'dashboard_sales_reset_at' => "ALTER TABLE companies ADD dashboard_sales_reset_at DATETIME NULL AFTER allow_dashboard_sales_reset",
                'allow_product_images' => "ALTER TABLE companies ADD allow_product_images TINYINT(1) NOT NULL DEFAULT 1 AFTER dashboard_sales_reset_at",
                'allow_point_system' => "ALTER TABLE companies ADD allow_point_system TINYINT(1) NOT NULL DEFAULT 1 AFTER allow_product_images",
                'allow_shop_data_reset' => "ALTER TABLE companies ADD allow_shop_data_reset TINYINT(1) NOT NULL DEFAULT 0 AFTER allow_point_system",
                'allow_owner_account_edit' => "ALTER TABLE companies ADD allow_owner_account_edit TINYINT(1) NOT NULL DEFAULT 1 AFTER allow_shop_data_reset",
                'subscription_billing_cycle' => "ALTER TABLE companies ADD subscription_billing_cycle ENUM('monthly','yearly') NOT NULL DEFAULT 'monthly' AFTER subscription_expires_at"
            ];
            foreach ($companyColumns as $col => $sql) if (!column_exists('companies', $col)) db()->exec($sql);
            db()->exec("UPDATE companies SET point_next_reset_at = DATE_ADD(CURDATE(), INTERVAL point_reset_months MONTH) WHERE point_next_reset_at IS NULL");
            db()->exec("UPDATE companies SET primary_color='#4f46e5' WHERE primary_color IS NULL OR primary_color='' OR LOWER(primary_color)='#111827'");
        }
        if (table_exists('plans')) {
            if (!column_exists('plans', 'terminal_limit')) db()->exec("ALTER TABLE plans ADD terminal_limit INT NOT NULL DEFAULT 1 AFTER product_limit");
            if (!column_exists('plans', 'user_limit')) db()->exec("ALTER TABLE plans ADD user_limit INT NOT NULL DEFAULT 2 AFTER terminal_limit");
            if (!column_exists('plans', 'branch_limit')) db()->exec("ALTER TABLE plans ADD branch_limit INT NOT NULL DEFAULT 1 AFTER user_limit");
            if (!column_exists('plans', 'yearly_price')) db()->exec("ALTER TABLE plans ADD yearly_price DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER monthly_price");
            ensure_default_plans();
            // Upgrade the original default branch limits to the multi-outlet defaults.
            // Custom package values outside these old defaults are left untouched.
            try { db()->exec("UPDATE plans SET branch_limit=3 WHERE name='Premium' AND branch_limit=1"); } catch (Throwable $e) {}
            try { db()->exec("UPDATE plans SET branch_limit=5 WHERE name='Professional' AND branch_limit=3"); } catch (Throwable $e) {}
            if (table_exists('companies') && column_exists('companies', 'plan_id')) {
                $basicId = (int)db()->query("SELECT id FROM plans WHERE name='Basic' LIMIT 1")->fetchColumn();
                if ($basicId) db()->exec("UPDATE companies SET plan_id = $basicId WHERE plan_id IS NULL");
            }
        }

        if (table_exists('outlets')) {
            foreach (db()->query('SELECT id FROM companies')->fetchAll() as $co) {
                $cid0=(int)$co['id'];$oid0=ensure_default_outlet($cid0);
                if($oid0 && table_exists('terminals') && column_exists('terminals','outlet_id')) db()->prepare('UPDATE terminals SET outlet_id=? WHERE company_id=? AND outlet_id IS NULL')->execute([$oid0,$cid0]);
                if($oid0 && table_exists('users') && column_exists('users','outlet_id')) {
                    db()->prepare('UPDATE users u LEFT JOIN terminals t ON t.id=u.terminal_id SET u.outlet_id=COALESCE(t.outlet_id,?) WHERE u.company_id=? AND u.role IN ("outlet_manager","cashier") AND u.outlet_id IS NULL')->execute([$oid0,$cid0]);
                }
                if($oid0 && table_exists('expenses') && column_exists('expenses','outlet_id')) db()->prepare('UPDATE expenses SET outlet_id=? WHERE company_id=? AND outlet_id IS NULL')->execute([$oid0,$cid0]);
                if($oid0 && table_exists('purchases') && column_exists('purchases','outlet_id')) db()->prepare('UPDATE purchases SET outlet_id=? WHERE company_id=? AND outlet_id IS NULL')->execute([$oid0,$cid0]);
            }
        }
        if (table_exists('products')) {
            if (!column_exists('products', 'terminal_id')) {
                db()->exec("ALTER TABLE products ADD terminal_id INT NULL AFTER company_id");
                try { db()->exec("ALTER TABLE products ADD INDEX idx_product_terminal (company_id, terminal_id)"); } catch (Throwable $e) {}
            }
            if (!column_exists('products', 'image_path')) {
                db()->exec("ALTER TABLE products ADD image_path VARCHAR(255) NULL AFTER barcode");
            }
            if (table_exists('terminals')) {
                $companyIds = db()->query('SELECT id FROM companies')->fetchAll();
                foreach ($companyIds as $companyRow) {
                    $companyId = (int)$companyRow['id'];
                    ensure_default_terminal($companyId);
                    $stmt = db()->prepare('SELECT id FROM terminals WHERE company_id=? AND status="active" ORDER BY id ASC LIMIT 1');
                    $stmt->execute([$companyId]);
                    $defaultTerminalId = (int)($stmt->fetchColumn() ?: 0);
                    if ($defaultTerminalId) {
                        db()->prepare('UPDATE products SET terminal_id=? WHERE company_id=? AND terminal_id IS NULL')->execute([$defaultTerminalId, $companyId]);
                    }
                }
            }
        }

        if (table_exists('categories') && table_exists('terminals')) {
            if (!column_exists('categories', 'terminal_id')) {
                db()->exec("ALTER TABLE categories ADD terminal_id INT NULL AFTER company_id");
                try { db()->exec("ALTER TABLE categories ADD INDEX idx_category_terminal (company_id, terminal_id)"); } catch (Throwable $e) {}
            }
            try { db()->exec("ALTER TABLE categories DROP INDEX uniq_category_company_name"); } catch (Throwable $e) {}
            try { db()->exec("ALTER TABLE categories ADD UNIQUE KEY uniq_category_company_terminal_name (company_id, terminal_id, name)"); } catch (Throwable $e) {}

            $categoryRows = db()->query('SELECT id, company_id, name FROM categories WHERE terminal_id IS NULL')->fetchAll();
            foreach ($categoryRows as $catRow) {
                $catId = (int)$catRow['id'];
                $companyId = (int)$catRow['company_id'];
                ensure_default_terminal($companyId);
                $stmt = db()->prepare('SELECT DISTINCT terminal_id FROM products WHERE company_id=? AND category_id=? AND terminal_id IS NOT NULL ORDER BY terminal_id ASC');
                $stmt->execute([$companyId, $catId]);
                $terminalIds = array_map('intval', array_column($stmt->fetchAll(), 'terminal_id'));
                if (!$terminalIds) {
                    $stmt = db()->prepare('SELECT id FROM terminals WHERE company_id=? AND status="active" ORDER BY id ASC LIMIT 1');
                    $stmt->execute([$companyId]);
                    $defaultTid = (int)($stmt->fetchColumn() ?: 0);
                    if ($defaultTid) $terminalIds = [$defaultTid];
                }
                if (!$terminalIds) continue;
                $firstTid = (int)$terminalIds[0];
                db()->prepare('UPDATE categories SET terminal_id=? WHERE id=? AND company_id=?')->execute([$firstTid, $catId, $companyId]);

                foreach (array_slice($terminalIds, 1) as $tid) {
                    $stmt = db()->prepare('SELECT id FROM categories WHERE company_id=? AND terminal_id=? AND name=? LIMIT 1');
                    $stmt->execute([$companyId, $tid, $catRow['name']]);
                    $newCatId = (int)($stmt->fetchColumn() ?: 0);
                    if (!$newCatId) {
                        $stmt = db()->prepare('INSERT INTO categories (company_id, terminal_id, name) VALUES (?,?,?)');
                        $stmt->execute([$companyId, $tid, $catRow['name']]);
                        $newCatId = (int)db()->lastInsertId();
                    }
                    db()->prepare('UPDATE products SET category_id=? WHERE company_id=? AND category_id=? AND terminal_id=?')->execute([$newCatId, $companyId, $catId, $tid]);
                }
            }
        }

        if (table_exists('customers')) {
            $customerColumns = [
                'points_balance' => "ALTER TABLE customers ADD points_balance DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER opening_due",
                'lifetime_purchase_total' => "ALTER TABLE customers ADD lifetime_purchase_total DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER points_balance",
                'status' => "ALTER TABLE customers ADD status ENUM('active','deleted') NOT NULL DEFAULT 'active' AFTER lifetime_purchase_total",
                'updated_at' => "ALTER TABLE customers ADD updated_at TIMESTAMP NULL DEFAULT NULL AFTER created_at"
            ];
            foreach ($customerColumns as $col => $sql) if (!column_exists('customers', $col)) db()->exec($sql);
            if (column_exists('customers', 'lifetime_purchase_total') && table_exists('sales')) {
                db()->exec("UPDATE customers c SET lifetime_purchase_total = COALESCE((SELECT SUM(s.total) FROM sales s WHERE s.customer_id=c.id AND s.company_id=c.company_id),0) WHERE lifetime_purchase_total = 0");
            }
        }
        if (table_exists('sales')) {
            if (!column_exists('sales', 'tendered_amount')) db()->exec("ALTER TABLE sales ADD tendered_amount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER paid");
            if (!column_exists('sales', 'change_back')) db()->exec("ALTER TABLE sales ADD change_back DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER tendered_amount");
            if (!column_exists('sales', 'points_earned')) db()->exec("ALTER TABLE sales ADD points_earned DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER due");
            if (!column_exists('sales', 'points_redeemed')) db()->exec("ALTER TABLE sales ADD points_redeemed DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER points_earned");
            if (!column_exists('sales', 'points_discount')) db()->exec("ALTER TABLE sales ADD points_discount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER discount");
            if (column_exists('sales', 'tendered_amount') && column_exists('sales', 'change_back')) {
                // Old versions stored customer tendered cash in paid. Normalize so dashboards show only actual money kept by shop.
                db()->exec("UPDATE sales SET tendered_amount = CASE WHEN tendered_amount IS NULL OR tendered_amount = 0 THEN paid ELSE tendered_amount END");
                if (table_exists('due_payments')) {
                    db()->exec("UPDATE sales s
                        LEFT JOIN (SELECT sale_id, COALESCE(SUM(amount),0) due_paid FROM due_payments WHERE sale_id IS NOT NULL GROUP BY sale_id) dp ON dp.sale_id=s.id
                        SET
                            s.change_back = GREATEST(COALESCE(s.tendered_amount,0) - GREATEST(COALESCE(s.total,0) - COALESCE(s.points_discount,0), 0), 0),
                            s.paid = LEAST(LEAST(COALESCE(s.tendered_amount,0), GREATEST(COALESCE(s.total,0) - COALESCE(s.points_discount,0), 0)) + COALESCE(dp.due_paid,0), GREATEST(COALESCE(s.total,0) - COALESCE(s.points_discount,0), 0)),
                            s.due = GREATEST(GREATEST(COALESCE(s.total,0) - COALESCE(s.points_discount,0), 0) - LEAST(LEAST(COALESCE(s.tendered_amount,0), GREATEST(COALESCE(s.total,0) - COALESCE(s.points_discount,0), 0)) + COALESCE(dp.due_paid,0), GREATEST(COALESCE(s.total,0) - COALESCE(s.points_discount,0), 0)), 0)
                        WHERE COALESCE(s.tendered_amount,0) > 0 OR COALESCE(dp.due_paid,0)>0");
                } else {
                    db()->exec("UPDATE sales SET change_back = GREATEST(tendered_amount - total, 0), paid = LEAST(tendered_amount, total), due = GREATEST(total - LEAST(tendered_amount, total), 0) WHERE tendered_amount > 0");
                }
            }
            if (column_exists('sales', 'points_discount') && column_exists('sales', 'points_redeemed')) {
                // Backfill point discount for rows saved before the discount column existed.
                db()->exec("UPDATE sales SET points_discount = points_redeemed WHERE COALESCE(points_discount,0)=0 AND COALESCE(points_redeemed,0)>0");
            }
            if (column_exists('sales', 'points_discount') && table_exists('customer_points')) {
                db()->exec("UPDATE sales s JOIN (SELECT sale_id, ABS(COALESCE(SUM(points),0)) redeemed FROM customer_points WHERE type='redeemed' AND sale_id IS NOT NULL GROUP BY sale_id) cp ON cp.sale_id=s.id SET s.points_redeemed = CASE WHEN COALESCE(s.points_redeemed,0)=0 THEN cp.redeemed ELSE s.points_redeemed END, s.points_discount = CASE WHEN COALESCE(s.points_discount,0)=0 THEN cp.redeemed ELSE s.points_discount END WHERE cp.redeemed>0");
            }
            if (column_exists('sales', 'points_discount') && column_exists('sales', 'tendered_amount') && table_exists('sale_items')) {
                // Final normalized format:
                // sales.total = full bill before point redeem; sales.paid = actual cash/payment kept by shop;
                // sales.points_discount = point value; sales.due = remaining cash due after points and paid.
                db()->exec("UPDATE sales s
                    JOIN (SELECT sale_id, COALESCE(SUM(total),0) item_total FROM sale_items GROUP BY sale_id) x ON x.sale_id=s.id
                    LEFT JOIN (SELECT sale_id, COALESCE(SUM(amount),0) due_paid FROM due_payments WHERE sale_id IS NOT NULL GROUP BY sale_id) dp ON dp.sale_id=s.id
                    SET
                        s.total = GREATEST(x.item_total - COALESCE(s.discount,0), 0),
                        s.paid = LEAST(LEAST((CASE WHEN COALESCE(s.tendered_amount,0)>0 THEN COALESCE(s.tendered_amount,0) ELSE COALESCE(s.paid,0) END), GREATEST(x.item_total - COALESCE(s.discount,0) - COALESCE(s.points_discount,0), 0)) + COALESCE(dp.due_paid,0), GREATEST(x.item_total - COALESCE(s.discount,0) - COALESCE(s.points_discount,0), 0)),
                        s.change_back = GREATEST((CASE WHEN COALESCE(s.tendered_amount,0)>0 THEN COALESCE(s.tendered_amount,0) ELSE COALESCE(s.paid,0) END) - GREATEST(x.item_total - COALESCE(s.discount,0) - COALESCE(s.points_discount,0), 0), 0),
                        s.due = GREATEST(GREATEST(x.item_total - COALESCE(s.discount,0) - COALESCE(s.points_discount,0), 0) - LEAST(LEAST((CASE WHEN COALESCE(s.tendered_amount,0)>0 THEN COALESCE(s.tendered_amount,0) ELSE COALESCE(s.paid,0) END), GREATEST(x.item_total - COALESCE(s.discount,0) - COALESCE(s.points_discount,0), 0)) + COALESCE(dp.due_paid,0), GREATEST(x.item_total - COALESCE(s.discount,0) - COALESCE(s.points_discount,0), 0)), 0)
                    WHERE COALESCE(s.points_discount,0)>0");
            }
        }
        if (!table_exists('customer_points')) {
            db()->exec("CREATE TABLE customer_points (
                id INT AUTO_INCREMENT PRIMARY KEY,
                company_id INT NOT NULL,
                customer_id INT NOT NULL,
                sale_id INT NULL,
                points DECIMAL(12,2) NOT NULL,
                balance_after DECIMAL(12,2) NOT NULL DEFAULT 0,
                type ENUM('earned','manual','reset','redeemed') NOT NULL DEFAULT 'earned',
                note VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_customer_points_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
                CONSTRAINT fk_customer_points_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
                CONSTRAINT fk_customer_points_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE SET NULL,
                INDEX idx_customer_points_customer (customer_id),
                INDEX idx_customer_points_company (company_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            try { db()->exec("ALTER TABLE customer_points MODIFY type ENUM('earned','manual','reset','redeemed') NOT NULL DEFAULT 'earned'"); } catch (Throwable $e) {}
        }
        if (!table_exists('due_payments')) {
            db()->exec("CREATE TABLE due_payments (
                id INT AUTO_INCREMENT PRIMARY KEY,
                company_id INT NOT NULL,
                customer_id INT NOT NULL,
                sale_id INT NULL,
                terminal_id INT NULL,
                received_by INT NULL,
                payment_no VARCHAR(80) NOT NULL,
                amount DECIMAL(12,2) NOT NULL,
                payment_method VARCHAR(40) DEFAULT 'cash',
                note TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_due_payments_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
                CONSTRAINT fk_due_payments_customer FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE,
                CONSTRAINT fk_due_payments_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE SET NULL,
                CONSTRAINT fk_due_payments_terminal FOREIGN KEY (terminal_id) REFERENCES terminals(id) ON DELETE SET NULL,
                CONSTRAINT fk_due_payments_user FOREIGN KEY (received_by) REFERENCES users(id) ON DELETE SET NULL,
                INDEX idx_due_payments_company_date (company_id, created_at),
                INDEX idx_due_payments_customer (customer_id),
                INDEX idx_due_payments_payment_no (payment_no),
                INDEX idx_due_payments_terminal (terminal_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (!table_exists('sale_delete_logs')) {
            db()->exec("CREATE TABLE sale_delete_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                company_id INT NOT NULL,
                sale_id INT NULL,
                invoice_no VARCHAR(80) NULL,
                deleted_by INT NULL,
                reason TEXT NULL,
                sale_snapshot LONGTEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_sale_delete_logs_company (company_id, created_at),
                INDEX idx_sale_delete_logs_invoice (invoice_no),
                CONSTRAINT fk_sale_delete_logs_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
                CONSTRAINT fk_sale_delete_logs_user FOREIGN KEY (deleted_by) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (!table_exists('password_reset_otps')) {
            db()->exec("CREATE TABLE password_reset_otps (
                id INT AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                email VARCHAR(150) NOT NULL,
                otp_hash VARCHAR(128) NOT NULL,
                expires_at DATETIME NOT NULL,
                used_at DATETIME NULL,
                ip_address VARCHAR(80) NULL,
                user_agent VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_password_reset_email (email, expires_at),
                INDEX idx_password_reset_user (user_id, used_at),
                CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        if (!table_exists('client_change_logs')) {
            db()->exec("CREATE TABLE client_change_logs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                company_id INT NOT NULL,
                user_id INT NULL,
                changed_by_user_id INT NULL,
                field_name VARCHAR(80) NOT NULL,
                old_value TEXT NULL,
                new_value TEXT NULL,
                note VARCHAR(255) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_client_logs_company (company_id, created_at),
                INDEX idx_client_logs_user (user_id),
                CONSTRAINT fk_client_logs_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
                CONSTRAINT fk_client_logs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (!table_exists('subscription_requests')) {
            db()->exec("CREATE TABLE subscription_requests (
                id INT AUTO_INCREMENT PRIMARY KEY,
                company_id INT NOT NULL,
                user_id INT NULL,
                current_plan_id INT NULL,
                requested_plan_id INT NOT NULL,
                billing_cycle ENUM('monthly','yearly') NOT NULL DEFAULT 'monthly',
                requested_price DECIMAL(12,2) NOT NULL DEFAULT 0,
                status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
                note TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                decided_at DATETIME NULL,
                decided_by INT NULL,
                INDEX idx_subscription_requests_company (company_id, status),
                CONSTRAINT fk_subscription_requests_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
                CONSTRAINT fk_subscription_requests_plan FOREIGN KEY (requested_plan_id) REFERENCES plans(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }
        if (!table_exists('client_plan_prices')) {
            db()->exec("CREATE TABLE client_plan_prices (
                id INT AUTO_INCREMENT PRIMARY KEY,
                company_id INT NOT NULL,
                plan_id INT NOT NULL,
                monthly_price DECIMAL(12,2) NULL,
                yearly_price DECIMAL(12,2) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT NULL,
                UNIQUE KEY uniq_client_plan_price (company_id, plan_id),
                INDEX idx_client_plan_prices_company (company_id),
                CONSTRAINT fk_client_plan_prices_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE,
                CONSTRAINT fk_client_plan_prices_plan FOREIGN KEY (plan_id) REFERENCES plans(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        if (table_exists('terminals') && table_exists('companies')) {
            $companyIds = db()->query('SELECT id FROM companies')->fetchAll();
            foreach ($companyIds as $companyRow) {
                $syncCompanyId = (int)$companyRow['id'];
                ensure_default_terminal($syncCompanyId);
                sync_company_terminals_to_plan($syncCompanyId);
            }
        }
    } catch (Throwable $e) {
        // Keep the app usable; the visible page will show the real error if a later query needs a missing column.
    }
}

function company_settings(int $companyId): array {
    $stmt = db()->prepare('SELECT * FROM companies WHERE id=? LIMIT 1');
    $stmt->execute([$companyId]);
    return $stmt->fetch() ?: [];
}

function next_point_reset_date(int $months, ?string $fromDate = null): string {
    $months = max(1, min(36, $months));
    $base = $fromDate ?: date('Y-m-d');
    return date('Y-m-d', strtotime('+' . $months . ' months', strtotime($base)));
}

function maybe_reset_points(int $companyId, bool $force = false): void {
    $settings = company_settings($companyId);
    if (!$settings) return;
    $enabled = company_points_enabled($companyId);
    $months = max(1, (int)($settings['point_reset_months'] ?? 3));
    $next = $settings['point_next_reset_at'] ?? null;
    if (!$force && !$enabled) return;
    if (!$force && $next && strtotime($next) > strtotime(date('Y-m-d'))) return;

    $started = !db()->inTransaction();
    if ($started) db()->beginTransaction();
    try {
        $stmt = db()->prepare('SELECT id, points_balance FROM customers WHERE company_id=? AND status="active" AND points_balance > 0');
        $stmt->execute([$companyId]);
        $customers = $stmt->fetchAll();
        foreach ($customers as $c) {
            $points = (float)$c['points_balance'];
            $ins = db()->prepare('INSERT INTO customer_points (company_id,customer_id,sale_id,points,balance_after,type,note) VALUES (?,?,?,?,?,?,?)');
            $ins->execute([$companyId, $c['id'], null, -$points, 0, 'reset', $force ? 'Manual points reset' : 'Automatic points reset']);
        }
        db()->prepare('UPDATE customers SET points_balance=0, updated_at=NOW() WHERE company_id=? AND status="active"')->execute([$companyId]);
        $newNext = next_point_reset_date($months);
        db()->prepare('UPDATE companies SET point_last_reset_at=CURDATE(), point_next_reset_at=? WHERE id=?')->execute([$newNext, $companyId]);
        if ($started) db()->commit();
    } catch (Throwable $e) {
        if ($started && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

function award_customer_points(int $companyId, int $customerId, int $saleId, float $saleTotal): float {
    $settings = company_settings($companyId);
    if (!$settings || !company_points_enabled($companyId)) return 0;
    $amountPerPoint = max(1, (float)($settings['points_per_amount'] ?? 100));
    $points = floor($saleTotal / $amountPerPoint);
    if ($points <= 0) return 0;
    $stmt = db()->prepare('UPDATE customers SET points_balance = points_balance + ?, updated_at=NOW() WHERE id=? AND company_id=? AND status="active"');
    $stmt->execute([$points, $customerId, $companyId]);
    $stmt = db()->prepare('SELECT points_balance FROM customers WHERE id=? AND company_id=?');
    $stmt->execute([$customerId, $companyId]);
    $balance = (float)($stmt->fetchColumn() ?: 0);
    $stmt = db()->prepare('INSERT INTO customer_points (company_id,customer_id,sale_id,points,balance_after,type,note) VALUES (?,?,?,?,?,?,?)');
    $stmt->execute([$companyId, $customerId, $saleId, $points, $balance, 'earned', 'Points earned from sale']);
    db()->prepare('UPDATE sales SET points_earned=? WHERE id=? AND company_id=?')->execute([$points, $saleId, $companyId]);
    return $points;
}


function dashboard_sales_reset_enabled(int $companyId): bool {
    if (!table_exists('companies') || !column_exists('companies', 'allow_dashboard_sales_reset')) return false;
    $stmt = db()->prepare('SELECT allow_dashboard_sales_reset FROM companies WHERE id=? LIMIT 1');
    $stmt->execute([$companyId]);
    return (int)($stmt->fetchColumn() ?: 0) === 1;
}




function low_stock_sql(string $alias = ''): string {
    $prefix = $alias !== '' ? rtrim($alias, '.') . '.' : '';
    return 'COALESCE(' . $prefix . 'stock,0) <= CASE WHEN COALESCE(' . $prefix . 'low_stock_alert,0) > 0 THEN ' . $prefix . 'low_stock_alert ELSE 5 END';
}

function product_is_low_stock(array $product): bool {
    $stock = (float)($product['stock'] ?? 0);
    $alert = (float)($product['low_stock_alert'] ?? 5);
    if ($alert <= 0) $alert = 5;
    return $stock <= $alert;
}


function company_points_allowed(int $companyId): bool {
    if (!table_exists('companies')) return true;
    if (!column_exists('companies', 'allow_point_system')) return true;
    $stmt = db()->prepare('SELECT allow_point_system FROM companies WHERE id=? LIMIT 1');
    $stmt->execute([$companyId]);
    return (int)($stmt->fetchColumn() ?? 1) === 1;
}

function company_points_enabled(int $companyId): bool {
    if (!company_points_allowed($companyId)) return false;
    if (!table_exists('companies') || !column_exists('companies', 'point_enabled')) return true;
    $stmt = db()->prepare('SELECT point_enabled FROM companies WHERE id=? LIMIT 1');
    $stmt->execute([$companyId]);
    return (int)($stmt->fetchColumn() ?? 1) === 1;
}

function product_images_enabled(int $companyId): bool {
    if (!table_exists('companies') || !column_exists('companies', 'allow_product_images')) return true;
    $stmt = db()->prepare('SELECT allow_product_images FROM companies WHERE id=? LIMIT 1');
    $stmt->execute([$companyId]);
    return (int)($stmt->fetchColumn() ?? 1) === 1;
}


function shop_data_reset_enabled(int $companyId): bool {
    if (!table_exists('companies') || !column_exists('companies', 'allow_shop_data_reset')) return false;
    $stmt = db()->prepare('SELECT allow_shop_data_reset FROM companies WHERE id=? LIMIT 1');
    $stmt->execute([$companyId]);
    return (int)($stmt->fetchColumn() ?: 0) === 1;
}

function reset_shop_data(int $companyId, array $modules): array {
    $allowed = ['sales','purchases','expenses','customers','products','categories','suppliers','terminals','staff'];
    $modules = array_values(array_unique(array_intersect($modules, $allowed)));
    if (!$modules) throw new Exception('Select at least one data type to reset.');
    $has = fn(string $m): bool => in_array($m, $modules, true);
    $summary = [];
    $imagesToDelete = [];

    $started = !db()->inTransaction();
    if ($started) db()->beginTransaction();
    try {
        if ($has('sales')) {
            if (table_exists('due_payments')) {
                $stmt = db()->prepare('DELETE FROM due_payments WHERE company_id=?');
                $stmt->execute([$companyId]);
            }
            if (table_exists('sale_delete_logs')) {
                $stmt = db()->prepare('DELETE FROM sale_delete_logs WHERE company_id=?');
                $stmt->execute([$companyId]);
                $summary['deleted invoice logs'] = $stmt->rowCount();
            }
            if (table_exists('customer_points')) {
                $stmt = db()->prepare('DELETE FROM customer_points WHERE company_id=?');
                $stmt->execute([$companyId]);
                $summary['point history'] = $stmt->rowCount();
            }
            if (table_exists('sale_items') && table_exists('sales')) {
                $stmt = db()->prepare('DELETE si FROM sale_items si INNER JOIN sales s ON s.id=si.sale_id WHERE s.company_id=?');
                $stmt->execute([$companyId]);
                $summary['sale items'] = $stmt->rowCount();
            }
            if (table_exists('sales')) {
                $stmt = db()->prepare('DELETE FROM sales WHERE company_id=?');
                $stmt->execute([$companyId]);
                $summary['sales invoices'] = $stmt->rowCount();
            }
            if (table_exists('customers')) {
                db()->prepare('UPDATE customers SET points_balance=0, lifetime_purchase_total=0, updated_at=NOW() WHERE company_id=?')->execute([$companyId]);
            }
            if (table_exists('companies') && column_exists('companies', 'dashboard_sales_reset_at')) {
                db()->prepare('UPDATE companies SET dashboard_sales_reset_at=NULL WHERE id=?')->execute([$companyId]);
            }
        }

        if ($has('purchases')) {
            if (table_exists('purchase_items') && table_exists('purchases')) {
                $stmt = db()->prepare('DELETE pi FROM purchase_items pi INNER JOIN purchases p ON p.id=pi.purchase_id WHERE p.company_id=?');
                $stmt->execute([$companyId]);
                $summary['purchase items'] = $stmt->rowCount();
            }
            if (table_exists('purchases')) {
                $stmt = db()->prepare('DELETE FROM purchases WHERE company_id=?');
                $stmt->execute([$companyId]);
                $summary['purchases'] = $stmt->rowCount();
            }
        }

        if ($has('expenses') && table_exists('expenses')) {
            $stmt = db()->prepare('DELETE FROM expenses WHERE company_id=?');
            $stmt->execute([$companyId]);
            $summary['expenses'] = $stmt->rowCount();
        }

        if ($has('customers')) {
            if (table_exists('customer_points')) {
                $stmt = db()->prepare('DELETE FROM customer_points WHERE company_id=?');
                $stmt->execute([$companyId]);
                $summary['customer points'] = ($summary['customer points'] ?? 0) + $stmt->rowCount();
            }
            if (table_exists('sales') && column_exists('sales', 'customer_id')) {
                db()->prepare('UPDATE sales SET customer_id=NULL WHERE company_id=?')->execute([$companyId]);
            }
            if (table_exists('customers')) {
                $stmt = db()->prepare('DELETE FROM customers WHERE company_id=?');
                $stmt->execute([$companyId]);
                $summary['customers'] = $stmt->rowCount();
            }
        }

        if ($has('products')) {
            if (table_exists('products') && column_exists('products', 'image_path')) {
                $stmt = db()->prepare('SELECT image_path FROM products WHERE company_id=? AND image_path IS NOT NULL AND image_path<>""');
                $stmt->execute([$companyId]);
                $imagesToDelete = array_column($stmt->fetchAll(), 'image_path');
            }
            if (table_exists('sale_items') && table_exists('products')) {
                $stmt = db()->prepare('DELETE si FROM sale_items si INNER JOIN products p ON p.id=si.product_id WHERE p.company_id=?');
                $stmt->execute([$companyId]);
                $summary['product-linked sale items'] = $stmt->rowCount();
            }
            if (table_exists('purchase_items') && table_exists('products')) {
                $stmt = db()->prepare('DELETE pi FROM purchase_items pi INNER JOIN products p ON p.id=pi.product_id WHERE p.company_id=?');
                $stmt->execute([$companyId]);
                $summary['product-linked purchase items'] = $stmt->rowCount();
            }
            if (table_exists('products')) {
                $stmt = db()->prepare('DELETE FROM products WHERE company_id=?');
                $stmt->execute([$companyId]);
                $summary['products'] = $stmt->rowCount();
            }
        }

        if ($has('categories')) {
            if (table_exists('products') && column_exists('products', 'category_id')) {
                db()->prepare('UPDATE products SET category_id=NULL WHERE company_id=?')->execute([$companyId]);
            }
            if (table_exists('categories')) {
                $stmt = db()->prepare('DELETE FROM categories WHERE company_id=?');
                $stmt->execute([$companyId]);
                $summary['categories'] = $stmt->rowCount();
            }
        }

        if ($has('suppliers')) {
            if (table_exists('purchases') && column_exists('purchases', 'supplier_id')) {
                db()->prepare('UPDATE purchases SET supplier_id=NULL WHERE company_id=?')->execute([$companyId]);
            }
            if (table_exists('suppliers')) {
                $stmt = db()->prepare('DELETE FROM suppliers WHERE company_id=?');
                $stmt->execute([$companyId]);
                $summary['suppliers'] = $stmt->rowCount();
            }
        }

        if ($has('terminals')) {
            if (table_exists('users') && column_exists('users', 'terminal_id')) db()->prepare('UPDATE users SET terminal_id=NULL WHERE company_id=?')->execute([$companyId]);
            if (table_exists('products') && column_exists('products', 'terminal_id')) db()->prepare('UPDATE products SET terminal_id=NULL WHERE company_id=?')->execute([$companyId]);
            if (table_exists('categories') && column_exists('categories', 'terminal_id')) db()->prepare('UPDATE categories SET terminal_id=NULL WHERE company_id=?')->execute([$companyId]);
            if (table_exists('sales') && column_exists('sales', 'terminal_id')) db()->prepare('UPDATE sales SET terminal_id=NULL WHERE company_id=?')->execute([$companyId]);
            if (table_exists('terminals')) {
                $stmt = db()->prepare('DELETE FROM terminals WHERE company_id=?');
                $stmt->execute([$companyId]);
                $summary['terminals'] = $stmt->rowCount();
            }
            ensure_default_terminal($companyId);
        }

        if ($has('staff') && table_exists('users')) {
            $stmt = db()->prepare("DELETE FROM users WHERE company_id=? AND role <> 'owner'");
            $stmt->execute([$companyId]);
            $summary['staff users'] = $stmt->rowCount();
        }

        if ($started) db()->commit();
    } catch (Throwable $e) {
        if ($started && db()->inTransaction()) db()->rollBack();
        throw $e;
    }

    foreach ($imagesToDelete as $relativePath) {
        $path = MATRIXPOS_ROOT . '/' . ltrim((string)$relativePath, '/');
        if (is_file($path)) @unlink($path);
    }
    return $summary;
}


function delete_client_completely(int $companyId): array {
    if ($companyId <= 0) throw new Exception('Invalid client ID.');
    $stmt = db()->prepare('SELECT * FROM companies WHERE id=? LIMIT 1');
    $stmt->execute([$companyId]);
    $company = $stmt->fetch();
    if (!$company) throw new Exception('Client not found.');

    $summary = [];
    $imagesToDelete = [];

    if (table_exists('products') && column_exists('products', 'image_path')) {
        $stmt = db()->prepare('SELECT image_path FROM products WHERE company_id=? AND image_path IS NOT NULL AND image_path<>""');
        $stmt->execute([$companyId]);
        $imagesToDelete = array_column($stmt->fetchAll(), 'image_path');
    }

    $started = !db()->inTransaction();
    if ($started) db()->beginTransaction();
    try {
        if (table_exists('sale_items') && table_exists('sales')) {
            $stmt = db()->prepare('DELETE si FROM sale_items si INNER JOIN sales s ON s.id=si.sale_id WHERE s.company_id=?');
            $stmt->execute([$companyId]);
            $summary['sale items'] = $stmt->rowCount();
        }
        if (table_exists('purchase_items') && table_exists('purchases')) {
            $stmt = db()->prepare('DELETE pi FROM purchase_items pi INNER JOIN purchases p ON p.id=pi.purchase_id WHERE p.company_id=?');
            $stmt->execute([$companyId]);
            $summary['purchase items'] = $stmt->rowCount();
        }
        if (table_exists('sale_items') && table_exists('products')) {
            $stmt = db()->prepare('DELETE si FROM sale_items si INNER JOIN products p ON p.id=si.product_id WHERE p.company_id=?');
            $stmt->execute([$companyId]);
            $summary['product sale items'] = ($summary['product sale items'] ?? 0) + $stmt->rowCount();
        }
        if (table_exists('purchase_items') && table_exists('products')) {
            $stmt = db()->prepare('DELETE pi FROM purchase_items pi INNER JOIN products p ON p.id=pi.product_id WHERE p.company_id=?');
            $stmt->execute([$companyId]);
            $summary['product purchase items'] = ($summary['product purchase items'] ?? 0) + $stmt->rowCount();
        }
        foreach (['due_payments','sale_delete_logs','customer_points','sales','purchases','expenses','products','categories','customers','suppliers','subscription_requests','client_plan_prices','client_change_logs','terminals','outlets','users'] as $table) {
            if (!table_exists($table)) continue;
            $stmt = db()->prepare("DELETE FROM `$table` WHERE company_id=?");
            $stmt->execute([$companyId]);
            $summary[$table] = $stmt->rowCount();
        }
        $stmt = db()->prepare('DELETE FROM companies WHERE id=? LIMIT 1');
        $stmt->execute([$companyId]);
        $summary['client account'] = $stmt->rowCount();
        if ($started) db()->commit();
    } catch (Throwable $e) {
        if ($started && db()->inTransaction()) db()->rollBack();
        throw $e;
    }

    foreach ($imagesToDelete as $relativePath) {
        $path = MATRIXPOS_ROOT . '/' . ltrim((string)$relativePath, '/');
        if (is_file($path)) @unlink($path);
    }
    $uploadDir = MATRIXPOS_ROOT . '/uploads/products/' . $companyId;
    if (is_dir($uploadDir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploadDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($uploadDir);
    }
    return $summary;
}


function owner_can_delete_sales(array $user): bool {
    return ($user['role'] ?? '') === 'owner';
}

function delete_sale_invoice(int $saleId, int $companyId, int $deletedBy, string $reason = ''): string {
    if ($saleId <= 0 || $companyId <= 0) throw new Exception('Invalid invoice.');
    $started = !db()->inTransaction();
    if ($started) db()->beginTransaction();
    try {
        $stmt = db()->prepare('SELECT * FROM sales WHERE id=? AND company_id=? LIMIT 1 FOR UPDATE');
        $stmt->execute([$saleId, $companyId]);
        $sale = $stmt->fetch();
        if (!$sale) throw new Exception('Invoice not found or already deleted.');

        $stmt = db()->prepare('SELECT * FROM sale_items WHERE sale_id=? ORDER BY id ASC');
        $stmt->execute([$saleId]);
        $items = $stmt->fetchAll();

        foreach ($items as $it) {
            $pid = (int)($it['product_id'] ?? 0);
            $qty = (float)($it['qty'] ?? 0);
            if ($pid > 0 && $qty > 0 && table_exists('products')) {
                $upd = db()->prepare('UPDATE products SET stock = stock + ? WHERE id=? AND company_id=?');
                $upd->execute([$qty, $pid, $companyId]);
            }
        }

        $customerId = (int)($sale['customer_id'] ?? 0);
        if ($customerId > 0 && table_exists('customers')) {
            $total = (float)($sale['total'] ?? 0);
            db()->prepare('UPDATE customers SET lifetime_purchase_total = GREATEST(0, lifetime_purchase_total - ?), updated_at=NOW() WHERE id=? AND company_id=?')->execute([$total, $customerId, $companyId]);
            if (table_exists('customer_points')) {
                $stmt = db()->prepare('SELECT COALESCE(SUM(points),0) FROM customer_points WHERE company_id=? AND customer_id=? AND sale_id=?');
                $stmt->execute([$companyId, $customerId, $saleId]);
                $points = (float)($stmt->fetchColumn() ?: 0);
                if ($points != 0) {
                    if ($points > 0) {
                        db()->prepare('UPDATE customers SET points_balance = GREATEST(0, points_balance - ?), updated_at=NOW() WHERE id=? AND company_id=?')->execute([$points, $customerId, $companyId]);
                    } else {
                        db()->prepare('UPDATE customers SET points_balance = points_balance + ?, updated_at=NOW() WHERE id=? AND company_id=?')->execute([abs($points), $customerId, $companyId]);
                    }
                }
                db()->prepare('DELETE FROM customer_points WHERE company_id=? AND sale_id=?')->execute([$companyId, $saleId]);
            }
        }

        $snapshot = json_encode(['sale'=>$sale, 'items'=>$items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (table_exists('sale_delete_logs')) {
            $stmt = db()->prepare('INSERT INTO sale_delete_logs (company_id,sale_id,invoice_no,deleted_by,reason,sale_snapshot) VALUES (?,?,?,?,?,?)');
            $stmt->execute([$companyId, $saleId, $sale['invoice_no'] ?? '', $deletedBy, $reason, $snapshot]);
        }

        db()->prepare('DELETE FROM sale_items WHERE sale_id=?')->execute([$saleId]);
        db()->prepare('DELETE FROM sales WHERE id=? AND company_id=?')->execute([$saleId, $companyId]);

        if ($started) db()->commit();
        return (string)($sale['invoice_no'] ?? 'Invoice');
    } catch (Throwable $e) {
        if ($started && db()->inTransaction()) db()->rollBack();
        throw $e;
    }
}

function save_uploaded_product_image(string $field, int $companyId): ?string {
    if (empty($_FILES[$field]) || !is_array($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return null;
    $file = $_FILES[$field];
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) throw new Exception('Product image upload failed.');
    if (($file['size'] ?? 0) > 3 * 1024 * 1024) throw new Exception('Product image maximum size is 3MB.');
    $tmp = $file['tmp_name'] ?? '';
    $info = @getimagesize($tmp);
    if (!$info) throw new Exception('Please upload a valid image file.');
    $mime = $info['mime'] ?? '';
    $extMap = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif'];
    if (!isset($extMap[$mime])) throw new Exception('Only JPG, PNG, WEBP or GIF images are allowed.');
    $dir = MATRIXPOS_ROOT . '/uploads/products/' . $companyId;
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) throw new Exception('Could not create product upload folder.');
    $name = 'product_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.' . $extMap[$mime];
    $dest = $dir . '/' . $name;
    if (!move_uploaded_file($tmp, $dest)) throw new Exception('Could not save product image. Check folder permission.');
    return 'uploads/products/' . $companyId . '/' . $name;
}

function product_image_url(?string $path): string {
    $path = trim((string)$path);
    if ($path !== '' && file_exists(MATRIXPOS_ROOT . '/' . $path)) {
        return base_url($path);
    }
    return '';
}

function dashboard_sales_reset_at_today(int $companyId): ?string {
    if (!table_exists('companies') || !column_exists('companies', 'dashboard_sales_reset_at')) return null;
    $stmt = db()->prepare('SELECT dashboard_sales_reset_at FROM companies WHERE id=? LIMIT 1');
    $stmt->execute([$companyId]);
    $resetAt = $stmt->fetchColumn();
    if (!$resetAt) return null;
    return date('Y-m-d', strtotime((string)$resetAt)) === date('Y-m-d') ? (string)$resetAt : null;
}

function dashboard_sales_date_sql(string $alias = ''): array {
    $companyId = company_id();
    $prefix = $alias ? $alias . '.' : '';
    $sql = ' AND DATE(' . $prefix . 'created_at)=CURDATE()';
    $params = [];
    if ($companyId) {
        $resetAt = dashboard_sales_reset_at_today((int)$companyId);
        if ($resetAt) {
            $sql .= ' AND ' . $prefix . 'created_at > ?';
            $params[] = $resetAt;
        }
    }
    return [$sql, $params];
}


function log_client_change(int $companyId, ?int $userId, ?int $changedByUserId, string $field, $oldValue, $newValue, string $note = ''): void {
    if (!table_exists('client_change_logs')) return;
    $old = is_scalar($oldValue) || $oldValue === null ? (string)$oldValue : json_encode($oldValue, JSON_UNESCAPED_UNICODE);
    $new = is_scalar($newValue) || $newValue === null ? (string)$newValue : json_encode($newValue, JSON_UNESCAPED_UNICODE);
    if ($old === $new) return;
    $stmt = db()->prepare('INSERT INTO client_change_logs (company_id,user_id,changed_by_user_id,field_name,old_value,new_value,note) VALUES (?,?,?,?,?,?,?)');
    $stmt->execute([$companyId, $userId, $changedByUserId, $field, $old, $new, $note]);
}

function owner_account_edit_enabled(int $companyId): bool {
    if (!table_exists('companies') || !column_exists('companies', 'allow_owner_account_edit')) return true;
    $stmt = db()->prepare('SELECT allow_owner_account_edit FROM companies WHERE id=? LIMIT 1');
    $stmt->execute([$companyId]);
    return (int)($stmt->fetchColumn() ?? 1) === 1;
}


function plan_feature_items(string $features, int $productLimit = 0, int $terminalLimit = 0): array {
    // Split plan features safely. This preserves numbers like 5,000 / 50,000 / 100,000
    // so the subscription page does not show broken items such as "000 products".
    $features = preg_replace('/(\d),(\d{3})/', '$1$2', $features);
    $raw = preg_split('/[,\n]+/', (string)$features);
    $items = [];
    foreach ($raw as $item) {
        $item = trim(preg_replace('/\s+/', ' ', $item));
        if ($item === '') continue;
        // Remove broken fragments left from old comma-separated thousand values.
        if (preg_match('/^0+\s*products?$/i', $item)) continue;
        if (preg_match('/^0+$/', $item)) continue;
        $key = strtolower($item);
        if (!isset($items[$key])) $items[$key] = $item;
    }
    return array_values($items);
}

function active_subscription_plans(?int $companyId = null): array {
    if (!table_exists('plans')) return [];
    ensure_default_plans();
    if ($companyId && table_exists('client_plan_prices')) {
        $stmt = db()->prepare('SELECT p.*, cpp.monthly_price AS custom_monthly_price, cpp.yearly_price AS custom_yearly_price,
            COALESCE(cpp.monthly_price, p.monthly_price) AS effective_monthly_price,
            CASE WHEN COALESCE(cpp.yearly_price, 0) > 0 THEN cpp.yearly_price WHEN COALESCE(p.yearly_price,0) > 0 THEN p.yearly_price ELSE p.monthly_price*10 END AS effective_yearly_price
            FROM plans p
            LEFT JOIN client_plan_prices cpp ON cpp.plan_id=p.id AND cpp.company_id=?
            WHERE p.status="active" ORDER BY p.monthly_price ASC, p.id ASC LIMIT 3');
        $stmt->execute([$companyId]);
        return $stmt->fetchAll();
    }
    $stmt = db()->query('SELECT p.*, NULL AS custom_monthly_price, NULL AS custom_yearly_price, p.monthly_price AS effective_monthly_price, CASE WHEN COALESCE(p.yearly_price,0) > 0 THEN p.yearly_price ELSE p.monthly_price*10 END AS effective_yearly_price FROM plans p WHERE p.status="active" ORDER BY p.monthly_price ASC, p.id ASC LIMIT 3');
    return $stmt->fetchAll();
}

function effective_plan_price(int $planId, int $companyId, string $cycle = 'monthly'): float {
    $cycle = $cycle === 'yearly' ? 'yearly' : 'monthly';
    if (table_exists('client_plan_prices')) {
        $stmt = db()->prepare('SELECT p.monthly_price, p.yearly_price, cpp.monthly_price AS custom_monthly_price, cpp.yearly_price AS custom_yearly_price
            FROM plans p LEFT JOIN client_plan_prices cpp ON cpp.plan_id=p.id AND cpp.company_id=?
            WHERE p.id=? AND p.status="active" LIMIT 1');
        $stmt->execute([$companyId, $planId]);
    } else {
        $stmt = db()->prepare('SELECT monthly_price, yearly_price, NULL AS custom_monthly_price, NULL AS custom_yearly_price FROM plans WHERE id=? AND status="active" LIMIT 1');
        $stmt->execute([$planId]);
    }
    $plan = $stmt->fetch();
    if (!$plan) throw new Exception('Selected package is not active.');
    if ($cycle === 'yearly') {
        $price = (float)($plan['custom_yearly_price'] ?? 0);
        if ($price <= 0) $price = (float)($plan['yearly_price'] ?? 0);
        if ($price <= 0) {
            $monthly = (float)($plan['custom_monthly_price'] ?? 0);
            if ($monthly <= 0) $monthly = (float)($plan['monthly_price'] ?? 0);
            $price = $monthly * 10;
        }
        return $price;
    }
    $price = (float)($plan['custom_monthly_price'] ?? 0);
    if ($price <= 0) $price = (float)($plan['monthly_price'] ?? 0);
    return $price;
}


function sales_point_payable_sql(string $alias = 's'): string {
    // Cash/customer-payable amount after point discount.
    // Preferred format: sales.total = full bill before points, points_discount = redeemed value.
    // Compatibility: if an older row saved total already after points, keep that total as payable.
    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 's';
    $totalExpr = "GREATEST(0, COALESCE($alias.total,0))";
    if (!column_exists('sales', 'points_discount')) {
        return $totalExpr;
    }
    $pointExpr = "GREATEST(0, COALESCE($alias.points_discount,0))";
    $subtotalExpr = column_exists('sales', 'subtotal') ? "COALESCE($alias.subtotal,0)" : "COALESCE($alias.total,0)";
    $discountExpr = column_exists('sales', 'discount') ? "COALESCE($alias.discount,0)" : "0";
    $fullBillExpr = "GREATEST(0, ($subtotalExpr - $discountExpr))";
    return "CASE
        WHEN $pointExpr > 0 AND ABS(($totalExpr + $pointExpr) - ($fullBillExpr)) <= 0.05 THEN $totalExpr
        WHEN $pointExpr > 0 THEN GREATEST(0, ($totalExpr - $pointExpr))
        ELSE $totalExpr
    END";
}

function sales_actual_paid_sql(string $alias = 's'): string {
    // Actual cash/payment kept by shop. Point discount is NOT cash/payment, and change/back is returned.
    // Formula is intentionally compatible with old invoices where paid/total may have included point discount.
    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 's';
    $payable = sales_point_payable_sql($alias);
    $paidSource = "COALESCE($alias.paid,0)";
    if (column_exists('sales', 'tendered_amount')) {
        $paidSource = "CASE WHEN COALESCE($alias.tendered_amount,0) > 0 THEN COALESCE($alias.tendered_amount,0) ELSE COALESCE($alias.paid,0) END";
    }
    return "GREATEST(0, LEAST(($paidSource), ($payable)))";
}

function sale_point_payable_amount(array $sale): float {
    // Cash payable after point discount. Supports both formats:
    // 1) total already after points; 2) total before points.
    $total = max(0, (float)($sale['total'] ?? 0));
    $pointDiscount = max(0, (float)($sale['points_discount'] ?? 0));
    if ($pointDiscount <= 0) return $total;
    $subtotal = array_key_exists('subtotal', $sale) ? (float)$sale['subtotal'] : $total;
    $discount = array_key_exists('discount', $sale) ? (float)$sale['discount'] : 0.0;
    $fullBill = max(0, $subtotal - $discount);
    // Older row: total already after points.
    if (abs(($total + $pointDiscount) - $fullBill) <= 0.05) {
        return $total;
    }
    // Preferred row: total is full bill before points.
    return max(0, $total - $pointDiscount);
}

function sale_actual_paid_amount(array $sale): float {
    $payable = sale_point_payable_amount($sale);
    $source = (float)($sale['paid'] ?? 0);
    if (array_key_exists('tendered_amount', $sale) && (float)$sale['tendered_amount'] > 0) {
        $source = (float)$sale['tendered_amount'];
    }
    return max(0, min($source, $payable));
}

function sale_actual_change_amount(array $sale): float {
    $payable = sale_point_payable_amount($sale);
    $source = (float)($sale['paid'] ?? 0);
    if (array_key_exists('tendered_amount', $sale) && (float)$sale['tendered_amount'] > 0) {
        $source = (float)$sale['tendered_amount'];
    }
    return max(0, $source - $payable);
}

run_auto_migrations();
