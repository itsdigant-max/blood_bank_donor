<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo            = ensureDatabaseReady();
$user           = requireAuth($pdo);
$isStaffOrAdmin = isStaffOrAdmin($user);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf('donations.php');

    if (!$isStaffOrAdmin) {
        require_once __DIR__ . '/includes/portal_views.php';
        handleSelfDonatePost($pdo, $user, 'donations.php');
    }

    $donorId  = (int)($_POST['donor_id'] ?? 0);
    $volumeMl = (int)($_POST['volume_ml'] ?? 350);
    $hbRaw    = trim((string)($_POST['hemoglobin'] ?? ''));
    $hb       = $hbRaw !== '' ? (float)$hbRaw : null;
    $location = trim((string)($_POST['storage_location'] ?? ''));
    $dateRaw  = trim((string)($_POST['collected_on'] ?? ''));
    $notes    = trim((string)($_POST['notes'] ?? ''));

    $res = recordDonation(
        $pdo,
        $donorId,
        $volumeMl,
        $hb,
        $notes !== '' ? $notes : null,
        currentAdminId($pdo),
        $location !== '' ? $location : null,
        $dateRaw !== '' ? $dateRaw : null
    );

    if (!empty($res['success'])) {
        setFlash(
            'success',
            'Recorded donation #' . $res['donation_id'] . ' -> stock unit ' . $res['unit_code'] . ' (expires ' . $res['expires_on'] . ').'
        );
    } else {
        setFlash('error', implode(' ', $res['errors'] ?? ['Could not record donation.']));
    }
    redirectTo('donations.php');
}

$selectedDonorId = (int)($_GET['donor_id'] ?? 0);
$donors          = listDonors($pdo);
$donations       = listDonations($pdo, 100);

renderHeader('Donations & Collection', 'donations', $user);
?>

<?php if (!$isStaffOrAdmin): ?>
    <?php
    require_once __DIR__ . '/includes/portal_views.php';
    renderSelfDonateCard($pdo, $user, 'donations.php');
    ?>
<?php else: ?>
<div class="card">
    <h2>Record Whole-Blood Donation</h2>
    <form method="post" action="donations.php" class="form-grid">
        <?= csrfField() ?>
        <div class="form-group">
            <label for="donor_id">Donor</label>
            <select id="donor_id" name="donor_id" required>
                <option value="">-- Select Donor --</option>
                <?php foreach ($donors as $d): ?>
                    <?php $eligTag = $d['eligibility']['eligible'] ? 'Eligible' : 'Ineligible'; ?>
                    <option value="<?= e($d['id']) ?>" <?= ($selectedDonorId === (int)$d['id']) ? 'selected' : '' ?>>
                        <?= e($d['full_name']) ?> (<?= e($d['blood_group']) ?> &middot; <?= e($eligTag) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="volume_ml">Volume (mL)</label>
            <input type="number" id="volume_ml" name="volume_ml" value="450" min="100" max="600" required>
        </div>
        <div class="form-group">
            <label for="hemoglobin">Hemoglobin g/dL (min 12.5 if measured)</label>
            <input type="number" id="hemoglobin" name="hemoglobin" step="0.1" min="5">
        </div>
        <div class="form-group">
            <label for="collected_on">Collection Date (optional, defaults today)</label>
            <input type="date" id="collected_on" name="collected_on" value="<?= e(date('Y-m-d')) ?>">
        </div>
        <div class="form-group">
            <label for="storage_location">Storage Location</label>
            <input type="text" id="storage_location" name="storage_location" placeholder="e.g. Fridge-A1">
        </div>
        <div class="form-group">
            <label for="notes">Notes (optional)</label>
            <input type="text" id="notes" name="notes">
        </div>
        <div class="form-group full">
            <button type="submit" class="btn btn-primary">Record Donation &amp; Add to Blood Stock</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <h2>Donation History (<?= count($donations) ?>)</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Date</th>
                    <th>Donor</th>
                    <th>Blood Group</th>
                    <th>Volume</th>
                    <th>Hemoglobin</th>
                    <th>Collected By</th>
                    <th>Notes</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$donations): ?>
                <tr><td colspan="8" class="muted">No donations recorded yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($donations as $dn): ?>
                <tr>
                    <td>#<?= e($dn['id']) ?></td>
                    <td><?= e($dn['donation_date']) ?></td>
                    <td><?= e($dn['donor_name']) ?></td>
                    <td><span class="badge badge-blood"><?= e($dn['blood_group']) ?></span></td>
                    <td><?= e($dn['volume_ml']) ?> mL</td>
                    <td><?= e($dn['hemoglobin'] !== null ? $dn['hemoglobin'] . ' g/dL' : '-') ?></td>
                    <td><?= e($dn['collected_by_name'] ?? '-') ?></td>
                    <td><?= e($dn['notes'] ?? '-') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php renderFooter(); ?>
