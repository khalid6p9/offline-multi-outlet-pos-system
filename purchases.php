<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager']);
require_active_subscription();
verify_csrf();
$cid = (int)company_id();
ensure_default_terminal($cid);

$visibleTerminalIds = product_terminal_ids_for_user($user);
if (!$visibleTerminalIds) $visibleTerminalIds = [];
$visibleTerminals = [];
if ($visibleTerminalIds) {
    $in = implode(',', array_fill(0, count($visibleTerminalIds), '?'));
    $stmt = db()->prepare("SELECT t.*,o.name outlet_name FROM terminals t LEFT JOIN outlets o ON o.id=t.outlet_id WHERE t.company_id=? AND t.id IN ($in) AND t.status='active' ORDER BY o.name,t.id ASC");
    $stmt->execute(array_merge([$cid], $visibleTerminalIds));
    $visibleTerminals = $stmt->fetchAll();
}

$selectedTerminalId = (int)($_GET['terminal_id'] ?? ($_POST['terminal_id'] ?? default_product_terminal_id($user)));
if (!$selectedTerminalId || !in_array($selectedTerminalId, $visibleTerminalIds, true)) {
    $selectedTerminalId = (int)($visibleTerminalIds[0] ?? 0);
}
$selectedCategoryId = (int)($_GET['category_id'] ?? ($_POST['category_id'] ?? 0));
$search = trim($_GET['product_search'] ?? '');

$filterFrom = trim($_GET['from'] ?? date('Y-m-01'));
$filterTo = trim($_GET['to'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterFrom)) $filterFrom = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterTo)) $filterTo = date('Y-m-d');
if ($filterFrom > $filterTo) [$filterFrom, $filterTo] = [$filterTo, $filterFrom];
$periodLabel = date('M d, Y', strtotime($filterFrom)) . ' - ' . date('M d, Y', strtotime($filterTo));

if ($_SERVER['REQUEST_METHOD']==='POST') {
    try {
        $productId = (int)($_POST['product_id'] ?? 0);
        $qty = (float)($_POST['qty'] ?? 0);
        $price = (float)($_POST['price'] ?? 0);
        $paid = ($_POST['paid'] ?? '') === '' ? 0 : (float)$_POST['paid'];
        if ($productId <= 0 || $qty <= 0) throw new Exception('Product and quantity required.');
        if ($price < 0 || $paid < 0) throw new Exception('Price and paid amount can not be negative.');

        $stmt = db()->prepare('SELECT p.id,p.terminal_id,p.name,t.outlet_id FROM products p LEFT JOIN terminals t ON t.id=p.terminal_id WHERE p.id=? AND p.company_id=? AND p.status="active" LIMIT 1');
        $stmt->execute([$productId, $cid]);
        $product = $stmt->fetch();
        if (!$product) throw new Exception('Selected product not found.');
        if (!user_can_access_terminal($user, (int)$product['terminal_id'])) throw new Exception('You can not stock-in product from this floor/terminal.');

        db()->beginTransaction();
        $total = $qty * $price;
        $stmt = db()->prepare('INSERT INTO purchases (company_id,outlet_id,supplier_id,invoice_no,total,paid,note) VALUES (?,?,?,?,?,?,?)');
        $stmt->execute([$cid,(int)($product['outlet_id']??0)?:null, ($_POST['supplier_id'] ?? '') ?: null, trim($_POST['invoice_no'] ?? ''), $total, $paid, trim($_POST['note'] ?? '')]);
        $purchaseId = (int)db()->lastInsertId();
        $stmt = db()->prepare('INSERT INTO purchase_items (purchase_id,product_id,qty,price,total) VALUES (?,?,?,?,?)');
        $stmt->execute([$purchaseId,$productId,$qty,$price,$total]);
        $stmt = db()->prepare('UPDATE products SET stock = stock + ?, purchase_price=? WHERE id=? AND company_id=?');
        $stmt->execute([$qty,$price,$productId,$cid]);
        db()->commit();
        flash('success','Stock in saved. Product stock updated: ' . $product['name']);
        redirect('purchase_print.php?id=' . $purchaseId . '&saved=1');
    } catch(Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('error',$e->getMessage());
    }
    redirect('purchases.php?terminal_id=' . (int)$selectedTerminalId . '&category_id=' . (int)$selectedCategoryId . '&from=' . urlencode($filterFrom) . '&to=' . urlencode($filterTo));
}

// Categories for selected terminal only.
$categories = [];
if ($selectedTerminalId) {
    $stmt = db()->prepare('SELECT id,name FROM categories WHERE company_id=? AND terminal_id=? ORDER BY name');
    $stmt->execute([$cid, $selectedTerminalId]);
    $categories = $stmt->fetchAll();
}
if ($selectedCategoryId) {
    $validCat = false;
    foreach ($categories as $cat) if ((int)$cat['id'] === $selectedCategoryId) $validCat = true;
    if (!$validCat) $selectedCategoryId = 0;
}

$productSql = 'SELECT p.id,p.name,p.stock,p.unit,p.barcode,p.sku,p.purchase_price,p.sale_price,c.name category_name,t.name terminal_name,t.location terminal_location FROM products p LEFT JOIN categories c ON c.id=p.category_id LEFT JOIN terminals t ON t.id=p.terminal_id WHERE p.company_id=? AND p.status="active" AND p.terminal_id=?';
$productParams = [$cid, $selectedTerminalId];
if ($selectedCategoryId > 0) { $productSql .= ' AND p.category_id=?'; $productParams[] = $selectedCategoryId; }
$productSql .= ' ORDER BY c.name, p.name';
$stmt = db()->prepare($productSql); $stmt->execute($productParams); $products = $stmt->fetchAll();

$stmt = db()->prepare('SELECT id,name,phone FROM suppliers WHERE company_id=? ORDER BY name'); $stmt->execute([$cid]); $suppliers = $stmt->fetchAll();

$visiblePurchaseWhere = '';
$visiblePurchaseParams = [];
if ($visibleTerminalIds) {
    $visiblePurchaseWhere = ' AND pr.terminal_id IN (' . implode(',', array_fill(0, count($visibleTerminalIds), '?')) . ')';
    $visiblePurchaseParams = $visibleTerminalIds;
} else {
    $visiblePurchaseWhere = ' AND 1=0';
}

$purchaseSql = 'SELECT p.*, o.name outlet_name, s.name supplier, GROUP_CONCAT(DISTINCT pr.name ORDER BY pr.name SEPARATOR ", ") product_name, GROUP_CONCAT(DISTINCT t.name ORDER BY t.name SEPARATOR ", ") terminal_name, GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR ", ") category_name, SUM(pi.qty) qty
    FROM purchases p
    LEFT JOIN outlets o ON o.id=p.outlet_id
    LEFT JOIN suppliers s ON s.id=p.supplier_id
    LEFT JOIN purchase_items pi ON pi.purchase_id=p.id
    LEFT JOIN products pr ON pr.id=pi.product_id
    LEFT JOIN terminals t ON t.id=pr.terminal_id
    LEFT JOIN categories c ON c.id=pr.category_id
    WHERE p.company_id=? AND DATE(p.created_at) BETWEEN ? AND ?' . $visiblePurchaseWhere . '
    GROUP BY p.id
    ORDER BY p.id DESC
    LIMIT 500';
$stmt = db()->prepare($purchaseSql);
$stmt->execute(array_merge([$cid, $filterFrom, $filterTo], $visiblePurchaseParams));
$purchases = $stmt->fetchAll();

$summarySql = 'SELECT COALESCE(SUM(x.total),0) total, COALESCE(SUM(x.paid),0) paid, COUNT(*) records FROM (
    SELECT p.id,p.total,p.paid
    FROM purchases p
    LEFT JOIN purchase_items pi ON pi.purchase_id=p.id
    LEFT JOIN products pr ON pr.id=pi.product_id
    WHERE p.company_id=? AND DATE(p.created_at) BETWEEN ? AND ?' . $visiblePurchaseWhere . '
    GROUP BY p.id
) x';
$stmt = db()->prepare($summarySql); $stmt->execute(array_merge([$cid, $filterFrom, $filterTo], $visiblePurchaseParams));
$periodSummary = $stmt->fetch() ?: ['total'=>0,'paid'=>0,'records'=>0];
$periodTotal = (float)$periodSummary['total'];
$periodPaid = (float)$periodSummary['paid'];
$periodDue = max(0, $periodTotal - $periodPaid);
$periodRecords = (int)$periodSummary['records'];

$todaySql = 'SELECT COALESCE(SUM(x.total),0) FROM (
    SELECT p.id,p.total FROM purchases p
    LEFT JOIN purchase_items pi ON pi.purchase_id=p.id
    LEFT JOIN products pr ON pr.id=pi.product_id
    WHERE p.company_id=? AND DATE(p.created_at)=CURDATE()' . $visiblePurchaseWhere . '
    GROUP BY p.id
) x';
$stmt = db()->prepare($todaySql); $stmt->execute(array_merge([$cid], $visiblePurchaseParams));
$todayStockIn = (float)$stmt->fetchColumn();

html_header('Purchase / Stock In');
?>
<div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
  <div>
    <h2 class="page-title mb-1">Purchase / Stock In</h2>
    <p class="text-muted mb-0">Stock-in entries, supplier purchase history, custom date report and printable purchase invoices.</p>
  </div>
  <a class="btn btn-outline-dark" href="purchase_report_print.php?from=<?= e($filterFrom) ?>&to=<?= e($filterTo) ?>" target="_blank"><i class="bi bi-printer me-1"></i> Print Filtered Report</a>
</div>

<div class="card mb-4">
  <div class="card-body">
    <form method="get" class="row g-3 align-items-end">
      <input type="hidden" name="terminal_id" value="<?= e($selectedTerminalId) ?>">
      <input type="hidden" name="category_id" value="<?= e($selectedCategoryId) ?>">
      <div class="col-md-3">
        <label class="form-label">From Date</label>
        <input class="form-control" type="date" name="from" value="<?= e($filterFrom) ?>">
      </div>
      <div class="col-md-3">
        <label class="form-label">To Date</label>
        <input class="form-control" type="date" name="to" value="<?= e($filterTo) ?>">
      </div>
      <div class="col-md-6 d-flex gap-2 flex-wrap">
        <button class="btn btn-primary"><i class="bi bi-funnel me-1"></i> Apply Filter</button>
        <a class="btn btn-outline-secondary" href="purchases.php">Reset</a>
        <a class="btn btn-outline-dark" href="purchases.php?from=<?= e(date('Y-m-d')) ?>&to=<?= e(date('Y-m-d')) ?>&terminal_id=<?= e($selectedTerminalId) ?>&category_id=<?= e($selectedCategoryId) ?>">Today</a>
        <a class="btn btn-outline-dark" href="purchases.php?from=<?= e(date('Y-m-01')) ?>&to=<?= e(date('Y-m-d')) ?>&terminal_id=<?= e($selectedTerminalId) ?>&category_id=<?= e($selectedCategoryId) ?>">This Month</a>
      </div>
    </form>
  </div>
</div>

<div class="row g-3 mb-4 mp-kpi-row mp-kpi-row-4">
  <div class="col-xl-3 col-md-6"><div class="mp-kpi-card h-100"><div class="mp-kpi-icon bg-success-subtle text-success"><i class="bi bi-box-seam"></i></div><div><div class="mp-kpi-label">Today Stock-In</div><div class="mp-kpi-value"><?= money($todayStockIn) ?></div><div class="text-muted small">Current day</div></div></div></div>
  <div class="col-xl-3 col-md-6"><div class="mp-kpi-card h-100"><div class="mp-kpi-icon bg-primary-subtle text-primary"><i class="bi bi-calendar-range"></i></div><div><div class="mp-kpi-label">Selected Period Stock-In</div><div class="mp-kpi-value"><?= money($periodTotal) ?></div><div class="text-muted small"><?= e($periodLabel) ?></div></div></div></div>
  <div class="col-xl-3 col-md-6"><div class="mp-kpi-card h-100"><div class="mp-kpi-icon bg-warning-subtle text-warning"><i class="bi bi-cash-stack"></i></div><div><div class="mp-kpi-label">Selected Period Paid</div><div class="mp-kpi-value"><?= money($periodPaid) ?></div><div class="text-muted small">Supplier paid amount</div></div></div></div>
  <div class="col-xl-3 col-md-6"><div class="mp-kpi-card h-100"><div class="mp-kpi-icon bg-danger-subtle text-danger"><i class="bi bi-hourglass-split"></i></div><div><div class="mp-kpi-label">Purchase Due</div><div class="mp-kpi-value"><?= money($periodDue) ?></div><div class="text-muted small"><?= $periodRecords ?> stock-in record(s)</div></div></div></div>
</div>

<div class="row g-4">
  <div class="col-lg-5">
    <div class="mp-panel">
      <div class="mp-panel-head">
        <div>
          <h3>Purchase / Stock In</h3>
          <p>Floor/terminal → category → product select করে stock বাড়ান।</p>
        </div>
      </div>

      <form method="get" class="row g-3 mb-3" id="stockFilterForm">
        <input type="hidden" name="from" value="<?= e($filterFrom) ?>">
        <input type="hidden" name="to" value="<?= e($filterTo) ?>">
        <div class="col-md-6">
          <label class="form-label">Floor / Terminal *</label>
          <select class="form-select" name="terminal_id" id="terminalFilter" onchange="document.getElementById('stockFilterForm').submit()" required>
            <?php foreach($visibleTerminals as $t): ?>
              <option value="<?= e($t['id']) ?>" <?= (int)$selectedTerminalId===(int)$t['id']?'selected':'' ?>><?= e(($t['outlet_name']?:'Main Outlet').' → '.$t['name']) ?><?= !empty($t['location'])?' - '.e($t['location']):'' ?></option>
            <?php endforeach; ?>
          </select>
          <small class="text-muted">যে floor/terminal-এর product stock-in করবেন সেটা select করুন।</small>
        </div>
        <div class="col-md-6">
          <label class="form-label">Category</label>
          <select class="form-select" name="category_id" id="categoryFilter" onchange="document.getElementById('stockFilterForm').submit()">
            <option value="0">All categories in selected floor</option>
            <?php foreach($categories as $cat): ?>
              <option value="<?= e($cat['id']) ?>" <?= (int)$selectedCategoryId===(int)$cat['id']?'selected':'' ?>><?= e($cat['name']) ?></option>
            <?php endforeach; ?>
          </select>
          <small class="text-muted">Category select করলে নিচে শুধু ওই category-এর product দেখাবে।</small>
        </div>
      </form>

      <form method="post" class="row g-3" id="purchaseForm"><?= csrf_field() ?>
        <input type="hidden" name="terminal_id" value="<?= e($selectedTerminalId) ?>">
        <input type="hidden" name="category_id" value="<?= e($selectedCategoryId) ?>">
        <div class="col-12">
          <label class="form-label">Product Search</label>
          <div class="input-group">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input class="form-control" id="stockProductSearch" placeholder="Product name, barcode or SKU লিখে খুঁজুন" autocomplete="off">
          </div>
        </div>
        <div class="col-12">
          <label class="form-label">Product *</label>
          <select class="form-select" name="product_id" id="productSelect" required>
            <option value="">Select product from selected floor/category</option>
            <?php foreach($products as $p):
              $label = $p['name'] . ' — Stock: ' . rtrim(rtrim((string)$p['stock'],'0'),'.') . ' ' . ($p['unit'] ?: 'pcs');
              $searchText = strtolower(trim($p['name'].' '.$p['barcode'].' '.$p['sku'].' '.$p['category_name']));
            ?>
              <option value="<?= e($p['id']) ?>" data-search="<?= e($searchText) ?>" data-price="<?= e($p['purchase_price']) ?>"><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if(!$products): ?><small class="text-danger">এই floor/category-তে কোনো active product নেই। আগে Products page থেকে product add করুন।</small><?php endif; ?>
        </div>
        <div class="col-12">
          <label class="form-label">Supplier</label>
          <select class="form-select" name="supplier_id">
            <option value="">No supplier / Supplier not selected</option>
            <?php foreach($suppliers as $s): ?><option value="<?= e($s['id']) ?>"><?= e($s['name']) ?><?= $s['phone'] ? ' - '.e($s['phone']) : '' ?></option><?php endforeach; ?>
          </select>
          <div class="d-flex gap-2 mt-1"><a href="suppliers.php" class="small">Add / manage suppliers</a><span class="text-muted small">Supplier দিলে পরবর্তীতে কোথা থেকে stock কিনেছেন সেটা report/history-তে থাকবে।</span></div>
        </div>
        <div class="col-md-6"><label class="form-label">Qty *</label><input class="form-control" type="number" step="0.01" min="0.01" name="qty" placeholder="Quantity" required></div>
        <div class="col-md-6"><label class="form-label">Purchase Price *</label><input class="form-control" type="number" step="0.01" min="0" name="price" id="purchasePriceInput" placeholder="Unit purchase price" required></div>
        <div class="col-md-6"><label class="form-label">Paid</label><input class="form-control" type="number" step="0.01" min="0" name="paid" placeholder="Paid amount"></div>
        <div class="col-md-6"><label class="form-label">Invoice No</label><input class="form-control" name="invoice_no" placeholder="Supplier invoice no"></div>
        <div class="col-12"><label class="form-label">Note</label><textarea class="form-control" name="note" placeholder="Optional note"></textarea></div>
        <div class="col-12"><button class="btn btn-primary w-100">Save Stock In</button></div>
      </form>
    </div>
    <div class="mp-panel mt-3">
      <div class="mp-panel-head"><div><h3>Supplier কীভাবে ব্যবহার করবেন?</h3><p>Supplier হলো যার কাছ থেকে দোকান product কিনে stock করে।</p></div><span class="mp-icon blue"><i class="bi bi-truck"></i></span></div>
      <ul class="mb-0 small text-muted">
        <li>যেমন: wholesaler, distributor, company representative।</li>
        <li>Supplier select করলে purchase history-তে থাকবে কোন supplier থেকে কত টাকার product এসেছে।</li>
        <li>Paid কম দিলে পরে supplier বাকি হিসাব upgrade করা যাবে।</li>
      </ul>
    </div>
  </div>
  <div class="col-lg-7">
    <div class="mp-panel">
      <div class="mp-panel-head"><div><h3>Recent Purchases</h3><p>Showing stock-in entries for <?= e($periodLabel) ?>.</p></div><div class="d-flex gap-2"><a class="btn btn-outline-dark btn-sm" href="suppliers.php">Suppliers</a><a class="btn btn-primary btn-sm" href="purchase_report_print.php?from=<?= e($filterFrom) ?>&to=<?= e($filterTo) ?>" target="_blank"><i class="bi bi-printer me-1"></i> Print Report</a></div></div>
      <div class="table-responsive"><table class="table mp-table align-middle"><thead><tr><th>Date</th><th>Outlet</th><th>Product</th><th>Floor</th><th>Category</th><th>Supplier</th><th>Qty</th><th>Total</th><th>Paid</th><th>Action</th></tr></thead><tbody>
        <?php foreach($purchases as $r): ?><tr><td><?= e(date('Y-m-d H:i', strtotime($r['created_at']))) ?></td><td><span class="outlet-badge"><i class="bi bi-shop"></i><?= e($r['outlet_name'] ?: 'Main Outlet') ?></span></td><td><b><?= e($r['product_name'] ?? '-') ?></b><br><small><?= e($r['invoice_no']) ?></small></td><td><?= e($r['terminal_name'] ?? '-') ?></td><td><?= e($r['category_name'] ?? '-') ?></td><td><?= e($r['supplier'] ?: '-') ?></td><td><?= e(rtrim(rtrim((string)($r['qty'] ?? 0),'0'),'.')) ?></td><td><?= money($r['total']) ?></td><td><?= money($r['paid']) ?></td><td><a class="btn btn-sm btn-outline-dark" href="purchase_print.php?id=<?= (int)$r['id'] ?>" target="_blank"><i class="bi bi-printer"></i> Print</a></td></tr><?php endforeach; ?>
        <?php if(!$purchases): ?><tr><td colspan="10" class="text-center text-muted py-4">No purchase / stock-in entry for selected date range.</td></tr><?php endif; ?>
      </tbody></table></div>
    </div>
  </div>
</div>
<script>
(function(){
  const search = document.getElementById('stockProductSearch');
  const select = document.getElementById('productSelect');
  const price = document.getElementById('purchasePriceInput');
  if (!search || !select) return;
  const allOptions = Array.from(select.options).map(o => ({value:o.value, text:o.textContent, search:o.dataset.search || '', price:o.dataset.price || '', disabled:o.disabled}));
  function rebuild(q){
    const value = select.value;
    const query = (q || '').trim().toLowerCase();
    select.innerHTML = '';
    const first = document.createElement('option');
    first.value = '';
    first.textContent = 'Select product from selected floor/category';
    select.appendChild(first);
    allOptions.slice(1).forEach(item => {
      if (!query || item.search.includes(query)) {
        const opt = document.createElement('option');
        opt.value = item.value; opt.textContent = item.text; opt.dataset.price = item.price; opt.dataset.search = item.search;
        select.appendChild(opt);
      }
    });
    if (Array.from(select.options).some(o => o.value === value)) select.value = value;
  }
  search.addEventListener('input', () => rebuild(search.value));
  search.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') {
      e.preventDefault();
      const options = Array.from(select.options).filter(o => o.value);
      if (options.length === 1) {
        select.value = options[0].value;
        select.dispatchEvent(new Event('change'));
      } else {
        select.focus();
      }
    }
  });
  select.addEventListener('change', () => {
    const opt = select.options[select.selectedIndex];
    if (opt && opt.dataset.price && !price.value) price.value = parseFloat(opt.dataset.price || '0').toFixed(2);
  });
})();
</script>
<?php html_footer(); ?>
