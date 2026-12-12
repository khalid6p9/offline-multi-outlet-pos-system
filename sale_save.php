<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_role(['owner','manager','outlet_manager','cashier']);
require_active_subscription();
verify_csrf();
$cid = company_id();
if (company_points_enabled((int)$cid)) maybe_reset_points($cid);
try {
    $pointSystemEnabled = company_points_enabled((int)$cid);
    $terminalId = resolve_sale_terminal_id($user, $cid, $_POST['terminal_id'] ?? null);
    $items = json_decode($_POST['items_json'] ?? '[]', true);
    if (!$items || !is_array($items)) throw new Exception('No cart items found.');
    $discount = max(0, (float)($_POST['discount'] ?? 0));
    // Cashier may type the cash/note amount received from customer.
    // paid = actual money kept by shop; change_back = money returned to customer.
    $tendered = max(0, (float)($_POST['paid'] ?? 0));
    $customerId = !empty($_POST['customer_id']) ? (int)$_POST['customer_id'] : null;
    $pointsRequested = $pointSystemEnabled ? (int)floor(max(0, (float)($_POST['points_redeemed'] ?? 0))) : 0;
    $pointValue = 1.0; // 1 point = 1 currency discount
    if ($pointsRequested > 0 && $pointsRequested < 100) throw new Exception('Minimum 100 points required to redeem.');
    if ($pointsRequested > 0 && !$customerId) throw new Exception('Point redeem needs a selected customer.');
    if ($customerId) {
        $stmt = db()->prepare('SELECT id FROM customers WHERE id=? AND company_id=? AND status="active" LIMIT 1');
        $stmt->execute([$customerId, $cid]);
        if (!$stmt->fetch()) throw new Exception('Selected customer not found.');
    }
    db()->beginTransaction();
    $subtotal = 0; $cleanItems = [];
    foreach ($items as $item) {
        $pid = (int)($item['id'] ?? 0); $qty = (float)($item['qty'] ?? 0);
        if ($pid <= 0 || $qty <= 0) continue;
        $stmt = db()->prepare('SELECT * FROM products WHERE id=? AND company_id=? AND status="active" FOR UPDATE');
        $stmt->execute([$pid,$cid]); $p = $stmt->fetch();
        if (!$p) throw new Exception('Product not found.');
        if ((int)($p['terminal_id'] ?? 0) !== (int)$terminalId) throw new Exception('This product does not belong to the selected terminal/floor: ' . $p['name']);
        if ((float)$p['stock'] < $qty) throw new Exception('Not enough stock for: ' . $p['name']);
        $lineTotal = $qty * (float)$p['sale_price'];
        $subtotal += $lineTotal;
        $cleanItems[] = ['id'=>$pid,'name'=>$p['name'],'qty'=>$qty,'price'=>(float)$p['sale_price'],'total'=>$lineTotal];
    }
    if (!$cleanItems) throw new Exception('No valid item.');
    $totalBeforePoints = max(0, $subtotal - $discount);
    $pointsRedeemed = 0;
    $pointsDiscount = 0.0;
    $customerBalanceBefore = 0.0;
    if ($pointSystemEnabled && $pointsRequested > 0) {
        $stmt = db()->prepare('SELECT points_balance FROM customers WHERE id=? AND company_id=? AND status="active" FOR UPDATE');
        $stmt->execute([$customerId, $cid]);
        $customerBalanceBefore = (float)($stmt->fetchColumn() ?: 0);
        if ($customerBalanceBefore < 100) throw new Exception('This customer has less than 100 points, so points cannot be used.');
        if ($pointsRequested > $customerBalanceBefore) throw new Exception('Customer does not have enough points. Available: ' . number_format($customerBalanceBefore, 0) . ' pts');
        $maxByBill = (int)floor($totalBeforePoints / $pointValue);
        $pointsRedeemed = min($pointsRequested, $maxByBill);
        if ($pointsRedeemed < 100) throw new Exception('Minimum 100 points required to redeem on this bill.');
        $pointsDiscount = $pointsRedeemed * $pointValue;
    }
    // Sale total should stay as full product bill after normal discount.
    // Point redeem is a separate payment/discount column, not cash payment.
    // Example: product 200, points 100, cash 100 => total=200, paid=100, points_discount=100, due=0.
    $total = $totalBeforePoints;
    $cashPayable = max(0, $total - $pointsDiscount);
    $actualPaid = min($tendered, $cashPayable);
    $changeBack = max(0, $tendered - $cashPayable);
    $due = max(0, $cashPayable - $actualPaid);
    if ($due > 0 && !$customerId) throw new Exception('Due sale needs a selected customer.');
    $invoiceNo = next_invoice_no($cid);
    if (column_exists('sales', 'points_redeemed') && column_exists('sales', 'points_discount') && column_exists('sales', 'tendered_amount') && column_exists('sales', 'change_back')) {
        $stmt = db()->prepare('INSERT INTO sales (company_id,user_id,terminal_id,customer_id,invoice_no,subtotal,discount,points_discount,tax,total,paid,tendered_amount,change_back,due,points_earned,points_redeemed,payment_method,note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([$cid,$user['id'],$terminalId,$customerId,$invoiceNo,$subtotal,$discount,$pointsDiscount,0,$total,$actualPaid,$tendered,$changeBack,$due,0,$pointsRedeemed,$_POST['payment_method'] ?? 'cash',trim($_POST['note'] ?? '')]);
    } elseif (column_exists('sales', 'tendered_amount') && column_exists('sales', 'change_back')) {
        $stmt = db()->prepare('INSERT INTO sales (company_id,user_id,terminal_id,customer_id,invoice_no,subtotal,discount,tax,total,paid,tendered_amount,change_back,due,points_earned,payment_method,note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([$cid,$user['id'],$terminalId,$customerId,$invoiceNo,$subtotal,$discount,0,$total,$actualPaid,$tendered,$changeBack,$due,0,$_POST['payment_method'] ?? 'cash',trim($_POST['note'] ?? '')]);
    } else {
        $stmt = db()->prepare('INSERT INTO sales (company_id,user_id,terminal_id,customer_id,invoice_no,subtotal,discount,tax,total,paid,due,points_earned,payment_method,note) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([$cid,$user['id'],$terminalId,$customerId,$invoiceNo,$subtotal,$discount,0,$total,$actualPaid,$due,0,$_POST['payment_method'] ?? 'cash',trim($_POST['note'] ?? '')]);
    }
    $saleId = (int)db()->lastInsertId();
    foreach ($cleanItems as $it) {
        $stmt = db()->prepare('INSERT INTO sale_items (sale_id,product_id,product_name,qty,price,total) VALUES (?,?,?,?,?,?)');
        $stmt->execute([$saleId,$it['id'],$it['name'],$it['qty'],$it['price'],$it['total']]);
        $stmt = db()->prepare('UPDATE products SET stock = stock - ? WHERE id=? AND company_id=?');
        $stmt->execute([$it['qty'],$it['id'],$cid]);
    }
    if ($customerId) {
        if ($pointsRedeemed > 0) {
            $stmt = db()->prepare('UPDATE customers SET points_balance = GREATEST(0, points_balance - ?), updated_at=NOW() WHERE id=? AND company_id=? AND status="active"');
            $stmt->execute([$pointsRedeemed, $customerId, $cid]);
            $stmt = db()->prepare('SELECT points_balance FROM customers WHERE id=? AND company_id=?');
            $stmt->execute([$customerId, $cid]);
            $balanceAfterRedeem = (float)($stmt->fetchColumn() ?: 0);
            $stmt = db()->prepare('INSERT INTO customer_points (company_id,customer_id,sale_id,points,balance_after,type,note) VALUES (?,?,?,?,?,?,?)');
            $stmt->execute([$cid, $customerId, $saleId, -$pointsRedeemed, $balanceAfterRedeem, 'redeemed', 'Points redeemed on invoice ' . $invoiceNo]);
        }
        $stmt = db()->prepare('UPDATE customers SET lifetime_purchase_total = lifetime_purchase_total + ?, updated_at=NOW() WHERE id=? AND company_id=? AND status="active"');
        $stmt->execute([$total, $customerId, $cid]);
        if ($pointSystemEnabled) award_customer_points($cid, $customerId, $saleId, $cashPayable);
    }
    db()->commit();
    redirect('sale_print.php?id=' . $saleId);
} catch(Throwable $e) {
    if (db()->inTransaction()) db()->rollBack();
    flash('error',$e->getMessage());
    redirect('pos.php');
}
