<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_login();
require_active_subscription();
verify_csrf();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'subscription_renew_request') {
    try {
        send_subscription_renewal_request($user, 'dashboard');
        flash('success', 'Renewal request sent to Super Admin.');
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('dashboard.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'dashboard_sales_reset') {
    if ($user['role'] !== 'owner') {
        flash('error', 'Only shop owner can reset dashboard sales view.');
        redirect('dashboard.php');
    }
    $cidForReset = company_id();
    if (!$cidForReset || !dashboard_sales_reset_enabled((int)$cidForReset)) {
        flash('error', 'Dashboard sales reset is not enabled for this client. Contact Super Admin.');
        redirect('dashboard.php');
    }
    $stmt = db()->prepare('UPDATE companies SET dashboard_sales_reset_at = NOW() WHERE id = ?');
    $stmt->execute([(int)$cidForReset]);
    flash('success', 'Dashboard sales reset done. Dashboard will count new sales from now. Old sales are still saved in Sales/Reports.');
    redirect('dashboard.php');
}

function mp_pct($value, $total): float { return $total > 0 ? round(((float)$value / (float)$total) * 100, 1) : 0.0; }
function mp_num($value): string { return number_format((float)$value, 0); }
function mp_svg_line_chart(array $points, int $width = 640, int $height = 230): string {
    $max = max(array_merge([1], array_map(fn($p) => (float)$p['total'], $points)));
    $padL = 45; $padR = 20; $padT = 18; $padB = 28;
    $innerW = $width - $padL - $padR; $innerH = $height - $padT - $padB;
    $count = max(1, count($points) - 1);
    $coords = [];
    foreach ($points as $i => $p) {
        $x = $padL + ($count ? ($innerW * $i / $count) : 0);
        $y = $padT + $innerH - (((float)$p['total'] / $max) * $innerH);
        $coords[] = [round($x,2), round($y,2), $p];
    }
    $path = '';
    foreach ($coords as $i => $c) $path .= ($i === 0 ? 'M' : ' L') . $c[0] . ' ' . $c[1];
    $area = $path . ' L' . ($padL+$innerW) . ' ' . ($padT+$innerH) . ' L' . $padL . ' ' . ($padT+$innerH) . ' Z';
    $html = '<svg class="mp-chart" viewBox="0 0 '.$width.' '.$height.'" role="img" aria-label="Sales trend chart">';
    $html .= '<defs><linearGradient id="mpLineGrad" x1="0" x2="0" y1="0" y2="1"><stop stop-color="#4f46e5" stop-opacity=".20"/><stop offset="1" stop-color="#4f46e5" stop-opacity="0"/></linearGradient></defs>';
    for ($g=0;$g<=4;$g++) { $y=$padT+$innerH*($g/4); $label=money($max*(1-$g/4)); $html.='<line x1="'.$padL.'" y1="'.$y.'" x2="'.($padL+$innerW).'" y2="'.$y.'" stroke="#edf2f7" stroke-dasharray="5 6"/><text x="6" y="'.($y+4).'" fill="#667085" font-size="11">'.e($label).'</text>'; }
    $html .= '<path d="'.$area.'" fill="url(#mpLineGrad)"/><path d="'.$path.'" fill="none" stroke="#4f46e5" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>';
    foreach ($coords as $c) {
        $tooltip = (string)($c[2]['label'] ?? '') . ' • Sales: ' . money((float)($c[2]['total'] ?? 0));
        $html .= '<g class="mp-chart-point" style="cursor:pointer"><title>'.e($tooltip).'</title><circle cx="'.$c[0].'" cy="'.$c[1].'" r="5" fill="#fff" stroke="#4f46e5" stroke-width="3"/></g>';
    }
    // Avoid crowded dates on long ranges. Hover/tap any point to see the date and amount.
    if (count($coords) <= 10) {
        foreach ($coords as $c) { $html .= '<text x="'.$c[0].'" y="'.($height-8).'" text-anchor="middle" fill="#667085" font-size="11">'.e($c[2]['label']).'</text>'; }
    } else {
        $html .= '<text x="'.($padL + $innerW/2).'" y="'.($height-8).'" text-anchor="middle" fill="#98a2b3" font-size="11">Hover points to view date and sales</text>';
    }
    $html .= '</svg>';
    return $html;
}
function mp_bar_chart(array $rows, int $height = 220): string {
    $max = max(array_merge([1], array_map(fn($r)=>(float)$r['total'], $rows)));
    $colors = ['#4f46e5','#8b5cf6','#10b981','#f97316','#3b82f6','#ec4899','#14b8a6'];
    $html = '<div class="mp-bars" style="height:'.$height.'px">';
    foreach ($rows as $i=>$r) {
        $h = max(6, round(((float)$r['total'] / $max) * ($height - 56)));
        $html .= '<div class="mp-bar-item"><div class="mp-bar-value">'.money($r['total']).'</div><div class="mp-bar" style="height:'.$h.'px;background:linear-gradient(180deg,'.$colors[$i%count($colors)].',#c7d2fe)"></div><div class="mp-bar-label">'.e(strlen((string)$r['name']) > 12 ? substr((string)$r['name'],0,12).'…' : (string)$r['name']).'</div></div>';
    }
    $html .= '</div>';
    return $html;
}
function mp_donut_style(array $values, array $colors): string {
    $total = array_sum(array_map('floatval', $values));
    if ($total <= 0) return 'background:#eef2ff;';
    $start = 0; $parts = [];
    foreach ($values as $i=>$v) {
        $end = $start + ((float)$v / $total) * 100;
        $parts[] = $colors[$i % count($colors)] . ' ' . round($start,2) . '% ' . round($end,2) . '%';
        $start = $end;
    }
    return 'background:conic-gradient(' . implode(',', $parts) . ');';
}

function mp_profit_loss_chart(array $points, int $width = 640, int $height = 250): string {
    $values = array_map(fn($p) => (float)($p['net_profit'] ?? 0), $points);
    $max = max(array_merge([1], $values));
    $min = min(array_merge([-1], $values));
    if ($max === $min) { $max += 1; $min -= 1; }
    $padL = 58; $padR = 24; $padT = 22; $padB = 32;
    $innerW = $width - $padL - $padR; $innerH = $height - $padT - $padB;
    $count = max(1, count($points) - 1);
    $scaleY = function(float $v) use ($min,$max,$padT,$innerH) {
        return $padT + $innerH - (($v - $min) / ($max - $min) * $innerH);
    };
    $coords = [];
    foreach ($points as $i => $p) {
        $x = $padL + ($count ? ($innerW * $i / $count) : 0);
        $coords[] = [round($x,2), round($scaleY((float)($p['net_profit'] ?? 0)),2), $p];
    }
    $path = '';
    foreach ($coords as $i => $c) $path .= ($i === 0 ? 'M' : ' L') . $c[0] . ' ' . $c[1];
    $zeroY = round($scaleY(0), 2);
    $last = (float)($points[count($points)-1]['net_profit'] ?? 0);
    $stroke = $last >= 0 ? '#10b981' : '#ef4444';
    $html = '<svg class="mp-chart mp-profit-trend" viewBox="0 0 '.$width.' '.$height.'" role="img" aria-label="Profit loss trend chart">';
    for ($g=0; $g<=4; $g++) {
        $v = $max - (($max-$min) * ($g/4));
        $y = round($scaleY($v), 2);
        $html .= '<line x1="'.$padL.'" y1="'.$y.'" x2="'.($padL+$innerW).'" y2="'.$y.'" stroke="#edf2f7" stroke-dasharray="5 6"/>';
        $html .= '<text x="6" y="'.($y+4).'" fill="#667085" font-size="11">'.e(money($v)).'</text>';
    }
    $html .= '<line x1="'.$padL.'" y1="'.$zeroY.'" x2="'.($padL+$innerW).'" y2="'.$zeroY.'" stroke="#94a3b8" stroke-width="1.2"/>';
    if ($path !== '') $html .= '<path d="'.$path.'" fill="none" stroke="'.$stroke.'" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>';
    foreach ($coords as $c) {
        $row = $c[2];
        $val = (float)($row['net_profit'] ?? 0);
        $color = $val >= 0 ? '#10b981' : '#ef4444';
        $tooltip = (string)($row['label'] ?? '')
            . ' • Sales: ' . money((float)($row['total'] ?? 0))
            . ' • Gross: ' . money((float)($row['gross_profit'] ?? 0))
            . ' • Expense: ' . money((float)($row['expense'] ?? 0))
            . ' • Net: ' . money($val);
        $html .= '<g class="mp-chart-point" style="cursor:pointer"><title>'.e($tooltip).'</title><circle cx="'.$c[0].'" cy="'.$c[1].'" r="5" fill="#fff" stroke="'.$color.'" stroke-width="3"/></g>';
    }
    // Long date ranges make the axis unreadable. For 15/30+ days we hide daily labels and use hover tooltips.
    if (count($coords) <= 10) {
        foreach ($coords as $c) $html .= '<text x="'.$c[0].'" y="'.($height-8).'" text-anchor="middle" fill="#667085" font-size="11">'.e($c[2]['label']).'</text>';
    } else {
        $html .= '<text x="'.($padL + $innerW/2).'" y="'.($height-8).'" text-anchor="middle" fill="#98a2b3" font-size="11">Hover points to view date, sales, gross, expense and net profit/loss</text>';
    }
    $html .= '</svg>';
    return $html;
}
function mp_profit_breakdown_bars(array $rows, int $height = 240): string {
    $max = max(array_merge([1], array_map(fn($r)=>abs((float)$r['value']), $rows)));
    $colors = ['sales'=>'#4f46e5','gross'=>'#10b981','expense'=>'#f97316','net'=>'#8b5cf6','loss'=>'#ef4444'];
    $html = '<div class="mp-bars mp-profit-bars" style="height:'.$height.'px">';
    foreach ($rows as $r) {
        $value = (float)$r['value'];
        $h = max(8, round((abs($value) / $max) * ($height - 70)));
        $key = (string)($r['key'] ?? 'sales');
        if ($key === 'net' && $value < 0) $key = 'loss';
        $color = $colors[$key] ?? '#4f46e5';
        $html .= '<div class="mp-bar-item"><div class="mp-bar-value">'.money($value).'</div><div class="mp-bar" style="height:'.$h.'px;background:linear-gradient(180deg,'.$color.',#e0e7ff)"></div><div class="mp-bar-label">'.e($r['label']).'</div></div>';
    }
    $html .= '</div>';
    return $html;
}

html_header('Dashboard');

if ($user['role'] === 'super_admin') {
    $totalClients = db()->query('SELECT COUNT(*) c FROM companies')->fetch()['c'] ?? 0;
    $activeClients = db()->query("SELECT COUNT(*) c FROM companies WHERE status='active'")->fetch()['c'] ?? 0;
    $expired = db()->query("SELECT COUNT(*) c FROM companies WHERE subscription_expires_at IS NOT NULL AND subscription_expires_at < CURDATE()")->fetch()['c'] ?? 0;
    $salesToday = db()->query('SELECT COALESCE(SUM(total),0) s FROM sales WHERE DATE(created_at)=CURDATE()')->fetch()['s'] ?? 0;
    $clients = db()->query('SELECT c.*, p.name plan_name, (SELECT COUNT(*) FROM users u WHERE u.company_id=c.id) user_count FROM companies c LEFT JOIN plans p ON p.id=c.plan_id ORDER BY c.id DESC LIMIT 8')->fetchAll();
?>
<div class="mp-page-head">
  <div><h1>Agency Dashboard</h1><p>Manage clients, packages, subscriptions and POS usage.</p></div>
  <a href="companies.php" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i> Create Client</a>
</div>
<div class="mp-kpi-grid four">
  <div class="mp-kpi"><span class="mp-icon blue"><i class="bi bi-buildings"></i></span><div><small>Total Clients</small><strong><?= e($totalClients) ?></strong><em>All shops</em></div></div>
  <div class="mp-kpi"><span class="mp-icon green"><i class="bi bi-check2-circle"></i></span><div><small>Active Clients</small><strong><?= e($activeClients) ?></strong><em>Currently active</em></div></div>
  <div class="mp-kpi"><span class="mp-icon orange"><i class="bi bi-clock-history"></i></span><div><small>Expired</small><strong><?= e($expired) ?></strong><em>Need renewal</em></div></div>
  <div class="mp-kpi"><span class="mp-icon purple"><i class="bi bi-cash-stack"></i></span><div><small>Today Processed</small><strong><?= money($salesToday) ?></strong><em>All shops</em></div></div>
</div>
<div class="mp-panel mt-4"><div class="mp-panel-head"><div><h3>Recent Clients</h3><p>Latest shops using your POS service.</p></div><a class="btn btn-outline-dark" href="companies.php">Manage Clients</a></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Client</th><th>Package</th><th>Status</th><th>Expiry</th><th>Users</th></tr></thead><tbody><?php foreach($clients as $c): ?><tr><td><b><?= e($c['name']) ?></b><br><small><?= e($c['phone']) ?></small></td><td><span class="badge text-bg-dark"><?= e($c['plan_name'] ?: 'No plan') ?></span></td><td><span class="badge <?= $c['status']==='active'?'text-bg-success':'text-bg-danger' ?>"><?= e($c['status']) ?></span></td><td><?= e($c['subscription_expires_at'] ?: '-') ?></td><td><?= e($c['user_count']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
<?php
} else {
    $cid = (int) company_id();
    $pointSystemEnabled = company_points_enabled((int)$cid);
    ensure_default_terminal($cid);
    $resetEnabled = dashboard_sales_reset_enabled($cid);
    $resetAtToday = dashboard_sales_reset_at_today($cid);
    [$dashboardDateSql, $dashboardDateParams] = dashboard_sales_date_sql('s');
    $terminal = terminal_for_user($user);
    $outlets = active_outlets($cid,$user);
    $requestedOutletId = (int)($_GET['outlet_id'] ?? 0);
    $selectedOutletId = 0;
    if (in_array(($user['role'] ?? ''), ['outlet_manager','cashier'], true)) $selectedOutletId = resolve_user_outlet_id($user,$requestedOutletId);
    elseif ($requestedOutletId > 0 && user_can_access_outlet($user,$requestedOutletId)) $selectedOutletId = $requestedOutletId;
    $scopeTerminalIds = user_accessible_terminal_ids($user,$selectedOutletId ?: null);
    $actualPaidSql = sales_actual_paid_sql('s');
    $terminalSql = $scopeTerminalIds ? ' AND s.terminal_id IN (' . implode(',',array_fill(0,count($scopeTerminalIds),'?')) . ')' : ' AND 1=0';
    $terminalParams = $scopeTerminalIds;
    $dashboardScope = 'All outlets';
    if ($terminal) $dashboardScope = (($terminal['outlet_name'] ?? '') ? $terminal['outlet_name'].' → ' : '') . $terminal['name'];
    elseif ($selectedOutletId) { foreach($outlets as $o) if((int)$o['id']===$selectedOutletId) $dashboardScope=$o['name']; }
    $stmt = db()->prepare('SELECT COALESCE(SUM(s.total),0) total, COALESCE(SUM(' . $actualPaidSql . '),0) paid, COALESCE(SUM(s.due),0) due, COUNT(*) invoices, COUNT(DISTINCT s.customer_id) customers FROM sales s WHERE s.company_id=?' . $dashboardDateSql . $terminalSql);
    $stmt->execute(array_merge([$cid], $dashboardDateParams, $terminalParams));
    $sales = $stmt->fetch();
    $avgOrder = ((int)($sales['invoices'] ?? 0) > 0) ? ((float)$sales['total'] / (int)$sales['invoices']) : 0;

    // Point-sale summary: money/discount paid by redeeming loyalty points.
    $pointSalesToday = ['amount' => 0, 'points' => 0, 'invoices' => 0];
    if ($pointSystemEnabled && column_exists('sales', 'points_discount') && column_exists('sales', 'points_redeemed')) {
        $stmt = db()->prepare('SELECT COALESCE(SUM(s.points_discount),0) amount, COALESCE(SUM(s.points_redeemed),0) points, COUNT(*) invoices FROM sales s WHERE s.company_id=?' . $dashboardDateSql . $terminalSql . ' AND COALESCE(s.points_discount,0) > 0');
        $stmt->execute(array_merge([$cid], $dashboardDateParams, $terminalParams));
        $pointSalesToday = $stmt->fetch() ?: $pointSalesToday;
    }

    $expenseToday = 0;
    if ($user['role'] === 'owner') {
        $expenseSql='SELECT COALESCE(SUM(amount),0) s FROM expenses WHERE company_id=? AND expense_date=CURDATE()';$expenseParams=[$cid];
        if($selectedOutletId && column_exists('expenses','outlet_id')){$expenseSql.=' AND outlet_id=?';$expenseParams[]=$selectedOutletId;}
        $stmt = db()->prepare($expenseSql); $stmt->execute($expenseParams);
        $expenseToday = $stmt->fetch()['s'] ?? 0;
    }

    $productWhere = 'company_id=? AND status="active"'; $productParams = [$cid];
    if ($scopeTerminalIds) { $productWhere .= ' AND terminal_id IN (' . implode(',',array_fill(0,count($scopeTerminalIds),'?')) . ')'; $productParams=array_merge($productParams,$scopeTerminalIds); } else { $productWhere.=' AND 1=0'; }
    $stmt = db()->prepare('SELECT COUNT(*) c FROM products WHERE ' . $productWhere); $stmt->execute($productParams); $productCount = (int)($stmt->fetch()['c'] ?? 0);
    $stmt = db()->prepare('SELECT * FROM products WHERE ' . $productWhere . ' AND ' . low_stock_sql() . ' ORDER BY stock ASC, id DESC LIMIT 5'); $stmt->execute($productParams); $lowStockRows = $stmt->fetchAll();
    $lowStock = count($lowStockRows);
    $limits = company_limits($cid); $terminalCount = ($selectedOutletId || in_array(($user['role'] ?? ''), ['outlet_manager','cashier'], true)) ? count($scopeTerminalIds) : company_terminal_count($cid); $activeOutletCount = in_array(($user['role'] ?? ''), ['owner','manager'], true) && !$selectedOutletId ? company_outlet_count($cid) : count(user_accessible_outlet_ids($user));

    $terminalDashboardSql = ' AND DATE(s.created_at)=CURDATE()'; $terminalDashboardParams = [];
    if ($resetAtToday) { $terminalDashboardSql .= ' AND s.created_at > ?'; $terminalDashboardParams[] = $resetAtToday; }
    $terminalScopeSql = $scopeTerminalIds ? ' AND t.id IN (' . implode(',',array_fill(0,count($scopeTerminalIds),'?')) . ')' : ' AND 1=0';
    $stmt = db()->prepare('SELECT t.id,t.name,t.location,t.outlet_id,o.name outlet_name,COALESCE(SUM(s.total),0) total,COALESCE(SUM(' . $actualPaidSql . '),0) paid,COALESCE(SUM(s.due),0) due,COUNT(s.id) invoices FROM terminals t LEFT JOIN outlets o ON o.id=t.outlet_id LEFT JOIN sales s ON s.terminal_id=t.id' . $terminalDashboardSql . ' WHERE t.company_id=? AND t.status="active"' . $terminalScopeSql . ' GROUP BY t.id ORDER BY o.name,t.id ASC');
    $stmt->execute(array_merge($terminalDashboardParams, [$cid],$scopeTerminalIds)); $terminalSales = $stmt->fetchAll();

    $trend = [];
    for ($i=6;$i>=0;$i--) {
        $date = date('Y-m-d', strtotime('-'.$i.' days'));
        $label = date('D', strtotime($date));
        $sql = 'SELECT COALESCE(SUM(total),0) total FROM sales WHERE company_id=? AND DATE(created_at)=?';
        $params = [$cid, $date];
        if ($scopeTerminalIds) { $sql .= ' AND terminal_id IN (' . implode(',',array_fill(0,count($scopeTerminalIds),'?')) . ')'; $params=array_merge($params,$scopeTerminalIds); } else { $sql.=' AND 1=0'; }
        if ($date === date('Y-m-d') && $resetAtToday) { $sql .= ' AND created_at > ?'; $params[] = $resetAtToday; }
        $stmt = db()->prepare($sql); $stmt->execute($params);
        $trend[] = ['date'=>$date,'label'=>$label,'total'=>(float)($stmt->fetch()['total'] ?? 0)];
    }

    $stmt = db()->prepare('SELECT s.*, c.name customer, u.name cashier, t.name terminal_name, o.name outlet_name FROM sales s LEFT JOIN customers c ON c.id=s.customer_id LEFT JOIN users u ON u.id=s.user_id LEFT JOIN terminals t ON t.id=s.terminal_id LEFT JOIN outlets o ON o.id=t.outlet_id WHERE s.company_id=?' . $dashboardDateSql . $terminalSql . ' ORDER BY s.id DESC LIMIT 5');
    $stmt->execute(array_merge([$cid], $dashboardDateParams, $terminalParams)); $recent = $stmt->fetchAll();
    $stmt = db()->prepare('SELECT COUNT(*) c, COALESCE(SUM(points_balance),0) pts, COALESCE(SUM(lifetime_purchase_total),0) lifetime FROM customers WHERE company_id=? AND status="active"');
    $stmt->execute([$cid]); $loyalty = $stmt->fetch();
    $terminalColors = ['#4f46e5','#8b5cf6','#10b981','#f97316','#3b82f6','#ec4899'];
    $terminalTotals = array_map(fn($r)=>(float)$r['total'], $terminalSales);
    $terminalTotal = array_sum($terminalTotals);

    $ownerProfitAnalytics = null;
    if ($user['role'] === 'owner') {
        $profitRange = (string)($_GET['profit_range'] ?? '7');
        if (!in_array($profitRange, ['7','10','30','custom'], true)) $profitRange = '7';

        // Fixed: preset ranges must ignore old profit_from/profit_to query values.
        // Otherwise choosing Last 7/10/30 after a custom range kept showing the old dates.
        if ($profitRange === 'custom') {
            $profitTo = $_GET['profit_to'] ?? date('Y-m-d');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$profitTo)) $profitTo = date('Y-m-d');
            if (!empty($_GET['profit_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$_GET['profit_from'])) {
                $profitFrom = (string)$_GET['profit_from'];
            } else {
                $profitFrom = date('Y-m-d', strtotime('-6 days', strtotime($profitTo)));
            }
        } else {
            $profitTo = date('Y-m-d');
            $daysBack = ((int)$profitRange - 1);
            $profitFrom = date('Y-m-d', strtotime('-'.$daysBack.' days', strtotime($profitTo)));
        }

        if (strtotime($profitFrom) > strtotime($profitTo)) { $tmp = $profitFrom; $profitFrom = $profitTo; $profitTo = $tmp; }
        $maxDays = 90;
        if ((strtotime($profitTo) - strtotime($profitFrom)) / 86400 > $maxDays) {
            $profitFrom = date('Y-m-d', strtotime('-'.$maxDays.' days', strtotime($profitTo)));
        }
        $profitRows = [];
        $totalRevenue = 0; $totalGrossProfit = 0; $totalExpense = 0; $totalNetProfit = 0; $totalInvoicesForProfit = 0;
        $startTs = strtotime($profitFrom); $endTs = strtotime($profitTo);
        for ($ts=$startTs; $ts <= $endTs; $ts += 86400) {
            $d = date('Y-m-d', $ts);
            $profitTerminalSql=$scopeTerminalIds?' AND s.terminal_id IN ('.implode(',',array_fill(0,count($scopeTerminalIds),'?')).')':' AND 1=0';
            $stmt = db()->prepare('SELECT COALESCE(SUM(s.total),0) revenue, COUNT(DISTINCT s.id) invoices, COALESCE(SUM(si.total - (si.qty * COALESCE(p.purchase_price,0))),0) gross_profit FROM sales s LEFT JOIN sale_items si ON si.sale_id=s.id LEFT JOIN products p ON p.id=si.product_id WHERE s.company_id=? AND DATE(s.created_at)=?'.$profitTerminalSql);
            $stmt->execute(array_merge([$cid, $d],$scopeTerminalIds));
            $row = $stmt->fetch() ?: [];
            $profitExpenseSql='SELECT COALESCE(SUM(amount),0) expense FROM expenses WHERE company_id=? AND expense_date=?';$profitExpenseParams=[$cid,$d];
            if($selectedOutletId&&column_exists('expenses','outlet_id')){$profitExpenseSql.=' AND outlet_id=?';$profitExpenseParams[]=$selectedOutletId;}
            $stmt = db()->prepare($profitExpenseSql);
            $stmt->execute($profitExpenseParams);
            $expenseForDay = (float)($stmt->fetch()['expense'] ?? 0);
            $revenue = (float)($row['revenue'] ?? 0);
            $gross = (float)($row['gross_profit'] ?? 0);
            $net = $gross - $expenseForDay;
            $profitRows[] = ['date'=>$d,'label'=>date('M d', $ts),'total'=>$revenue,'gross_profit'=>$gross,'expense'=>$expenseForDay,'net_profit'=>$net,'invoices'=>(int)($row['invoices'] ?? 0)];
            $totalRevenue += $revenue; $totalGrossProfit += $gross; $totalExpense += $expenseForDay; $totalNetProfit += $net; $totalInvoicesForProfit += (int)($row['invoices'] ?? 0);
        }
        $today = date('Y-m-d');
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        $dailyProfitCalc = function(string $d) use ($cid,$scopeTerminalIds,$selectedOutletId): array {
            $scope=$scopeTerminalIds?' AND s.terminal_id IN ('.implode(',',array_fill(0,count($scopeTerminalIds),'?')).')':' AND 1=0';
            $stmt = db()->prepare('SELECT COALESCE(SUM(si.total - (si.qty * COALESCE(p.purchase_price,0))),0) gross_profit FROM sales s LEFT JOIN sale_items si ON si.sale_id=s.id LEFT JOIN products p ON p.id=si.product_id WHERE s.company_id=? AND DATE(s.created_at)=?'.$scope);
            $stmt->execute(array_merge([$cid, $d],$scopeTerminalIds));
            $gross = (float)($stmt->fetch()['gross_profit'] ?? 0);
            $expSql='SELECT COALESCE(SUM(amount),0) expense FROM expenses WHERE company_id=? AND expense_date=?';$expParams=[$cid,$d];
            if($selectedOutletId&&column_exists('expenses','outlet_id')){$expSql.=' AND outlet_id=?';$expParams[]=$selectedOutletId;}
            $stmt = db()->prepare($expSql);$stmt->execute($expParams);
            $expense = (float)($stmt->fetch()['expense'] ?? 0);
            return ['gross'=>$gross,'expense'=>$expense,'net'=>$gross-$expense];
        };
        $todayDaily = $dailyProfitCalc($today);
        $yesterdayDaily = $dailyProfitCalc($yesterday);
        $todayGrossProfit = (float)$todayDaily['gross'];
        $yesterdayGrossProfit = (float)$yesterdayDaily['gross'];
        $grossProfitDiff = $todayGrossProfit - $yesterdayGrossProfit;
        $todayProfit = (float)$todayDaily['net'];
        $yesterdayProfit = (float)$yesterdayDaily['net'];
        $profitDiff = $todayProfit - $yesterdayProfit;
        $topScope=$scopeTerminalIds?' AND s.terminal_id IN ('.implode(',',array_fill(0,count($scopeTerminalIds),'?')).')':' AND 1=0';
        $stmt = db()->prepare('SELECT si.product_name name, COALESCE(SUM(si.qty),0) qty, COALESCE(SUM(si.total),0) revenue, COALESCE(SUM(si.total - (si.qty * COALESCE(p.purchase_price,0))),0) profit FROM sale_items si JOIN sales s ON s.id=si.sale_id LEFT JOIN products p ON p.id=si.product_id WHERE s.company_id=? AND DATE(s.created_at) BETWEEN ? AND ?'.$topScope.' GROUP BY si.product_name ORDER BY profit DESC LIMIT 5');
        $stmt->execute(array_merge([$cid,$profitFrom,$profitTo],$scopeTerminalIds));
        $topProfitProducts = $stmt->fetchAll();
        $ownerProfitAnalytics = [
            'from'=>$profitFrom,'to'=>$profitTo,'range'=>(string)$profitRange,'rows'=>$profitRows,
            'revenue'=>$totalRevenue,'gross_profit'=>$totalGrossProfit,'expense'=>$totalExpense,'net_profit'=>$totalNetProfit,'invoices'=>$totalInvoicesForProfit,
            'today_gross_profit'=>$todayGrossProfit,'yesterday_gross_profit'=>$yesterdayGrossProfit,'gross_diff'=>$grossProfitDiff,
            'today_profit'=>$todayProfit,'yesterday_profit'=>$yesterdayProfit,'diff'=>$profitDiff,'top_products'=>$topProfitProducts,
        ];
    }

    $renewNotice = null;
    if ($user['role'] === 'owner' && !empty($user['subscription_expires_at']) && !empty($user['plan_id'])) {
        $expiryTs = strtotime((string)$user['subscription_expires_at']);
        if ($expiryTs !== false) {
            $daysLeft = (int)floor(($expiryTs - strtotime(date('Y-m-d'))) / 86400);
            if ($daysLeft <= 3) {
                $pendingRenew = false;
                if (table_exists('subscription_requests')) {
                    $stmt = db()->prepare('SELECT COUNT(*) FROM subscription_requests WHERE company_id=? AND status="pending" AND note LIKE "%renew%"');
                    $stmt->execute([$cid]);
                    $pendingRenew = ((int)$stmt->fetchColumn()) > 0;
                }
                $renewNotice = ['days' => $daysLeft, 'pending' => $pendingRenew];
            }
        }
    }
?>
<div class="mp-page-head">
  <div>
    <h1><?= e($user['company_name']) ?> Dashboard</h1>
    <p>Subscription expiry: <?= e($user['subscription_expires_at'] ?: 'No expiry set') ?> · Package: <?= e($limits['plan_name']) ?> · View: <?= e($dashboardScope) ?><?= $resetAtToday ? ' · Manual reset: ' . e(date('h:i A', strtotime($resetAtToday))) : '' ?></p>
  </div>
  <div class="d-flex gap-2 flex-wrap">
    <?php if(in_array($user['role'],['owner','manager'],true) && count($outlets)>1): ?>
      <form method="get" class="d-flex gap-2"><select class="form-select" name="outlet_id" onchange="this.form.submit()"><option value="">All Outlets</option><?php foreach($outlets as $o): ?><option value="<?= e($o['id']) ?>" <?= $selectedOutletId===(int)$o['id']?'selected':'' ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></form>
    <?php endif; ?>
    <?php if($user['role'] === 'owner' && $resetEnabled): ?>
      <form method="post" onsubmit="return confirm('Dashboard sales 0 থেকে আবার শুরু হবে। পুরোনো sales Sales/Reports-এ থাকবে। Reset করবেন?')"><?= csrf_field() ?><input type="hidden" name="action" value="dashboard_sales_reset"><button class="btn btn-outline-danger"><i class="bi bi-arrow-clockwise me-1"></i> Reset Today Dashboard Sales</button></form>
    <?php endif; ?>
    <a href="pos.php" class="btn btn-primary"><i class="bi bi-cart3 me-1"></i> Open POS</a>
  </div>
</div>
<?php if($renewNotice): ?>
<div class="alert alert-warning mp-soft-alert d-flex justify-content-between align-items-center flex-wrap gap-2">
  <div>
    <b><i class="bi bi-calendar2-event me-1"></i> Subscription renewal reminder:</b>
    <?php if((int)$renewNotice['days'] < 0): ?> আপনার subscription expired হয়েছে।<?php elseif((int)$renewNotice['days'] === 0): ?> আজ আপনার subscription expire হবে।<?php else: ?> আপনার subscription আর <?= e($renewNotice['days']) ?> দিন পরে expire হবে।<?php endif; ?>
    <?php if($renewNotice['pending']): ?><span class="text-success ms-1">Renewal request already pending.</span><?php endif; ?>
  </div>
  <?php if(!$renewNotice['pending']): ?>
  <form method="post" class="m-0" onsubmit="return confirm('Renewal request Super Admin-এর কাছে পাঠাবেন?')">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="subscription_renew_request">
    <button class="btn btn-primary btn-sm"><i class="bi bi-arrow-repeat me-1"></i> Renew Now</button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php if($resetAtToday): ?><div class="alert alert-warning mp-soft-alert"><b>Dashboard manual reset active:</b> আজ <?= e(date('h:i A', strtotime($resetAtToday))) ?> থেকে নতুন sales dashboard-এ count হচ্ছে। Reset-এর আগের sales <b>Sales/Reports</b>-এ আগের মতো থাকবে।</div><?php endif; ?>
<div class="mp-kpi-grid <?= $user['role'] === 'owner' ? 'five' : 'four' ?>">
  <div class="mp-kpi"><span class="mp-icon blue"><i class="bi bi-bag-check"></i></span><div><small>Today’s Sales</small><strong><?= money($sales['total'] ?? 0) ?></strong><em><?= e($sales['invoices'] ?? 0) ?> invoices</em></div></div>
  <div class="mp-kpi"><span class="mp-icon purple"><i class="bi bi-cash-stack"></i></span><div><small>Today Paid</small><strong><?= money($sales['paid'] ?? 0) ?></strong><em>Received amount</em></div></div>
  <div class="mp-kpi"><span class="mp-icon orange"><i class="bi bi-clock-history"></i></span><div><small>Today Due</small><strong><?= money($sales['due'] ?? 0) ?></strong><em>Pending amount</em></div></div>
  <div class="mp-kpi"><span class="mp-icon green"><i class="bi bi-receipt"></i></span><div><small>Average Order</small><strong><?= money($avgOrder) ?></strong><em>Per invoice</em></div></div>
  <?php if($user['role'] === 'owner'): ?>
  <div class="mp-kpi"><span class="mp-icon red"><i class="bi bi-wallet2"></i></span><div><small>Today Expense</small><strong><?= money($expenseToday) ?></strong><em>Daily cost</em></div></div>
  <?php endif; ?>
</div>

<div class="row g-3 mt-1">
  <div class="col-xl-7"><div class="mp-panel h-100"><div class="mp-panel-head"><div><h3>Sales Trend</h3><p>Last 7 days sales performance.</p></div><span class="mp-chip">This Week</span></div><?= mp_svg_line_chart($trend) ?></div></div>
  <div class="col-xl-5"><div class="mp-panel h-100"><div class="mp-panel-head"><div><h3>Terminal-wise Performance</h3><p>Today sales by terminal/floor.</p></div><span class="mp-chip">Today</span></div><div class="mp-donut-wrap"><div class="mp-donut" style="<?= e(mp_donut_style($terminalTotals, $terminalColors)) ?>"><span>Total<br><b><?= money($terminalTotal) ?></b></span></div><div class="mp-legend"><?php foreach($terminalSales as $i=>$ts): ?><div><i style="background:<?= e($terminalColors[$i%count($terminalColors)]) ?>"></i><span><?= e(($ts['outlet_name'] ? $ts['outlet_name'].' → ' : '').$ts['name']) ?></span><b><?= money($ts['total']) ?> <small>(<?= e(mp_pct($ts['total'],$terminalTotal)) ?>%)</small></b></div><?php endforeach; ?></div></div></div></div>
</div>

<div class="mp-panel mt-3"><div class="mp-panel-head"><div><h3>Floor / Terminal Sales Summary</h3><p>Each floor/counter total after today’s dashboard reset view.</p></div><?php if($user['role'] === 'owner'): ?><a href="reports.php" class="btn btn-outline-dark btn-sm">Full Report</a><?php endif; ?></div><div class="mp-terminal-grid"><?php foreach($terminalSales as $i=>$ts): ?><div class="mp-terminal-card"><span class="mp-icon <?= ['green','purple','orange','blue','red'][$i%5] ?>"><i class="bi <?= ['bi-cart3','bi-shirt','bi-cup-hot','bi-pc-display','bi-shop'][$i%5] ?>"></i></span><div><b><?= e($ts['name']) ?></b><small><?= e(($ts['outlet_name'] ? $ts['outlet_name'].' · ' : '').$ts['location']) ?></small></div><div class="mp-terminal-metrics"><span>Sales <b><?= money($ts['total']) ?></b></span><span>Invoices <b><?= e($ts['invoices']) ?></b></span><span>Due <b><?= money($ts['due']) ?></b></span></div></div><?php endforeach; ?></div></div>


<?php if($pointSystemEnabled): ?>
<div class="mp-panel mt-3 point-sales-summary">
  <div class="mp-panel-head"><div><h3>Point Sales Today</h3><p>আজ customers point use করে যত discount নিয়েছে। Cash/Paid-এর বাইরে আলাদা হিসাব।</p></div><span class="mp-chip"><?= e($dashboardScope) ?></span></div>
  <div class="mp-kpi-grid three mt-3">
    <div class="mp-kpi"><span class="mp-icon purple"><i class="bi bi-gift"></i></span><div><small>Point Discount</small><strong><?= money($pointSalesToday['amount'] ?? 0) ?></strong><em>Today used as point payment</em></div></div>
    <div class="mp-kpi"><span class="mp-icon blue"><i class="bi bi-stars"></i></span><div><small>Points Used</small><strong><?= e(number_format((float)($pointSalesToday['points'] ?? 0), 0)) ?> pts</strong><em>Redeemed today</em></div></div>
    <div class="mp-kpi"><span class="mp-icon green"><i class="bi bi-receipt-cutoff"></i></span><div><small>Point Invoices</small><strong><?= e((int)($pointSalesToday['invoices'] ?? 0)) ?></strong><em>Bills using points</em></div></div>
  </div>
</div>
<?php endif; ?>

<?php if($user['role'] === 'owner' && $ownerProfitAnalytics): ?>
<div class="mp-panel mt-3 owner-profit-analytics">
  <div class="mp-panel-head align-items-start">
    <div><h3>Profit / Loss Analytics</h3><p>Owner-only profit view. Gross profit = sales margin, net profit = gross profit - expenses.</p></div>
    <form class="mp-filter-row compact" method="get"><?php if($selectedOutletId): ?><input type="hidden" name="outlet_id" value="<?= e($selectedOutletId) ?>"><?php endif; ?>
      <select class="form-select" name="profit_range" id="profitRangeSelect">
        <option value="7" <?= $ownerProfitAnalytics['range']==='7'?'selected':'' ?>>Last 7 days</option>
        <option value="10" <?= $ownerProfitAnalytics['range']==='10'?'selected':'' ?>>Last 10 days</option>
        <option value="30" <?= $ownerProfitAnalytics['range']==='30'?'selected':'' ?>>Last 30 days</option>
        <option value="custom" <?= $ownerProfitAnalytics['range']==='custom'?'selected':'' ?>>Custom</option>
      </select>
      <input class="form-control" type="date" name="profit_from" value="<?= e($ownerProfitAnalytics['from']) ?>">
      <input class="form-control" type="date" name="profit_to" value="<?= e($ownerProfitAnalytics['to']) ?>">
      <button class="btn btn-primary">Apply</button>
    </form>
  </div>
  <div class="mp-kpi-grid four mt-3">
    <div class="mp-kpi"><span class="mp-icon blue"><i class="bi bi-cash-stack"></i></span><div><small>Selected Sales</small><strong><?= money($ownerProfitAnalytics['revenue']) ?></strong><em><?= e($ownerProfitAnalytics['invoices']) ?> invoices</em></div></div>
    <div class="mp-kpi"><span class="mp-icon green"><i class="bi bi-graph-up-arrow"></i></span><div><small>Gross Profit</small><strong><?= money($ownerProfitAnalytics['gross_profit']) ?></strong><em>Sales - purchase cost</em></div></div>
    <div class="mp-kpi"><span class="mp-icon orange"><i class="bi bi-wallet2"></i></span><div><small>Expenses</small><strong><?= money($ownerProfitAnalytics['expense']) ?></strong><em>Selected period cost</em></div></div>
    <div class="mp-kpi"><span class="mp-icon <?= $ownerProfitAnalytics['net_profit'] >= 0 ? 'purple' : 'red' ?>"><i class="bi <?= $ownerProfitAnalytics['net_profit'] >= 0 ? 'bi-trophy' : 'bi-exclamation-triangle' ?>"></i></span><div><small>Net Profit / Loss</small><strong class="<?= $ownerProfitAnalytics['net_profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($ownerProfitAnalytics['net_profit']) ?></strong><em><?= $ownerProfitAnalytics['net_profit'] >= 0 ? 'Profit' : 'Loss' ?> after expenses</em></div></div>
  </div>
  <div class="row g-3 mt-1">
    <div class="col-xl-7"><div class="mp-subpanel h-100"><div class="mp-panel-head"><div><h3>Profit / Loss Trend</h3><p>Filter by any date range. Positive is profit, negative is loss.</p></div><span class="mp-chip"><?= e(date('M d', strtotime($ownerProfitAnalytics['from']))) ?> - <?= e(date('M d', strtotime($ownerProfitAnalytics['to']))) ?></span></div><?= mp_profit_loss_chart($ownerProfitAnalytics['rows']) ?></div></div>
    <div class="col-xl-5"><div class="mp-subpanel h-100"><div class="mp-panel-head"><div><h3>Revenue vs Expense</h3><p>Quick comparison for selected period.</p></div><span class="mp-chip">Summary</span></div><?= mp_profit_breakdown_bars([['key'=>'sales','label'=>'Sales','value'=>$ownerProfitAnalytics['revenue']],['key'=>'gross','label'=>'Gross Profit','value'=>$ownerProfitAnalytics['gross_profit']],['key'=>'expense','label'=>'Expenses','value'=>$ownerProfitAnalytics['expense']],['key'=>'net','label'=>'Net','value'=>$ownerProfitAnalytics['net_profit']]]) ?></div></div>
  </div>
  <div class="row g-3 mt-1">
    <div class="col-xl-5"><div class="mp-subpanel h-100"><div class="mp-panel-head"><div><h3>Today vs Yesterday</h3><p>Gross and net profit/loss daily movement.</p></div></div><div class="mp-split-stats three today-vs-yesterday"><div><small>Today Gross Profit</small><b class="<?= $ownerProfitAnalytics['today_gross_profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($ownerProfitAnalytics['today_gross_profit']) ?></b><em>Sale - purchase cost</em></div><div><small>Yesterday Gross Profit</small><b class="<?= $ownerProfitAnalytics['yesterday_gross_profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($ownerProfitAnalytics['yesterday_gross_profit']) ?></b><em>Previous day margin</em></div><div><small>Gross Difference</small><b class="<?= $ownerProfitAnalytics['gross_diff'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($ownerProfitAnalytics['gross_diff']) ?></b><em><?= $ownerProfitAnalytics['gross_diff'] >= 0 ? 'Improved' : 'Decreased' ?></em></div><div><small>Today Net Profit/Loss</small><b class="<?= $ownerProfitAnalytics['today_profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($ownerProfitAnalytics['today_profit']) ?></b><em>After expenses</em></div><div><small>Yesterday Net Profit/Loss</small><b class="<?= $ownerProfitAnalytics['yesterday_profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($ownerProfitAnalytics['yesterday_profit']) ?></b><em>Previous day net</em></div><div><small>Net Difference</small><b class="<?= $ownerProfitAnalytics['diff'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($ownerProfitAnalytics['diff']) ?></b><em><?= $ownerProfitAnalytics['diff'] >= 0 ? 'Improved' : 'Decreased' ?></em></div></div></div></div>
    <div class="col-xl-7"><div class="mp-subpanel h-100"><div class="mp-panel-head"><div><h3>Top Profit Products</h3><p>Products creating the highest margin in this period.</p></div><a href="reports.php" class="mp-link">Open Reports</a></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Product</th><th>Qty</th><th>Sales</th><th>Profit</th></tr></thead><tbody><?php foreach($ownerProfitAnalytics['top_products'] as $p): ?><tr><td><b><?= e($p['name']) ?></b></td><td><?= e(rtrim(rtrim((string)$p['qty'],'0'),'.')) ?></td><td><?= money($p['revenue']) ?></td><td><b class="<?= (float)$p['profit'] >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($p['profit']) ?></b></td></tr><?php endforeach; ?><?php if(!$ownerProfitAnalytics['top_products']): ?><tr><td colspan="4" class="text-muted text-center py-4">No profit data in selected period.</td></tr><?php endif; ?></tbody></table></div></div></div>
  </div>
</div>
<?php endif; ?>

<div class="row g-3 mt-1">
  <div class="col-xl-8"><div class="mp-panel"><div class="mp-panel-head"><div><h3>Recent Transactions</h3><p>Latest sales after current dashboard view.</p></div><a href="sales.php" class="btn btn-outline-dark btn-sm">View All Transactions</a></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Invoice #</th><th>Time</th><th>Terminal</th><th>Cashier</th><th>Amount</th><th>Payment</th><th>Status</th></tr></thead><tbody><?php foreach($recent as $r): ?><tr><td><a class="mp-link" href="sale_print.php?id=<?= e($r['id']) ?>"><?= e($r['invoice_no']) ?></a></td><td><?= e(date('h:i A', strtotime($r['created_at']))) ?></td><td><span class="mp-dot"></span><?= e((($r['outlet_name'] ?? '') ? $r['outlet_name'].' → ' : '').($r['terminal_name'] ?: 'N/A')) ?></td><td><?= e($r['cashier'] ?: '-') ?></td><td><b><?= money($r['total']) ?></b></td><td><span class="badge text-bg-secondary"><?= e(strtoupper($r['payment_method'] ?: 'cash')) ?></span></td><td><span class="badge <?= ((float)$r['due']>0?'text-bg-warning':'text-bg-success') ?>"><?= ((float)$r['due']>0?'Due':'Completed') ?></span></td></tr><?php endforeach; ?><?php if(!$recent): ?><tr><td colspan="7" class="text-center text-muted py-4">No transaction yet.</td></tr><?php endif; ?></tbody></table></div></div></div>
  <div class="col-xl-4"><div class="mp-panel mb-3"><div class="mp-panel-head"><div><h3>Low Stock Alerts</h3><p>Items at or below alert quantity.</p></div><a href="low_stock.php" class="mp-link">View All</a></div><div class="mp-lowstock-list"><?php foreach($lowStockRows as $p): ?><div><span><?php if(product_image_url($p['image_path'] ?? null)): ?><img src="<?= e(product_image_url($p['image_path'])) ?>" alt=""><?php else: ?><i class="bi bi-box-seam"></i><?php endif; ?></span><div><b><?= e($p['name']) ?></b><small><?= e($p['unit']) ?></small></div><strong><?= e(rtrim(rtrim((string)$p['stock'],'0'),'.')) ?> pcs</strong></div><?php endforeach; ?><?php if(!$lowStockRows): ?><p class="text-muted mb-0">No low stock item right now.</p><?php endif; ?></div></div><?php if($pointSystemEnabled && in_array(($user['role'] ?? ''), ['owner','manager'], true)): ?><div class="mp-panel"><div class="mp-panel-head"><div><h3>Loyalty / Points Summary</h3><p>Customer lifetime and points.</p></div><span class="mp-icon purple"><i class="bi bi-gift"></i></span></div><div class="mp-split-stats"><div><small>Total Members</small><b><?= e($loyalty['c'] ?? 0) ?></b><em>Active customers</em></div><div><small>Total Points</small><b><?= e(mp_num($loyalty['pts'] ?? 0)) ?></b><em>Current balance</em></div></div></div><?php endif; ?></div>
</div>

<div class="row g-3 mt-1">
  <div class="col-md-6"><div class="mp-panel"><div class="mp-panel-head"><div><h3>Products & Package</h3><p>Package usage, outlets and inventory control.</p></div></div><div class="mp-package four"><div><b><?= e($productCount) ?></b><small>Products used / <?= e($limits['product_limit']) ?></small><span style="width:<?= e(min(100, mp_pct($productCount,$limits['product_limit']))) ?>%"></span></div><div><b><?= e($activeOutletCount) ?></b><small>Active outlets / <?= e($limits['branch_limit']) ?></small><span style="width:<?= e(min(100, mp_pct($activeOutletCount,$limits['branch_limit']))) ?>%"></span></div><div><b><?= e($terminalCount) ?></b><small>Active floors/counters / <?= e($limits['terminal_limit']) ?></small><span style="width:<?= e(min(100, mp_pct($terminalCount,$limits['terminal_limit']))) ?>%"></span></div><div><b class="text-danger"><?= e($lowStock) ?></b><small>Low stock items</small></div></div></div></div>
  <div class="col-md-6"><div class="mp-panel"><div class="mp-panel-head"><div><h3>Business Insights</h3><p>Quick operational notes.</p></div></div><div class="mp-insights"><div><span class="mp-icon green"><i class="bi bi-graph-up-arrow"></i></span><b>Dashboard ready</b><small>Today’s view resets automatically each day.</small></div><div><span class="mp-icon blue"><i class="bi bi-pc-display"></i></span><b>Terminal-wise tracking</b><small>Staff sees only assigned terminal inventory.</small></div><div><span class="mp-icon orange"><i class="bi bi-upc-scan"></i></span><b>Barcode supported</b><small>Scan in inventory and POS billing.</small></div></div></div></div>
</div>

<?php if($user['role'] === 'owner' && $ownerProfitAnalytics): ?>
<script>
(function(){
  const range = document.getElementById('profitRangeSelect');
  if(!range) return;
  const from = document.querySelector('input[name="profit_from"]');
  const to = document.querySelector('input[name="profit_to"]');
  function pad(n){ return String(n).padStart(2,'0'); }
  function fmt(d){ return d.getFullYear() + '-' + pad(d.getMonth()+1) + '-' + pad(d.getDate()); }
  function updatePresetDates(){
    const value = range.value;
    if(value === 'custom') return;
    const days = parseInt(value, 10);
    if(!days || !from || !to) return;
    const end = new Date();
    const start = new Date();
    start.setDate(end.getDate() - (days - 1));
    from.value = fmt(start);
    to.value = fmt(end);
  }
  range.addEventListener('change', updatePresetDates);
  updatePresetDates();
})();
</script>
<?php endif; ?>
<?php } html_footer(); ?>
