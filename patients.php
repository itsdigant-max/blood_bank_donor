<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo     = ensureDatabaseReady();
$user    = requireAuth($pdo);
$isAdmin = isAdminUser($user);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf('patients.php');
    requireAdminMutation($user, 'patients.php');
    $action = (string)($_POST['action'] ?? 'register');

    if ($action === 'delete') {
        $patientId = (int)($_POST['patient_id'] ?? 0);
        $res       = deletePatient($pdo, $patientId);
        setFlash(
            !empty($res['success']) ? 'success' : 'error',
            !empty($res['success'])
                ? 'Deleted patient ' . $res['patient_code'] . ' (' . $res['full_name'] . ').'
                : implode(' ', $res['errors'] ?? ['Could not delete patient.'])
        );
    } else {
        $res = registerPatient($pdo, $_POST);
        if (!empty($res['success'])) {
            setFlash('success', 'Registered patient ' . $res['patient_code'] . '.');
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not register patient.']));
        }
    }
    redirectTo('patients.php');
}

$filters = [
    'blood_group' => $_GET['blood_group'] ?? '',
    'hospital_id' => $_GET['hospital_id'] ?? '',
];
$patients  = listPatients($pdo, $filters);
$hospitals = listHospitals($pdo);

renderHeader('Patients Registry', 'patients', $user);
?>

<?php if (!$isAdmin): ?>
<div class="alert alert-info">
    Read-only directory view: only administrators can add, edit, or delete patient records.
</div>
<?php else: ?>
<div class="card">
    <h2>Register Recipient Patient</h2>
    <form method="post" action="patients.php" class="form-grid">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="register">
        <div class="form-group">
            <label for="full_name">Full Name</label>
            <input type="text" id="full_name" name="full_name" required>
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
            <label for="date_of_birth">Date of Birth (optional)</label>
            <input type="date" id="date_of_birth" name="date_of_birth">
        </div>
        <div class="form-group">
            <label for="gender">Gender (optional)</label>
            <select id="gender" name="gender">
                <option value="">Unspecified</option>
                <option value="male">Male</option>
                <option value="female">Female</option>
                <option value="other">Other</option>
            </select>
        </div>
        <div class="form-group">
            <label for="phone">Phone (optional)</label>
            <input type="text" id="phone" name="phone">
        </div>
        <div class="form-group">
            <label for="hospital_id">Admitting Hospital (optional)</label>
            <select id="hospital_id" name="hospital_id">
                <option value="">-- None --</option>
                <?php foreach ($hospitals as $h): ?>
                    <option value="<?= e($h['id']) ?>"><?= e($h['hospital_code']) ?> - <?= e($h['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group full">
            <label for="medical_notes">Medical Notes (optional)</label>
            <input type="text" id="medical_notes" name="medical_notes">
        </div>
        <div class="form-group full">
            <button type="submit" class="btn btn-primary">Register Patient</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-header-row">
        <h2>Patients (<?= count($patients) ?>)</h2>
        <?php if ($isAdmin): ?>
            <a href="manage_records.php?tab=patients" class="btn btn-sm btn-secondary">Manage Records &rarr;</a>
        <?php endif; ?>
    </div>
    <form method="get" action="patients.php" class="form-grid" style="margin-bottom: 1rem;">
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
            <label for="f_hosp">Hospital</label>
            <select id="f_hosp" name="hospital_id">
                <option value="">All Hospitals</option>
                <?php foreach ($hospitals as $h): ?>
                    <option value="<?= e($h['id']) ?>" <?= ((string)$filters['hospital_id'] === (string)$h['id']) ? 'selected' : '' ?>>
                        <?= e($h['name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="form-group" style="justify-content: end;">
            <button type="submit" class="btn btn-secondary">Filter Patients</button>
        </div>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Patient</th>
                    <th>Blood Group</th>
                    <th>DOB / Gender</th>
                    <th>Hospital</th>
                    <th>Medical Notes</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$patients): ?>
                <tr><td colspan="7" class="muted">No patients registered yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($patients as $p): ?>
                <tr>
                    <td><strong><?= e($p['patient_code']) ?></strong></td>
                    <td>
                        <?= e($p['full_name']) ?>
                        <?php if (!empty($p['phone'])): ?>
                            <br><span class="muted"><?= e($p['phone']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td><span class="badge badge-blood"><?= e($p['blood_group']) ?></span></td>
                    <td><?= e($p['date_of_birth'] ?? '-') ?> / <?= e($p['gender'] ?? '-') ?></td>
                    <td><?= e($p['hospital_name'] ?? '-') ?></td>
                    <td><?= e($p['medical_notes'] ?? '-') ?></td>
                    <td>
                        <?php if ($isAdmin): ?>
                            <div class="inline-form">
                                <a href="blood_requests.php?patient_id=<?= e($p['id']) ?>&amp;hospital_id=<?= e($p['hospital_id'] ?? '') ?>&amp;blood_group=<?= urlencode((string)$p['blood_group']) ?>"
                                   class="btn btn-sm btn-secondary">Request Blood</a>
                                <a href="manage_records.php?tab=patients&amp;edit=<?= e($p['id']) ?>" class="btn btn-sm btn-secondary">Edit</a>
                                <form method="post" action="patients.php" class="inline-form"
                                      onsubmit="return confirm('Delete patient <?= e($p['full_name']) ?> (<?= e($p['patient_code']) ?>)? Any linked blood requests for this patient will also be removed.');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="patient_id" value="<?= e($p['id']) ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            </div>
                        <?php elseif (isStaffOrAdmin($user)): ?>
                            <a href="blood_requests.php?patient_id=<?= e($p['id']) ?>&amp;hospital_id=<?= e($p['hospital_id'] ?? '') ?>&amp;blood_group=<?= urlencode((string)$p['blood_group']) ?>"
                               class="btn btn-sm btn-secondary">Request Blood</a>
                        <?php else: ?>
                            <span class="muted">Admin only</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php renderFooter(); ?>
