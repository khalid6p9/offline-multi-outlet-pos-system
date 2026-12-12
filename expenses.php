<?php
require_once __DIR__ . '/app/bootstrap.php';
$u = require_role(['owner','manager','outlet_manager']);
require_active_subscription();
verify_csrf();
$cid = company_id();
$canManageExpense = true;
$outlets=active_outlets((int)$cid,$u);$requestedOutletId=(int)($_GET['outlet_id']??($_POST['outlet_id']??0));$selectedOutletId=0;if(($u['role']??'')==='outlet_manager')$selectedOutletId=resolve_user_outlet_id($u,$requestedOutletId);elseif($requestedOutletId&&user_can_access_outlet($u,$requestedOutletId))$selectedOutletId=$requestedOutletId;if(!$selectedOutletId&&count($outlets)===1)$selectedOutletId=(int)$outlets[0]['id'];

$editRow = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? 'add';

    if ($action === 'delete') {
        if (!$canManageExpense) {
            http_response_code(403);
            exit('Access denied.');
        }
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $sql='DELETE FROM expenses WHERE id=? AND company_id=?';$pp=[$id,$cid];if(($u['role']??'')==='outlet_manager'){$sql.=' AND outlet_id=?';$pp[]=$selectedOutletId;}$stmt=db()->prepare($sql);$stmt->execute($pp);
            flash('success', 'Expense deleted.');
        }
        redirect('expenses.php');
    }

    $title = trim($_POST['title'] ?? '');
    $amount = (float)($_POST['amount'] ?? 0);
    $note = trim($_POST['note'] ?? '');
    $expenseDate = $_POST['expense_date'] ?: date('Y-m-d');
    $outletId=(int)($_POST['outlet_id']??$selectedOutletId);if(!$outletId||!user_can_access_outlet($u,$outletId))throw new Exception('Select a valid outlet.');

    if ($title === '' || $amount < 0) {
        flash('error', 'Please enter a valid expense title and amount.');
        redirect('expenses.php');
    }

    if ($action === 'update') {
        if (!$canManageExpense) {
            http_response_code(403);
            exit('Access denied.');
        }
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $updateSql='UPDATE expenses SET outlet_id=?, title=?, amount=?, note=?, expense_date=? WHERE id=? AND company_id=?';
            $updateParams=[$outletId,$title,$amount,$note,$expenseDate,$id,$cid];
            if(($u['role']??'')==='outlet_manager'){$updateSql.=' AND outlet_id=?';$updateParams[]=$selectedOutletId;}
            $stmt = db()->prepare($updateSql);
            $stmt->execute($updateParams);
            flash('success', 'Expense updated.');
        }
        redirect('expenses.php');
    }

    $stmt = db()->prepare('INSERT INTO expenses (company_id,outlet_id,title,amount,note,expense_date) VALUES (?,?,?,?,?,?)');
    $stmt->execute([$cid,$outletId, $title, $amount, $note, $expenseDate]);
    flash('success','Expense added.');
    redirect('expenses.php');
}

if ($canManageExpense && isset($_GET['edit'])) {
    $id = (int)$_GET['edit'];
    $stmt = db()->prepare('SELECT * FROM expenses WHERE id=? AND company_id=? LIMIT 1');
    $stmt->execute([$id, $cid]);
    $editRow = $stmt->fetch() ?: null;
    if($editRow && !user_can_access_outlet($u,(int)($editRow['outlet_id']??0))) $editRow=null;
    if($editRow)$selectedOutletId=(int)$editRow['outlet_id'];
    if (!$editRow) {
        flash('error', 'Expense not found.');
        redirect('expenses.php');
    }
}

$filterFrom = trim($_GET['from'] ?? date('Y-m-01'));
$filterTo = trim($_GET['to'] ?? date('Y-m-d'));

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterFrom)) {
    $filterFrom = date('Y-m-01');
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterTo)) {
    $filterTo = date('Y-m-d');
}
if ($filterFrom > $filterTo) {
    [$filterFrom, $filterTo] = [$filterTo, $filterFrom];
}

$expenseScope='company_id=?';$expenseScopeParams=[$cid];if($selectedOutletId){$expenseScope.=' AND outlet_id=?';$expenseScopeParams[]=$selectedOutletId;}
$stmt=db()->prepare('SELECT e.*,o.name outlet_name FROM expenses e LEFT JOIN outlets o ON o.id=e.outlet_id WHERE e.'.$expenseScope.' AND e.expense_date BETWEEN ? AND ? ORDER BY e.expense_date DESC,e.id DESC LIMIT 500');$stmt->execute(array_merge($expenseScopeParams,[$filterFrom,$filterTo]));$rows=$stmt->fetchAll();
$filteredStmt=db()->prepare('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE '.$expenseScope.' AND expense_date BETWEEN ? AND ?');$filteredStmt->execute(array_merge($expenseScopeParams,[$filterFrom,$filterTo]));$filteredExpenses=(float)$filteredStmt->fetchColumn();
$totalStmt=db()->prepare('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE '.$expenseScope);$totalStmt->execute($expenseScopeParams);$totalExpenses=(float)$totalStmt->fetchColumn();
$todayStmt=db()->prepare('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE '.$expenseScope.' AND expense_date=CURDATE()');$todayStmt->execute($expenseScopeParams);$todayExpenses=(float)$todayStmt->fetchColumn();
$recordStmt=db()->prepare('SELECT COUNT(*) FROM expenses WHERE '.$expenseScope);$recordStmt->execute($expenseScopeParams);$allRecords=(int)$recordStmt->fetchColumn();

$periodLabel = date('M d, Y', strtotime($filterFrom)) . ' - ' . date('M d, Y', strtotime($filterTo));

html_header('Expenses');
?>
<div class="d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
    <div>
        <h2 class="page-title mb-1">Expenses</h2>
        <p class="text-muted mb-0">Daily business costs, bills, rent, utilities and filtered expense reports.</p>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <form method="get" class="row g-3 align-items-end">
            <?php if(in_array($u['role'],['owner','manager'],true)&&count($outlets)>1): ?><div class="col-md-3"><label class="form-label">Outlet</label><select class="form-select" name="outlet_id"><option value="">All Outlets</option><?php foreach($outlets as $o): ?><option value="<?= e($o['id']) ?>" <?= $selectedOutletId===(int)$o['id']?'selected':'' ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
            <div class="col-md-3">
                <label class="form-label">From Date</label>
                <input class="form-control" type="date" name="from" value="<?= e($filterFrom) ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label">To Date</label>
                <input class="form-control" type="date" name="to" value="<?= e($filterTo) ?>">
            </div>
            <div class="col-md-6 d-flex gap-2 flex-wrap">
                <button class="btn btn-primary"><i class="bi bi-funnel me-1"></i> Apply Filter</button>
                <a class="btn btn-outline-secondary" href="expenses.php">Reset</a>
                <a class="btn btn-outline-dark" href="expenses.php?from=<?= e(date('Y-m-d')) ?>&to=<?= e(date('Y-m-d')) ?><?= $selectedOutletId?'&outlet_id='.$selectedOutletId:'' ?>">Today</a>
                <a class="btn btn-outline-dark" href="expenses.php?from=<?= e(date('Y-m-01')) ?>&to=<?= e(date('Y-m-d')) ?><?= $selectedOutletId?'&outlet_id='.$selectedOutletId:'' ?>">This Month</a>
            </div>
        </form>
    </div>
</div>

<div class="row g-3 mb-4 mp-kpi-row mp-kpi-row-4">
    <div class="col-xl-3 col-md-6">
        <div class="mp-kpi-card h-100">
            <div class="mp-kpi-icon bg-danger-subtle text-danger"><i class="bi bi-wallet2"></i></div>
            <div>
                <div class="mp-kpi-label">Today Expense</div>
                <div class="mp-kpi-value"><?= money($todayExpenses) ?></div>
                <div class="text-muted small">Current day</div>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="mp-kpi-card h-100">
            <div class="mp-kpi-icon bg-primary-subtle text-primary"><i class="bi bi-calendar-range"></i></div>
            <div>
                <div class="mp-kpi-label">Selected Period Expense</div>
                <div class="mp-kpi-value"><?= money($filteredExpenses) ?></div>
                <div class="text-muted small"><?= e($periodLabel) ?></div>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="mp-kpi-card h-100">
            <div class="mp-kpi-icon bg-warning-subtle text-warning"><i class="bi bi-receipt"></i></div>
            <div>
                <div class="mp-kpi-label">All Time Expense</div>
                <div class="mp-kpi-value"><?= money($totalExpenses) ?></div>
                <div class="text-muted small">All records</div>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="mp-kpi-card h-100">
            <div class="mp-kpi-icon bg-success-subtle text-success"><i class="bi bi-list-check"></i></div>
            <div>
                <div class="mp-kpi-label">Filtered Records</div>
                <div class="mp-kpi-value"><?= count($rows) ?></div>
                <div class="text-muted small">Total records: <?= $allRecords ?></div>
            </div>
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card h-100">
            <div class="card-body">
                <h4><?= $editRow ? 'Edit Expense' : 'Add Expense' ?></h4>
                <p class="text-muted small mb-3"><?= $editRow ? 'Update selected expense information.' : 'Add daily shop expense information.' ?></p>
                <form method="post" class="row g-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= $editRow ? 'update' : 'add' ?>">
                    <?php if($editRow): ?><input type="hidden" name="id" value="<?= (int)$editRow['id'] ?>"><?php endif; ?>
                    <div class="col-12"><label class="form-label">Outlet *</label><select class="form-select" name="outlet_id" required><?php foreach($outlets as $o): ?><option value="<?= e($o['id']) ?>" <?= (int)($editRow['outlet_id']??$selectedOutletId)===(int)$o['id']?'selected':'' ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></div>
                    <div class="col-12">
                        <label class="form-label">Title</label>
                        <input class="form-control" name="title" value="<?= e($editRow['title'] ?? '') ?>" required placeholder="Example: electricity bill">
                    </div>
                    <div class="col-12">
                        <label class="form-label">Amount</label>
                        <input class="form-control" type="number" step="0.01" min="0" name="amount" value="<?= $editRow ? e($editRow['amount']) : '' ?>" required placeholder="Expense amount">
                    </div>
                    <div class="col-12">
                        <label class="form-label">Date</label>
                        <input class="form-control" type="date" name="expense_date" value="<?= e($editRow['expense_date'] ?? date('Y-m-d')) ?>">
                    </div>
                    <div class="col-12">
                        <label class="form-label">Note</label>
                        <textarea class="form-control" name="note" rows="4" placeholder="Optional note"><?= e($editRow['note'] ?? '') ?></textarea>
                    </div>
                    <div class="col-12">
                        <button class="btn btn-primary w-100"><?= $editRow ? 'Update Expense' : 'Save Expense' ?></button>
                        <?php if($editRow): ?>
                            <a class="btn btn-link w-100 mt-2" href="expenses.php">Cancel edit</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card">
            <div class="card-body">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                    <div>
                        <h4 class="mb-1">Expenses</h4>
                        <p class="text-muted small mb-0">Showing expenses for <?= e($periodLabel) ?>. Edit/Delete role অনুযায়ী নিজের outlet scope-এর মধ্যে করা যাবে।</p>
                    </div>
                    <span class="badge bg-light text-dark border"><?= count($rows) ?> records</span>
                </div>
                <div class="table-responsive">
                    <table class="table align-middle">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Outlet</th>
                                <th>Title</th>
                                <th>Amount</th>
                                <th>Note</th>
                                <?php if($canManageExpense): ?><th class="text-end">Action</th><?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if(!$rows): ?>
                                <tr><td colspan="<?= $canManageExpense ? 6 : 5 ?>" class="text-center text-muted py-4">No expense added yet.</td></tr>
                            <?php endif; ?>
                            <?php foreach($rows as $r): ?>
                                <tr>
                                    <td><?= e($r['expense_date']) ?></td>
                                    <td><?= e($r['outlet_name']?:'Main Outlet') ?></td>
                                    <td><strong><?= e($r['title']) ?></strong></td>
                                    <td><?= money($r['amount']) ?></td>
                                    <td><?= e($r['note']) ?></td>
                                    <?php if($canManageExpense): ?>
                                    <td class="text-end">
                                        <a class="btn btn-sm btn-outline-dark" href="expenses.php?edit=<?= (int)$r['id'] ?>&outlet_id=<?= (int)$r['outlet_id'] ?>">Edit</a>
                                        <form method="post" class="d-inline" onsubmit="return confirm('Delete this expense? This can affect profit/loss reports.');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger">Delete</button>
                                        </form>
                                    </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<?php html_footer(); ?>
