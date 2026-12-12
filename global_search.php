<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_login();
require_active_subscription();

header('Content-Type: application/json; charset=utf-8');
$q = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($q) < 1) {
    echo json_encode(['ok' => true, 'query' => $q, 'results' => []]);
    exit;
}

$like = '%' . $q . '%';
$needle = mb_strtolower($q);
$results = [];

function mp_search_add(array &$results, string $type, string $title, string $subtitle, string $url, string $icon = 'bi-search'): void {
    if (count($results) >= 30) return;
    foreach ($results as $existing) {
        if (($existing['url'] ?? '') === $url && ($existing['title'] ?? '') === $title) return;
    }
    $results[] = [
        'type' => $type,
        'title' => $title,
        'subtitle' => $subtitle,
        'url' => $url,
        'icon' => $icon,
    ];
}

function mp_match_nav(string $q, string $title, string $keywords): bool {
    $q = mb_strtolower(trim($q));
    if ($q === '') return false;
    $hay = mb_strtolower($title . ' ' . $keywords);
    return str_contains($hay, $q);
}

function mp_add_nav_results(array &$results, array $user, string $q): void {
    $role = $user['role'] ?? '';
    $nav = [];
    if ($role === 'super_admin') {
        $nav = [
            ['Dashboard', 'Agency overview, clients, subscription, revenue', 'dashboard.php', 'bi-speedometer2', 'home overview stats agency'],
            ['Clients', 'Create, edit and manage shop clients', 'companies.php', 'bi-buildings', 'client shop company subscription package business'],
            ['Outlets', 'View every client outlet, branch, counter and manager', 'admin_outlets.php', 'bi-shop-window', 'outlet branch showroom location counter manager'],
            ['Plans', 'Basic, Premium, Professional package settings', 'plans.php', 'bi-layers', 'package plan pricing terminal product outlet limit'],
            ['Reports', 'Agency reports and subscription status', 'reports.php', 'bi-pie-chart', 'report analytics subscription revenue'],
            ['Notifications', 'View all agency notifications', 'notifications.php', 'bi-bell', 'notification alert bell subscription client'],
        ];
    } else {
        $nav = [
            ['Dashboard', 'Today sales, terminal summary and alerts', 'dashboard.php', 'bi-speedometer2', 'home overview sales today terminal'],
            ['POS Sell', 'Open billing screen, scan barcode and print invoice', 'pos.php', 'bi-cart', 'sell sale billing invoice pos scan barcode checkout'],
            ['Products', 'Inventory, product add, barcode, stock and images', 'products.php', 'bi-box-seam', 'product inventory stock barcode sku image item'],
            ['Categories', 'Floor-wise category management', 'categories.php', 'bi-tags', 'category floor terminal product group'],
            ['Customers', 'Customer due and lifetime purchase', 'customers.php', 'bi-people', 'customer phone due point lifetime shopping'],
            ['Purchase', 'Supplier purchase and stock entry', 'purchases.php', 'bi-download', 'purchase supplier stock buy inventory'],
            ['Sales', 'Invoice history, paid, due and payment reports', 'sales.php', 'bi-graph-up-arrow', 'sale sales invoice transaction paid due payment'],
            ['Due Customers', 'Customer due list and pending due invoices', 'due.php', 'bi-receipt-cutoff', 'due customer pending balance baki accounts'],
            ['Expenses', 'Daily cost and business expense tracking', 'expenses.php', 'bi-wallet2', 'expense cost spending daily'],
            ['Reports', 'Charts, analytics, top products and profit', 'reports.php', 'bi-pie-chart', 'report analytics graph chart profit sales terminal'],
            ['Outlets', 'Branch and outlet management', 'outlets.php', 'bi-buildings', 'outlet branch showroom location'],
            ['Terminals', 'Floor, counter and terminal setup', 'terminals.php', 'bi-pc-display', 'terminal floor counter pos device'],
            ['Staff', 'Cashier and manager account management', 'users.php', 'bi-person-badge', 'staff cashier manager user terminal login'],
            ['Settings', 'Shop settings, invoice and data reset', 'settings.php', 'bi-gear', 'setting shop invoice point reset data preference'],
        ];
        if ($role === 'outlet_manager') {
            $nav = array_values(array_filter($nav, fn($n) => !in_array($n[0], ['Outlets','Settings'], true)));
        }
        if (!in_array($role, ['owner','manager','outlet_manager'], true)) {
            $nav = array_values(array_filter($nav, fn($n) => in_array($n[0], ['POS Sell','Customers','Sales','Due Customers'], true)));
        }
    }
    foreach ($nav as [$title, $subtitle, $url, $icon, $keywords]) {
        if (mp_match_nav($q, $title, $keywords)) {
            mp_search_add($results, 'Page', $title, $subtitle, $url, $icon);
        }
    }
}

try {
    mp_add_nav_results($results, $user, $q);

    if (($user['role'] ?? '') === 'super_admin') {
        if (table_exists('companies')) {
            $stmt = db()->prepare('SELECT c.*, p.name plan_name FROM companies c LEFT JOIN plans p ON p.id=c.plan_id WHERE c.name LIKE ? OR c.phone LIKE ? OR c.address LIKE ? ORDER BY c.id DESC LIMIT 8');
            $stmt->execute([$like, $like, $like]);
            foreach ($stmt->fetchAll() as $r) {
                mp_search_add($results, 'Client', (string)$r['name'], 'Package: ' . ($r['plan_name'] ?: 'No plan') . ' · Status: ' . $r['status'], 'companies.php?search=' . urlencode($q), 'bi-buildings');
            }
        }
        if (table_exists('plans')) {
            $stmt = db()->prepare('SELECT * FROM plans WHERE name LIKE ? OR features LIKE ? ORDER BY id DESC LIMIT 5');
            $stmt->execute([$like, $like]);
            foreach ($stmt->fetchAll() as $r) {
                mp_search_add($results, 'Package', (string)$r['name'], 'Products: ' . (int)$r['product_limit'] . ' · Terminals: ' . (int)$r['terminal_limit'], 'plans.php', 'bi-layers');
            }
        }
        if (table_exists('users')) {
            $stmt = db()->prepare('SELECT u.*, c.name company_name FROM users u LEFT JOIN companies c ON c.id=u.company_id WHERE u.name LIKE ? OR u.email LIKE ? OR u.phone LIKE ? ORDER BY u.id DESC LIMIT 6');
            $stmt->execute([$like, $like, $like]);
            foreach ($stmt->fetchAll() as $r) {
                mp_search_add($results, 'User', (string)$r['name'], (string)$r['role'] . ' · ' . ($r['company_name'] ?: 'Agency'), 'companies.php?search=' . urlencode($q), 'bi-person-badge');
            }
        }
    } else {
        $cid = (int)company_id();
        $pointSystemEnabled = company_points_enabled((int)$cid);
        $terminal = terminal_for_user($user);
        $scopeTerminalIds = user_accessible_terminal_ids($user);
        $terminalFilter = $scopeTerminalIds ? ' AND p.terminal_id IN (' . implode(',',array_fill(0,count($scopeTerminalIds),'?')) . ')' : ' AND 1=0';
        $terminalParams = $scopeTerminalIds;

        if (table_exists('products')) {
            $sql = 'SELECT p.*, c.name category_name, t.name terminal_name, o.name outlet_name FROM products p LEFT JOIN categories c ON c.id=p.category_id LEFT JOIN terminals t ON t.id=p.terminal_id LEFT JOIN outlets o ON o.id=t.outlet_id WHERE p.company_id=? AND p.status="active" AND (p.name LIKE ? OR p.barcode LIKE ? OR p.sku LIKE ? OR c.name LIKE ?) ' . $terminalFilter . ' ORDER BY p.id DESC LIMIT 8';
            $params = array_merge([$cid, $like, $like, $like, $like], $terminalParams);
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $r) {
                mp_search_add($results, 'Product', (string)$r['name'], 'Price: ' . money($r['sale_price']) . ' · Stock: ' . rtrim(rtrim((string)$r['stock'], '0'), '.') . ' · ' . (($r['outlet_name'] ?: 'Main Outlet').' → '.($r['terminal_name'] ?: 'No terminal')), 'products.php?search=' . urlencode($q), 'bi-box-seam');
            }
        }

        if (table_exists('customers')) {
            $stmt = db()->prepare('SELECT * FROM customers WHERE company_id=? AND status="active" AND (name LIKE ? OR phone LIKE ? OR address LIKE ?) ORDER BY id DESC LIMIT 8');
            $stmt->execute([$cid, $like, $like, $like]);
            foreach ($stmt->fetchAll() as $r) {
                $due = (float)($r['total_due'] ?? $r['opening_due'] ?? 0);
                $points = (float)($r['points_balance'] ?? 0);
                mp_search_add($results, 'Customer', (string)$r['name'], 'Phone: ' . ($r['phone'] ?: '-') . ' · Due: ' . money($due) . ($pointSystemEnabled ? ' · Points: ' . $points : ''), 'customer_details.php?id=' . (int)$r['id'], 'bi-people');
            }
        }

        if (table_exists('sales')) {
            $saleTerminalFilter = $scopeTerminalIds ? ' AND s.terminal_id IN (' . implode(',',array_fill(0,count($scopeTerminalIds),'?')) . ')' : ' AND 1=0';
            $saleTerminalParams = $scopeTerminalIds;
            $sql = 'SELECT s.*, c.name customer_name, t.name terminal_name, o.name outlet_name FROM sales s LEFT JOIN customers c ON c.id=s.customer_id LEFT JOIN terminals t ON t.id=s.terminal_id LEFT JOIN outlets o ON o.id=t.outlet_id WHERE s.company_id=? AND (s.invoice_no LIKE ? OR c.name LIKE ? OR s.payment_method LIKE ? OR t.name LIKE ?) ' . $saleTerminalFilter . ' ORDER BY s.id DESC LIMIT 8';
            $params = array_merge([$cid, $like, $like, $like, $like], $saleTerminalParams);
            $stmt = db()->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $r) {
                mp_search_add($results, 'Invoice', (string)$r['invoice_no'], 'Customer: ' . ($r['customer_name'] ?: 'Walk-in') . ' · Total: ' . money($r['total']) . ' · ' . (($r['outlet_name'] ?: 'Main Outlet').' → '.($r['terminal_name'] ?: 'No terminal')), 'sale_print.php?id=' . (int)$r['id'], 'bi-receipt');
            }
        }

        if (in_array(($user['role'] ?? ''), ['owner','manager','outlet_manager'], true)) {
            if (table_exists('categories')) {
                $catScope = $scopeTerminalIds ? ' AND c.terminal_id IN (' . implode(',',array_fill(0,count($scopeTerminalIds),'?')) . ')' : ' AND 1=0';
                $stmt = db()->prepare('SELECT c.*, t.name terminal_name, o.name outlet_name FROM categories c LEFT JOIN terminals t ON t.id=c.terminal_id LEFT JOIN outlets o ON o.id=t.outlet_id WHERE c.company_id=? AND (c.name LIKE ? OR t.name LIKE ? OR o.name LIKE ?)' . $catScope . ' ORDER BY c.id DESC LIMIT 6');
                $stmt->execute(array_merge([$cid, $like, $like, $like],$scopeTerminalIds));
                foreach ($stmt->fetchAll() as $r) {
                    mp_search_add($results, 'Category', (string)$r['name'], 'Outlet/floor: ' . (($r['outlet_name'] ?: 'Main Outlet').' → '.($r['terminal_name'] ?: 'No terminal')), 'categories.php?search=' . urlencode($q), 'bi-tags');
                }
            }
            if (table_exists('terminals')) {
                $termScope = $scopeTerminalIds ? ' AND t.id IN (' . implode(',',array_fill(0,count($scopeTerminalIds),'?')) . ')' : ' AND 1=0';
                $stmt = db()->prepare('SELECT t.*,o.name outlet_name FROM terminals t LEFT JOIN outlets o ON o.id=t.outlet_id WHERE t.company_id=? AND (t.name LIKE ? OR t.location LIKE ? OR t.code LIKE ? OR o.name LIKE ?)' . $termScope . ' ORDER BY t.id DESC LIMIT 6');
                $stmt->execute(array_merge([$cid, $like, $like, $like, $like],$scopeTerminalIds));
                foreach ($stmt->fetchAll() as $r) {
                    mp_search_add($results, 'Terminal', (string)$r['name'], (($r['outlet_name'] ?: 'Main Outlet').' → '.($r['location'] ?: 'No location')) . ' · Status: ' . $r['status'], 'terminals.php?search=' . urlencode($q), 'bi-pc-display');
                }
            }
            if (table_exists('users')) {
                $staffScope='';$staffParams=[];
                if(($user['role']??'')==='outlet_manager'){$staffScope=' AND outlet_id=?';$staffParams[]=(int)$user['outlet_id'];}
                $stmt = db()->prepare('SELECT * FROM users WHERE company_id=? AND (name LIKE ? OR email LIKE ? OR phone LIKE ? OR role LIKE ?)' . $staffScope . ' ORDER BY id DESC LIMIT 6');
                $stmt->execute(array_merge([$cid, $like, $like, $like, $like],$staffParams));
                foreach ($stmt->fetchAll() as $r) {
                    mp_search_add($results, 'Staff', (string)$r['name'], (string)$r['role'] . ' · ' . ($r['email'] ?: $r['phone']), 'users.php?search=' . urlencode($q), 'bi-person-badge');
                }
            }
        }
    }
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => 'Search failed. Please refresh and try again.', 'results' => []]);
    exit;
}

echo json_encode(['ok' => true, 'query' => $q, 'results' => $results]);
