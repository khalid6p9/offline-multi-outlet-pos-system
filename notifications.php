<?php
require_once __DIR__ . '/app/bootstrap.php';
$user = require_login();
require_active_subscription();
$items = mp_notifications($user);
html_header('Notifications');
?>
<div class="mp-page-head">
  <div>
    <h1>Notifications</h1>
    <p>All important alerts for your account, shop, sales, stock and subscription.</p>
  </div>
  <a class="btn btn-outline-dark" href="dashboard.php"><i class="bi bi-arrow-left me-1"></i>Back to Dashboard</a>
</div>

<div class="mp-panel">
  <div class="mp-panel-head">
    <div>
      <h3>All Notifications</h3>
      <p>এই page থেকে notification দেখবেন। Reports দেখতে চাইলে আলাদা Reports menu ব্যবহার করবেন।</p>
    </div>
    <span class="badge text-bg-primary"><?= e(count(array_filter($items, fn($n) => ($n['title'] ?? '') !== 'All clear'))) ?> active</span>
  </div>
  <div class="mp-notification-list">
    <?php foreach ($items as $n):
      $type = $n['type'] ?? 'info';
      $href = $n['href'] ?? 'dashboard.php';
      // Staff/cashier should not be pushed to restricted reports from notification area.
      if (($user['role'] ?? '') === 'cashier' && basename($href) === 'reports.php') {
          $href = 'notifications.php';
      }
    ?>
      <a class="mp-notification-card <?= e($type) ?>" href="<?= e($href) ?>">
        <span class="mp-notification-icon"><i class="bi <?= e($n['icon'] ?? 'bi-bell') ?>"></i></span>
        <div class="flex-grow-1">
          <b><?= e($n['title'] ?? 'Notification') ?></b>
          <p><?= e($n['body'] ?? '') ?></p>
        </div>
        <i class="bi bi-chevron-right text-muted"></i>
      </a>
    <?php endforeach; ?>
  </div>
</div>
<style>
.mp-notification-list{display:grid;gap:12px}.mp-notification-card{display:flex;align-items:center;gap:14px;padding:16px;border:1px solid #e5e7eb;border-radius:18px;background:#fff;text-decoration:none;color:#0f172a;box-shadow:0 14px 38px rgba(15,23,42,.05)}.mp-notification-card:hover{transform:translateY(-1px);box-shadow:0 18px 45px rgba(15,23,42,.08)}.mp-notification-card p{margin:4px 0 0;color:#64748b}.mp-notification-icon{width:44px;height:44px;border-radius:14px;display:grid;place-items:center;background:#eef2ff;color:#4f46e5;font-size:1.1rem}.mp-notification-card.danger .mp-notification-icon{background:#fee2e2;color:#dc2626}.mp-notification-card.warning .mp-notification-icon{background:#ffedd5;color:#f97316}.mp-notification-card.success .mp-notification-icon{background:#dcfce7;color:#16a34a}.mp-notification-card.info .mp-notification-icon{background:#e0f2fe;color:#0284c7}
</style>
<?php html_footer(); ?>
