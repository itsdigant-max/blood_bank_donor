<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo  = ensureDatabaseReady();
$user = requireAuth($pdo, ['admin']);

$allowedTabs = ['donors', 'patients', 'hospitals'];
$tab         = (string)($_GET['tab'] ?? 'donors');
if (!in_array($tab, $allowedTabs, true)) {
    $tab = 'donors';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postTab = (string)($_POST['tab'] ?? $tab);
    if (!in_array($postTab, $allowedTabs, true)) {
        $postTab = 'donors';
    }
    requireValidCsrf('manage_records.php?tab=' . $postTab);

    $action   = (string)($_POST['action'] ?? '');
    $redirect = 'manage_records.php?tab=' . $postTab;

    if ($action === 'create_donor') {
        $res = registerDonor($pdo, $_POST);
        setFlash(
            !empty($res['success']) ? 'success' : 'error',
            !empty($res['success'])
                ? 'Added donor #' . $res['donor_id'] . '.'
                : implode(' ', $res['errors'] ?? ['Could not add donor.'])
        );
    } elseif ($action === 'update_donor') {
        $donorId = (int)($_POST['donor_id'] ?? 0);
        $res     = updateDonor($pdo, $donorId, $_POST);
        if (!empty($res['success'])) {
            setFlash('success', 'Updated donor #' . $donorId . '.');
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not update donor.']));
            $redirect .= '&edit=' . $donorId;
        }
    } elseif ($action === 'delete_donor') {
        $donorId = (int)($_POST['donor_id'] ?? 0);
        $res     = deleteDonor($pdo, $donorId);
        setFlash(
            !empty($res['success']) ? 'success' : 'error',
            !empty($res['success'])
                ? 'Deleted donor "' . $res['full_name'] . '" (#' . $donorId . ') and any linked donations/stock.'
                : implode(' ', $res['errors'] ?? ['Could not delete donor.'])
        );
    } elseif ($action === 'defer_donor') {
        $res = setDonorDeferral($pdo, (int)($_POST['donor_id'] ?? 0), true, (string)($_POST['reason'] ?? ''));
        setFlash($res['success'] ? 'success' : 'error', $res['success'] ? 'Donor marked as deferred.' : implode(' ', $res['errors']));
    } elseif ($action === 'clear_defer_donor') {
        $res = setDonorDeferral($pdo, (int)($_POST['donor_id'] ?? 0), false);
        setFlash($res['success'] ? 'success' : 'error', $res['success'] ? 'Donor deferral cleared.' : implode(' ', $res['errors']));
    } elseif ($action === 'create_patient') {
        $res = registerPatient($pdo, $_POST);
        setFlash(
            !empty($res['success']) ? 'success' : 'error',
            !empty($res['success'])
                ? 'Added patient ' . $res['patient_code'] . '.'
                : implode(' ', $res['errors'] ?? ['Could not add patient.'])
        );
    } elseif ($action === 'update_patient') {
        $patientId = (int)($_POST['patient_id'] ?? 0);
        $res       = updatePatient($pdo, $patientId, $_POST);
        if (!empty($res['success'])) {
            setFlash('success', 'Updated patient ' . $res['patient_code'] . '.');
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not update patient.']));
            $redirect .= '&edit=' . $patientId;
        }
    } elseif ($action === 'delete_patient') {
        $patientId = (int)($_POST['patient_id'] ?? 0);
        $res       = deletePatient($pdo, $patientId);
        setFlash(
            !empty($res['success']) ? 'success' : 'error',
            !empty($res['success'])
                ? 'Deleted patient ' . $res['patient_code'] . ' (' . $res['full_name'] . ').'
                : implode(' ', $res['errors'] ?? ['Could not delete patient.'])
        );
    } elseif ($action === 'create_hospital') {
        $res = registerHospital($pdo, $_POST);
        setFlash(
            !empty($res['success']) ? 'success' : 'error',
            !empty($res['success'])
                ? 'Added hospital ' . $res['hospital_code'] . '.'
                : implode(' ', $res['errors'] ?? ['Could not add hospital.'])
        );
    } elseif ($action === 'update_hospital') {
        $hospitalId = (int)($_POST['hospital_id'] ?? 0);
        $res        = updateHospital($pdo, $hospitalId, $_POST);
        if (!empty($res['success'])) {
            setFlash('success', 'Updated hospital ' . $res['hospital_code'] . '.');
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not update hospital.']));
            $redirect .= '&edit=' . $hospitalId;
        }
    } elseif ($action === 'toggle_verify_hospital') {
        verifyHospital($pdo, (int)($_POST['hospital_id'] ?? 0), (bool)(int)($_POST['new_state'] ?? 0));
        setFlash('success', 'Hospital verification status updated.');
    } elseif ($action === 'delete_hospital') {
        $hospitalId = (int)($_POST['hospital_id'] ?? 0);
        $res        = deleteHospital($pdo, $hospitalId);
        setFlash(
            !empty($res['success']) ? 'success' : 'error',
            !empty($res['success'])
                ? 'Deleted hospital ' . $res['hospital_code'] . ' (' . $res['name'] . ').'
                : implode(' ', $res['errors'] ?? ['Could not delete hospital.'])
        );
    }

    redirectTo($redirect);
}

$search = trim((string)($_GET['search'] ?? ''));
$editId = (int)($_GET['edit'] ?? 0);

$allDonors    = listDonors($pdo);
$allPatients  = listPatients($pdo);
$allHospitals = listHospitals($pdo);

$eligibleDonorCount = 0;
foreach ($allDonors as $d) {
    if (!empty($d['eligibility']['eligible'])) {
        $eligibleDonorCount++;
    }
}
$verifiedHospitalCount = 0;
foreach ($allHospitals as $h) {
    if ((int)$h['is_verified'] === 1) {
        $verifiedHospitalCount++;
    }
}

$donors    = $tab === 'donors' ? listDonors($pdo, ['search' => $search]) : [];
$patients  = $tab === 'patients' ? listPatients($pdo, ['search' => $search]) : [];
$hospitals = $tab === 'hospitals' ? listHospitals($pdo, ['search' => $search]) : [];

$editRecord = null;
if ($editId > 0) {
    if ($tab === 'donors') {
        $editRecord = getDonorById($pdo, $editId);
    } elseif ($tab === 'patients') {
        $editRecord = getPatientById($pdo, $editId);
    } elseif ($tab === 'hospitals') {
        $editRecord = getHospitalById($pdo, $editId);
    }
}

renderHeader('Admin Record Management', 'manage_records', $user);
?>

<div class="grid grid-3" style="margin-bottom: 1.15rem;">
    <div class="stat-card">
        <div class="stat-label">Donor Records</div>
        <div class="stat-value"><?= count($allDonors) ?></div>
        <div class="stat-sub"><?= e($eligibleDonorCount) ?> currently eligible to donate</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Patient Records</div>
        <div class="stat-value"><?= count($allPatients) ?></div>
        <div class="stat-sub">Registered recipient patients</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Hospital Records</div>
        <div class="stat-value"><?= count($allHospitals) ?></div>
        <div class="stat-sub"><?= e($verifiedHospitalCount) ?> verified partner hospitals</div>
    </div>
</div>

<nav class="record-tabs" aria-label="Record Types">
    <a href="manage_records.php?tab=donors" class="record-tab <?= $tab === 'donors' ? 'active' : '' ?>">
        <span>Donors</span>
        <span class="record-tab-count"><?= count($allDonors) ?></span>
    </a>
    <a href="manage_records.php?tab=patients" class="record-tab <?= $tab === 'patients' ? 'active' : '' ?>">
        <span>Patients</span>
        <span class="record-tab-count"><?= count($allPatients) ?></span>
    </a>
    <a href="manage_records.php?tab=hospitals" class="record-tab <?= $tab === 'hospitals' ? 'active' : '' ?>">
        <span>Hospitals</span>
        <span class="record-tab-count"><?= count($allHospitals) ?></span>
    </a>
</nav>

<?php if ($tab === 'donors'): ?>
    <div class="card">
        <div class="card-header-row">
            <h2><?= $editRecord ? 'Edit Donor #' . e($editRecord['id']) : 'Add New Donor' ?></h2>
            <?php if ($editRecord): ?>
                <a href="manage_records.php?tab=donors" class="btn btn-sm btn-secondary">Cancel Edit</a>
            <?php endif; ?>
        </div>
        <form method="post" action="manage_records.php?tab=donors" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="tab" value="donors">
            <input type="hidden" name="action" value="<?= $editRecord ? 'update_donor' : 'create_donor' ?>">
            <?php if ($editRecord): ?>
                <input type="hidden" name="donor_id" value="<?= e($editRecord['id']) ?>">
            <?php endif; ?>
            <div class="form-group">
                <label for="d_full_name">Full Name</label>
                <input type="text" id="d_full_name" name="full_name" value="<?= e($editRecord['full_name'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="d_email">Email</label>
                <input type="email" id="d_email" name="email" value="<?= e($editRecord['email'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="d_phone">Phone</label>
                <input type="text" id="d_phone" name="phone" value="<?= e($editRecord['phone'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="d_dob">Date of Birth</label>
                <input type="date" id="d_dob" name="date_of_birth" value="<?= e($editRecord['date_of_birth'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="d_gender">Gender</label>
                <?php $dGender = (string)($editRecord['gender'] ?? 'male'); ?>
                <select id="d_gender" name="gender" required>
                    <option value="male" <?= $dGender === 'male' ? 'selected' : '' ?>>Male</option>
                    <option value="female" <?= $dGender === 'female' ? 'selected' : '' ?>>Female</option>
                    <option value="other" <?= $dGender === 'other' ? 'selected' : '' ?>>Other</option>
                </select>
            </div>
            <div class="form-group">
                <label for="d_bg">Blood Group</label>
                <?php $dBg = (string)($editRecord['blood_group'] ?? 'O+'); ?>
                <select id="d_bg" name="blood_group" required>
                    <?php foreach (BLOOD_GROUPS as $bg): ?>
                        <option value="<?= e($bg) ?>" <?= $dBg === $bg ? 'selected' : '' ?>><?= e($bg) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="d_weight">Weight (kg)</label>
                <input type="number" id="d_weight" name="weight_kg" step="0.1" min="45" value="<?= e($editRecord['weight_kg'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="d_hb">Hemoglobin g/dL (optional)</label>
                <input type="number" id="d_hb" name="hemoglobin" step="0.1" min="5" value="<?= e($editRecord['hemoglobin'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label for="d_city">City</label>
                <input type="text" id="d_city" name="city" value="<?= e($editRecord['city'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="d_addr">Address (optional)</label>
                <input type="text" id="d_addr" name="address" value="<?= e($editRecord['address'] ?? '') ?>">
            </div>
            <?php if ($editRecord): ?>
                <div class="form-group" style="justify-content: end;">
                    <input type="hidden" name="is_active" value="0">
                    <label class="checkbox-row">
                        <input type="checkbox" name="is_active" value="1" <?= (int)$editRecord['is_active'] ? 'checked' : '' ?>>
                        Active donor account
                    </label>
                </div>
            <?php endif; ?>
            <div class="form-group full">
                <button type="submit" class="btn btn-primary"><?= $editRecord ? 'Save Donor Changes' : 'Add Donor Record' ?></button>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="card-header-row">
            <h2>Manage Donors (<?= count($donors) ?>)</h2>
            <form method="get" action="manage_records.php" class="inline-form">
                <input type="hidden" name="tab" value="donors">
                <input type="text" name="search" value="<?= e($search) ?>" placeholder="Search name, email, phone..." style="width: 220px;">
                <button type="submit" class="btn btn-sm btn-secondary">Search</button>
                <?php if ($search !== ''): ?>
                    <a href="manage_records.php?tab=donors" class="btn btn-sm btn-secondary">Clear</a>
                <?php endif; ?>
            </form>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Donor</th>
                        <th>Group</th>
                        <th>Vitals / City</th>
                        <th>Last Donation</th>
                        <th>Eligibility</th>
                        <th>Admin Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$donors): ?>
                    <tr><td colspan="7" class="muted">No donor records found.</td></tr>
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
                            <?= e($d['weight_kg']) ?> kg<?= $d['hemoglobin'] !== null ? ' &middot; Hb ' . e($d['hemoglobin']) : '' ?><br>
                            <span class="muted"><?= e($d['city']) ?></span>
                        </td>
                        <td><?= e($d['last_donation_date'] ?? 'Never') ?></td>
                        <td>
                            <?php if ($elig['eligible']): ?>
                                <span class="badge badge-success">Eligible</span>
                            <?php else: ?>
                                <span class="badge badge-danger">Ineligible</span>
                                <div class="muted"><?= e($elig['reason']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="inline-form">
                                <a href="manage_records.php?tab=donors&amp;edit=<?= e($d['id']) ?>" class="btn btn-sm btn-secondary">Edit</a>
                                <?php if ((int)$d['is_deferred']): ?>
                                    <form method="post" action="manage_records.php?tab=donors" class="inline-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="tab" value="donors">
                                        <input type="hidden" name="action" value="clear_defer_donor">
                                        <input type="hidden" name="donor_id" value="<?= e($d['id']) ?>">
                                        <button type="submit" class="btn btn-sm btn-secondary">Clear Deferral</button>
                                    </form>
                                <?php else: ?>
                                    <form method="post" action="manage_records.php?tab=donors" class="inline-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="tab" value="donors">
                                        <input type="hidden" name="action" value="defer_donor">
                                        <input type="hidden" name="donor_id" value="<?= e($d['id']) ?>">
                                        <input type="text" name="reason" placeholder="Defer reason" required style="width:105px;">
                                        <button type="submit" class="btn btn-sm btn-secondary">Defer</button>
                                    </form>
                                <?php endif; ?>
                                <form method="post" action="manage_records.php?tab=donors" class="inline-form"
                                      onsubmit="return confirm('Delete donor <?= e($d['full_name']) ?>? Linked donations and stock units for this donor will also be removed.');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="tab" value="donors">
                                    <input type="hidden" name="action" value="delete_donor">
                                    <input type="hidden" name="donor_id" value="<?= e($d['id']) ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php elseif ($tab === 'patients'): ?>
    <div class="card">
        <div class="card-header-row">
            <h2><?= $editRecord ? 'Edit Patient ' . e($editRecord['patient_code']) : 'Add New Patient' ?></h2>
            <?php if ($editRecord): ?>
                <a href="manage_records.php?tab=patients" class="btn btn-sm btn-secondary">Cancel Edit</a>
            <?php endif; ?>
        </div>
        <form method="post" action="manage_records.php?tab=patients" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="tab" value="patients">
            <input type="hidden" name="action" value="<?= $editRecord ? 'update_patient' : 'create_patient' ?>">
            <?php if ($editRecord): ?>
                <input type="hidden" name="patient_id" value="<?= e($editRecord['id']) ?>">
            <?php endif; ?>
            <div class="form-group">
                <label for="p_full_name">Full Name</label>
                <input type="text" id="p_full_name" name="full_name" value="<?= e($editRecord['full_name'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="p_bg">Blood Group</label>
                <?php $pBg = (string)($editRecord['blood_group'] ?? 'O+'); ?>
                <select id="p_bg" name="blood_group" required>
                    <?php foreach (BLOOD_GROUPS as $bg): ?>
                        <option value="<?= e($bg) ?>" <?= $pBg === $bg ? 'selected' : '' ?>><?= e($bg) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="p_dob">Date of Birth (optional)</label>
                <input type="date" id="p_dob" name="date_of_birth" value="<?= e($editRecord['date_of_birth'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label for="p_gender">Gender (optional)</label>
                <?php $pGender = (string)($editRecord['gender'] ?? ''); ?>
                <select id="p_gender" name="gender">
                    <option value="">Unspecified</option>
                    <option value="male" <?= $pGender === 'male' ? 'selected' : '' ?>>Male</option>
                    <option value="female" <?= $pGender === 'female' ? 'selected' : '' ?>>Female</option>
                    <option value="other" <?= $pGender === 'other' ? 'selected' : '' ?>>Other</option>
                </select>
            </div>
            <div class="form-group">
                <label for="p_phone">Phone (optional)</label>
                <input type="text" id="p_phone" name="phone" value="<?= e($editRecord['phone'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label for="p_hosp">Admitting Hospital (optional)</label>
                <?php $pHospId = (int)($editRecord['hospital_id'] ?? 0); ?>
                <select id="p_hosp" name="hospital_id">
                    <option value="">-- None --</option>
                    <?php foreach ($allHospitals as $h): ?>
                        <option value="<?= e($h['id']) ?>" <?= $pHospId === (int)$h['id'] ? 'selected' : '' ?>>
                            <?= e($h['hospital_code']) ?> - <?= e($h['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group full">
                <label for="p_notes">Medical Notes (optional)</label>
                <input type="text" id="p_notes" name="medical_notes" value="<?= e($editRecord['medical_notes'] ?? '') ?>">
            </div>
            <div class="form-group full">
                <button type="submit" class="btn btn-primary"><?= $editRecord ? 'Save Patient Changes' : 'Add Patient Record' ?></button>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="card-header-row">
            <h2>Manage Patients (<?= count($patients) ?>)</h2>
            <form method="get" action="manage_records.php" class="inline-form">
                <input type="hidden" name="tab" value="patients">
                <input type="text" name="search" value="<?= e($search) ?>" placeholder="Search code, name, phone..." style="width: 220px;">
                <button type="submit" class="btn btn-sm btn-secondary">Search</button>
                <?php if ($search !== ''): ?>
                    <a href="manage_records.php?tab=patients" class="btn btn-sm btn-secondary">Clear</a>
                <?php endif; ?>
            </form>
        </div>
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
                        <th>Admin Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$patients): ?>
                    <tr><td colspan="7" class="muted">No patient records found.</td></tr>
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
                            <div class="inline-form">
                                <a href="manage_records.php?tab=patients&amp;edit=<?= e($p['id']) ?>" class="btn btn-sm btn-secondary">Edit</a>
                                <form method="post" action="manage_records.php?tab=patients" class="inline-form"
                                      onsubmit="return confirm('Delete patient <?= e($p['full_name']) ?> (<?= e($p['patient_code']) ?>)? Any linked blood requests for this patient will also be removed.');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="tab" value="patients">
                                    <input type="hidden" name="action" value="delete_patient">
                                    <input type="hidden" name="patient_id" value="<?= e($p['id']) ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php else: ?>
    <div class="card">
        <div class="card-header-row">
            <h2><?= $editRecord ? 'Edit Hospital ' . e($editRecord['hospital_code']) : 'Add New Hospital' ?></h2>
            <?php if ($editRecord): ?>
                <a href="manage_records.php?tab=hospitals" class="btn btn-sm btn-secondary">Cancel Edit</a>
            <?php endif; ?>
        </div>
        <form method="post" action="manage_records.php?tab=hospitals" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="tab" value="hospitals">
            <input type="hidden" name="action" value="<?= $editRecord ? 'update_hospital' : 'create_hospital' ?>">
            <?php if ($editRecord): ?>
                <input type="hidden" name="hospital_id" value="<?= e($editRecord['id']) ?>">
            <?php endif; ?>
            <div class="form-group">
                <label for="h_name">Hospital Name</label>
                <input type="text" id="h_name" name="name" value="<?= e($editRecord['name'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="h_lic">License Number (optional)</label>
                <input type="text" id="h_lic" name="license_number" value="<?= e($editRecord['license_number'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label for="h_contact">Contact Person</label>
                <input type="text" id="h_contact" name="contact_person" value="<?= e($editRecord['contact_person'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="h_phone">Phone</label>
                <input type="text" id="h_phone" name="phone" value="<?= e($editRecord['phone'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="h_email">Email (optional)</label>
                <input type="email" id="h_email" name="email" value="<?= e($editRecord['email'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label for="h_city">City</label>
                <input type="text" id="h_city" name="city" value="<?= e($editRecord['city'] ?? '') ?>" required>
            </div>
            <div class="form-group full">
                <label for="h_addr">Address (optional)</label>
                <input type="text" id="h_addr" name="address" value="<?= e($editRecord['address'] ?? '') ?>">
            </div>
            <?php if ($editRecord): ?>
                <div class="form-group full">
                    <input type="hidden" name="is_verified" value="0">
                    <label class="checkbox-row">
                        <input type="checkbox" name="is_verified" value="1" <?= (int)$editRecord['is_verified'] ? 'checked' : '' ?>>
                        Verified partner hospital
                    </label>
                </div>
            <?php endif; ?>
            <div class="form-group full">
                <button type="submit" class="btn btn-primary"><?= $editRecord ? 'Save Hospital Changes' : 'Add Hospital Record' ?></button>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="card-header-row">
            <h2>Manage Hospitals (<?= count($hospitals) ?>)</h2>
            <form method="get" action="manage_records.php" class="inline-form">
                <input type="hidden" name="tab" value="hospitals">
                <input type="text" name="search" value="<?= e($search) ?>" placeholder="Search code, name, city..." style="width: 220px;">
                <button type="submit" class="btn btn-sm btn-secondary">Search</button>
                <?php if ($search !== ''): ?>
                    <a href="manage_records.php?tab=hospitals" class="btn btn-sm btn-secondary">Clear</a>
                <?php endif; ?>
            </form>
        </div>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Hospital</th>
                        <th>License</th>
                        <th>Contact</th>
                        <th>City</th>
                        <th>Status</th>
                        <th>Admin Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$hospitals): ?>
                    <tr><td colspan="7" class="muted">No hospital records found.</td></tr>
                <?php endif; ?>
                <?php foreach ($hospitals as $h): ?>
                    <tr>
                        <td><strong><?= e($h['hospital_code']) ?></strong></td>
                        <td>
                            <?= e($h['name']) ?>
                            <?php if (!empty($h['email'])): ?>
                                <br><span class="muted"><?= e($h['email']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= e($h['license_number'] ?? '-') ?></td>
                        <td><?= e($h['contact_person']) ?><br><span class="muted"><?= e($h['phone']) ?></span></td>
                        <td><?= e($h['city']) ?></td>
                        <td>
                            <?php if ((int)$h['is_verified']): ?>
                                <span class="badge badge-success">Verified</span>
                            <?php else: ?>
                                <span class="badge badge-warning">Unverified</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="inline-form">
                                <a href="manage_records.php?tab=hospitals&amp;edit=<?= e($h['id']) ?>" class="btn btn-sm btn-secondary">Edit</a>
                                <form method="post" action="manage_records.php?tab=hospitals" class="inline-form">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="tab" value="hospitals">
                                    <input type="hidden" name="action" value="toggle_verify_hospital">
                                    <input type="hidden" name="hospital_id" value="<?= e($h['id']) ?>">
                                    <input type="hidden" name="new_state" value="<?= (int)$h['is_verified'] ? '0' : '1' ?>">
                                    <button type="submit" class="btn btn-sm btn-secondary">
                                        <?= (int)$h['is_verified'] ? 'Unverify' : 'Verify' ?>
                                    </button>
                                </form>
                                <form method="post" action="manage_records.php?tab=hospitals" class="inline-form"
                                      onsubmit="return confirm('Delete hospital <?= e($h['name']) ?> (<?= e($h['hospital_code']) ?>)? Patients will be unlinked and hospital blood requests will be removed.');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="tab" value="hospitals">
                                    <input type="hidden" name="action" value="delete_hospital">
                                    <input type="hidden" name="hospital_id" value="<?= e($h['id']) ?>">
                                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php renderFooter(); ?>
