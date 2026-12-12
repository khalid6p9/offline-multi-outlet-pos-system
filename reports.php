<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['super_admin','owner','manager','outlet_manager']);
require_active_subscription();

if (!function_exists('mp_pct')) { function mp_pct($value, $total): float { return $total > 0 ? round(((float)$value / (float)$total) * 100, 1) : 0.0; } }
function mp_report_svg_line_chart(array $points, int $width = 640, int $height = 230): string {
    $max = max(array_merge([1], array_map(fn($p) => (float)$p['total'], $points)));
    $padL=45; $padR=20; $padT=18; $padB=28; $innerW=$width-$padL-$padR; $innerH=$height-$padT-$padB;
    $count=max(1,count($points)-1); $coords=[];
    foreach($points as $i=>$p){$x=$padL+($innerW*$i/$count);$y=$padT+$innerH-(((float)$p['total']/$max)*$innerH);$coords[]=[round($x,2),round($y,2),$p];}
    $path='';foreach($coords as $i=>$c){$path.=($i===0?'M':' L').$c[0].' '.$c[1];}
    $area=$path.' L'.($padL+$innerW).' '.($padT+$innerH).' L'.$padL.' '.($padT+$innerH).' Z';
    $html='<svg class="mp-chart" viewBox="0 0 '.$width.' '.$height.'" role="img" aria-label="Report sales trend"><defs><linearGradient id="mpRptLineGrad" x1="0" x2="0" y1="0" y2="1"><stop stop-color="#4f46e5" stop-opacity=".20"/><stop offset="1" stop-color="#4f46e5" stop-opacity="0"/></linearGradient></defs>';
    for($g=0;$g<=4;$g++){$y=$padT+$innerH*($g/4);$label=money($max*(1-$g/4));$html.='<line x1="'.$padL.'" y1="'.$y.'" x2="'.($padL+$innerW).'" y2="'.$y.'" stroke="#edf2f7" stroke-dasharray="5 6"/><text x="6" y="'.($y+4).'" fill="#667085" font-size="11">'.e($label).'</text>';}
    $html.='<path d="'.$area.'" fill="url(#mpRptLineGrad)"/><path d="'.$path.'" fill="none" stroke="#4f46e5" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>';
    foreach($coords as $c){$tooltip=(string)($c[2]['label']??'').' • Sales: '.money((float)($c[2]['total']??0));$html.='<g style="cursor:pointer"><title>'.e($tooltip).'</title><circle cx="'.$c[0].'" cy="'.$c[1].'" r="5" fill="#fff" stroke="#4f46e5" stroke-width="3"/></g>';}
    if(count($coords)<=10){foreach($coords as $c){$html.='<text x="'.$c[0].'" y="'.($height-8).'" text-anchor="middle" fill="#667085" font-size="11">'.e($c[2]['label']).'</text>';}}else{$html.='<text x="'.($padL+$innerW/2).'" y="'.($height-8).'" text-anchor="middle" fill="#98a2b3" font-size="11">Hover points to view date and sales</text>';}
    return $html.'</svg>';
}
function mp_report_bar_chart(array $rows, int $height=230): string {
    $max=max(array_merge([1],array_map(fn($r)=>(float)$r['total'],$rows))); $colors=['#4f46e5','#8b5cf6','#10b981','#f97316','#3b82f6','#ec4899','#14b8a6'];
    $html='<div class="mp-bars" style="height:'.$height.'px">';
    foreach($rows as $i=>$r){$h=max(6,round(((float)$r['total']/$max)*($height-56)));$html.='<div class="mp-bar-item"><div class="mp-bar-value">'.money($r['total']).'</div><div class="mp-bar" style="height:'.$h.'px;background:linear-gradient(180deg,'.$colors[$i%count($colors)].',#c7d2fe)"></div><div class="mp-bar-label">'.e(strlen((string)$r['name']) > 12 ? substr((string)$r['name'],0,12).'…' : (string)$r['name']).'</div></div>';}
    return $html.'</div>';
}
function mp_report_donut_style(array $values, array $colors): string {
    $total=array_sum(array_map('floatval',$values)); if($total<=0) return 'background:#eef2ff;'; $start=0; $parts=[];
    foreach($values as $i=>$v){$end=$start+((float)$v/$total)*100;$parts[]=$colors[$i%count($colors)].' '.round($start,2).'% '.round($end,2).'%';$start=$end;}
    return 'background:conic-gradient('.implode(',',$parts).');';
}

function mp_report_profit_loss_chart(array $points, int $width = 640, int $height = 230): string {
    $values = array_map(fn($p)=>(float)($p['net_profit'] ?? 0), $points);
    $max = max(array_merge([1], $values)); $min = min(array_merge([-1], $values));
    if ($max === $min) { $max += 1; $min -= 1; }
    $padL=58; $padR=20; $padT=18; $padB=32; $innerW=$width-$padL-$padR; $innerH=$height-$padT-$padB;
    $count=max(1,count($points)-1);
    $scaleY=function(float $v) use($min,$max,$padT,$innerH){ return $padT+$innerH-(($v-$min)/($max-$min)*$innerH); };
    $coords=[]; foreach($points as $i=>$p){$x=$padL+($count?($innerW*$i/$count):0);$coords[]=[round($x,2),round($scaleY((float)($p['net_profit'] ?? 0)),2),$p];}
    $path=''; foreach($coords as $i=>$c){$path.=($i===0?'M':' L').$c[0].' '.$c[1];}
    $zeroY=round($scaleY(0),2); $last=(float)($points[count($points)-1]['net_profit'] ?? 0); $stroke=$last>=0?'#10b981':'#ef4444';
    $html='<svg class="mp-chart" viewBox="0 0 '.$width.' '.$height.'" role="img" aria-label="Profit/loss report chart">';
    for($g=0;$g<=4;$g++){$v=$max-(($max-$min)*($g/4));$y=round($scaleY($v),2);$html.='<line x1="'.$padL.'" y1="'.$y.'" x2="'.($padL+$innerW).'" y2="'.$y.'" stroke="#edf2f7" stroke-dasharray="5 6"/><text x="6" y="'.($y+4).'" fill="#667085" font-size="11">'.e(money($v)).'</text>';}
    $html.='<line x1="'.$padL.'" y1="'.$zeroY.'" x2="'.($padL+$innerW).'" y2="'.$zeroY.'" stroke="#94a3b8" stroke-width="1.2"/>';
    if($path!=='') $html.='<path d="'.$path.'" fill="none" stroke="'.$stroke.'" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/>';
    foreach($coords as $c){$row=$c[2];$val=(float)($row['net_profit']??0);$color=$val>=0?'#10b981':'#ef4444';$tooltip=(string)($row['label']??'').' • Sales: '.money((float)($row['total']??0)).' • Gross: '.money((float)($row['gross_profit']??0)).' • Expense: '.money((float)($row['expense']??0)).' • Net: '.money($val);$html.='<g style="cursor:pointer"><title>'.e($tooltip).'</title><circle cx="'.$c[0].'" cy="'.$c[1].'" r="5" fill="#fff" stroke="'.$color.'" stroke-width="3"/></g>';}
    if(count($coords)<=10){foreach($coords as $c){$html.='<text x="'.$c[0].'" y="'.($height-8).'" text-anchor="middle" fill="#667085" font-size="11">'.e($c[2]['label']).'</text>';}}else{$html.='<text x="'.($padL+$innerW/2).'" y="'.($height-8).'" text-anchor="middle" fill="#98a2b3" font-size="11">Hover points to view date, sales, gross, expense and net profit/loss</text>';}
    return $html.'</svg>';
}
function mp_report_profit_bars(array $rows, int $height=230): string {
    $max=max(array_merge([1],array_map(fn($r)=>abs((float)$r['value']),$rows))); $colors=['sales'=>'#4f46e5','gross'=>'#10b981','expense'=>'#f97316','net'=>'#8b5cf6','loss'=>'#ef4444'];
    $html='<div class="mp-bars mp-profit-bars" style="height:'.$height.'px">';
    foreach($rows as $r){$v=(float)$r['value'];$h=max(8,round((abs($v)/$max)*($height-60)));$key=(string)($r['key']??'sales');if($key==='net'&&$v<0)$key='loss';$color=$colors[$key]??'#4f46e5';$html.='<div class="mp-bar-item"><div class="mp-bar-value">'.money($v).'</div><div class="mp-bar" style="height:'.$h.'px;background:linear-gradient(180deg,'.$color.',#e0e7ff)"></div><div class="mp-bar-label">'.e($r['label']).'</div></div>';}
    return $html.'</div>';
}

html_header('Reports');
if ($user['role'] === 'super_admin') {
    $rows = db()->query('SELECT c.name, c.status, c.subscription_expires_at, p.name plan_name, COALESCE(SUM(s.total),0) total_sales, COUNT(DISTINCT s.id) invoices FROM companies c LEFT JOIN plans p ON p.id=c.plan_id LEFT JOIN sales s ON s.company_id=c.id GROUP BY c.id ORDER BY c.id DESC')->fetchAll();
    $totalRevenue = array_sum(array_map(fn($r)=>(float)$r['total_sales'], $rows));
?>
<div class="mp-page-head"><div><h1>Agency Reports</h1><p>Client-wise sales processed through your POS platform.</p></div><a href="companies.php" class="btn btn-primary">Manage Clients</a></div>
<div class="mp-kpi-grid four"><div class="mp-kpi"><span class="mp-icon blue"><i class="bi bi-cash-stack"></i></span><div><small>Total Sales Processed</small><strong><?= money($totalRevenue) ?></strong><em>All shops</em></div></div><div class="mp-kpi"><span class="mp-icon green"><i class="bi bi-buildings"></i></span><div><small>Clients</small><strong><?= e(count($rows)) ?></strong><em>Registered shops</em></div></div><div class="mp-kpi"><span class="mp-icon purple"><i class="bi bi-receipt"></i></span><div><small>Invoices</small><strong><?= e(array_sum(array_map(fn($r)=>(int)$r['invoices'],$rows))) ?></strong><em>All time</em></div></div><div class="mp-kpi"><span class="mp-icon orange"><i class="bi bi-check2-circle"></i></span><div><small>Active</small><strong><?= e(count(array_filter($rows, fn($r)=>$r['status']==='active'))) ?></strong><em>Active clients</em></div></div></div>
<div class="mp-panel mt-4"><div class="mp-panel-head"><div><h3>Client Report</h3><p>Sales and subscription overview.</p></div></div><div class="table-responsive"><table class="table"><thead><tr><th>Client</th><th>Package</th><th>Status</th><th>Expiry</th><th>Invoices</th><th>Total Sales Processed</th></tr></thead><tbody><?php foreach($rows as $r): ?><tr><td><b><?= e($r['name']) ?></b></td><td><span class="badge text-bg-dark"><?= e($r['plan_name'] ?: '-') ?></span></td><td><span class="badge <?= $r['status']==='active'?'text-bg-success':'text-bg-danger' ?>"><?= e($r['status']) ?></span></td><td><?= e($r['subscription_expires_at']) ?></td><td><?= e($r['invoices']) ?></td><td><b><?= money($r['total_sales']) ?></b></td></tr><?php endforeach; ?></tbody></table></div></div>
<?php
} else {
    $cid = (int) company_id(); $pointSystemEnabled = company_points_enabled((int)$cid); ensure_default_terminal($cid);
    $from = $_GET['from'] ?? date('Y-m-d', strtotime('-6 days')); $to = $_GET['to'] ?? date('Y-m-d');
    $outlets=active_outlets($cid,$user);$requestedOutletId=(int)($_GET['outlet_id']??0);$selectedOutletId=0;
    if(in_array(($user['role']??''),['outlet_manager','cashier'],true))$selectedOutletId=resolve_user_outlet_id($user,$requestedOutletId);
    elseif($requestedOutletId&&user_can_access_outlet($user,$requestedOutletId))$selectedOutletId=$requestedOutletId;
    $userTerminal = terminal_for_user($user); $terminalId = $_GET['terminal_id'] ?? '';
    $visibleTerminalIds=user_accessible_terminal_ids($user,$selectedOutletId?:null);
    if($terminalId!==''&&!in_array((int)$terminalId,$visibleTerminalIds,true))$terminalId='';
    if($terminalId!==''){
        $stmt=db()->prepare('SELECT outlet_id FROM terminals WHERE id=? AND company_id=?');$stmt->execute([(int)$terminalId,$cid]);$selectedOutletId=(int)($stmt->fetchColumn()?:$selectedOutletId);
        $scopeIds=[(int)$terminalId];
    }else{$scopeIds=$visibleTerminalIds;}
    $actualPaidSql = sales_actual_paid_sql('s');
    $where = 's.company_id=? AND DATE(s.created_at) BETWEEN ? AND ?'; $params = [$cid,$from,$to];
    if($scopeIds){$where.=' AND s.terminal_id IN ('.implode(',',array_fill(0,count($scopeIds),'?')).')';$params=array_merge($params,$scopeIds);}else{$where.=' AND 1=0';}
    $stmt = db()->prepare('SELECT COALESCE(SUM(s.total),0) total, COALESCE(SUM(' . $actualPaidSql . '),0) paid, COALESCE(SUM(s.due),0) due, COUNT(*) invoices, COUNT(DISTINCT s.customer_id) customers FROM sales s WHERE '.$where); $stmt->execute($params); $sales = $stmt->fetch();
    $pointSales = ['amount' => 0, 'points' => 0, 'invoices' => 0];
    if ($pointSystemEnabled && column_exists('sales', 'points_discount') && column_exists('sales', 'points_redeemed')) {
        $stmt = db()->prepare('SELECT COALESCE(SUM(s.points_discount),0) amount, COALESCE(SUM(s.points_redeemed),0) points, COUNT(*) invoices FROM sales s WHERE '.$where.' AND COALESCE(s.points_discount,0) > 0');
        $stmt->execute($params);
        $pointSales = $stmt->fetch() ?: $pointSales;
    }
    $expenseSql='SELECT COALESCE(SUM(e.amount),0) expense FROM expenses e WHERE e.company_id=? AND e.expense_date BETWEEN ? AND ?';$expenseParams=[$cid,$from,$to];if($selectedOutletId&&column_exists('expenses','outlet_id')){$expenseSql.=' AND e.outlet_id=?';$expenseParams[]=$selectedOutletId;} $stmt=db()->prepare($expenseSql);$stmt->execute($expenseParams);$expense=(float)($stmt->fetch()['expense']??0);
    $stmt = db()->prepare('SELECT COALESCE(SUM(si.total - (si.qty * COALESCE(p.purchase_price,0))),0) profit FROM sale_items si JOIN sales s ON s.id=si.sale_id LEFT JOIN products p ON p.id=si.product_id WHERE '.$where); $stmt->execute($params); $grossProfit = (float)($stmt->fetch()['profit'] ?? 0);
    $avgBasket = ((int)($sales['invoices'] ?? 0) > 0) ? ((float)$sales['total'] / (int)$sales['invoices']) : 0;

    $trend=[]; $startTs=strtotime($from); $endTs=strtotime($to); $days=max(0,min(90,(int)floor(($endTs-$startTs)/86400)));
    for($i=0;$i<=$days;$i++){ $date=date('Y-m-d', strtotime('+'.$i.' days',$startTs)); $sql='SELECT COALESCE(SUM(total),0) total FROM sales s WHERE s.company_id=? AND DATE(s.created_at)=?'; $p=[$cid,$date]; if($scopeIds){$sql.=' AND s.terminal_id IN ('.implode(',',array_fill(0,count($scopeIds),'?')).')';$p=array_merge($p,$scopeIds);}else{$sql.=' AND 1=0';} $stmt=db()->prepare($sql);$stmt->execute($p);$trend[]=['date'=>$date,'label'=>date('M d',strtotime($date)),'total'=>(float)($stmt->fetch()['total']??0)]; }

    $netProfit = $grossProfit - $expense;
    $reportProfitRows = [];
    if ($user['role'] === 'owner') {
        foreach ($trend as $tr) {
            $d = $tr['date'];
            $sql = 'SELECT COALESCE(SUM(si.total - (si.qty * COALESCE(p.purchase_price,0))),0) gross_profit FROM sale_items si JOIN sales s ON s.id=si.sale_id LEFT JOIN products p ON p.id=si.product_id WHERE s.company_id=? AND DATE(s.created_at)=?';
            $pp = [$cid, $d];
            if($scopeIds){$sql.=' AND s.terminal_id IN ('.implode(',',array_fill(0,count($scopeIds),'?')).')';$pp=array_merge($pp,$scopeIds);}else{$sql.=' AND 1=0';}
            $stmt = db()->prepare($sql); $stmt->execute($pp); $dayGross = (float)($stmt->fetch()['gross_profit'] ?? 0);
            $dayExpenseSql='SELECT COALESCE(SUM(amount),0) expense FROM expenses WHERE company_id=? AND expense_date=?';$dayExpenseParams=[$cid,$d];if($selectedOutletId&&column_exists('expenses','outlet_id')){$dayExpenseSql.=' AND outlet_id=?';$dayExpenseParams[]=$selectedOutletId;}$stmt=db()->prepare($dayExpenseSql);$stmt->execute($dayExpenseParams);$dayExpense=(float)($stmt->fetch()['expense']??0);
            $reportProfitRows[] = ['date'=>$d,'label'=>$tr['label'],'net_profit'=>$dayGross-$dayExpense,'gross_profit'=>$dayGross,'expense'=>$dayExpense];
        }
        $today = date('Y-m-d'); $yesterday = date('Y-m-d', strtotime('-1 day'));
        $profitForDay = function(string $d) use ($cid,$scopeIds,$selectedOutletId): float {
            $scope=$scopeIds?' AND s.terminal_id IN ('.implode(',',array_fill(0,count($scopeIds),'?')).')':' AND 1=0';
            $stmt=db()->prepare('SELECT COALESCE(SUM(si.total - (si.qty * COALESCE(p.purchase_price,0))),0) gross_profit FROM sale_items si JOIN sales s ON s.id=si.sale_id LEFT JOIN products p ON p.id=si.product_id WHERE s.company_id=? AND DATE(s.created_at)=?'.$scope);
            $stmt->execute(array_merge([$cid,$d],$scopeIds)); $g=(float)($stmt->fetch()['gross_profit'] ?? 0);
            $expSql='SELECT COALESCE(SUM(amount),0) expense FROM expenses WHERE company_id=? AND expense_date=?';$expParams=[$cid,$d];
            if($selectedOutletId&&column_exists('expenses','outlet_id')){$expSql.=' AND outlet_id=?';$expParams[]=$selectedOutletId;}
            $stmt=db()->prepare($expSql);$stmt->execute($expParams); $e=(float)($stmt->fetch()['expense'] ?? 0);
            return $g-$e;
        };
        $todayNetProfit = $profitForDay($today);
        $yesterdayNetProfit = $profitForDay($yesterday);
    }


    $terminals = active_terminals($cid,$selectedOutletId?:null,$user);
    $terminalWhere = 't.company_id=?'; $terminalParams = [$cid];
    if($scopeIds){$terminalWhere.=' AND t.id IN ('.implode(',',array_fill(0,count($scopeIds),'?')).')';$terminalParams=array_merge($terminalParams,$scopeIds);}else{$terminalWhere.=' AND 1=0';}
    $stmt = db()->prepare('SELECT t.id,t.name,t.location,o.name outlet_name,COALESCE(SUM(s.total),0) total,COALESCE(SUM(' . $actualPaidSql . '),0) paid,COALESCE(SUM(s.due),0) due,COUNT(s.id) invoices FROM terminals t LEFT JOIN outlets o ON o.id=t.outlet_id LEFT JOIN sales s ON s.terminal_id=t.id AND DATE(s.created_at) BETWEEN ? AND ? WHERE '.$terminalWhere.' GROUP BY t.id ORDER BY o.name,t.id ASC');
    $stmt->execute(array_merge([$from,$to], $terminalParams)); $terminalRows = $stmt->fetchAll();

    $stmt = db()->prepare('SELECT COALESCE(c.name,"Uncategorized") name, COALESCE(SUM(si.total),0) total FROM sale_items si JOIN sales s ON s.id=si.sale_id LEFT JOIN products p ON p.id=si.product_id LEFT JOIN categories c ON c.id=p.category_id WHERE '.$where.' GROUP BY c.id, c.name ORDER BY total DESC LIMIT 6'); $stmt->execute($params); $categoryRows = $stmt->fetchAll();
    $stmt = db()->prepare('SELECT COALESCE(s.payment_method,"cash") name, COALESCE(SUM(s.total),0) total FROM sales s WHERE '.$where.' GROUP BY s.payment_method ORDER BY total DESC'); $stmt->execute($params); $paymentRows = $stmt->fetchAll();
    $stmt = db()->prepare('SELECT si.product_name name, COALESCE(c.name,"Uncategorized") category, COALESCE(SUM(si.qty),0) qty, COALESCE(SUM(si.total),0) total FROM sale_items si JOIN sales s ON s.id=si.sale_id LEFT JOIN products p ON p.id=si.product_id LEFT JOIN categories c ON c.id=p.category_id WHERE '.$where.' GROUP BY si.product_name, c.name ORDER BY total DESC LIMIT 5'); $stmt->execute($params); $topProducts = $stmt->fetchAll();
    $lowSql='SELECT * FROM products WHERE company_id=? AND status="active" AND '.low_stock_sql();$lowParams=[$cid];if($scopeIds){$lowSql.=' AND terminal_id IN ('.implode(',',array_fill(0,count($scopeIds),'?')).')';$lowParams=array_merge($lowParams,$scopeIds);}else{$lowSql.=' AND 1=0';}$lowSql.=' ORDER BY stock ASC,id DESC LIMIT 5';$stmt=db()->prepare($lowSql);$stmt->execute($lowParams);$lowStockRows=$stmt->fetchAll();
    $colors=['#4f46e5','#8b5cf6','#10b981','#f97316','#3b82f6','#ec4899','#14b8a6'];
?>
<div class="mp-page-head"><div><h1>Reports</h1><p>Deep insights into your business performance.</p></div><button class="btn btn-outline-dark" onclick="window.print()"><i class="bi bi-download me-1"></i> Export Report</button></div>
<div class="mp-panel mb-3"><form class="mp-filter-row"><input class="form-control" type="date" name="from" value="<?= e($from) ?>"><input class="form-control" type="date" name="to" value="<?= e($to) ?>"><?php if(in_array($user['role'],['owner','manager'],true)&&count($outlets)>1): ?><select class="form-select" name="outlet_id"><option value="">All Outlets</option><?php foreach($outlets as $o): ?><option value="<?= e($o['id']) ?>" <?= $selectedOutletId===(int)$o['id']?'selected':'' ?>><?= e($o['name']) ?></option><?php endforeach; ?></select><?php endif; ?><?php if(!$userTerminal || $user['role']==='owner'): ?><select class="form-select" name="terminal_id"><option value="">All terminals</option><?php foreach($terminals as $t): ?><option value="<?= e($t['id']) ?>" <?= (string)$terminalId===(string)$t['id']?'selected':'' ?>><?= e(($t['outlet_name'] ? $t['outlet_name'].' → ' : '').$t['name']) ?></option><?php endforeach; ?></select><?php else: ?><span class="badge text-bg-dark align-self-center">Terminal: <?= e($userTerminal['name']) ?></span><?php endif; ?><button class="btn btn-primary">Apply Filter</button><a href="reports.php" class="btn btn-outline-dark">Reset</a></form></div>
<div class="row g-3 mb-2 mp-kpi-row">
  <div class="col-12 col-md-6 col-xl-3"><div class="mp-kpi"><span class="mp-icon blue"><i class="bi bi-bag-check"></i></span><div><small>Net Sales</small><strong><?= money($sales['total']) ?></strong><em>Selected period</em></div></div></div>
  <div class="col-12 col-md-6 col-xl-3"><div class="mp-kpi"><span class="mp-icon purple"><i class="bi bi-diagram-3"></i></span><div><small>Gross Profit</small><strong><?= money($grossProfit) ?></strong><em>Sale - purchase</em></div></div></div>
  <div class="col-12 col-md-6 col-xl-3"><div class="mp-kpi"><span class="mp-icon orange"><i class="bi bi-hourglass-split"></i></span><div><small>Expenses</small><strong><?= money($expense) ?></strong><em>Selected period</em></div></div></div>
  <div class="col-12 col-md-6 col-xl-3"><div class="mp-kpi"><span class="mp-icon red"><i class="bi bi-exclamation-circle"></i></span><div><small>Total Due</small><strong><?= money($sales['due']) ?></strong><em>Pending amount</em></div></div></div>
  <?php if($pointSystemEnabled): ?><div class="col-12 col-md-6 col-xl-3"><div class="mp-kpi"><span class="mp-icon purple"><i class="bi bi-gift"></i></span><div><small>Point Sales</small><strong><?= money($pointSales['amount'] ?? 0) ?></strong><em><?= e(number_format((float)($pointSales['points'] ?? 0),0)) ?> points used</em></div></div></div><?php endif; ?>
  <div class="col-12 col-md-6 col-xl-3"><div class="mp-kpi"><span class="mp-icon green"><i class="bi bi-receipt"></i></span><div><small>Transactions</small><strong><?= e($sales['invoices']) ?></strong><em>Total invoices</em></div></div></div>
  <div class="col-12 col-md-6 col-xl-3"><div class="mp-kpi"><span class="mp-icon blue"><i class="bi bi-people"></i></span><div><small>Top Customers</small><strong><?= e($sales['customers']) ?></strong><em>Buying customers</em></div></div></div>
  <div class="col-12 col-md-6 col-xl-3"><div class="mp-kpi"><span class="mp-icon red"><i class="bi bi-cart-check"></i></span><div><small>Avg. Basket Size</small><strong><?= money($avgBasket) ?></strong><em>Per invoice</em></div></div></div>
</div>

<?php if($user['role'] === 'owner'): ?>
<div class="mp-panel mt-3 owner-profit-analytics">
  <div class="mp-panel-head"><div><h3>Profit / Loss Report</h3><p>Selected date range profit/loss. Gross profit = sales margin; net = gross profit - expenses.</p></div><span class="mp-chip"><?= e(date('M d', strtotime($from))) ?> - <?= e(date('M d', strtotime($to))) ?></span></div>
  <div class="mp-kpi-grid four mt-3">
    <div class="mp-kpi"><span class="mp-icon green"><i class="bi bi-graph-up-arrow"></i></span><div><small>Gross Profit</small><strong><?= money($grossProfit) ?></strong><em>Sale - purchase cost</em></div></div>
    <div class="mp-kpi"><span class="mp-icon orange"><i class="bi bi-wallet2"></i></span><div><small>Expenses</small><strong><?= money($expense) ?></strong><em>Selected period cost</em></div></div>
    <div class="mp-kpi"><span class="mp-icon <?= $netProfit >= 0 ? 'purple' : 'red' ?>"><i class="bi <?= $netProfit >= 0 ? 'bi-trophy' : 'bi-exclamation-triangle' ?>"></i></span><div><small>Net Profit / Loss</small><strong class="<?= $netProfit >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($netProfit) ?></strong><em><?= $netProfit >= 0 ? 'Profit' : 'Loss' ?></em></div></div>
    <div class="mp-kpi"><span class="mp-icon blue"><i class="bi bi-arrow-left-right"></i></span><div><small>Today vs Yesterday</small><strong class="<?= ($todayNetProfit-$yesterdayNetProfit) >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($todayNetProfit-$yesterdayNetProfit) ?></strong><em>Today <?= money($todayNetProfit) ?> / Yesterday <?= money($yesterdayNetProfit) ?></em></div></div>
  </div>
  <div class="row g-3 mt-1"><div class="col-xl-7"><div class="mp-subpanel h-100"><div class="mp-panel-head"><div><h3>Profit / Loss Trend</h3><p>Positive values are profit, negative values are loss.</p></div></div><?= mp_report_profit_loss_chart($reportProfitRows) ?></div></div><div class="col-xl-5"><div class="mp-subpanel h-100"><div class="mp-panel-head"><div><h3>Revenue vs Expense</h3><p>Selected period comparison.</p></div></div><?= mp_report_profit_bars([['key'=>'sales','label'=>'Sales','value'=>$sales['total']],['key'=>'gross','label'=>'Gross Profit','value'=>$grossProfit],['key'=>'expense','label'=>'Expenses','value'=>$expense],['key'=>'net','label'=>'Net','value'=>$netProfit]]) ?></div></div></div>
</div>
<?php endif; ?>

<div class="row g-3 mt-1"><div class="col-xl-7"><div class="mp-panel h-100"><div class="mp-panel-head"><div><h3>Sales Trend</h3><p>Sales movement by day.</p></div><span class="mp-chip">By Day</span></div><?= mp_report_svg_line_chart($trend) ?></div></div><div class="col-xl-5"><div class="mp-panel h-100"><div class="mp-panel-head"><div><h3>Sales by Terminal</h3><p>Compare floor/counter performance.</p></div><span class="mp-chip">This Period</span></div><?= mp_report_bar_chart($terminalRows) ?></div></div></div>
<div class="row g-3 mt-1"><div class="col-xl-4"><div class="mp-panel h-100"><div class="mp-panel-head"><div><h3>Category Contribution</h3><p>Sales split by category.</p></div></div><div class="mp-donut-wrap stacked"><div class="mp-donut" style="<?= e(mp_report_donut_style(array_map(fn($r)=>(float)$r['total'],$categoryRows),$colors)) ?>"><span>Total<br><b><?= money($sales['total']) ?></b></span></div><div class="mp-legend w-100"><?php $ctotal=array_sum(array_map(fn($r)=>(float)$r['total'],$categoryRows)); foreach($categoryRows as $i=>$r): ?><div><i style="background:<?= e($colors[$i%count($colors)]) ?>"></i><span><?= e($r['name']) ?></span><b><?= money($r['total']) ?> <small><?= e(mp_pct($r['total'],$ctotal)) ?>%</small></b></div><?php endforeach; ?></div></div></div></div><div class="col-xl-4"><div class="mp-panel h-100"><div class="mp-panel-head"><div><h3>Payment Method Split</h3><p>Cash, card, mobile wallet and due.</p></div></div><div class="mp-donut-wrap stacked"><div class="mp-donut" style="<?= e(mp_report_donut_style(array_map(fn($r)=>(float)$r['total'],$paymentRows),$colors)) ?>"><span>Total<br><b><?= money($sales['total']) ?></b></span></div><div class="mp-legend w-100"><?php $ptotal=array_sum(array_map(fn($r)=>(float)$r['total'],$paymentRows)); foreach($paymentRows as $i=>$r): ?><div><i style="background:<?= e($colors[$i%count($colors)]) ?>"></i><span><?= e(strtoupper($r['name'])) ?></span><b><?= money($r['total']) ?> <small><?= e(mp_pct($r['total'],$ptotal)) ?>%</small></b></div><?php endforeach; ?></div></div></div></div><div class="col-xl-4"><div class="mp-panel h-100"><div class="mp-panel-head"><div><h3>Top Selling Products</h3><p>Best performers in this period.</p></div><a href="sales.php" class="mp-link">View sales</a></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>#</th><th>Product</th><th>Qty</th><th>Sales</th></tr></thead><tbody><?php foreach($topProducts as $i=>$p): ?><tr><td><?= e($i+1) ?></td><td><b><?= e($p['name']) ?></b><br><small><?= e($p['category']) ?></small></td><td><?= e(rtrim(rtrim((string)$p['qty'],'0'),'.')) ?></td><td><b><?= money($p['total']) ?></b></td></tr><?php endforeach; ?><?php if(!$topProducts): ?><tr><td colspan="4" class="text-muted text-center py-4">No sales yet.</td></tr><?php endif; ?></tbody></table></div></div></div></div>
<div class="row g-3 mt-1"><div class="col-xl-8"><div class="mp-panel"><div class="mp-panel-head"><div><h3>Business Insights</h3><p>Simple notes from current report data.</p></div></div><div class="mp-insights"><div><span class="mp-icon green"><i class="bi bi-graph-up-arrow"></i></span><b>Net sales</b><small><?= money($sales['total']) ?> in selected period.</small></div><?php if($pointSystemEnabled): ?><div><span class="mp-icon purple"><i class="bi bi-gift"></i></span><b>Point sales</b><small><?= money($pointSales['amount'] ?? 0) ?> discount from <?= e(number_format((float)($pointSales['points'] ?? 0),0)) ?> points.</small></div><?php endif; ?><div><span class="mp-icon orange"><i class="bi bi-exclamation-triangle"></i></span><b>Due amount</b><small><?= money($sales['due']) ?> still pending.</small></div></div></div></div><div class="col-xl-4"><div class="mp-panel"><div class="mp-panel-head"><div><h3>Low Stock Alerts</h3><p>Items needing restock.</p></div><a href="products.php" class="mp-link">View All</a></div><div class="mp-lowstock-list"><?php foreach($lowStockRows as $p): ?><div><span><?php if(product_image_url($p['image_path'] ?? null)): ?><img src="<?= e(product_image_url($p['image_path'])) ?>" alt=""><?php else: ?><i class="bi bi-box-seam"></i><?php endif; ?></span><div><b><?= e($p['name']) ?></b><small><?= e($p['unit']) ?></small></div><strong><?= e(rtrim(rtrim((string)$p['stock'],'0'),'.')) ?> pcs</strong></div><?php endforeach; ?><?php if(!$lowStockRows): ?><p class="text-muted mb-0">No low stock item right now.</p><?php endif; ?></div></div></div></div>
<?php } html_footer(); ?>
