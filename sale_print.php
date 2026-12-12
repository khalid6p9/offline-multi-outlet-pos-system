<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager','cashier']);
require_active_subscription();
$cid = company_id();
$id = (int)($_GET['id'] ?? 0);
$stmt = db()->prepare('SELECT s.*, c.name customer, c.phone customer_phone, u.name cashier, t.name terminal_name, t.location terminal_location, o.name outlet_name, o.address outlet_address, o.phone outlet_phone, co.name company_name, co.phone company_phone, co.address company_address, co.logo company_logo, co.invoice_footer, co.receipt_width FROM sales s LEFT JOIN customers c ON c.id=s.customer_id LEFT JOIN users u ON u.id=s.user_id LEFT JOIN terminals t ON t.id=s.terminal_id LEFT JOIN outlets o ON o.id=t.outlet_id JOIN companies co ON co.id=s.company_id WHERE s.id=? AND s.company_id=?');
$stmt->execute([$id,$cid]); $sale = $stmt->fetch();
if (!$sale) exit_with_layout('Not found','<div class="alert alert-danger">Invoice not found.</div>');
if (!in_array(($user['role'] ?? ''), ['owner','manager'], true) && !user_can_access_terminal($user,(int)($sale['terminal_id']??0))) exit_with_layout('Access Denied','<div class="alert alert-danger">You cannot view an invoice from another outlet/counter.</div>');
$stmt = db()->prepare('SELECT * FROM sale_items WHERE sale_id=?'); $stmt->execute([$id]); $items = $stmt->fetchAll();
$showLogo=pref_bool((int)$cid,'invoice_show_logo',true);$showName=pref_bool((int)$cid,'invoice_show_name',true);$showAddress=pref_bool((int)$cid,'invoice_show_address',true);$showQr=pref_bool((int)$cid,'invoice_qr_enabled',false);$qrType=(string)company_pref((int)$cid,'invoice_qr_content','invoice');$qrValue=(string)$sale['invoice_no'];if($qrType==='website')$qrValue=(string)company_pref((int)$cid,'business_website',$sale['invoice_no']);elseif($qrType==='custom')$qrValue=(string)company_pref((int)$cid,'invoice_qr_custom',$sale['invoice_no']);if($qrValue==='')$qrValue=(string)$sale['invoice_no'];$autoPrint=pref_bool((int)$cid,'auto_print',false);
html_header('Invoice');
?>
<div class="no-print mb-3 text-center d-flex justify-content-center gap-2 flex-wrap"><button onclick="window.print()" class="btn btn-dark">Print Invoice</button> <a href="pos.php" class="btn btn-outline-dark">New Sale</a><?php $printUser=current_user(); if(($printUser['role'] ?? '')==='owner'): ?><form method="post" action="sale_delete.php" onsubmit="return confirm('এই bill delete করবেন? Stock/customer due/points rollback হবে।');" class="d-inline"><?= csrf_field() ?><input type="hidden" name="sale_id" value="<?= e($sale['id']) ?>"><input type="hidden" name="back" value="sales.php"><input type="hidden" name="reason" value="Deleted from invoice print page by owner"><button class="btn btn-outline-danger" type="submit"><i class="bi bi-trash"></i> Delete Bill</button></form><?php endif; ?></div>
<div class="receipt shadow <?= ($sale['receipt_width']??'80mm')==='A4'?'receipt-a4':'' ?>" style="--receipt-width:<?= e($sale['receipt_width']??'80mm') ?>">
  <div class="text-center"><?php if($showLogo && company_logo_url($sale['company_logo']??'')): ?><img src="<?= e(company_logo_url($sale['company_logo'])) ?>" alt="Logo" style="max-width:90px;max-height:65px;object-fit:contain;margin-bottom:6px"><?php endif; ?><?php if($showName): ?><h5 class="mb-0"><?= e($sale['company_name']) ?></h5><?php endif; ?><?php if(!empty($sale['outlet_name'])): ?><div><b><?= e($sale['outlet_name']) ?></b></div><?php endif; ?><?php if($showAddress): ?><div><?= e($sale['outlet_address'] ?: $sale['company_address']) ?></div><?php endif; ?><div><?= e($sale['outlet_phone'] ?: $sale['company_phone']) ?></div></div><hr>
  <div><b>Invoice:</b> <?= e($sale['invoice_no']) ?></div><div><b>Date:</b> <?= e($sale['created_at']) ?></div><div><b>Customer:</b> <?= e($sale['customer'] ?: 'Walk-in') ?> <?= $sale['customer_phone'] ? '(' . e($sale['customer_phone']) . ')' : '' ?></div><div><b>Cashier:</b> <?= e($sale['cashier']) ?></div><div><b>Outlet / Terminal:</b> <?= e(($sale['outlet_name'] ?: 'Main Outlet').' → '.($sale['terminal_name'] ?: 'N/A')) ?> <?= $sale['terminal_location'] ? '(' . e($sale['terminal_location']) . ')' : '' ?></div><hr>
  <table class="w-100"><thead><tr><th>Item</th><th class="text-end">Qty</th><th class="text-end">Total</th></tr></thead><tbody><?php foreach($items as $it): ?><tr><td><?= e($it['product_name']) ?><br><small><?= money($it['price']) ?></small></td><td class="text-end"><?= e($it['qty']) ?></td><td class="text-end"><?= money($it['total']) ?></td></tr><?php endforeach; ?></tbody></table><hr>
  <div class="d-flex justify-content-between"><span>Subtotal</span><b><?= money($sale['subtotal']) ?></b></div>
  <div class="d-flex justify-content-between"><span>Discount</span><b><?= money($sale['discount']) ?></b></div>
  <?php if((float)($sale['points_discount'] ?? 0) > 0): ?><div class="d-flex justify-content-between"><span>Point Discount</span><b><?= money($sale['points_discount']) ?></b></div><?php endif; ?>
  <div class="d-flex justify-content-between"><span>Total</span><b><?= money($sale['total']) ?></b></div>
  <?php $tenderedAmount = isset($sale['tendered_amount']) ? (float)$sale['tendered_amount'] : (float)$sale['paid']; ?>
  <?php $actualPaidAmount = sale_actual_paid_amount($sale); ?>
  <?php $changeBack = sale_actual_change_amount($sale); ?>
  <?php if($tenderedAmount > 0 && $tenderedAmount != (float)$sale['paid']): ?><div class="d-flex justify-content-between"><span>Cash Received</span><b><?= money($tenderedAmount) ?></b></div><?php endif; ?>
  <div class="d-flex justify-content-between"><span>Paid / Kept</span><b><?= money($actualPaidAmount) ?></b></div>
  <?php if($changeBack > 0): ?><div class="d-flex justify-content-between"><span>Change / Back</span><b><?= money($changeBack) ?></b></div><?php endif; ?>
  <div class="d-flex justify-content-between"><span>Due</span><b><?= money($sale['due']) ?></b></div>
  <?php if((float)($sale['points_redeemed'] ?? 0) > 0): ?><div class="d-flex justify-content-between"><span>Points Used</span><b><?= e(number_format((float)$sale['points_redeemed'],0)) ?> pts</b></div><?php endif; ?>
  <?php if((float)($sale['points_earned'] ?? 0) > 0): ?><div class="d-flex justify-content-between"><span>Points Earned</span><b><?= e(number_format((float)$sale['points_earned'],0)) ?> pts</b></div><?php endif; ?>
  <div class="d-flex justify-content-between"><span>Method</span><b><?= e($sale['payment_method']) ?></b></div><hr>
  <div class="text-center small"><?= e($sale['invoice_footer']) ?></div>
  <?php if($showQr): ?><div class="text-center mt-2"><div id="invoiceQr" style="display:inline-block"></div><div class="small text-muted mt-1">Scan invoice QR</div></div><?php endif; ?>
</div>
<?php if($showQr): ?><script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script><script>document.addEventListener('DOMContentLoaded',function(){if(window.QRCode){new QRCode(document.getElementById('invoiceQr'),{text:<?= json_encode($qrValue,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) ?>,width:96,height:96});}});</script><?php endif; ?>
<?php if($autoPrint): ?><script>window.addEventListener('load',function(){setTimeout(function(){window.print();},350);});</script><?php endif; ?>
<?php html_footer(); ?>
