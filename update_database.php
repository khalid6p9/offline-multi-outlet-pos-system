<?php
require_once __DIR__ . '/app/bootstrap.php';
require_login();
try {
    run_auto_migrations();
    ensure_default_plans();
    try {
        db()->exec("UPDATE plans SET features=REPLACE(REPLACE(REPLACE(features, '5,000', '5000'), '50,000', '50000'), '100,000', '100000')");
    } catch (Throwable $e) {}
    clean_stale_company_limit_overrides();
    if (table_exists('companies') && table_exists('terminals')) {
        foreach (db()->query('SELECT id FROM companies')->fetchAll() as $row) {
            sync_company_outlets_to_plan((int)$row['id']);
            sync_company_terminals_to_plan((int)$row['id']);
        }
    }
    html_header('Database Update');
    echo '<div class="card"><div class="card-body p-4"><h3>Database Updated</h3><p class="text-muted">New features are ready: account dropdown, Manage Account page, client change logs, monthly/yearly subscription page, client information edit, permanent client delete, account logs, client-specific subscription prices, Super Admin subscription requests, premium UI, product pictures, low-stock notifications, terminal/floor inventory, package limits, and forgot-password email OTP reset, fixed package limits, synced package outlets and terminals, fixed current monthly/yearly subscription badge, cleaned broken subscription feature text, added due customers and due payment system, and installed the new Business, Printer, Invoice, Tax, Backup, Security, API/Integration and System Settings center with activity logs, 2FA, auto logout, login-attempt protection, theme controls and invoice branding. Multi-outlet/branch support is now ready with outlet-wise floors/counters, Outlet Manager access, Cashier counter scope, outlet filters, package outlet limits, and automatic outlet/terminal disable-restore on plan changes.</p><a class="btn btn-dark" href="dashboard.php">Go to Dashboard</a></div></div>';
    html_footer();
} catch (Throwable $e) {
    html_header('Database Update Error');
    echo '<div class="alert alert-danger">' . e($e->getMessage()) . '</div>';
    html_footer();
}
