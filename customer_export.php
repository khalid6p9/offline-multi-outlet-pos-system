<?php
require_once __DIR__ . '/app/bootstrap.php';
require_role(['owner','manager']);
require_active_subscription();

$cid = company_id();
$settings = company_settings($cid);
$pointSystemEnabled = company_points_enabled((int)$cid);

$sql = 'SELECT
    cu.id,
    cu.name,
    cu.phone,
    cu.address,
    cu.opening_due,
    cu.points_balance,
    cu.lifetime_purchase_total,
    cu.created_at,
    COALESCE((SELECT SUM(s.due) FROM sales s WHERE s.customer_id=cu.id AND s.company_id=cu.company_id),0) AS sales_due,
    (cu.opening_due + COALESCE((SELECT SUM(s2.due) FROM sales s2 WHERE s2.customer_id=cu.id AND s2.company_id=cu.company_id),0)) AS total_due,
    (SELECT COUNT(*) FROM sales s3 WHERE s3.customer_id=cu.id AND s3.company_id=cu.company_id) AS sales_count,
    (SELECT MAX(s4.created_at) FROM sales s4 WHERE s4.customer_id=cu.id AND s4.company_id=cu.company_id) AS last_purchase_at
  FROM customers cu
  WHERE cu.company_id=? AND cu.status="active"
  ORDER BY cu.name ASC, cu.id ASC';
$stmt = db()->prepare($sql);
$stmt->execute([$cid]);
$rows = $stmt->fetchAll();

$shopName = trim((string)($settings['business_name'] ?? current_user()['company_name'] ?? 'shop'));
$safeShopName = preg_replace('/[^A-Za-z0-9_-]+/', '-', $shopName) ?: 'shop';
$filename = strtolower(trim($safeShopName, '-')) . '-customer-list-' . date('Y-m-d') . '.csv';

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$out = fopen('php://output', 'w');
// UTF-8 BOM keeps Bangla/Arabic/customer names readable in Microsoft Excel.
fwrite($out, "\xEF\xBB\xBF");

$headers = ['SL','Customer Name','Phone','Address','Opening Due','Sales Due','Total Due','Lifetime Purchase'];
if ($pointSystemEnabled) $headers[] = 'Current Points';
$headers = array_merge($headers, ['Total Sales','Last Purchase Date','Customer Since']);
fputcsv($out, $headers);

$csvSafe = static function ($value): string {
    $value = trim((string)$value);
    // Prevent spreadsheet formula execution while keeping phone numbers/text intact.
    if ($value !== '' && preg_match('/^[=+\-@]/u', $value)) return "'" . $value;
    return $value;
};

foreach ($rows as $index => $row) {
    $line = [
        $index + 1,
        $csvSafe($row['name'] ?? ''),
        $csvSafe($row['phone'] ?? ''),
        $csvSafe(preg_replace('/\s+/u', ' ', (string)($row['address'] ?? ''))),
        number_format((float)($row['opening_due'] ?? 0), 2, '.', ''),
        number_format((float)($row['sales_due'] ?? 0), 2, '.', ''),
        number_format((float)($row['total_due'] ?? 0), 2, '.', ''),
        number_format((float)($row['lifetime_purchase_total'] ?? 0), 2, '.', ''),
    ];
    if ($pointSystemEnabled) $line[] = number_format((float)($row['points_balance'] ?? 0), 0, '.', '');
    $line[] = (int)($row['sales_count'] ?? 0);
    $line[] = !empty($row['last_purchase_at']) ? date('Y-m-d H:i', strtotime($row['last_purchase_at'])) : '';
    $line[] = !empty($row['created_at']) ? date('Y-m-d H:i', strtotime($row['created_at'])) : '';
    fputcsv($out, $line);
}

fclose($out);
exit;
