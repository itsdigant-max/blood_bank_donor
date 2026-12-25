<?php
/**
 * Self-service User Portal (Donate Blood, Request Blood as Patient or Hospital)
 * for non-admin/non-staff registered users. Zero access to Manage Records or directory pages.
 */

function handleSelfServicePortalPost(PDO $pdo, array $user): never
{
    requireValidCsrf('index.php');
    $action = (string)($_POST['action'] ?? '');
    $portal = (string)($_POST['portal'] ?? 'donate');
    if (!in_array($portal, ['donate', 'patient_request', 'hospital_request'], true)) {
        $portal = 'donate';
    }

    if ($action === 'user_donate') {
        $res = submitUserBloodDonation($pdo, $user, $_POST);
        if (!empty($res['success'])) {
            setFlash(
                'success',
                'Thank you! Recorded donation #' . $res['donation_id'] . ' -> stock unit ' . $res['unit_code'] . ' (expires ' . $res['expires_on'] . ').'
            );
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not record donation.']));
        }
        redirectTo('index.php?portal=donate');
    } elseif ($action === 'user_patient_request') {
        $res = submitUserBloodRequest($pdo, $user, 'patient', $_POST);
        if (!empty($res['success'])) {
            $unitsText = $res['issued_units'] ? (' [' . implode(', ', $res['issued_units']) . ']') : '';
            setFlash(
                'success',
                'Blood request ' . $res['request_code'] . ' (' . $res['status'] . '): ' . $res['units_fulfilled'] . ' unit(s) issued' . $unitsText . '.'
            );
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not submit blood request.']));
        }
        redirectTo('index.php?portal=patient_request');
    } elseif ($action === 'user_hospital_request') {
        $res = submitUserBloodRequest($pdo, $user, 'hospital', $_POST);
        if (!empty($res['success'])) {
            $unitsText = $res['issued_units'] ? (' [' . implode(', ', $res['issued_units']) . ']') : '';
            setFlash(
                'success',
                'Blood request ' . $res['request_code'] . ' (' . $res['status'] . '): ' . $res['units_fulfilled'] . ' unit(s) issued' . $unitsText . '.'
            );
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not submit blood request.']));
        }
        redirectTo('index.php?portal=hospital_request');
    }

    setFlash('error', 'Unsupported action.');
    redirectTo('index.php?portal=' . $portal);
}

function renderSelfServicePortal(PDO $pdo, array $user): void
{
    $userId    = (int)$user['id'];
    $role      = (string)($user['role'] ?? 'user');
    $inventory = getInventory($pdo);

    $defaultPortal = match ($role) {
        'patient'  => 'patient_request',
        'hospital' => 'hospital_request',
        default    => 'donate',
    };
    $portal = (string)($_GET['portal'] ?? $defaultPortal);
    if (!in_array($portal, ['donate', 'patient_request', 'hospital_request'], true)) {
        $portal = 'donate';
    }

    $donor         = getDonorByUserId($pdo, $userId);
    $patient       = getPatientByUserId($pdo, $userId);
    $hospital      = getHospitalByUserId($pdo, $userId);
    $myDonations   = $donor ? listDonations($pdo, 100, (int)$donor['id']) : [];
    $myRequests    = listBloodRequests($pdo, ['requested_by_user_id' => $userId]);
    if (!$myRequests && $patient) {
        $myRequests = listBloodRequests($pdo, ['patient_id' => (int)$patient['id']]);
    } elseif (!$myRequests && $hospital) {
        $myRequests = listBloodRequests($pdo, ['hospital_id' => (int)$hospital['id']]);
    }
    $allHospitals     = listHospitals($pdo);
    $hospitalPatients = $hospital ? listPatients($pdo, ['hospital_id' => (int)$hospital['id']]) : [];

    renderHeader('User Blood Bank Portal', 'dashboard', $user);
    ?>

    <div class="grid grid-3" style="margin-bottom: 1.15rem;">
        <div class="stat-card">
            <div class="stat-label">Signed In As</div>
            <div class="stat-value" style="font-size: 1.3rem;"><?= e($user['username']) ?></div>
            <div class="stat-sub"><?= e($user['email'] ?? 'Verified user account') ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label">My Donations</div>
            <div class="stat-value"><?= count($myDonations) ?></div>
            <div class="stat-sub">
                <?php if ($donor): ?>
                    Group <?= e($donor['blood_group']) ?> &middot; Last: <?= e($donor['last_donation_date'] ?? 'Never') ?>
                <?php else: ?>
                    Complete Donor screening below to donate
                <?php endif; ?>
            </div>
        </div>
        <div class="stat-card">
            <div class="stat-label">My Blood Requests</div>
            <div class="stat-value"><?= count($myRequests) ?></div>
            <div class="stat-sub">Submitted as patient or hospital</div>
        </div>
    </div>

    <nav class="record-tabs" aria-label="User Services">
        <a href="index.php?portal=donate" class="record-tab <?= $portal === 'donate' ? 'active' : '' ?>">
            <span>Donate Blood</span>
        </a>
        <a href="index.php?portal=patient_request" class="record-tab <?= $portal === 'patient_request' ? 'active' : '' ?>">
            <span>Request Blood (Patient)</span>
        </a>
        <a href="index.php?portal=hospital_request" class="record-tab <?= $portal === 'hospital_request' ? 'active' : '' ?>">
            <span>Request Blood (Hospital)</span>
        </a>
    </nav>

    <?php if ($portal === 'donate'): ?>
        <?php $elig = $donor ? evaluateDonorRowEligibility($donor) : null; ?>
        <div class="card">
            <h2><?= $donor ? 'Donate Blood' : 'Donate Blood (Donor Profile &amp; Donation)' ?></h2>
            <?php if ($donor && $elig && !$elig['eligible']): ?>
                <div class="alert alert-info" style="margin-bottom: 0;">
                    You are currently not eligible to donate: <strong><?= e($elig['reason']) ?></strong>
                    <?php if (!empty($elig['next_eligible_date'])): ?>
                        Next eligible date: <strong><?= e($elig['next_eligible_date']) ?></strong>.
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <form method="post" action="index.php?portal=donate" class="form-grid">
                    <?= csrfField() ?>
                    <input type="hidden" name="portal" value="donate">
                    <input type="hidden" name="action" value="user_donate">
                    <?php if (!$donor): ?>
                        <div class="form-group">
                            <label for="d_name">Full Name</label>
                            <input type="text" id="d_name" name="full_name" required>
                        </div>
                        <div class="form-group">
                            <label for="d_phone">Phone</label>
                            <input type="text" id="d_phone" name="phone" required>
                        </div>
                        <div class="form-group">
                            <label for="d_dob">Date of Birth (Age 18&ndash;65)</label>
                            <input type="date" id="d_dob" name="date_of_birth" required>
                        </div>
                        <div class="form-group">
                            <label for="d_gender">Gender</label>
                            <select id="d_gender" name="gender" required>
                                <option value="male">Male</option>
                                <option value="female">Female</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="d_bg">Blood Group</label>
                            <select id="d_bg" name="blood_group" required>
                                <?php foreach (BLOOD_GROUPS as $bg): ?>
                                    <option value="<?= e($bg) ?>"><?= e($bg) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="d_weight">Weight (kg, min 45)</label>
                            <input type="number" id="d_weight" name="weight_kg" step="0.1" min="45" required>
                        </div>
                        <div class="form-group">
                            <label for="d_city">City</label>
                            <input type="text" id="d_city" name="city" required>
                        </div>
                        <div class="form-group">
                            <label for="d_addr">Address (optional)</label>
                            <input type="text" id="d_addr" name="address">
                        </div>
                    <?php endif; ?>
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
                        <label for="storage_location">Donation Center (optional)</label>
                        <input type="text" id="storage_location" name="storage_location" placeholder="e.g. Main Center">
                    </div>
                    <div class="form-group full">
                        <label for="d_notes">Notes (optional)</label>
                        <input type="text" id="d_notes" name="notes">
                    </div>
                    <div class="form-group full">
                        <button type="submit" class="btn btn-primary">Donate Blood &amp; Add to Blood Stock</button>
                    </div>
                </form>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>My Donation History (<?= count($myDonations) ?>)</h2>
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
                    <?php if (!$myDonations): ?>
                        <tr><td colspan="6" class="muted">You have not logged any donations yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($myDonations as $dn): ?>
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

    <?php elseif ($portal === 'patient_request'): ?>
        <div class="card">
            <h2>Request Blood as Patient</h2>
            <?php if (!$allHospitals): ?>
                <div class="alert alert-info" style="margin-bottom: 0;">
                    No hospitals are registered yet. Switch to the <strong>Request Blood (Hospital)</strong> tab or contact an administrator.
                </div>
            <?php else: ?>
                <form method="post" action="index.php?portal=patient_request" class="form-grid">
                    <?= csrfField() ?>
                    <input type="hidden" name="portal" value="patient_request">
                    <input type="hidden" name="action" value="user_patient_request">
                    <?php if (!$patient): ?>
                        <div class="form-group">
                            <label for="p_name">Patient Full Name</label>
                            <input type="text" id="p_name" name="patient_name" required>
                        </div>
                        <div class="form-group">
                            <label for="p_phone">Phone (optional)</label>
                            <input type="text" id="p_phone" name="phone">
                        </div>
                        <div class="form-group">
                            <label for="p_dob">Date of Birth (optional)</label>
                            <input type="date" id="p_dob" name="date_of_birth">
                        </div>
                        <div class="form-group">
                            <label for="p_gender">Gender (optional)</label>
                            <select id="p_gender" name="gender">
                                <option value="">Unspecified</option>
                                <option value="male">Male</option>
                                <option value="female">Female</option>
                                <option value="other">Other</option>
                            </select>
                        </div>
                    <?php else: ?>
                        <div class="form-group full">
                            <div class="muted">
                                Patient Profile: <strong><?= e($patient['patient_code']) ?></strong> &middot; <?= e($patient['full_name']) ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <div class="form-group">
                        <label for="pr_hosp">Hospital</label>
                        <select id="pr_hosp" name="hospital_id" required>
                            <option value="">-- Select Hospital --</option>
                            <?php foreach ($allHospitals as $h): ?>
                                <option value="<?= e($h['id']) ?>" <?= ($patient && (int)($patient['hospital_id'] ?? 0) === (int)$h['id']) ? 'selected' : '' ?>>
                                    <?= e($h['hospital_code']) ?> - <?= e($h['name']) ?> (<?= e($h['city']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="pr_bg">Required Blood Group</label>
                        <?php $patDefaultBg = (string)($patient['blood_group'] ?? 'O+'); ?>
                        <select id="pr_bg" name="blood_group" required>
                            <?php foreach (BLOOD_GROUPS as $bg): ?>
                                <option value="<?= e($bg) ?>" <?= $patDefaultBg === $bg ? 'selected' : '' ?>><?= e($bg) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="pr_units">Units Requested</label>
                        <input type="number" id="pr_units" name="units_requested" value="1" min="1" max="10" required>
                    </div>
                    <div class="form-group">
                        <label for="pr_urgency">Urgency</label>
                        <select id="pr_urgency" name="urgency">
                            <option value="routine">Routine</option>
                            <option value="urgent">Urgent</option>
                            <option value="emergency">Emergency</option>
                        </select>
                    </div>
                    <div class="form-group full">
                        <label for="pr_notes">Medical / Request Notes (optional)</label>
                        <input type="text" id="pr_notes" name="notes">
                    </div>
                    <div class="form-group full" style="flex-direction: row; gap: 1.5rem; flex-wrap: wrap;">
                        <label class="checkbox-row">
                            <input type="checkbox" name="allow_compatible" value="1" checked>
                            Allow ABO/Rh compatible donor blood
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

    <?php else: ?>
        <div class="card">
            <h2>Request Blood as Hospital</h2>
            <form method="post" action="index.php?portal=hospital_request" class="form-grid">
                <?= csrfField() ?>
                <input type="hidden" name="portal" value="hospital_request">
                <input type="hidden" name="action" value="user_hospital_request">
                <?php if (!$hospital): ?>
                    <div class="form-group">
                        <label for="hr_hname">Hospital Name</label>
                        <input type="text" id="hr_hname" name="hospital_name" required>
                    </div>
                    <div class="form-group">
                        <label for="hr_contact">Contact Person</label>
                        <input type="text" id="hr_contact" name="contact_person" required>
                    </div>
                    <div class="form-group">
                        <label for="hr_phone">Hospital Phone</label>
                        <input type="text" id="hr_phone" name="hospital_phone" required>
                    </div>
                    <div class="form-group">
                        <label for="hr_city">City</label>
                        <input type="text" id="hr_city" name="city" required>
                    </div>
                    <div class="form-group">
                        <label for="hr_lic">License Number (optional)</label>
                        <input type="text" id="hr_lic" name="license_number">
                    </div>
                    <div class="form-group">
                        <label for="hr_addr">Address (optional)</label>
                        <input type="text" id="hr_addr" name="address">
                    </div>
                <?php else: ?>
                    <div class="form-group full">
                        <div class="muted">
                            Hospital: <strong><?= e($hospital['hospital_code']) ?> - <?= e($hospital['name']) ?></strong>
                            (<?= (int)$hospital['is_verified'] ? 'Verified' : 'Pending Verification' ?>)
                        </div>
                    </div>
                <?php endif; ?>
                <?php if ($hospitalPatients): ?>
                    <div class="form-group">
                        <label for="hr_pat_select">Existing Hospital Patient (or enter new below)</label>
                        <select id="hr_pat_select" name="patient_id">
                            <option value="">-- Enter New Patient Name Below --</option>
                            <?php foreach ($hospitalPatients as $p): ?>
                                <option value="<?= e($p['id']) ?>">
                                    <?= e($p['patient_code']) ?> - <?= e($p['full_name']) ?> (<?= e($p['blood_group']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <div class="form-group">
                    <label for="hr_pname">Recipient Patient Name<?= $hospitalPatients ? ' (if new)' : '' ?></label>
                    <input type="text" id="hr_pname" name="patient_name" <?= $hospitalPatients ? '' : 'required' ?>>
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
                        Allow ABO/Rh compatible donor blood
                    </label>
                    <label class="checkbox-row">
                        <input type="checkbox" name="allow_partial" value="1" checked>
                        Queue request as pending if stock is currently low
                    </label>
                </div>
                <div class="form-group full">
                    <button type="submit" class="btn btn-primary">Submit Hospital Blood Request</button>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <?php if ($portal !== 'donate'): ?>
        <div class="card">
            <h2>My Submitted Blood Requests (<?= count($myRequests) ?>)</h2>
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
                    <?php if (!$myRequests): ?>
                        <tr><td colspan="9" class="muted">No blood requests submitted yet.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($myRequests as $req): ?>
                        <tr>
                            <td><strong><?= e($req['request_code']) ?></strong></td>
                            <td><?= e($req['patient_name']) ?></td>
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
    <?php endif; ?>

    <section class="stock-overview-section" style="margin-top: 1.25rem;">
        <div class="page-head" style="margin-bottom: 1rem;">
            <h2 style="margin: 0;">Blood Stock by Group</h2>
        </div>
        <?php renderBloodGroupCards($inventory, true, false); ?>
    </section>
    <?php
    renderFooter();
}
