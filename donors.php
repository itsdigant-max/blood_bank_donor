<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo     = ensureDatabaseReady();
$user    = requireAuth($pdo, ['admin', 'staff']);
$isAdmin = isAdminUser($user);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf('donors.php');
    requireAdminMutation($user, 'donors.php');
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'register') {
        $res = registerDonor($pdo, $_POST);
        if (!empty($res['success'])) {
            setFlash('success', 'Registered donor #' . $res['donor_id'] . '.');
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not register donor.']));
        }
    } elseif ($action === 'defer') {
        $res = setDonorDeferral($pdo, (int)($_POST['donor_id'] ?? 0), true, (string)($_POST['reason'] ?? ''));
        setFlash($res['success'] ? 'success' : 'error', $res['success'] ? 'Donor marked as deferred.' : implode(' ', $res['errors']));
    } elseif ($action === 'clear_defer') {
        $res = setDonorDeferral($pdo, (int)($_POST['donor_id'] ?? 0), false);
        setFlash($res['success'] ? 'success' : 'error', $res['success'] ? 'Donor deferral cleared.' : implode(' ', $res['errors']));
    } elseif ($action === 'delete') {
        $donorId = (int)($_POST['donor_id'] ?? 0);
        $res     = deleteDonor($pdo, $donorId);
        setFlash(
            !empty($res['success']) ? 'success' : 'error',
            !empty($res['success'])
                ? 'Deleted donor "' . $res['full_name'] . '" (#' . $donorId . ').'
                : implode(' ', $res['errors'] ?? ['Could not delete donor.'])
        );
    }
    redirectTo('donors.php');
}

$filters = [
    'blood_group'   => $_GET['blood_group'] ?? '',
    'city'          => $_GET['city'] ?? '',
    'search'        => $_GET['search'] ?? '',
    'eligible_only' => !empty($_GET['eligible_only']),
];
$donors = listDonors($pdo, $filters);

renderHeader('Donors & Eligibility Screening', 'donors', $user);
?>

<?php if (!$isAdmin): ?>
<div class="alert alert-info">
    Read-only directory view: only administrators can add, edit, defer, or delete donor records.
</div>
<?php else: ?>
<div class="card">
    <h2>Register New Donor</h2>
    <form method="post" action="donors.php" class="form-grid">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="register">
        <div class="form-group">
            <label for="full_name">Full Name</label>
            <input type="text" id="full_name" name="full_name" required>
        </div>
        <div class="form-group">
            <label for="email">Email</label>
            <input type="email" id="email" name="email" required>
        </div>
        <div class="form-group">
            <label for="phone">Phone</label>
            <input type="text" id="phone" name="phone" required>
        </div>
        <div class="form-group">
            <label for="date_of_birth">Date of Birth</label>
            <input type="date" id="date_of_birth" name="date_of_birth" required>
        </div>
        <div class="form-group">
            <label for="gender">Gender</label>
            <select id="gender" name="gender" required>
                <option value="male">Male</option>
                <option value="female">Female</option>
                <option value="other">Other</option>
            </select>
        </div>
        <div class="form-group">
            <label for="blood_group">Blood Group</label>
            <select id="blood_group" name="blood_group" required>
                <?php foreach (BLOOD_GROUPS as $bg): ?>
                    <option value="<?= e($bg) ?>"><?= e($bg) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="weight_kg">Weight (kg)</label>
            <input type="number" id="weight_kg" name="weight_kg" step="0.1" min="45" required>
        </div>
        <div class="form-group">
            <label for="hemoglobin">Hemoglobin g/dL (optional)</label>
            <input type="number" id="hemoglobin" name="hemoglobin" step="0.1" min="5">
        </div>
        <div class="form-group">
            <label for="city">City</label>
            <input type="text" id="city" name="city" required>
        </div>
        <div class="form-group">
            <label for="address">Address (optional)</label>
            <input type="text" id="address" name="address">
        </div>
        <div class="form-group full">
            <button type="submit" class="btn btn-primary">Register Donor</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-header-row">
        <h2>Donor Directory (<?= count($donors) ?>)</h2>
        <?php if ($isAdmin): ?>
            <a href="manage_records.php?tab=donors" class="btn btn-sm btn-secondary">Manage Records &rarr;</a>
        <?php endif; ?>
    </div>
    <form method="get" action="donors.php" class="form-grid" style="margin-bottom: 1rem;">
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
            <label for="f_city">City</label>
            <input type="text" id="f_city" name="city" value="<?= e($filters['city']) ?>" placeholder="Filter by city">
        </div>
        <div class="form-group">
            <label for="f_search">Search Name / Email / Phone</label>
            <input type="text" id="f_search" name="search" value="<?= e($filters['search']) ?>">
        </div>
        <div class="form-group" style="justify-content: end;">
            <label class="checkbox-row">
                <input type="checkbox" name="eligible_only" value="1" <?= $filters['eligible_only'] ? 'checked' : '' ?>>
                Eligible donors only
            </label>
            <button type="submit" class="btn btn-secondary">Filter</button>
        </div>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Donor</th>
                    <th>Group</th>
                    <th>Vitals</th>
                    <th>City</th>
                    <th>Last Donation</th>
                    <th>Eligibility</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$donors): ?>
                <tr><td colspan="8" class="muted">No matching donors found.</td></tr>
            <?php endif; ?>
            <?php foreach ($donors as $d): ?>
                <?php $elig = $d['eligibility']; ?>
                <tr>
                    <td>#<?= e($d['id']) ?></td>
                    <td>
                        <strong><?= e($d['full_name']) ?></strong><br>
                        <span class="muted"><?= e($d['email']) ?> &middot; <?= e($d['phone']) ?></span>
                    </td>
                    <td><span class="badge badge-blood"><?= e($d['blood_group']) ?></span></td>
                    <td>
                        <?= e($d['weight_kg']) ?> kg
                        <?php if ($d['hemoglobin'] !== null): ?>
                            <br><span class="muted">Hb <?= e($d['hemoglobin']) ?> g/dL</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($d['city']) ?></td>
                    <td><?= e($d['last_donation_date'] ?? 'Never') ?></td>
                    <td>
                        <?php if ($elig['eligible']): ?>
                            <span class="badge badge-success">Eligible</span>
                        <?php else: ?>
                            <span class="badge badge-danger">Ineligible</span>
                            <div class="muted">
                                <?= e($elig['reason']) ?>
                                <?php if (!empty($elig['next_eligible_date'])): ?>
                                    (Next: <?= e($elig['next_eligible_date']) ?>)
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="inline-form">
                            <?php if ($elig['eligible']): ?>
                                <a href="donations.php?donor_id=<?= e($d['id']) ?>" class="btn btn-sm btn-primary">Donate</a>
                            <?php endif; ?>
                            <?php if ($isAdmin): ?>
                                <a href="manage_records.php?tab=donors&amp;edit=<?= e($d['id']) ?>" class="btn btn-sm btn-secondary">Edit</a>
                                <?php if ((int)$d['is_deferred']): ?>
                                    <form method="post" action="donors.php" class="inline-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="clear_defer">
                                        <input type="hidden" name="donor_id" value="<?= e($d['id']) ?>">
                                        <button type="submit" class="btn btn-sm btn-secondary">Clear Deferral</button>
                                    </form>
                                <?php else: ?>
                                    <form method="post" action="donors.php" class="inline-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="defer">
                                        <input type="hidden" name="donor_id" value="<?= e($d['id']) ?>">
                                        <input type="text" name="reason" placeholder="Defer reason" required style="width:110px;">
                                        <button type="submit" class="btn btn-sm btn-secondary">Defer</button>
                                    </form>
                                <?php endif; ?>
                                <form method="post" action="donors.php" class="inline-form"
                                      onsubmit="return confirm('Delete donor <?= e($d['full_name']) ?>? Linked donations and stock units for this donor will also be removed.');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="donor_id" value="<?= e($d['id']) ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            <?php elseif (!$elig['eligible']): ?>
                                <span class="muted">Admin only</span>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php renderFooter(); ?>
