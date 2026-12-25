<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo            = ensureDatabaseReady();
$user           = requireAuth($pdo);
$isStaffOrAdmin = isStaffOrAdmin($user);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf('blood_requests.php');

    if (!$isStaffOrAdmin) {
        require_once __DIR__ . '/includes/portal_views.php';
        $mode = (string)($_POST['mode'] ?? 'patient');
        handleSelfRequestPost($pdo, $user, $mode, 'blood_requests.php');
    }

    $res = requestBlood($pdo, [
        'patient_id'           => (int)($_POST['patient_id'] ?? 0),
        'hospital_id'          => (int)($_POST['hospital_id'] ?? 0),
        'blood_group'          => (string)($_POST['blood_group'] ?? ''),
        'units_requested'      => (int)($_POST['units_requested'] ?? 0),
        'urgency'              => (string)($_POST['urgency'] ?? 'routine'),
        'allow_compatible'     => !empty($_POST['allow_compatible']),
        'allow_partial'        => !empty($_POST['allow_partial']),
        'requested_by_user_id' => (int)$user['id'],
        'approved_by_admin_id' => currentAdminId($pdo),
        'notes'                => $_POST['notes'] ?? null,
    ]);

    if (!empty($res['success'])) {
        $unitsText = $res['issued_units'] ? (' [' . implode(', ', $res['issued_units']) . ']') : '';
        setFlash(
            'success',
            'Request ' . $res['request_code'] . ' (' . $res['status'] . '): issued ' . $res['units_fulfilled'] . ' unit(s)' . $unitsText . '.'
        );
    } else {
        setFlash('error', implode(' ', $res['errors'] ?? ['Could not process blood request.']));
    }
    redirectTo('blood_requests.php');
}

$selectedPatientId  = (int)($_GET['patient_id'] ?? 0);
$selectedHospitalId = (int)($_GET['hospital_id'] ?? 0);
$selectedBloodGroup = (string)($_GET['blood_group'] ?? '');
$statusFilter       = $_GET['status'] ?? '';
$requestMode        = (string)($_GET['mode'] ?? 'patient');
$requests           = listBloodRequests($pdo, ['status' => $statusFilter]);
$patients           = $isStaffOrAdmin ? listPatients($pdo) : [];
$hospitals          = $isStaffOrAdmin ? listHospitals($pdo) : [];

renderHeader('Blood Requests & FEFO Issuing', 'blood_requests', $user);
?>

<?php if (!$isStaffOrAdmin): ?>
    <?php
    require_once __DIR__ . '/includes/portal_views.php';
    renderSelfBloodRequestCard($pdo, $user, $requestMode, 'blood_requests.php');
    ?>
<?php else: ?>
<div class="card">
    <h2>Submit &amp; Fulfill Blood Request</h2>
    <form method="post" action="blood_requests.php" class="form-grid">
        <?= csrfField() ?>
        <div class="form-group">
            <label for="patient_id">Patient</label>
            <select id="patient_id" name="patient_id" required>
                <option value="">-- Select Patient --</option>
                <?php foreach ($patients as $p): ?>
                    <option value="<?= e($p['id']) ?>" <?= ($selectedPatientId === (int)$p['id']) ? 'selected' : '' ?>>
                        <?= e($p['patient_code']) ?> - <?= e($p['full_name']) ?> (<?= e($p['blood_group']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="hospital_id">Requesting Hospital</label>
            <select id="hospital_id" name="hospital_id" required>
                <option value="">-- Select Hospital --</option>
                <?php foreach ($hospitals as $h): ?>
                    <option value="<?= e($h['id']) ?>" <?= ($selectedHospitalId === (int)$h['id']) ? 'selected' : '' ?>><?= e($h['hospital_code']) ?> - <?= e($h['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="blood_group">Required Blood Group</label>
            <select id="blood_group" name="blood_group" required>
                <?php foreach (BLOOD_GROUPS as $bg): ?>
                    <option value="<?= e($bg) ?>" <?= ($selectedBloodGroup === $bg) ? 'selected' : '' ?>><?= e($bg) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group">
            <label for="units_requested">Units Requested</label>
            <input type="number" id="units_requested" name="units_requested" value="1" min="1" required>
        </div>
        <div class="form-group">
            <label for="urgency">Urgency</label>
            <select id="urgency" name="urgency">
                <option value="routine">Routine</option>
                <option value="urgent">Urgent</option>
                <option value="emergency">Emergency</option>
            </select>
        </div>
        <div class="form-group">
            <label for="notes">Notes (optional)</label>
            <input type="text" id="notes" name="notes">
        </div>
        <div class="form-group full" style="flex-direction: row; gap: 1.5rem; flex-wrap: wrap;">
            <label class="checkbox-row">
                <input type="checkbox" name="allow_compatible" value="1" checked>
                Allow ABO/Rh compatible donor units if exact match is short
            </label>
            <label class="checkbox-row">
                <input type="checkbox" name="allow_partial" value="1">
                Allow partial fulfillment / pending queue
            </label>
        </div>
        <div class="form-group full">
            <button type="submit" class="btn btn-primary">Allocate &amp; Issue Blood Units</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <h2>Blood Request History (<?= count($requests) ?>)</h2>
    <form method="get" action="blood_requests.php" class="inline-form" style="margin-bottom: 1rem;">
        <select name="status">
            <option value="">All Statuses</option>
            <?php foreach (['pending', 'partially_fulfilled', 'fulfilled', 'cancelled'] as $st): ?>
                <option value="<?= e($st) ?>" <?= ($statusFilter === $st) ? 'selected' : '' ?>><?= e($st) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-secondary">Filter</button>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Request</th>
                    <th>Patient</th>
                    <th>Hospital</th>
                    <th>Group</th>
                    <th>Fulfilled</th>
                    <th>Urgency</th>
                    <th>Status</th>
                    <th>Issued Units</th>
                    <th>Requested At</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$requests): ?>
                <tr><td colspan="9" class="muted">No blood requests yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($requests as $req): ?>
                <tr>
                    <td><strong><?= e($req['request_code']) ?></strong></td>
                    <td><?= e($req['patient_name']) ?> <span class="muted">(<?= e($req['patient_code']) ?>)</span></td>
                    <td><?= e($req['hospital_name']) ?></td>
                    <td><span class="badge badge-blood"><?= e($req['blood_group']) ?></span></td>
                    <td><?= e($req['units_fulfilled']) ?> / <?= e($req['units_requested']) ?></td>
                    <td><span class="badge badge-<?= e($req['urgency']) ?>"><?= e($req['urgency']) ?></span></td>
                    <td><span class="badge badge-<?= e($req['status']) ?>"><?= e($req['status']) ?></span></td>
                    <td><?= e($req['issued_unit_codes'] ?: '-') ?></td>
                    <td><?= e($req['requested_at']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php renderFooter(); ?>
