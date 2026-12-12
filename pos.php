<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager','cashier']);
require_active_subscription();
$cid = company_id();
maybe_reset_points($cid);
$settings = company_settings($cid);
$limits = company_limits($cid);
ensure_default_terminal($cid);
$terminals = active_terminals($cid, null, $user);
$userTerminal = terminal_for_user($user);
$defaultTerminalId = $userTerminal ? (int)$userTerminal['id'] : (int)($terminals[0]['id'] ?? 0);

// Floor-wise inventory: assigned staff sees only assigned terminal products. Owner/manager without assignment can select terminal on POS.
$visibleTerminalIds = user_accessible_terminal_ids($user);
$productSql = 'SELECT p.*, c.name category, t.name terminal_name, o.name outlet_name FROM products p LEFT JOIN categories c ON c.id=p.category_id LEFT JOIN terminals t ON t.id=p.terminal_id LEFT JOIN outlets o ON o.id=t.outlet_id WHERE p.company_id=? AND p.status="active" AND p.stock > 0';
$productParams = [$cid];
if ($visibleTerminalIds) {
    $productSql .= ' AND p.terminal_id IN (' . implode(',', array_fill(0,count($visibleTerminalIds),'?')) . ')';
    $productParams = array_merge($productParams,$visibleTerminalIds);
} else { $productSql .= ' AND 1=0'; }
$productSql .= ' ORDER BY o.name,t.name,p.name LIMIT 3000';
$stmt = db()->prepare($productSql);
$stmt->execute($productParams);
$products = $stmt->fetchAll();
foreach ($products as &$__p) { $__p['image_url'] = product_image_url($__p['image_path'] ?? null); } unset($__p);
$stmt = db()->prepare('SELECT id,name,phone,address,points_balance FROM customers WHERE company_id=? AND status="active" ORDER BY name LIMIT 5000');
$stmt->execute([$cid]);
$customers = $stmt->fetchAll();
$pointEnabled = company_points_enabled((int)$cid);
$pointsPerAmount = max(1, (float)($settings['points_per_amount'] ?? 100));
html_header('POS Sell');
?>
<form method="post" action="sale_save.php" id="posForm">
<?= csrf_field() ?>
<input type="hidden" name="items_json" id="items_json">
<input type="hidden" name="customer_id" id="customer_id" value="">
<input type="hidden" name="terminal_id" id="terminal_id" value="<?= e($defaultTerminalId) ?>">
<input type="hidden" name="points_redeemed" id="points_redeemed" value="0">
<input type="hidden" name="points_discount" id="points_discount" value="0">
<div class="row g-3">
  <div class="col-lg-7">
    <div class="card"><div class="card-body">
      <div class="d-flex justify-content-between gap-2 flex-wrap mb-3">
        <div><h4 class="mb-0">POS Billing</h4><small class="text-muted">Floor-wise inventory active. Staff শুধু নিজের terminal/floor product search করতে পারবে।</small><div id="activeTerminalLabel" class="small text-primary fw-semibold mt-1"></div></div>
        <input id="productSearch" class="form-control search-input" style="max-width:380px" placeholder="Search product / scan barcode/QR" autofocus autocomplete="off">
      </div>
      <div class="row g-2" id="productList" style="max-height:590px;overflow:auto"></div>
    </div></div>
  </div>
  <div class="col-lg-5">
    <div class="card pos-cart-card"><div class="card-body">
      <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap mb-2"><div><h4 class="mb-0">Cart</h4><small class="text-muted">Sale terminal-wise save হবে।</small></div></div>
      <?php if($userTerminal): ?>
        <div class="terminal-current mb-3"><b>Current Terminal:</b> <?= e(($userTerminal['outlet_name'] ? $userTerminal['outlet_name'].' → ' : '').$userTerminal['name']) ?> <?= $userTerminal['location'] ? '<small>(' . e($userTerminal['location']) . ')</small>' : '' ?></div>
      <?php else: ?>
        <div class="mb-3"><label class="form-label">Selling Terminal / Floor</label><select class="form-select" id="terminalSelect"><?php foreach($terminals as $t): ?><option value="<?= e($t['id']) ?>" <?= (int)$defaultTerminalId===(int)$t['id']?'selected':'' ?>><?= e(($t['outlet_name'] ? $t['outlet_name'].' → ' : '').$t['name']) ?><?= $t['location'] ? ' - '.e($t['location']) : '' ?></option><?php endforeach; ?></select><small class="text-muted">Owner/All-manager চাইলে যেই floor/counter থেকে sell হচ্ছে সেটা select করবে। Cashier হলে fixed terminal থাকবে।</small></div>
      <?php endif; ?>
      <div class="table-responsive cart-table"><table class="table align-middle"><thead><tr><th>Item</th><th width="90">Qty</th><th>Price</th><th>Total</th><th></th></tr></thead><tbody id="cartBody"><tr><td colspan="5" class="text-muted text-center">No item added</td></tr></tbody></table></div>
      <div class="row g-2">
        <div class="col-12"><label class="form-label">Customer Search</label>
          <div class="customer-search-wrap position-relative">
            <input class="form-control" id="customerSearch" placeholder="Walk-in Customer / phone number search" autocomplete="off">
            <div id="customerResults" class="customer-results shadow-sm"></div>
          </div>
          <div id="selectedCustomer" class="selected-customer mt-2 text-muted small">No customer selected. Walk-in sale.</div>
        </div>
        <?php if($pointEnabled): ?>
        <div class="col-12" id="pointRedeemBox" style="display:none">
          <div class="p-3 rounded-4 border bg-light-subtle">
            <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">
              <div>
                <label class="form-label mb-1">Use Customer Points</label>
                <div class="small text-muted">Minimum 100 points required. 1 point = <?= e(current_currency()) ?>1 discount.</div>
                <div class="small" id="pointRedeemHelp"></div>
              </div>
              <button class="btn btn-sm btn-outline-secondary" type="button" onclick="useMaxPoints()">Use Max</button>
            </div>
            <div class="row g-2 mt-1 align-items-end">
              <div class="col-md-6"><input class="form-control" id="redeemPointsInput" type="number" step="1" min="0" placeholder="Points to use"></div>
              <div class="col-md-6"><input class="form-control fw-bold text-success" id="redeemDiscountPreview" readonly placeholder="Point discount"></div>
            </div>
          </div>
        </div>
        <?php endif; ?>
        <div class="col-md-6"><label class="form-label">Payment Method</label><select class="form-select" name="payment_method"><option value="cash">Cash</option><option value="bKash">bKash</option><option value="Nagad">Nagad</option><option value="card">Card</option><option value="due">Due</option></select></div>
        <div class="col-md-6"><label class="form-label">Subtotal</label><input class="form-control" id="subtotal" readonly placeholder="0.00"></div>
        <div class="col-md-4"><label class="form-label">Discount</label><input class="form-control" id="discount" name="discount" type="number" step="0.01" placeholder="0"></div>
        <?php if($pointEnabled): ?><div class="col-md-4"><label class="form-label">Point Discount</label><input class="form-control fw-bold text-success" id="pointDiscount" readonly placeholder="0.00"></div><?php endif; ?>
        <div class="col-md-4"><label class="form-label">Paid</label><input class="form-control" id="paid" name="paid" type="number" step="0.01" placeholder="Paid amount"></div>
        <div class="col-md-4"><label class="form-label">Due</label><input class="form-control fw-bold" id="due" readonly placeholder="0.00"></div>
        <div class="col-md-4"><label class="form-label">Grand Total</label><input class="form-control fw-bold" id="grandTotal" readonly placeholder="0.00"></div>
        <div class="col-md-4"><label class="form-label">Change / Back</label><input class="form-control fw-bold text-success" id="changeAmount" readonly placeholder="0.00"></div>
        <?php if($pointEnabled): ?><div class="col-md-4"><label class="form-label">Point Earn</label><input class="form-control fw-bold" id="pointsPreview" readonly placeholder="0 pts"></div><?php endif; ?>
        <div class="col-12"><label class="form-label">Note</label><textarea class="form-control" name="note" rows="2"></textarea></div>
        <div class="col-12"><button class="btn btn-dark btn-lg w-100" id="submitBtn" type="submit">Save & Print Invoice</button></div>
      </div>
    </div></div>
  </div>
</div>
</form>
<script>
const PRODUCTS = <?= json_encode($products, JSON_UNESCAPED_UNICODE) ?>;
const CUSTOMERS = <?= json_encode($customers, JSON_UNESCAPED_UNICODE) ?>;
const TERMINALS = <?= json_encode($terminals, JSON_UNESCAPED_UNICODE) ?>;
const POINT_ENABLED = <?= $pointEnabled ? 'true' : 'false' ?>;
const POINTS_PER_AMOUNT = <?= json_encode($pointsPerAmount) ?>;
const MIN_REDEEM_POINTS = 100;
const POINT_VALUE = 1;
const terminalSelect = document.getElementById('terminalSelect');
if(terminalSelect){ terminalSelect.addEventListener('change', e => { document.getElementById('terminal_id').value = e.target.value; cart = []; renderCart(); renderProducts(currentTerminalProducts()); updateActiveTerminalLabel(); }); }
let cart = [];
let selectedCustomer = null;
const money = n => '<?= e(current_currency()) ?>' + Number(n || 0).toFixed(2);
function escapeHtml(s){ return String(s||'').replace(/[&<>'"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c])); }
function currentTerminalProducts(){
  const tid = Number(document.getElementById('terminal_id').value || 0);
  return PRODUCTS.filter(p => Number(p.terminal_id || 0) === tid);
}
function updateActiveTerminalLabel(){
  const tid = Number(document.getElementById('terminal_id').value || 0);
  const t = TERMINALS.find(x => Number(x.id||0)===tid);
  const terminalName = t ? (t.name || 'Selected terminal') : 'Selected terminal';
  const el = document.getElementById('activeTerminalLabel'); if(el) el.textContent = 'Showing products from: ' + terminalName;
}
function renderProducts(list=null){
  if(list === null) list = currentTerminalProducts();
  const box = document.getElementById('productList');
  box.innerHTML = '';
  if(!list.length){ box.innerHTML='<div class="text-muted p-3">No product found</div>'; return; }
  list.slice(0,100).forEach(p => {
    const col = document.createElement('div'); col.className='col-md-6 col-xl-4';
    const img = p.image_url ? `<img class="pos-product-img" src="${escapeHtml(p.image_url)}" alt="">` : `<div class="pos-product-img pos-product-img-empty"><i class="bi bi-box-seam"></i></div>`;
    col.innerHTML = `<div class="card pos-product h-100" onclick="addToCart(${p.id})"><div class="card-body p-3">${img}<b>${escapeHtml(p.name)}</b><br><small>${escapeHtml(p.barcode||p.sku||'No barcode')}</small><div class="small text-muted">${escapeHtml(p.category||'Uncategorized')}</div><div class="mt-2 d-flex justify-content-between align-items-center"><span class="fw-bold">${money(p.sale_price)}</span><span class="badge text-bg-secondary">Stock ${p.stock}</span></div><button class="btn btn-sm btn-outline-primary w-100 mt-2" type="button">+ Add</button></div></div>`;
    box.appendChild(col);
  });
}
function addToCart(id){
  const p = currentTerminalProducts().find(x => Number(x.id) === Number(id)); if(!p){ alert('This product is not available in selected terminal/floor.'); return; }
  const existing = cart.find(x => Number(x.id) === Number(id));
  if(existing){
    if(existing.qty + 1 > Number(existing.stock)){ alert('Stock limit reached.'); return; }
    existing.qty += 1;
  } else {
    cart.push({id:p.id, name:p.name, price:Number(p.sale_price), qty:1, stock:Number(p.stock), image_url:p.image_url||''});
  }
  renderCart();
}
function removeItem(id){ cart = cart.filter(x => Number(x.id)!==Number(id)); renderCart(); }
function changeQty(id, qty){
  const item=cart.find(x=>Number(x.id)===Number(id));
  if(item){
    let q = Math.max(0.01, Number(qty||1));
    if(q > Number(item.stock)){ q = Number(item.stock); alert('Quantity cannot be more than stock.'); }
    item.qty = q; renderCart();
  }
}
function renderCart(){
  const body = document.getElementById('cartBody'); body.innerHTML='';
  if(!cart.length){ body.innerHTML='<tr><td colspan="5" class="text-muted text-center">No item added</td></tr>'; }
  cart.forEach(item => {
    const tr=document.createElement('tr');
    const itemImg = item.image_url ? `<img class="cart-thumb" src="${escapeHtml(item.image_url)}" alt="">` : `<span class="cart-thumb cart-thumb-empty"><i class="bi bi-box"></i></span>`;
    tr.innerHTML=`<td><div class="d-flex align-items-center gap-2">${itemImg}<div><b>${escapeHtml(item.name)}</b><br><small>Stock ${item.stock}</small></div></div></td><td><input class="form-control form-control-sm" type="number" step="0.01" min="0.01" value="${item.qty}" onchange="changeQty(${item.id}, this.value)"></td><td>${money(item.price)}</td><td>${money(item.qty*item.price)}</td><td><button class="btn btn-sm btn-outline-danger" type="button" onclick="removeItem(${item.id})">×</button></td>`;
    body.appendChild(tr);
  });
  calcTotals();
}
function normalizeRedeemPoints(subtotalAfterDiscount){
  const input = document.getElementById('redeemPointsInput');
  if(!POINT_ENABLED){
    const hiddenPts = document.getElementById('points_redeemed');
    const hiddenDiscount = document.getElementById('points_discount');
    if(hiddenPts) hiddenPts.value = 0;
    if(hiddenDiscount) hiddenDiscount.value = '0';
    return 0;
  }
  const help = document.getElementById('pointRedeemHelp');
  const hiddenPts = document.getElementById('points_redeemed');
  const hiddenDiscount = document.getElementById('points_discount');
  const preview = document.getElementById('redeemDiscountPreview');
  const pointDiscountBox = document.getElementById('pointDiscount');
  let requested = Math.floor(Number(input ? input.value : 0) || 0);
  let applied = 0;
  let discountValue = 0;
  const balance = selectedCustomer ? Math.floor(Number(selectedCustomer.points_balance || 0)) : 0;
  if(!selectedCustomer){ requested = 0; if(input) input.value=''; }
  if(balance < MIN_REDEEM_POINTS){ requested = 0; if(input) input.value=''; }
  if(requested > 0 && requested < MIN_REDEEM_POINTS){ requested = 0; }
  if(requested >= MIN_REDEEM_POINTS){
    applied = Math.min(requested, balance, Math.floor(subtotalAfterDiscount / POINT_VALUE));
    if(applied < MIN_REDEEM_POINTS) applied = 0;
    discountValue = applied * POINT_VALUE;
  }
  if(input && requested && applied !== requested) input.value = applied ? applied : '';
  if(hiddenPts) hiddenPts.value = applied;
  if(hiddenDiscount) hiddenDiscount.value = discountValue.toFixed(2);
  if(preview) preview.value = discountValue > 0 ? money(discountValue) : '';
  if(pointDiscountBox) pointDiscountBox.value = discountValue > 0 ? discountValue.toFixed(2) : '';
  if(help){
    if(!selectedCustomer) help.innerHTML = '<span class="text-muted">Select a customer to use points.</span>';
    else if(balance < MIN_REDEEM_POINTS) help.innerHTML = '<span class="text-danger">This customer has '+balance+' pts. Minimum 100 pts needed.</span>';
    else help.innerHTML = '<span class="text-success">Available: <b>'+balance+' pts</b>. You can use points on this bill.</span>';
  }
  return discountValue;
}
function useMaxPoints(){
  if(!selectedCustomer){ alert('Select customer first.'); return; }
  const subtotal = cart.reduce((s,i)=>s + i.qty*i.price, 0);
  const discount = Math.max(0, Number(document.getElementById('discount').value || 0));
  const subtotalAfterDiscount = Math.max(0, subtotal - discount);
  const maxUsable = Math.min(Math.floor(Number(selectedCustomer.points_balance||0)), Math.floor(subtotalAfterDiscount / POINT_VALUE));
  if(maxUsable < MIN_REDEEM_POINTS){ alert('Minimum 100 points needed to redeem.'); return; }
  document.getElementById('redeemPointsInput').value = maxUsable;
  calcTotals();
}
function calcTotals(){
  const subtotal = cart.reduce((s,i)=>s + i.qty*i.price, 0);
  const discount = Math.max(0, Number(document.getElementById('discount').value || 0));
  const subtotalAfterDiscount = Math.max(0, subtotal - discount);
  const pointDiscount = normalizeRedeemPoints(subtotalAfterDiscount);
  const paidRaw = document.getElementById('paid').value;
  const paid = Math.max(0, Number(paidRaw || 0));
  const total = Math.max(0, subtotalAfterDiscount - pointDiscount);
  const due = Math.max(0, total - paid);
  const change = Math.max(0, paid - total);
  const points = (POINT_ENABLED && selectedCustomer) ? Math.floor(total / POINTS_PER_AMOUNT) : 0;
  document.getElementById('subtotal').value = cart.length ? subtotal.toFixed(2) : '';
  document.getElementById('grandTotal').value = cart.length ? total.toFixed(2) : '';
  document.getElementById('due').value = cart.length ? due.toFixed(2) : '';
  document.getElementById('changeAmount').value = (cart.length && change > 0) ? change.toFixed(2) : '';
  const pp = document.getElementById('pointsPreview'); if(pp) pp.value = (cart.length && points > 0) ? points + ' pts' : '';
}
function renderCustomerResults(q=''){
  const box = document.getElementById('customerResults');
  q = q.toLowerCase().trim();
  if(!q){ box.style.display='none'; box.innerHTML=''; return; }
  const found = CUSTOMERS.filter(c => String(c.phone||'').toLowerCase().includes(q) || String(c.name||'').toLowerCase().includes(q)).slice(0,10);
  box.innerHTML = '';
  if(!found.length){ box.innerHTML = '<div class="customer-result text-muted">No customer found. Add from Customers page.</div>'; box.style.display='block'; return; }
  found.forEach(c => {
    const div = document.createElement('div'); div.className='customer-result';
    div.innerHTML = `<b>${escapeHtml(c.name)}</b><br><small>${escapeHtml(c.phone||'No phone')}${POINT_ENABLED ? ' · '+Number(c.points_balance||0).toFixed(0)+' pts' : ''}</small>`;
    div.onclick = () => selectCustomer(c);
    box.appendChild(div);
  });
  box.style.display='block';
}
function selectCustomer(c){
  selectedCustomer = c;
  document.getElementById('customer_id').value = c.id;
  document.getElementById('customerSearch').value = `${c.name}${c.phone ? ' - ' + c.phone : ''}`;
  document.getElementById('customerResults').style.display='none';
  document.getElementById('selectedCustomer').innerHTML = `<span class="badge text-bg-success">Selected</span> <b>${escapeHtml(c.name)}</b> ${c.phone ? '('+escapeHtml(c.phone)+')' : ''}${POINT_ENABLED ? ' · Current points: <b>'+Number(c.points_balance||0).toFixed(0)+'</b>' : ''} <button type="button" class="btn btn-sm btn-link p-0 ms-2" onclick="clearCustomer()">Clear</button>`;
  const prb = document.getElementById('pointRedeemBox'); if(prb && POINT_ENABLED) prb.style.display = 'block';
  calcTotals();
}
function clearCustomer(){
  selectedCustomer = null; document.getElementById('customer_id').value=''; document.getElementById('customerSearch').value=''; document.getElementById('selectedCustomer').innerHTML='No customer selected. Walk-in sale.'; const prb = document.getElementById('pointRedeemBox'); if(prb) prb.style.display='none'; const rpi=document.getElementById('redeemPointsInput'); if(rpi) rpi.value=''; calcTotals();
}
document.getElementById('discount').addEventListener('input', calcTotals);
document.getElementById('paid').addEventListener('input', calcTotals);
const redeemInputEl = document.getElementById('redeemPointsInput'); if(redeemInputEl) redeemInputEl.addEventListener('input', calcTotals);
document.getElementById('customerSearch').addEventListener('input', e=>{ selectedCustomer = null; document.getElementById('customer_id').value=''; document.getElementById('selectedCustomer').innerHTML='No customer selected. Walk-in sale.'; const prb=document.getElementById('pointRedeemBox'); if(prb) prb.style.display='none'; const rpi=document.getElementById('redeemPointsInput'); if(rpi) rpi.value=''; renderCustomerResults(e.target.value); calcTotals(); });
function findProductByCode(q){
  q = String(q||'').toLowerCase().trim();
  return currentTerminalProducts().find(p => String(p.barcode||'').toLowerCase()===q || String(p.sku||'').toLowerCase()===q);
}
document.getElementById('productSearch').addEventListener('input', e=>{
  const q=e.target.value.toLowerCase().trim();
  const found=currentTerminalProducts().filter(p => String(p.name).toLowerCase().includes(q) || String(p.barcode||'').toLowerCase().includes(q) || String(p.sku||'').toLowerCase().includes(q));
  renderProducts(found);
  const exact = findProductByCode(q);
  if(q && exact){
    addToCart(exact.id); e.target.value=''; renderProducts(currentTerminalProducts());
  }
});
document.getElementById('productSearch').addEventListener('keydown', e=>{
  if(e.key === 'Enter'){
    e.preventDefault();
    const q = e.target.value.toLowerCase().trim();
    if(!q) return;
    const exact = findProductByCode(q);
    if(exact){ addToCart(exact.id); e.target.value=''; renderProducts(currentTerminalProducts()); return; }
    const found=currentTerminalProducts().filter(p => String(p.name).toLowerCase().includes(q) || String(p.barcode||'').toLowerCase().includes(q) || String(p.sku||'').toLowerCase().includes(q));
    if(found.length===1){ addToCart(found[0].id); e.target.value=''; renderProducts(currentTerminalProducts()); }
  }
});
document.getElementById('posForm').addEventListener('submit', e=>{
  if(!cart.length){ alert('Add product first.'); e.preventDefault(); return; }
  const due = Number(document.getElementById('due').value || 0);
  if(due > 0 && !document.getElementById('customer_id').value){ alert('Due sale needs a selected customer. Search customer by phone/name first.'); e.preventDefault(); return; }
  const redeemPts = Number(document.getElementById('points_redeemed').value || 0);
  if(redeemPts > 0 && !document.getElementById('customer_id').value){ alert('Point redeem needs a selected customer.'); e.preventDefault(); return; }
  if(redeemPts > 0 && redeemPts < MIN_REDEEM_POINTS){ alert('Minimum 100 points required to redeem.'); e.preventDefault(); return; }
  document.getElementById('items_json').value = JSON.stringify(cart.map(i=>({id:i.id,qty:i.qty})));
});
document.addEventListener('click', e => { if(!e.target.closest('.customer-search-wrap')) document.getElementById('customerResults').style.display='none'; });
updateActiveTerminalLabel();
renderProducts();
</script>
<?php html_footer(); ?>
