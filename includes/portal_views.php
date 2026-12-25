<?php
/**
 * Self-service portal handlers and views for Donor, Patient, and Hospital users.
 */

function handleSelfServicePortalPost(PDO $pdo, array $user): never
{
    requireValidCsrf('index.php');
    $role   = (string)($user['role'] ?? '');
    $action = (string)($_POST['action'] ?? '');

    if ($role === 'donor' && $action === 'self_donate') {
        $donor = getDonorByUserId($pdo, (int)$user['id']);
        if (!$donor) {
            setFlash('error', 'Your donor profile could not be found.');
            redirectTo('index.php');
        }
        $volumeMl = (int)($_POST['volume_ml'] ?? 450);
        $hbRaw    = trim((string)($_POST['hemoglobin'] ?? ''));
        $hb       = $hbRaw !== '' ? (float)$hbRaw : null;
        $dateRaw  = trim((string)($_POST['collected_on'] ?? ''));
        $location = trim((string)($_POST['storage_location'] ?? ''));
        $notes    = trim((string)($_POST['notes'] ?? ''));

        $res = recordDonation(
            $pdo,
            (int)$donor['id'],
            $volumeMl,
            $hb,
            $notes !== '' ? $notes : null,
            null,
            $location !== '' ? $location : 'Donor Self-Logged',
            $dateRaw !== '' ? $dateRaw : null
        );
        if (!empty($res['success'])) {
            setFlash(
                'success',
                'Thank you! Recorded donation #' . $res['donation_id'] . ' -> stock unit ' . $res['unit_code'] . ' (expires ' . $res['expires_on'] . ').'
            );
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not record donation.']));
        }
    } elseif ($role === 'patient' && $action === 'self_request_blood') {
        $patient = getPatientByUserId($pdo, (int)$user['id']);
        if (!$patient) {
            setFlash('error', 'Your patient profile could not be found.');
            redirectTo('index.php');
        }
        $res = requestBlood($pdo, [
            'patient_id'           => (int)$patient['id'],
            'hospital_id'          => (int)($_POST['hospital_id'] ?? 0),
            'blood_group'          => (string)($_POST['blood_group'] ?? $patient['blood_group']),
            'units_requested'      => (int)($_POST['units_requested'] ?? 1),
            'urgency'              => (string)($_POST['urgency'] ?? 'routine'),
            'allow_compatible'     => !empty($_POST['allow_compatible']),
            'allow_partial'        => !empty($_POST['allow_partial']),
            'requested_by_user_id' => (int)$user['id'],
            'notes'                => $_POST['notes'] ?? null,
        ]);
        if (!empty($res['success'])) {
            $unitsText = $res['issued_units'] ? (' [' . implode(', ', $res['issued_units']) . ']') : '';
            setFlash(
                'success',
                'Blood request ' . $res['request_code'] . ' (' . $res['status'] . '): ' . $res['units_fulfilled'] . ' unit(s) issued' . $unitsText . '.'
            );
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not submit blood request.']));
        }
    } elseif ($role === 'hospital' && $action === 'hospital_add_patient') {
        $hospital = getHospitalByUserId($pdo, (int)$user['id']);
        if (!$hospital) {
            setFlash('error', 'Your hospital profile could not be found.');
            redirectTo('index.php');
        }
        $input                = $_POST;
        $input['hospital_id'] = (int)$hospital['id'];
        $res                  = registerPatient($pdo, $input);
        setFlash(
            !empty($res['success']) ? 'success' : 'error',
            !empty($res['success'])
                ? 'Registered patient ' . $res['patient_code'] . ' under ' . $hospital['name'] . '.'
                : implode(' ', $res['errors'] ?? ['Could not register patient.'])
        );
    } elseif ($role === 'hospital' && $action === 'hospital_request_blood') {
        $hospital = getHospitalByUserId($pdo, (int)$user['id']);
        if (!$hospital) {
            setFlash('error', 'Your hospital profile could not be found.');
            redirectTo('index.php');
        }
        $patientId = (int)($_POST['patient_id'] ?? 0);
        $pat       = getPatientById($pdo, $patientId);
        if (!$pat || (int)($pat['hospital_id'] ?? 0) !== (int)$hospital['id']) {
            setFlash('error', 'Please select a patient registered under your hospital.');
            redirectTo('index.php');
        }
        $res = requestBlood($pdo, [
            'patient_id'           => $patientId,
            'hospital_id'          => (int)$hospital['id'],
            'blood_group'          => (string)($_POST['blood_group'] ?? $pat['blood_group']),
            'units_requested'      => (int)($_POST['units_requested'] ?? 1),
            'urgency'              => (string)($_POST['urgency'] ?? 'routine'),
            'allow_compatible'     => !empty($_POST['allow_compatible']),
            'allow_partial'        => !empty($_POST['allow_partial']),
            'requested_by_user_id' => (int)$user['id'],
            'notes'                => $_POST['notes'] ?? null,
        ]);
        if (!empty($res['success'])) {
            $unitsText = $res['issued_units'] ? (' [' . implode(', ', $res['issued_units']) . ']') : '';
            setFlash(
                'success',
                'Blood request ' . $res['request_code'] . ' (' . $res['status'] . '): ' . $res['units_fulfilled'] . ' unit(s) issued' . $unitsText . '.'
            );
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not submit blood request.']));
        }
    } else {
        setFlash('error', 'Unsupported action.');
    }

    redirectTo('index.php');
}

function renderSelfServicePortal(PDO $pdo, array $user): void
{
    $role      = (string)($user['role'] ?? '');
    $inventory = getInventory($pdo);

    if ($role === 'donor') {
        $donor = getDonorByUserId($pdo, (int)$user['id']);
        renderHeader('Donor Self-Service Portal', 'dashboard', $user);
        if (!$donor) {
            ?>
            <div class="card">
                <h2>Donor Profile Unavailable</h2>
                <p class="muted">Your donor profile was not found or was removed by an administrator.</p>
            </div>
            <?php
            renderFooter();
            return;
        }
        $elig      = evaluateDonorRowEligibility($donor);
        $donations = listDonations($pdo, 100, (int)$donor['id']);
        ?>
        <div class="grid grid-3" style="margin-bottom: 1.15rem;">
            <div class="stat-card">
                <div class="stat-label">Donor Profile</div>
                <div class="stat-value"><?= e($donor['blood_group']) ?></div>
                <div class="stat-sub"><?= e($donor['full_name']) ?> &middot; <?= e($donor['city']) ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Eligibility Status</div>
                <div class="stat-value"><?= $elig['eligible'] ? 'Eligible' : 'Waiting' ?></div>
                <div class="stat-sub">
                    <?= e($elig['reason']) ?>
                    <?php if (!empty($elig['next_eligible_date'])): ?>
                        (Next: <?= e($elig['next_eligible_date']) ?>)
                    <?php endif; ?>
                </div>
            </div>
            <div class="stat-card">
                <div class="stat-label">My Donations</div>
                <div class="stat-value"><?= count($donations) ?></div>
                <div class="stat-sub">Last donation: <?= e($donor['last_donation_date'] ?? 'Never') ?></div>
            </div>
        </div>

        <div class="card">
            <h2>Donate Blood</h2>
            <?php if ($elig['eligible']): ?>
                <form method="post" action="index.php" class="form-grid">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="self_donate">
                    <div class="form-group">
                        <label for="volume_ml">Volume (mL)</label>
                        <input type="number" id="volume_ml" name="volume_ml" value="450" min="100" max="600" required>
                    </div>
                    <div class="form-group">
                        <label for="hemoglobin">Hemoglobin g/dL (optional, min 12.5)</label>
                        <input type="number" id="hemoglobin" name="hemoglobin" step="0.1" min="5" value="<?= e($donor['hemoglobin'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label for="collected_on">Collection Date</label>
                        <input type="date" id="collected_on" name="collected_on" value="<?= e(date('Y-m-d')) ?>">
                    </div>
                    <div class="form-group">
                        <label for="storage_location">Donation Center / Storage (optional)</label>
                        <input type="text" id="storage_location" name="storage_location" placeholder="e.g. Main Center">
                    </div>
                    <div class="form-group full">
                        <label for="notes">Notes (optional)</label>
                        <input type="text" id="notes" name="notes">
                    </div>
                    <div class="form-group full">
                        <button type="submit" class="btn btn-primary">Donate Blood &amp; Add to Blood Stock</button>
                    </div>
                </form>
            <?php else: ?>
                <div class="alert alert-info" style="margin-bottom: 0;">
                    You are currently not eligible to donate: <strong><?= e($elig['reason']) ?></strong>
                    <?php if (!empty($elig['next_eligible_date'])): ?>
                        Next eligible date: <strong><?= e($elig['next_eligible_date']) ?></strong>.
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>My Donation History (<?= count($donations) ?>)</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Date</th>
                            <th>Group</th>
                            <th>Volume</th>
                            <th>Hemoglobin</th>
                            <th>Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php if (!$donations): ?>
                        <tr><td colspan="6" class="muted">You have not logged any donations yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($donations as $dn): ?>
                        <tr>
                            <td>#<?= e($dn['id']) ?></td>
                            <td><?= e($dn['donation_date']) ?></td>
                            <td><span class="badge badge-blood"><?= e($dn['blood_group']) ?></span></td>
                            <td><?= e($dn['volume_ml']) ?> mL</td>
                            <td><?= $dn['hemoglobin'] !== null ? e($dn['hemoglobin']) . ' g/dL' : '-' ?></td>
                            <td><?= e($dn['notes'] ?? '-') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php
    } elseif ($role === 'patient') {
        $patient   = getPatientByUserId($pdo, (int)$user['id']);
        $hospitals = listHospitals($pdo);
        renderHeader('Patient Blood Request Portal', 'dashboard', $user);
        if (!$patient) {
            ?>
            <div class="card">
                <h2>Patient Profile Unavailable</h2>
                <p class="muted">Your patient profile was not found or was removed by an administrator.</p>
            </div>
            <?php
            renderFooter();
            return;
        }
        $requests = listBloodRequests($pdo, ['patient_id' => (int)$patient['id']]);
        ?>
        <div class="grid grid-3" style="margin-bottom: 1.15rem;">
            <div class="stat-card">
                <div class="stat-label">Patient Code</div>
                <div class="stat-value"><?= e($patient['patient_code']) ?></div>
                <div class="stat-sub"><?= e($patient['full_name']) ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Blood Group</div>
                <div class="stat-value"><?= e($patient['blood_group']) ?></div>
                <div class="stat-sub">Hospital: <?= e($patient['hospital_name'] ?? 'Any registered hospital') ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">My Blood Requests</div>
                <div class="stat-value"><?= count($requests) ?></div>
                <div class="stat-sub">Tracked in real time</div>
            </div>
        </div>

        <div class="card">
            <h2>Request Blood</h2>
            <?php if (!$hospitals): ?>
                <div class="alert alert-info" style="margin-bottom: 0;">
                    No partner hospitals are registered yet. A hospital or administrator must register a hospital before submitting a request.
                </div>
            <?php else: ?>
                <form method="post" action="index.php" class="form-grid">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="self_request_blood">
                    <div class="form-group">
                        <label for="hospital_id">Hospital</label>
                        <select id="hospital_id" name="hospital_id" required>
                            <option value="">-- Select Hospital --</option>
                            <?php foreach ($hospitals as $h): ?>
                                <option value="<?= e($h['id']) ?>" <?= ((int)($patient['hospital_id'] ?? 0) === (int)$h['id']) ? 'selected' : '' ?>>
                                    <?= e($h['hospital_code']) ?> - <?= e($h['name']) ?> (<?= e($h['city']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="blood_group">Required Blood Group</label>
                        <select id="blood_group" name="blood_group" required>
                            <?php foreach (BLOOD_GROUPS as $bg): ?>
                                <option value="<?= e($bg) ?>" <?= ($patient['blood_group'] === $bg) ? 'selected' : '' ?>><?= e($bg) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="units_requested">Units Requested</label>
                        <input type="number" id="units_requested" name="units_requested" value="1" min="1" max="10" required>
                    </div>
                    <div class="form-group">
                        <label for="urgency">Urgency</label>
                        <select id="urgency" name="urgency">
                            <option value="routine">Routine</option>
                            <option value="urgent">Urgent</option>
                            <option value="emergency">Emergency</option>
                        </select>
                    </div>
                    <div class="form-group full">
                        <label for="notes">Notes (optional)</label>
                        <input type="text" id="notes" name="notes">
                    </div>
                    <div class="form-group full" style="flex-direction: row; gap: 1.5rem; flex-wrap: wrap;">
                        <label class="checkbox-row">
                            <input type="checkbox" name="allow_compatible" value="1" checked>
                            Allow ABO/Rh compatible donor blood if exact match is short
                        </label>
                        <label class="checkbox-row">
                            <input type="checkbox" name="allow_partial" value="1" checked>
                            Queue request as pending if stock is currently low
                        </label>
                    </div>
                    <div class="form-group full">
                        <button type="submit" class="btn btn-primary">Submit Blood Request</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>My Blood Requests (<?= count($requests) ?>)</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Request</th>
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
                        <tr><td colspan="8" class="muted">No blood requests submitted yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($requests as $req): ?>
                        <tr>
                            <td><strong><?= e($req['request_code']) ?></strong></td>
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
        <?php
    } elseif ($role === 'hospital') {
        $hospital = getHospitalByUserId($pdo, (int)$user['id']);
        renderHeader('Hospital Blood Request Portal', 'dashboard', $user);
        if (!$hospital) {
            ?>
            <div class="card">
                <h2>Hospital Profile Unavailable</h2>
                <p class="muted">Your hospital profile was not found or was removed by an administrator.</p>
            </div>
            <?php
            renderFooter();
            return;
        }
        $hospitalPatients = listPatients($pdo, ['hospital_id' => (int)$hospital['id']]);
        $requests         = listBloodRequests($pdo, ['hospital_id' => (int)$hospital['id']]);
        ?>
        <div class="grid grid-4" style="margin-bottom: 1.15rem;">
            <div class="stat-card">
                <div class="stat-label">Hospital Code</div>
                <div class="stat-value"><?= e($hospital['hospital_code']) ?></div>
                <div class="stat-sub"><?= e($hospital['name']) ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Verification</div>
                <div class="stat-value"><?= (int)$hospital['is_verified'] ? 'Verified' : 'Pending' ?></div>
                <div class="stat-sub"><?= e($hospital['city']) ?> &middot; <?= e($hospital['contact_person']) ?></div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Hospital Patients</div>
                <div class="stat-value"><?= count($hospitalPatients) ?></div>
                <div class="stat-sub">Patients linked to your hospital</div>
            </div>
            <div class="stat-card">
                <div class="stat-label">Blood Requests</div>
                <div class="stat-value"><?= count($requests) ?></div>
                <div class="stat-sub">Submitted by your hospital</div>
            </div>
        </div>

        <div class="grid grid-2">
            <div class="card">
                <h2>Add Patient for <?= e($hospital['name']) ?></h2>
                <form method="post" action="index.php" class="form-grid">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="hospital_add_patient">
                    <div class="form-group">
                        <label for="hp_name">Patient Full Name</label>
                        <input type="text" id="hp_name" name="full_name" required>
                    </div>
                    <div class="form-group">
                        <label for="hp_bg">Blood Group</label>
                        <select id="hp_bg" name="blood_group" required>
                            <?php foreach (BLOOD_GROUPS as $bg): ?>
                                <option value="<?= e($bg) ?>"><?= e($bg) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="hp_phone">Phone (optional)</label>
                        <input type="text" id="hp_phone" name="phone">
                    </div>
                    <div class="form-group">
                        <label for="hp_gender">Gender (optional)</label>
                        <select id="hp_gender" name="gender">
                            <option value="">Unspecified</option>
                            <option value="male">Male</option>
                            <option value="female">Female</option>
                            <option value="other">Other</option>
                        </select>
                    </div>
                    <div class="form-group full">
                        <label for="hp_notes">Medical Notes (optional)</label>
                        <input type="text" id="hp_notes" name="medical_notes">
                    </div>
                    <div class="form-group full">
                        <button type="submit" class="btn btn-primary">Register Patient</button>
                    </div>
                </form>
            </div>

            <div class="card">
                <h2>Request Blood for Patient</h2>
                <?php if (!$hospitalPatients): ?>
                    <div class="alert alert-info" style="margin-bottom: 0;">
                        Register a patient on the left first, then submit a blood request for that patient.
                    </div>
                <?php else: ?>
                    <form method="post" action="index.php" class="form-grid">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="hospital_request_blood">
                        <div class="form-group">
                            <label for="hr_patient">Patient</label>
                            <select id="hr_patient" name="patient_id" required>
                                <option value="">-- Select Patient --</option>
                                <?php foreach ($hospitalPatients as $p): ?>
                                    <option value="<?= e($p['id']) ?>">
                                        <?= e($p['patient_code']) ?> - <?= e($p['full_name']) ?> (<?= e($p['blood_group']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="hr_bg">Required Blood Group</label>
                            <select id="hr_bg" name="blood_group" required>
                                <?php foreach (BLOOD_GROUPS as $bg): ?>
                                    <option value="<?= e($bg) ?>"><?= e($bg) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="hr_units">Units Requested</label>
                            <input type="number" id="hr_units" name="units_requested" value="1" min="1" max="20" required>
                        </div>
                        <div class="form-group">
                            <label for="hr_urgency">Urgency</label>
                            <select id="hr_urgency" name="urgency">
                                <option value="routine">Routine</option>
                                <option value="urgent">Urgent</option>
                                <option value="emergency">Emergency</option>
                            </select>
                        </div>
                        <div class="form-group full">
                            <label for="hr_notes">Notes (optional)</label>
                            <input type="text" id="hr_notes" name="notes">
                        </div>
                        <div class="form-group full" style="flex-direction: row; gap: 1.5rem; flex-wrap: wrap;">
                            <label class="checkbox-row">
                                <input type="checkbox" name="allow_compatible" value="1" checked>
                                Allow compatible donor units
                            </label>
                            <label class="checkbox-row">
                                <input type="checkbox" name="allow_partial" value="1" checked>
                                Queue request if stock is short
                            </label>
                        </div>
                        <div class="form-group full">
                            <button type="submit" class="btn btn-primary">Submit Blood Request</button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <h2>Hospital Blood Requests (<?= count($requests) ?>)</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Request</th>
                            <th>Patient</th>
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
                        <tr><td colspan="8" class="muted">No blood requests submitted yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($requests as $req): ?>
                        <tr>
                            <td><strong><?= e($req['request_code']) ?></strong></td>
                            <td><?= e($req['patient_name']) ?> <span class="muted">(<?= e($req['patient_code']) ?>)</span></td>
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
        <?php
    } else {
        renderHeader('Member Portal', 'dashboard', $user);
    }
    ?>
    <section class="stock-overview-section" style="margin-top: 1.25rem;">
        <div class="page-head" style="margin-bottom: 1rem;">
            <h2 style="margin: 0;">Blood Stock by Group</h2>
        </div>
        <?php renderBloodGroupCards($inventory, true, false); ?>
    </section>
    <?php
    renderFooter();
}
