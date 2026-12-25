<?php
/**
 * Reusable self-service submission handlers and forms for regular users
 * on Donations and Blood Requests pages (without record management privileges).
 */

function handleSelfDonatePost(PDO $pdo, array $user, string $redirectTarget = 'donations.php'): never
{
    $res = submitUserBloodDonation($pdo, $user, $_POST);
    if (!empty($res['success'])) {
        setFlash(
            'success',
            'Thank you! Recorded donation #' . $res['donation_id'] . ' -> stock unit ' . $res['unit_code'] . ' (expires ' . $res['expires_on'] . ').'
        );
    } else {
        setFlash('error', implode(' ', $res['errors'] ?? ['Could not record donation.']));
    }
    redirectTo($redirectTarget);
}

function handleSelfRequestPost(PDO $pdo, array $user, string $mode, string $redirectBase = 'blood_requests.php'): never
{
    $cleanMode = $mode === 'hospital' ? 'hospital' : 'patient';
    $res       = submitUserBloodRequest($pdo, $user, $cleanMode, $_POST);
    if (!empty($res['success'])) {
        $unitsText = $res['issued_units'] ? (' [' . implode(', ', $res['issued_units']) . ']') : '';
        setFlash(
            'success',
            'Request ' . $res['request_code'] . ' (' . $res['status'] . '): ' . $res['units_fulfilled'] . ' unit(s) issued' . $unitsText . '.'
        );
    } else {
        setFlash('error', implode(' ', $res['errors'] ?? ['Could not submit blood request.']));
    }
    redirectTo($redirectBase . '?mode=' . $cleanMode);
}

function renderSelfDonateCard(PDO $pdo, array $user, string $formAction = 'donations.php'): void
{
    $donor = getDonorByUserId($pdo, (int)$user['id']);
    $elig  = $donor ? evaluateDonorRowEligibility($donor) : null;
    ?>
    <div class="card">
        <h2><?= $donor ? 'Donate Blood' : 'Donate Blood (Register Donor Profile &amp; Donate)' ?></h2>
        <?php if ($donor && $elig && !$elig['eligible']): ?>
            <div class="alert alert-info" style="margin-bottom: 0;">
                You are currently not eligible to donate: <strong><?= e($elig['reason']) ?></strong>
                <?php if (!empty($elig['next_eligible_date'])): ?>
                    Next eligible date: <strong><?= e($elig['next_eligible_date']) ?></strong>.
                <?php endif; ?>
            </div>
        <?php else: ?>
            <form method="post" action="<?= e($formAction) ?>" class="form-grid">
                <?= csrfField() ?>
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
                <?php else: ?>
                    <div class="form-group full">
                        <div class="muted">
                            Donor Profile: <strong><?= e($donor['full_name']) ?></strong> (<?= e($donor['blood_group']) ?>) &middot; <?= e($donor['city']) ?>
                        </div>
                    </div>
                <?php endif; ?>
                <div class="form-group">
                    <label for="volume_ml">Volume (mL)</label>
                    <input type="number" id="volume_ml" name="volume_ml" value="450" min="100" max="600" required>
                </div>
                <div class="form-group">
                    <label for="hemoglobin">Hemoglobin g/dL (min 12.5 if measured)</label>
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
    <?php
}

function renderSelfBloodRequestCard(PDO $pdo, array $user, string $mode = 'patient', string $baseUrl = 'blood_requests.php'): void
{
    $userId           = (int)$user['id'];
    $cleanMode        = $mode === 'hospital' ? 'hospital' : 'patient';
    $patient          = getPatientByUserId($pdo, $userId);
    $hospital         = getHospitalByUserId($pdo, $userId);
    $allHospitals     = listHospitals($pdo);
    $hospitalPatients = $hospital ? listPatients($pdo, ['hospital_id' => (int)$hospital['id']]) : [];
    ?>
    <nav class="record-tabs" aria-label="Request Mode">
        <a href="<?= e($baseUrl) ?>?mode=patient" class="record-tab <?= $cleanMode === 'patient' ? 'active' : '' ?>">
            <span>Request as Patient</span>
        </a>
        <a href="<?= e($baseUrl) ?>?mode=hospital" class="record-tab <?= $cleanMode === 'hospital' ? 'active' : '' ?>">
            <span>Request as Hospital</span>
        </a>
    </nav>

    <div class="card">
        <h2><?= $cleanMode === 'hospital' ? 'Submit Blood Request as Hospital' : 'Submit Blood Request as Patient' ?></h2>

        <?php if ($cleanMode === 'patient'): ?>
            <?php if (!$allHospitals): ?>
                <div class="alert alert-info" style="margin-bottom: 0;">
                    No hospitals are registered yet. Switch to <strong>Request as Hospital</strong> or ask an administrator to register a hospital.
                </div>
            <?php else: ?>
                <form method="post" action="<?= e($baseUrl) ?>?mode=patient" class="form-grid">
                    <?= csrfField() ?>
                    <input type="hidden" name="mode" value="patient">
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
        <?php else: ?>
            <form method="post" action="<?= e($baseUrl) ?>?mode=hospital" class="form-grid">
                <?= csrfField() ?>
                <input type="hidden" name="mode" value="hospital">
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
                            Hospital Profile: <strong><?= e($hospital['hospital_code']) ?> - <?= e($hospital['name']) ?></strong>
                            (<?= (int)$hospital['is_verified'] ? 'Verified' : 'Pending Admin Verification' ?>)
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
        <?php endif; ?>
    </div>
    <?php
}
