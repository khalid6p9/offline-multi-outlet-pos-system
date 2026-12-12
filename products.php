<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager']);
require_active_subscription();
verify_csrf();
$cid = company_id();
$allowImages = product_images_enabled($cid);
ensure_default_terminal($cid);
$limits = company_limits($cid);
$productCount = company_product_count($cid);
$userTerminal = terminal_for_user($user);
$accessibleTerminalIds = product_terminal_ids_for_user($user);
if (!$accessibleTerminalIds) {
    exit_with_layout('Products', '<div class="card"><div class="card-body"><h4>No terminal found</h4><p>Create a terminal first.</p><a class="btn btn-dark" href="terminals.php">Go to Terminals</a></div></div>');
}
$terminalsStmt = db()->prepare('SELECT t.*,o.name outlet_name FROM terminals t LEFT JOIN outlets o ON o.id=t.outlet_id WHERE t.company_id=? AND t.status="active" ORDER BY o.name,t.id ASC');
$terminalsStmt->execute([$cid]);
$allTerminals = $terminalsStmt->fetchAll();
$visibleTerminals = array_values(array_filter($allTerminals, fn($t) => in_array((int)$t['id'], $accessibleTerminalIds, true)));
$defaultTerminalId = default_product_terminal_id($user);
$selectedTerminalId = (int)($_GET['terminal_id'] ?? $defaultTerminalId);
if (!in_array($selectedTerminalId, $accessibleTerminalIds, true)) $selectedTerminalId = $defaultTerminalId;
$edit = null;
$prefillBarcode = trim($_GET['barcode_scan'] ?? $_GET['barcode'] ?? '');


function generate_product_barcode(int $companyId, int $terminalId): string {
    // Auto-generate a clean numeric barcode for products that do not have a factory barcode.
    // Format: 99 + company + terminal + random/time digits. It is checked for uniqueness inside the same floor/terminal.
    for ($i = 0; $i < 20; $i++) {
        $candidate = '99' . str_pad((string)$companyId, 3, '0', STR_PAD_LEFT)
            . str_pad((string)$terminalId, 3, '0', STR_PAD_LEFT)
            . date('ymdHis') . random_int(100, 999);
        $stmt = db()->prepare('SELECT id FROM products WHERE company_id=? AND terminal_id=? AND barcode=? LIMIT 1');
        $stmt->execute([$companyId, $terminalId, $candidate]);
        if (!$stmt->fetchColumn()) return $candidate;
    }
    // Very rare fallback.
    return '99' . $companyId . $terminalId . time() . random_int(1000, 9999);
}

if ($prefillBarcode) {
    $sql = 'SELECT * FROM products WHERE company_id=? AND status="active" AND terminal_id=? AND (barcode=? OR sku=?) LIMIT 1';
    $stmt = db()->prepare($sql);
    $stmt->execute([$cid, $selectedTerminalId, $prefillBarcode, $prefillBarcode]);
    $found = $stmt->fetch();
    if ($found) {
        $edit = $found;
        flash('success','Product found in selected floor/terminal. You can edit or quick add stock now.');
    } else {
        flash('error','No product found in selected floor/terminal for this code. Add a new product with this barcode/QR code.');
    }
}

if (isset($_GET['edit']) && !$edit) {
    $stmt = db()->prepare('SELECT * FROM products WHERE id=? AND company_id=?');
    $stmt->execute([(int)$_GET['edit'],$cid]);
    $edit = $stmt->fetch();
    if ($edit && !in_array((int)$edit['terminal_id'], $accessibleTerminalIds, true)) {
        $edit = null;
        flash('error', 'You do not have permission to edit this terminal/floor product.');
    }
}

if ($_SERVER['REQUEST_METHOD']==='POST') {
    $action = $_POST['action'] ?? 'save';
    try {
        if ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            $stmt = db()->prepare('SELECT terminal_id FROM products WHERE id=? AND company_id=? LIMIT 1');
            $stmt->execute([$id,$cid]);
            $terminalId = (int)($stmt->fetchColumn() ?: 0);
            if (!in_array($terminalId, $accessibleTerminalIds, true)) throw new Exception('You cannot delete product from another floor/terminal.');
            $stmt = db()->prepare('UPDATE products SET status="inactive" WHERE id=? AND company_id=?');
            $stmt->execute([$id,$cid]);
            flash('success','Product inactive/deleted from sale list.'); redirect('products.php');
        }
        if ($action === 'stock_add') {
            $id = (int)($_POST['id'] ?? 0);
            $qty = (float)($_POST['add_stock_qty'] ?? 0);
            if ($qty <= 0) throw new Exception('Add stock quantity must be greater than zero.');
            $stmt = db()->prepare('SELECT terminal_id FROM products WHERE id=? AND company_id=? AND status="active" LIMIT 1');
            $stmt->execute([$id,$cid]);
            $terminalId = (int)($stmt->fetchColumn() ?: 0);
            if (!in_array($terminalId, $accessibleTerminalIds, true)) throw new Exception('You cannot add stock to another floor/terminal product.');
            $stmt = db()->prepare('UPDATE products SET stock = stock + ? WHERE id=? AND company_id=? AND status="active"');
            $stmt->execute([$qty, $id, $cid]);
            flash('success','Stock added successfully.'); redirect('products.php?edit=' . $id);
        }
        $terminalId = (int)($_POST['terminal_id'] ?? $selectedTerminalId);
        if (!in_array($terminalId, $accessibleTerminalIds, true)) throw new Exception('Please select a valid floor/terminal.');
        $data = [
            'terminal_id' => $terminalId,
            'category_id' => $_POST['category_id'] ?: null,
            'sku' => trim($_POST['sku'] ?? ''),
            'barcode' => trim($_POST['barcode'] ?? ''),
            'name' => trim($_POST['name'] ?? ''),
            'unit' => trim($_POST['unit'] ?? 'pcs'),
            'purchase_price' => (float)($_POST['purchase_price'] ?? 0),
            'sale_price' => (float)($_POST['sale_price'] ?? 0),
            'stock' => (float)($_POST['stock'] ?? 0),
            'low_stock_alert' => (float)($_POST['low_stock_alert'] ?? 5),
        ];
        $imagePath = null;
        if (!empty($_POST['id'])) {
            $stmt = db()->prepare('SELECT terminal_id, image_path FROM products WHERE id=? AND company_id=? LIMIT 1');
            $stmt->execute([(int)$_POST['id'], $cid]);
            $existingProduct = $stmt->fetch();
            $imagePath = $existingProduct['image_path'] ?? null;
        }
        if ($allowImages) {
            if (!empty($_POST['remove_image'])) $imagePath = null;
            $uploadedImage = save_uploaded_product_image('product_image', $cid);
            if ($uploadedImage) $imagePath = $uploadedImage;
        }
        if (!$data['name']) throw new Exception('Product name required.');
        if ($data['barcode'] === '') {
            $data['barcode'] = generate_product_barcode($cid, (int)$data['terminal_id']);
            $autoGeneratedBarcode = true;
        } else {
            $autoGeneratedBarcode = false;
        }
        if (!empty($data['category_id'])) {
            $stmt = db()->prepare('SELECT id FROM categories WHERE id=? AND company_id=? AND terminal_id=? LIMIT 1');
            $stmt->execute([(int)$data['category_id'], $cid, $data['terminal_id']]);
            if (!$stmt->fetchColumn()) throw new Exception('Selected category does not belong to this floor/terminal.');
        }
        if (!empty($data['barcode'])) {
            $sql = 'SELECT id FROM products WHERE company_id=? AND status="active" AND terminal_id=? AND barcode=?';
            $params = [$cid, $data['terminal_id'], $data['barcode']];
            if (!empty($_POST['id'])) { $sql .= ' AND id<>?'; $params[] = (int)$_POST['id']; }
            $stmt = db()->prepare($sql); $stmt->execute($params);
            if ($stmt->fetchColumn()) throw new Exception('This barcode/QR code already exists in this floor/terminal.');
        }
        if (!empty($_POST['id'])) {
            $id = (int)$_POST['id'];
            if (empty($existingProduct)) throw new Exception('Product not found.');
            $oldTerminal = (int)($existingProduct['terminal_id'] ?? 0);
            if (!in_array($oldTerminal, $accessibleTerminalIds, true)) throw new Exception('You cannot edit product from another floor/terminal.');
            $stmt = db()->prepare('UPDATE products SET terminal_id=?, category_id=?, sku=?, barcode=?, image_path=?, name=?, unit=?, purchase_price=?, sale_price=?, stock=?, low_stock_alert=? WHERE id=? AND company_id=?');
            $stmt->execute([$data['terminal_id'],$data['category_id'],$data['sku'],$data['barcode'],$imagePath,$data['name'],$data['unit'],$data['purchase_price'],$data['sale_price'],$data['stock'],$data['low_stock_alert'],$id,$cid]);
            flash('success','Product updated.' . ($autoGeneratedBarcode ? ' Barcode auto-generated: ' . $data['barcode'] : ''));
        } else {
            enforce_product_limit($cid);
            $stmt = db()->prepare('INSERT INTO products (company_id,terminal_id,category_id,sku,barcode,image_path,name,unit,purchase_price,sale_price,stock,low_stock_alert) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
            $stmt->execute([$cid,$data['terminal_id'],$data['category_id'],$data['sku'],$data['barcode'],$imagePath,$data['name'],$data['unit'],$data['purchase_price'],$data['sale_price'],$data['stock'],$data['low_stock_alert']]);
            flash('success','Product added to selected floor/terminal.' . ($autoGeneratedBarcode ? ' Auto barcode: ' . $data['barcode'] : ''));
        }
        redirect('products.php?terminal_id=' . $data['terminal_id']);
    } catch (Throwable $e) { flash('error',$e->getMessage()); redirect('products.php' . (!empty($_POST['id']) ? '?edit='.(int)$_POST['id'] : '?terminal_id=' . (int)($_POST['terminal_id'] ?? $selectedTerminalId))); }
}

$stmt = db()->prepare('SELECT * FROM categories WHERE company_id=? AND terminal_id IN (' . implode(',', array_fill(0, count($accessibleTerminalIds), '?')) . ') ORDER BY terminal_id ASC, name ASC');
$stmt->execute(array_merge([$cid], $accessibleTerminalIds));
$categories = $stmt->fetchAll();
$categoriesByTerminal = [];
foreach ($visibleTerminals as $t) $categoriesByTerminal[(int)$t['id']] = [];
foreach ($categories as $cat) {
    $catTid = (int)$cat['terminal_id'];
    if (isset($categoriesByTerminal[$catTid])) $categoriesByTerminal[$catTid][] = $cat;
}
$q = trim($_GET['q'] ?? '');
$allProductsSql = 'SELECT p.*, c.name category, t.name terminal_name, t.location terminal_location FROM products p LEFT JOIN categories c ON c.id=p.category_id LEFT JOIN terminals t ON t.id=p.terminal_id WHERE p.company_id=? AND p.status="active"';
$params = [$cid];
if ($accessibleTerminalIds) {
    $ph = implode(',', array_fill(0, count($accessibleTerminalIds), '?'));
    $allProductsSql .= " AND p.terminal_id IN ($ph)";
    $params = array_merge($params, $accessibleTerminalIds);
}
if ($q) { $allProductsSql .= ' AND (p.name LIKE ? OR p.barcode LIKE ? OR p.sku LIKE ?)'; $params[]="%$q%"; $params[]="%$q%"; $params[]="%$q%"; }
$allProductsSql .= ' ORDER BY t.id ASC, p.id DESC LIMIT 2000';
$stmt = db()->prepare($allProductsSql); $stmt->execute($params); $products = $stmt->fetchAll();
$productsByTerminal = [];
foreach ($visibleTerminals as $t) $productsByTerminal[(int)$t['id']] = [];
foreach ($products as $p) { $productsByTerminal[(int)$p['terminal_id']][] = $p; }
html_header('Products');
?>
<div class="row g-4">
  <div class="col-12">
    <div class="card"><div class="card-body">
      <div class="row g-3 align-items-end">
        <div class="col-lg-4"><h4 class="mb-1">Floor-wise Inventory</h4><small class="text-muted">প্রতিটা terminal/floor-এর inventory আলাদা। POS-এ staff শুধু নিজের floor-এর product দেখবে।</small></div>
        <div class="col-lg-5"><form method="get" id="scanForm" class="row g-2"><div class="col-md-5"><label class="form-label">Floor/Terminal</label><select class="form-select" name="terminal_id"><?php foreach($visibleTerminals as $t): ?><option value="<?= e($t['id']) ?>" <?= (int)$selectedTerminalId===(int)$t['id']?'selected':'' ?>><?= e(($t['outlet_name'] ? $t['outlet_name'].' → ' : '').$t['name']) ?></option><?php endforeach; ?></select></div><div class="col-md-7"><label class="form-label">Scan barcode/QR/SKU</label><input class="form-control" id="barcodeScanInput" name="barcode_scan" value="<?= e($prefillBarcode) ?>" placeholder="Scan or type code then Enter" autocomplete="off"></div></form></div>
        <div class="col-lg-3"><div class="limit-box"><b>Package:</b> <?= e($limits['plan_name']) ?><br><small>Products: <?= e($productCount) ?>/<?= e($limits['product_limit']) ?> · Terminals: <?= e(company_terminal_count($cid)) ?>/<?= e($limits['terminal_limit']) ?></small></div></div>
      </div>
    </div></div>
  </div>

  <div class="col-lg-4"><div class="card"><div class="card-body">
    <h4><?= $edit?'Edit Product':'Add Product' ?></h4>
    <?php if($edit): ?>
      <div class="alert alert-light border small">Selected product: <b><?= e($edit['name']) ?></b>. Quick stock add করতে নিচের box use করুন।</div>
      <form method="post" class="row g-2 mb-3"><?= csrf_field() ?><input type="hidden" name="action" value="stock_add"><input type="hidden" name="id" value="<?= e($edit['id']) ?>"><div class="col-7"><input class="form-control" type="number" step="0.01" name="add_stock_qty" placeholder="Qty to add"></div><div class="col-5"><button class="btn btn-success w-100">Add Stock</button></div></form>
    <?php endif; ?>
    <form method="post" class="row g-3" enctype="multipart/form-data"><?= csrf_field() ?><input type="hidden" name="id" value="<?= e($edit['id'] ?? '') ?>">
      <div class="col-12"><label class="form-label">Floor / Terminal *</label><select class="form-select" id="productTerminalSelect" name="terminal_id" required><?php foreach($visibleTerminals as $t): ?><option value="<?= e($t['id']) ?>" <?= (int)($edit['terminal_id'] ?? $selectedTerminalId)===(int)$t['id']?'selected':'' ?>><?= e(($t['outlet_name'] ? $t['outlet_name'].' → ' : '').$t['name']) ?><?= $t['location'] ? ' - '.e($t['location']) : '' ?></option><?php endforeach; ?></select><small class="text-muted">এই product শুধু selected floor/terminal-এর POS-এ show হবে। Category list-ও floor অনুযায়ী change হবে।</small></div>
      <div class="col-12"><label class="form-label">Name *</label><input class="form-control" name="name" value="<?= e($edit['name'] ?? '') ?>" required></div>
      <?php if($allowImages): ?>
      <div class="col-12">
        <label class="form-label">Product Picture</label>
        <?php if(!empty($edit['image_path']) && product_image_url($edit['image_path'])): ?>
          <div class="d-flex align-items-center gap-3 mb-2"><img class="product-thumb-lg" src="<?= e(product_image_url($edit['image_path'])) ?>" alt="Product image"><div class="form-check"><input class="form-check-input" type="checkbox" name="remove_image" value="1" id="removeImage"><label class="form-check-label" for="removeImage">Remove current image</label></div></div>
        <?php endif; ?>
        <input class="form-control" type="file" name="product_image" accept="image/png,image/jpeg,image/webp,image/gif">
        <small class="text-muted">JPG, PNG, WEBP, GIF allowed. Max 3MB.</small>
      </div>
      <?php else: ?>
      <div class="col-12"><div class="alert alert-light border small mb-0"><i class="bi bi-image"></i> Product picture upload is disabled by Super Admin for this shop.</div></div>
      <?php endif; ?>
      <div class="col-md-6"><label class="form-label">SKU</label><input class="form-control" name="sku" value="<?= e($edit['sku'] ?? '') ?>" placeholder="Optional SKU"></div>
      <div class="col-md-6"><label class="form-label">Category</label><select class="form-select" id="productCategorySelect" name="category_id"><option value="">None</option></select><small class="text-muted">Selected floor-এর category শুধু এখানে show হবে।</small></div>
      <div class="col-md-6"><label class="form-label">Unit</label><input class="form-control" name="unit" value="<?= e($edit['unit'] ?? 'pcs') ?>"></div>
      <div class="col-md-6"><label class="form-label">Purchase Price</label><input class="form-control" type="number" step="0.01" name="purchase_price" value="<?= isset($edit['purchase_price']) && (float)$edit['purchase_price'] != 0 ? e($edit['purchase_price']) : '' ?>" placeholder="Purchase price"></div>
      <div class="col-md-6"><label class="form-label">Sale Price</label><input class="form-control" type="number" step="0.01" name="sale_price" value="<?= isset($edit['sale_price']) && (float)$edit['sale_price'] != 0 ? e($edit['sale_price']) : '' ?>" placeholder="Sale price"></div>
      <div class="col-md-6"><label class="form-label">Current Stock</label><input class="form-control" type="number" step="0.01" name="stock" value="<?= isset($edit['stock']) && (float)$edit['stock'] != 0 ? e($edit['stock']) : '' ?>" placeholder="Stock quantity"></div>
      <div class="col-md-6"><label class="form-label">Low Stock Alert</label><input class="form-control" type="number" step="0.01" name="low_stock_alert" value="<?= isset($edit['low_stock_alert']) && (float)$edit['low_stock_alert'] != 0 ? e($edit['low_stock_alert']) : '' ?>" placeholder="5"></div>
      <div class="col-12"><label class="form-label">Barcode / QR Code</label><input class="form-control" id="productBarcodeInput" name="barcode" value="<?= e($edit['barcode'] ?? $prefillBarcode) ?>" placeholder="Barcode না থাকলে খালি রাখুন, auto-generate হবে" autocomplete="off"><small class="text-muted">Barcode/QR না থাকলে এই box খালি রাখুন। Save দিলে system auto barcode তৈরি করবে।</small></div>
      <div class="col-12"><button class="btn btn-dark w-100">Save Product</button><?php if($edit): ?><a href="products.php" class="btn btn-link w-100">Cancel edit</a><?php endif; ?></div>
    </form>
  </div></div></div>

  <div class="col-lg-8"><div class="card"><div class="card-body">
    <div class="d-flex justify-content-between flex-wrap gap-2 mb-3"><div><h4 class="mb-0">Products by Floor/Terminal</h4><small class="text-muted">Box-এ click করলে ওই floor-এর product খুলবে। প্রতিটা box-এর ভিতরে আলাদা search আছে।</small></div><form><input class="form-control" name="q" value="<?= e($q) ?>" placeholder="Global search all visible products"></form></div>
    <div class="accordion" id="terminalProductAccordion">
      <?php foreach($visibleTerminals as $idx => $t): $tid=(int)$t['id']; $rows=$productsByTerminal[$tid] ?? []; ?>
      <div class="accordion-item mb-2 border rounded overflow-hidden">
        <h2 class="accordion-header"><button class="accordion-button <?= $idx===0?'':'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#terminalProducts<?= e($tid) ?>"><b><?= e(($t['outlet_name'] ? $t['outlet_name'].' → ' : '').$t['name']) ?></b><span class="badge text-bg-dark ms-2"><?= count($rows) ?> products</span><?= $t['location'] ? '<small class="ms-2 text-muted">'.e($t['location']).'</small>' : '' ?></button></h2>
        <div id="terminalProducts<?= e($tid) ?>" class="accordion-collapse collapse <?= $idx===0?'show':'' ?>" data-bs-parent="#terminalProductAccordion"><div class="accordion-body">
          <input class="form-control mb-3 terminal-product-search" data-terminal="<?= e($tid) ?>" placeholder="Search only <?= e(($t['outlet_name'] ? $t['outlet_name'].' → ' : '').$t['name']) ?> products by name/barcode/SKU">
          <div class="table-responsive"><table class="table table-hover align-middle"><thead><tr><th>Name</th><th>Barcode/QR</th><th>Category</th><th>Price</th><th>Stock</th><th></th></tr></thead><tbody id="tbody-terminal-<?= e($tid) ?>"><?php foreach($rows as $p): ?><tr class="terminal-product-row" data-terminal="<?= e($tid) ?>" data-search="<?= e(strtolower(($p['name'] ?? '').' '.($p['barcode'] ?? '').' '.($p['sku'] ?? '').' '.($p['category'] ?? ''))) ?>"><td><div class="d-flex align-items-center gap-2"><?php if(product_image_url($p['image_path'] ?? null)): ?><img class="product-thumb" src="<?= e(product_image_url($p['image_path'])) ?>" alt=""><?php else: ?><span class="product-thumb product-thumb-empty"><i class="bi bi-box-seam"></i></span><?php endif; ?><div><b><?= e($p['name']) ?></b><br><small><?= e($p['sku']) ?></small></div></div></td><td><?= e($p['barcode']) ?></td><td><?= e($p['category']) ?></td><td><?= money($p['sale_price']) ?></td><td><span class="<?= product_is_low_stock($p) ? 'text-danger fw-bold':'' ?>"><?= e($p['stock'].' '.$p['unit']) ?></span></td><td class="text-end"><a class="btn btn-sm btn-outline-success" href="products.php?terminal_id=<?= e($tid) ?>&barcode_scan=<?= e(urlencode($p['barcode'] ?: $p['sku'])) ?>">Scan/Edit</a> <a class="btn btn-sm btn-outline-dark" href="products.php?edit=<?= e($p['id']) ?>">Edit</a><form method="post" class="d-inline" onsubmit="return confirm('Mark inactive?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($p['id']) ?>"><button class="btn btn-sm btn-outline-danger">Delete</button></form></td></tr><?php endforeach; ?><?php if(!$rows): ?><tr><td colspan="6" class="text-muted text-center">No products in this floor/terminal yet.</td></tr><?php endif; ?></tbody></table></div>
        </div></div>
      </div>
      <?php endforeach; ?>
    </div>
  </div></div></div>
</div>
<script>
const categoriesByTerminal = <?= json_encode($categoriesByTerminal, JSON_UNESCAPED_UNICODE) ?>;
const selectedCategoryId = <?= json_encode((string)($edit['category_id'] ?? '')) ?>;
const terminalSelect = document.getElementById('productTerminalSelect');
const categorySelect = document.getElementById('productCategorySelect');
function refreshProductCategories(){
  if(!terminalSelect || !categorySelect) return;
  const tid = terminalSelect.value;
  const cats = categoriesByTerminal[tid] || [];
  const current = categorySelect.value || selectedCategoryId;
  categorySelect.innerHTML = '<option value="">None</option>';
  cats.forEach(cat => {
    const opt = document.createElement('option');
    opt.value = cat.id;
    opt.textContent = cat.name;
    if(String(cat.id) === String(current)) opt.selected = true;
    categorySelect.appendChild(opt);
  });
}
terminalSelect?.addEventListener('change', () => { refreshProductCategories(); categorySelect.value = ''; });
refreshProductCategories();

document.querySelectorAll('.terminal-product-search').forEach(input => {
  input.addEventListener('input', () => {
    const tid = input.dataset.terminal;
    const q = input.value.toLowerCase().trim();
    document.querySelectorAll('.terminal-product-row[data-terminal="'+tid+'"]').forEach(row => {
      row.style.display = row.dataset.search.includes(q) ? '' : 'none';
    });
  });
});
document.getElementById('barcodeScanInput')?.addEventListener('keydown', e => { if(e.key === 'Enter'){ e.target.form.submit(); } });
document.getElementById('productBarcodeInput')?.addEventListener('keydown', e => { if(e.key === 'Enter'){ e.preventDefault(); e.target.form.requestSubmit(); } });
</script>
<?php html_footer(); ?>
