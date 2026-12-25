<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo            = ensureDatabaseReady();
$user           = requireAuth($pdo);
$isStaffOrAdmin = isStaffOrAdmin($user);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf('blood_stock.php');
    if (!$isStaffOrAdmin) {
        setFlash('error', 'Only staff or administrators can modify blood stock.');
        redirectTo('blood_stock.php');
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'refresh_expired') {
        $count = refreshExpiredStock($pdo);
        setFlash('success', "Marked $count past-due blood stock unit(s) as expired.");
    } elseif ($action === 'discard') {
        $res = discardStockUnit($pdo, (int)($_POST['stock_id'] ?? 0), (string)($_POST['reason'] ?? ''));
        setFlash($res['success'] ? 'success' : 'error', $res['success'] ? 'Stock unit discarded.' : implode(' ', $res['errors']));
    }
    redirectTo('blood_stock.php');
}

$filters = [
    'blood_group' => $_GET['blood_group'] ?? '',
    'status'      => $_GET['status'] ?? '',
];
$units     = listBloodStock($pdo, $filters);
$inventory = getInventory($pdo);

renderHeader('Blood Stock Inventory', 'blood_stock', $user);
?>

<section class="stock-overview-section">
    <div class="page-head" style="margin-bottom: 1rem;">
        <h2 style="margin: 0;">Available Stock Overview</h2>
        <?php if ($isStaffOrAdmin): ?>
            <form method="post" action="blood_stock.php">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="refresh_expired">
                <button type="submit" class="btn btn-secondary">Mark Past-Due Units Expired</button>
            </form>
        <?php endif; ?>
    </div>
    <?php renderBloodGroupCards($inventory, true, true); ?>
</section>

<div class="card">
    <h2>Blood Stock Units (<?= count($units) ?>)</h2>
    <form method="get" action="blood_stock.php" class="form-grid" style="margin-bottom: 1rem;">
        <div class="form-group">
            <label for="f_bg">Blood Group</label>
            <select id="f_bg" name="blood_group">
                <option value="">All Groups</option>
                <?php foreach (BLOOD_GROUPS as $bg): ?>
                    <option value="<?= e($bg) ?>" <?= ($filters['blood_group'] === $bg) ? 'selected' : '' ?>><?= e($bg) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="f_status">Status</label>
            <select id="f_status" name="status">
                <option value="">All Statuses</option>
                <?php foreach (['available', 'reserved', 'issued', 'expired', 'discarded'] as $st): ?>
                    <option value="<?= e($st) ?>" <?= ($filters['status'] === $st) ? 'selected' : '' ?>><?= e($st) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group" style="justify-content: end;">
            <button type="submit" class="btn btn-secondary">Filter Stock</button>
        </div>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Unit Code</th>
                    <th>Group</th>
                    <th>Donor</th>
                    <th>Volume</th>
                    <th>Collected</th>
                    <th>Expires</th>
                    <th>Location</th>
                    <th>Status</th>
                    <?php if ($isStaffOrAdmin): ?>
                        <th>Actions</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
            <?php if (!$units): ?>
                <tr><td colspan="<?= $isStaffOrAdmin ? '9' : '8' ?>" class="muted">No blood stock units found.</td></tr>
            <?php endif; ?>
            <?php foreach ($units as $u): ?>
                <tr>
                    <td><strong><?= e($u['unit_code']) ?></strong></td>
                    <td><span class="badge badge-blood"><?= e($u['blood_group']) ?></span></td>
                    <td><?= e($u['donor_name']) ?></td>
                    <td><?= e($u['volume_ml']) ?> mL</td>
                    <td><?= e($u['collected_on']) ?></td>
                    <td><?= e($u['expires_on']) ?></td>
                    <td><?= e($u['storage_location'] ?? '-') ?></td>
                    <td><span class="badge badge-<?= e($u['status']) ?>"><?= e($u['status']) ?></span></td>
                    <?php if ($isStaffOrAdmin): ?>
                        <td>
                            <?php if ($u['status'] !== 'issued' && $u['status'] !== 'discarded'): ?>
                                <form method="post" action="blood_stock.php" class="inline-form">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="discard">
                                    <input type="hidden" name="stock_id" value="<?= e($u['id']) ?>">
                                    <input type="text" name="reason" placeholder="Reason" style="width:110px;">
                                    <button type="submit" class="btn btn-sm btn-secondary">Discard</button>
                                </form>
                            <?php else: ?>
                                <span class="muted">-</span>
                            <?php endif; ?>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php renderFooter(); ?>
