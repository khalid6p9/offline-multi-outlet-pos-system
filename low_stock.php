<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager','cashier']);
require_active_subscription();

$cid = (int) company_id();
ensure_default_terminal($cid);
$role=(string)($user['role']??'cashier');
$isCompanyWide=in_array($role,['owner','manager'],true);
$outlets=active_outlets($cid,$user);
$selectedOutletId=0;$requestedOutletId=(int)($_GET['outlet_id']??0);
if($isCompanyWide){if($requestedOutletId>0&&user_can_access_outlet($user,$requestedOutletId))$selectedOutletId=$requestedOutletId;}
else{$selectedOutletId=resolve_user_outlet_id($user,$requestedOutletId?:null);}
$assignedTerminal = terminal_for_user($user);
$terminals = active_terminals($cid,$selectedOutletId?:null,$user);
$scopeIds=user_accessible_terminal_ids($user,$selectedOutletId?:null);
$params = [$cid];
$where = 'p.company_id=? AND p.status="active" AND ' . low_stock_sql('p');
if($scopeIds){$where.=' AND p.terminal_id IN ('.implode(',',array_fill(0,count($scopeIds),'?')).')';$params=array_merge($params,$scopeIds);}else{$where.=' AND 1=0';}
$scopeTitle = $selectedOutletId ? 'Selected outlet' : 'All accessible outlets';
foreach($outlets as $o)if((int)$o['id']===$selectedOutletId)$scopeTitle=$o['name'];
$scopeHint = $isCompanyWide ? 'Outlet filter দিয়ে সব branch-এর low-stock inventory review করুন।' : 'You are viewing only your assigned outlet/counter inventory.';

$search = trim((string)($_GET['q'] ?? ''));
if ($search !== '') {
    $where .= ' AND (p.name LIKE ? OR p.barcode LIKE ? OR p.sku LIKE ? OR c.name LIKE ? OR t.name LIKE ? OR o.name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
}

$sql = 'SELECT p.*, c.name AS category_name, t.name AS terminal_name, t.location AS terminal_location, o.name AS outlet_name
        FROM products p
        LEFT JOIN categories c ON c.id=p.category_id
        LEFT JOIN terminals t ON t.id=p.terminal_id
        LEFT JOIN outlets o ON o.id=t.outlet_id
        WHERE ' . $where . '
        ORDER BY p.stock ASC, p.name ASC';
$stmt = db()->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

html_header('Low Stock Alerts');
?>
<div class="mp-page-head">
  <div>
    <h1>Low Stock Alerts</h1>
    <p><?= e($scopeHint) ?></p>
  </div>
  <a href="dashboard.php" class="btn btn-outline-dark"><i class="bi bi-arrow-left me-1"></i>Back to Dashboard</a>
</div>

<div class="mp-kpi-grid three">
  <div class="mp-kpi"><span class="mp-icon red"><i class="bi bi-exclamation-triangle"></i></span><div><small>Low Stock Items</small><strong><?= e(count($rows)) ?></strong><em><?= e($scopeTitle) ?></em></div></div>
  <div class="mp-kpi"><span class="mp-icon blue"><i class="bi bi-pc-display"></i></span><div><small>Outlet Scope</small><strong><?= e($scopeTitle) ?></strong><em><?= e($assignedTerminal['name'] ?? 'Floor-wise inventory') ?></em></div></div>
  <div class="mp-kpi"><span class="mp-icon green"><i class="bi bi-box-seam"></i></span><div><small>Restock Rule</small><strong>Stock ≤ Alert</strong><em>Example: stock 3, alert 5</em></div></div>
</div>

<div class="mp-panel">
  <div class="mp-panel-head">
    <div>
      <h3>Products Needing Restock</h3>
      <p>Stock quantity is equal to or below low stock alert quantity.</p>
    </div>
    <form method="get" class="d-flex gap-2 flex-wrap">
      <?php if($isCompanyWide): ?><select class="form-select" name="outlet_id" style="min-width:220px" onchange="this.form.submit()"><option value="">All outlets</option><?php foreach($outlets as $o): ?><option value="<?= e($o['id']) ?>" <?= $selectedOutletId===(int)$o['id']?'selected':'' ?>><?= e($o['name']) ?></option><?php endforeach; ?></select><?php else: ?><input type="hidden" name="outlet_id" value="<?= e($selectedOutletId) ?>"><?php endif; ?>
      <input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Search product, barcode, category..." style="min-width:260px">
      <button class="btn btn-primary"><i class="bi bi-search me-1"></i>Search</button>
      <?php if($search !== ''): ?><a class="btn btn-outline-dark" href="low_stock.php">Reset</a><?php endif; ?>
    </form>
  </div>
  <div class="table-responsive">
    <table class="table align-middle">
      <thead>
        <tr>
          <th>Product</th>
          <th>Barcode/SKU</th>
          <th>Category</th>
          <th>Terminal/Floor</th>
          <th>Current Stock</th>
          <th>Alert Qty</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach($rows as $p): ?>
          <tr>
            <td>
              <div class="d-flex align-items-center gap-2">
                <?php if(product_image_url($p['image_path'] ?? null)): ?>
                  <img class="product-thumb" src="<?= e(product_image_url($p['image_path'])) ?>" alt="">
                <?php else: ?>
                  <span class="product-thumb product-thumb-empty"><i class="bi bi-box-seam"></i></span>
                <?php endif; ?>
                <div><b><?= e($p['name']) ?></b><br><small><?= e($p['unit'] ?: 'pcs') ?></small></div>
              </div>
            </td>
            <td><?= e($p['barcode'] ?: $p['sku'] ?: '-') ?></td>
            <td><?= e($p['category_name'] ?: 'None') ?></td>
            <td><span class="mp-dot"></span><?= e(($p['outlet_name'] ?: 'Main Outlet').' → '.($p['terminal_name'] ?: 'N/A')) ?><br><small><?= e($p['terminal_location'] ?: '') ?></small></td>
            <td><span class="text-danger fw-semibold"><?= e(rtrim(rtrim((string)$p['stock'], '0'), '.')) ?> <?= e($p['unit'] ?: 'pcs') ?></span></td>
            <td><?= e(rtrim(rtrim((string)($p['low_stock_alert'] ?: 5), '0'), '.')) ?></td>
            <td><span class="badge text-bg-danger">Low Stock</span></td>
          </tr>
        <?php endforeach; ?>
        <?php if(!$rows): ?>
          <tr><td colspan="7" class="text-center text-muted py-5"><i class="bi bi-check2-circle me-1"></i>No low stock product found for this scope.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php html_footer(); ?>
