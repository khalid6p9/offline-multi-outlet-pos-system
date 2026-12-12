<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager']);
require_active_subscription();
verify_csrf();
$cid = company_id();
ensure_default_terminal($cid);
$accessibleTerminalIds = product_terminal_ids_for_user($user);
if (!$accessibleTerminalIds) {
    exit_with_layout('Categories', '<div class="card"><div class="card-body"><h4>No terminal found</h4><p>Create a terminal first.</p><a class="btn btn-dark" href="terminals.php">Go to Terminals</a></div></div>');
}
$terminalsStmt = db()->prepare('SELECT t.*,o.name outlet_name FROM terminals t LEFT JOIN outlets o ON o.id=t.outlet_id WHERE t.company_id=? AND t.status="active" ORDER BY o.name,t.id ASC');
$terminalsStmt->execute([$cid]);
$allTerminals = $terminalsStmt->fetchAll();
$visibleTerminals = array_values(array_filter($allTerminals, fn($t) => in_array((int)$t['id'], $accessibleTerminalIds, true)));
$defaultTerminalId = default_product_terminal_id($user);
$selectedTerminalId = (int)($_GET['terminal_id'] ?? $defaultTerminalId);
if (!in_array($selectedTerminalId, $accessibleTerminalIds, true)) $selectedTerminalId = $defaultTerminalId;

$edit = null;
if (isset($_GET['edit'])) {
    $stmt = db()->prepare('SELECT * FROM categories WHERE id=? AND company_id=?');
    $stmt->execute([(int)$_GET['edit'], $cid]);
    $edit = $stmt->fetch();
    if ($edit && !in_array((int)$edit['terminal_id'], $accessibleTerminalIds, true)) {
        $edit = null;
        flash('error', 'You do not have permission to edit this floor/terminal category.');
    }
    if ($edit) $selectedTerminalId = (int)$edit['terminal_id'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'save';
    try {
        if ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('Invalid category.');
            $stmt = db()->prepare('SELECT terminal_id FROM categories WHERE id=? AND company_id=? LIMIT 1');
            $stmt->execute([$id, $cid]);
            $terminalId = (int)($stmt->fetchColumn() ?: 0);
            if (!in_array($terminalId, $accessibleTerminalIds, true)) throw new Exception('You cannot delete category from another floor/terminal.');
            $stmt = db()->prepare('UPDATE products SET category_id=NULL WHERE category_id=? AND company_id=?');
            $stmt->execute([$id, $cid]);
            $stmt = db()->prepare('DELETE FROM categories WHERE id=? AND company_id=?');
            $stmt->execute([$id, $cid]);
            flash('success', 'Category deleted. Related products will show category as empty.');
            redirect('categories.php?terminal_id=' . $terminalId);
        }
        $terminalId = (int)($_POST['terminal_id'] ?? $selectedTerminalId);
        if (!in_array($terminalId, $accessibleTerminalIds, true)) throw new Exception('Please select a valid floor/terminal.');
        $name = trim($_POST['name'] ?? '');
        if (!$name) throw new Exception('Category name required.');

        $sql = 'SELECT id FROM categories WHERE company_id=? AND terminal_id=? AND name=?';
        $params = [$cid, $terminalId, $name];
        if (!empty($_POST['id'])) { $sql .= ' AND id<>?'; $params[] = (int)$_POST['id']; }
        $stmt = db()->prepare($sql); $stmt->execute($params);
        if ($stmt->fetchColumn()) throw new Exception('This category already exists in selected floor/terminal.');

        if (!empty($_POST['id'])) {
            $id = (int)$_POST['id'];
            $stmt = db()->prepare('SELECT terminal_id FROM categories WHERE id=? AND company_id=? LIMIT 1');
            $stmt->execute([$id, $cid]);
            $oldTerminalId = (int)($stmt->fetchColumn() ?: 0);
            if (!in_array($oldTerminalId, $accessibleTerminalIds, true)) throw new Exception('You cannot edit category from another floor/terminal.');
            $stmt = db()->prepare('UPDATE categories SET terminal_id=?, name=? WHERE id=? AND company_id=?');
            $stmt->execute([$terminalId, $name, $id, $cid]);
            // If moved to another terminal, detach products from old terminal that no longer match this category terminal.
            $stmt = db()->prepare('UPDATE products SET category_id=NULL WHERE category_id=? AND company_id=? AND terminal_id<>?');
            $stmt->execute([$id, $cid, $terminalId]);
            flash('success', 'Category updated.');
        } else {
            $stmt = db()->prepare('INSERT INTO categories (company_id,terminal_id,name) VALUES (?,?,?)');
            $stmt->execute([$cid, $terminalId, $name]);
            flash('success', 'Category added to selected floor/terminal.');
        }
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('categories.php?terminal_id=' . (int)($_POST['terminal_id'] ?? $selectedTerminalId));
}

$stmt = db()->prepare('SELECT c.*, t.name terminal_name, t.location terminal_location, (SELECT COUNT(*) FROM products p WHERE p.category_id=c.id AND p.status="active") product_count FROM categories c LEFT JOIN terminals t ON t.id=c.terminal_id WHERE c.company_id=? ORDER BY t.id ASC, c.name ASC');
$stmt->execute([$cid]);
$rows = $stmt->fetchAll();
$rowsByTerminal = [];
foreach ($visibleTerminals as $t) $rowsByTerminal[(int)$t['id']] = [];
foreach ($rows as $r) {
    $tid = (int)($r['terminal_id'] ?: 0);
    if (isset($rowsByTerminal[$tid])) $rowsByTerminal[$tid][] = $r;
}
html_header('Categories');
?>
<div class="page-title d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
  <div><h3 class="mb-1">Categories</h3><div class="text-muted">প্রতিটা floor/terminal-এর category আলাদা রাখুন। Product add করার সময় selected floor-এর category-ই show হবে।</div></div>
  <a href="products.php" class="btn btn-outline-dark">Manage Products</a>
</div>
<div class="row g-4">
  <div class="col-lg-4">
    <div class="card"><div class="card-body">
      <h4><?= $edit ? 'Edit Category' : 'Add Category' ?></h4>
      <form method="post" class="row g-3">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= e($edit['id'] ?? '') ?>">
        <div class="col-12">
          <label class="form-label">Floor / Terminal *</label>
          <select class="form-select" name="terminal_id" required>
            <?php foreach($visibleTerminals as $t): ?>
              <option value="<?= e($t['id']) ?>" <?= (int)($edit['terminal_id'] ?? $selectedTerminalId)===(int)$t['id']?'selected':'' ?>><?= e(($t['outlet_name'] ? $t['outlet_name'].' → ' : '').$t['name']) ?><?= $t['location'] ? ' - '.e($t['location']) : '' ?></option>
            <?php endforeach; ?>
          </select>
          <small class="text-muted">যেই floor select করবেন, এই category শুধু ওই floor-এর product-এর জন্য থাকবে।</small>
        </div>
        <div class="col-12"><label class="form-label">Category Name</label><input class="form-control" name="name" value="<?= e($edit['name'] ?? '') ?>" placeholder="Example: Grocery" required></div>
        <div class="col-12"><button class="btn btn-dark w-100"><?= $edit ? 'Update Category' : 'Save Category' ?></button><?php if($edit): ?><a href="categories.php?terminal_id=<?= e($selectedTerminalId) ?>" class="btn btn-link w-100">Cancel edit</a><?php endif; ?></div>
      </form>
    </div></div>
  </div>
  <div class="col-lg-8">
    <div class="card"><div class="card-body">
      <div class="d-flex justify-content-between align-items-center mb-3"><h4 class="mb-0">Categories by Floor/Terminal</h4><span class="badge text-bg-secondary"><?= count($rows) ?> Categories</span></div>
      <div class="accordion" id="categoryTerminalAccordion">
        <?php foreach($visibleTerminals as $idx => $t): $tid=(int)$t['id']; $terminalRows=$rowsByTerminal[$tid] ?? []; ?>
        <div class="accordion-item mb-2 border rounded overflow-hidden">
          <h2 class="accordion-header"><button class="accordion-button <?= $tid===$selectedTerminalId?'':'collapsed' ?>" type="button" data-bs-toggle="collapse" data-bs-target="#catTerminal<?= e($tid) ?>"><b><?= e(($t['outlet_name'] ? $t['outlet_name'].' → ' : '').$t['name']) ?></b><span class="badge text-bg-dark ms-2"><?= count($terminalRows) ?> categories</span><?= $t['location'] ? '<small class="ms-2 text-muted">'.e($t['location']).'</small>' : '' ?></button></h2>
          <div id="catTerminal<?= e($tid) ?>" class="accordion-collapse collapse <?= $tid===$selectedTerminalId?'show':'' ?>" data-bs-parent="#categoryTerminalAccordion"><div class="accordion-body">
            <input class="form-control mb-3 category-search" data-terminal="<?= e($tid) ?>" placeholder="Search only <?= e(($t['outlet_name'] ? $t['outlet_name'].' → ' : '').$t['name']) ?> categories">
            <div class="table-responsive"><table class="table table-hover align-middle">
              <thead><tr><th>Name</th><th>Products</th><th class="text-end">Action</th></tr></thead>
              <tbody>
              <?php foreach($terminalRows as $r): ?>
                <tr class="category-row" data-terminal="<?= e($tid) ?>" data-search="<?= e(strtolower($r['name'])) ?>">
                  <td><b><?= e($r['name']) ?></b><br><small class="text-muted">ID: <?= e($r['id']) ?></small></td>
                  <td><?= e($r['product_count']) ?></td>
                  <td class="text-end">
                    <a class="btn btn-sm btn-outline-dark" href="categories.php?edit=<?= e($r['id']) ?>">Edit</a>
                    <form method="post" class="d-inline" onsubmit="return confirm('Delete this category? Products will not be deleted.')">
                      <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= e($r['id']) ?>"><input type="hidden" name="terminal_id" value="<?= e($tid) ?>">
                      <button class="btn btn-sm btn-outline-danger">Delete</button>
                    </form>
                  </td>
                </tr>
              <?php endforeach; ?>
              <?php if(!$terminalRows): ?><tr><td colspan="3" class="text-center text-muted py-4">No category added for this floor/terminal.</td></tr><?php endif; ?>
              </tbody>
            </table></div>
          </div></div>
        </div>
        <?php endforeach; ?>
      </div>
    </div></div>
  </div>
</div>
<script>
document.querySelectorAll('.category-search').forEach(input => {
  input.addEventListener('input', () => {
    const tid = input.dataset.terminal;
    const q = input.value.toLowerCase().trim();
    document.querySelectorAll('.category-row[data-terminal="'+tid+'"]').forEach(row => {
      row.style.display = row.dataset.search.includes(q) ? '' : 'none';
    });
  });
});
</script>
<?php html_footer(); ?>
