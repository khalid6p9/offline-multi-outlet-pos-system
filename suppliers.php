<?php
require_once __DIR__ . '/app/bootstrap.php';
require_role(['owner','manager','outlet_manager']);
require_active_subscription();
verify_csrf();
$cid = company_id();
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $stmt = db()->prepare('INSERT INTO suppliers (company_id,name,phone,address) VALUES (?,?,?,?)');
    $stmt->execute([$cid, trim($_POST['name']), trim($_POST['phone'] ?? ''), trim($_POST['address'] ?? '')]);
    flash('success','Supplier added.'); redirect('suppliers.php');
}
$stmt = db()->prepare('SELECT * FROM suppliers WHERE company_id=? ORDER BY id DESC'); $stmt->execute([$cid]); $rows = $stmt->fetchAll();
html_header('Suppliers');
?>
<div class="row g-4"><div class="col-md-4"><div class="card"><div class="card-body"><h4>Add Supplier</h4><form method="post" class="row g-3"><?= csrf_field() ?><div class="col-12"><input class="form-control" name="name" placeholder="Supplier name" required></div><div class="col-12"><input class="form-control" name="phone" placeholder="Phone"></div><div class="col-12"><textarea class="form-control" name="address" placeholder="Address"></textarea></div><div class="col-12"><button class="btn btn-dark w-100">Add</button></div></form></div></div></div><div class="col-md-8"><div class="card"><div class="card-body"><h4>Suppliers</h4><table class="table"><thead><tr><th>Name</th><th>Phone</th><th>Address</th></tr></thead><tbody><?php foreach($rows as $r): ?><tr><td><?= e($r['name']) ?></td><td><?= e($r['phone']) ?></td><td><?= e($r['address']) ?></td></tr><?php endforeach; ?></tbody></table></div></div></div></div>
<?php html_footer(); ?>
