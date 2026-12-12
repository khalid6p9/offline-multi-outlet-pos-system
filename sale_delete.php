<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner']);
require_active_subscription();
verify_csrf();
$cid = (int)company_id();
$saleId = (int)($_POST['sale_id'] ?? 0);
$reason = trim((string)($_POST['reason'] ?? 'Owner deleted mistaken bill'));
try {
    if (!owner_can_delete_sales($user)) throw new Exception('Only shop owner can delete invoices.');
    $invoiceNo = delete_sale_invoice($saleId, $cid, (int)$user['id'], $reason);
    flash('success', $invoiceNo . ' deleted. Stock, customer due, lifetime purchase and points were adjusted.');
} catch (Throwable $e) {
    flash('error', $e->getMessage());
}
$back = $_POST['back'] ?? 'sales.php';
if (!preg_match('/^[a-zA-Z0-9_\.\?=&-]+$/', $back)) $back = 'sales.php';
redirect($back);
