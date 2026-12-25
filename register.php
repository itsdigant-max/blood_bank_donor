<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo = ensureDatabaseReady();
if (currentUser()) {
    redirectTo('index.php');
}

$allowedRoles = ['donor', 'patient', 'hospital'];
$role         = (string)($_GET['role'] ?? ($_SESSION['pending_reg_otp']['role'] ?? 'donor'));
if (!in_array($role, $allowedRoles, true)) {
    $role = 'donor';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postRole = (string)($_POST['role'] ?? $role);
    if (!in_array($postRole, $allowedRoles, true)) {
        $postRole = 'donor';
    }
    requireValidCsrf('register.php?role=' . $postRole);

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'cancel_otp') {
        unset($_SESSION['pending_reg_otp'], $_SESSION['reg_form_old']);
        setFlash('info', 'Registration reset. Enter your details to request a new OTP.');
        redirectTo('register.php?role=' . $postRole);
    } elseif ($action === 'send_otp') {
        $_SESSION['reg_form_old'] = array_diff_key($_POST, array_flip(['password', 'confirm_password', 'csrf_token']));
        $res = initiateEmailOtpRegistration($pdo, $postRole, $_POST);
        if (!empty($res['success'])) {
            $_SESSION['pending_reg_otp'] = [
                'otp_id'   => (int)$res['otp_id'],
                'email'    => (string)$res['email'],
                'role'     => (string)$res['role'],
                'demo_otp' => $res['demo_otp'] ?? null,
            ];
            unset($_SESSION['reg_form_old']);
            if (!empty($res['demo_otp'])) {
                setFlash('info', 'OTP generated in Demo Mode (SMTP not configured on server). See your verification code below.');
            } else {
                setFlash('success', 'A 6-digit verification OTP was sent to ' . $res['email'] . '. Please check your inbox.');
            }
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not send OTP.']));
        }
        redirectTo('register.php?role=' . $postRole);
    } elseif ($action === 'verify_otp') {
        $pending = $_SESSION['pending_reg_otp'] ?? null;
        if (!is_array($pending) || empty($pending['otp_id']) || empty($pending['email'])) {
            setFlash('error', 'Verification session expired. Please submit your registration details again.');
            redirectTo('register.php?role=' . $postRole);
        }

        $otpCode = (string)($_POST['otp_code'] ?? '');
        $res     = verifyEmailOtpRegistration($pdo, (int)$pending['otp_id'], (string)$pending['email'], $otpCode);
        if (!empty($res['success']) && !empty($res['user'])) {
            unset($_SESSION['pending_reg_otp'], $_SESSION['reg_form_old']);
            signInUser($res['user']);
            setFlash('success', 'Email verified! Welcome to Life Line Blood Bank (' . ucfirst((string)$res['user']['role']) . ' Portal).');
            redirectTo('index.php');
        }

        setFlash('error', implode(' ', $res['errors'] ?? ['OTP verification failed.']));
        redirectTo('register.php?role=' . (string)$pending['role']);
    }
}

$pending   = $_SESSION['pending_reg_otp'] ?? null;
$hasPending = is_array($pending) && !empty($pending['otp_id']) && !empty($pending['email']);
$old       = $_SESSION['reg_form_old'] ?? [];
unset($_SESSION['reg_form_old']);

if ($hasPending) {
    $role = (string)$pending['role'];
}

$hospitals = listHospitals($pdo);

renderHeader('Create Account (Email & OTP)', 'register', null);
?>

<?php if (!$hasPending): ?>
    <nav class="record-tabs" aria-label="Registration Account Type">
        <a href="register.php?role=donor" class="record-tab <?= $role === 'donor' ? 'active' : '' ?>">
            <span>Register as Donor</span>
        </a>
        <a href="register.php?role=patient" class="record-tab <?= $role === 'patient' ? 'active' : '' ?>">
            <span>Register as Patient</span>
        </a>
        <a href="register.php?role=hospital" class="record-tab <?= $role === 'hospital' ? 'active' : '' ?>">
            <span>Register as Hospital</span>
        </a>
    </nav>
<?php endif; ?>

<?php if ($hasPending): ?>
    <div class="card auth-box">
        <h2>Verify Your Email (OTP)</h2>
        <p class="muted">
            Account type: <strong><?= e(ucfirst((string)$pending['role'])) ?></strong> &middot;
            Email: <strong><?= e($pending['email']) ?></strong>
        </p>

        <?php if (!empty($pending['demo_otp'])): ?>
            <div class="alert alert-info">
                <strong>Demo OTP Preview (SMTP email is not configured on this server):</strong><br>
                Your 6-digit verification code is <strong style="font-size: 1.15rem; letter-spacing: 0.12em;"><?= e($pending['demo_otp']) ?></strong>
                (valid for 10 minutes).
            </div>
        <?php endif; ?>

        <form method="post" action="register.php?role=<?= e($pending['role']) ?>" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="role" value="<?= e($pending['role']) ?>">
            <input type="hidden" name="action" value="verify_otp">
            <div class="form-group full">
                <label for="otp_code">Enter 6-Digit OTP</label>
                <input type="text" id="otp_code" name="otp_code" inputmode="numeric" pattern="\d{6}" maxlength="6"
                       placeholder="e.g. 123456" required autofocus>
            </div>
            <div class="form-group full">
                <button type="submit" class="btn btn-primary">Verify OTP &amp; Create Account</button>
            </div>
        </form>

        <form method="post" action="register.php?role=<?= e($pending['role']) ?>" style="margin-top: 0.75rem;">
            <?= csrfField() ?>
            <input type="hidden" name="role" value="<?= e($pending['role']) ?>">
            <input type="hidden" name="action" value="cancel_otp">
            <button type="submit" class="btn btn-sm btn-secondary">Use Different Details / Start Over</button>
        </form>
    </div>

<?php elseif ($role === 'donor'): ?>
    <div class="card">
        <h2>Register as Blood Donor</h2>
        <p class="muted">Verify your email with a 6-digit OTP to create your donor account and log donations.</p>
        <form method="post" action="register.php?role=donor" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="role" value="donor">
            <input type="hidden" name="action" value="send_otp">
            <div class="form-group">
                <label for="d_email">Email Address (used for login &amp; OTP)</label>
                <input type="email" id="d_email" name="email" value="<?= e($old['email'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="d_password">Password (min 6 chars)</label>
                <input type="password" id="d_password" name="password" minlength="6" required>
            </div>
            <div class="form-group">
                <label for="d_confirm">Confirm Password</label>
                <input type="password" id="d_confirm" name="confirm_password" minlength="6" required>
            </div>
            <div class="form-group">
                <label for="d_name">Full Name</label>
                <input type="text" id="d_name" name="full_name" value="<?= e($old['full_name'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="d_phone">Phone</label>
                <input type="text" id="d_phone" name="phone" value="<?= e($old['phone'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="d_dob">Date of Birth (Age 18&ndash;65)</label>
                <input type="date" id="d_dob" name="date_of_birth" value="<?= e($old['date_of_birth'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="d_gender">Gender</label>
                <?php $oldGender = (string)($old['gender'] ?? 'male'); ?>
                <select id="d_gender" name="gender" required>
                    <option value="male" <?= $oldGender === 'male' ? 'selected' : '' ?>>Male</option>
                    <option value="female" <?= $oldGender === 'female' ? 'selected' : '' ?>>Female</option>
                    <option value="other" <?= $oldGender === 'other' ? 'selected' : '' ?>>Other</option>
                </select>
            </div>
            <div class="form-group">
                <label for="d_bg">Blood Group</label>
                <?php $oldBg = (string)($old['blood_group'] ?? 'O+'); ?>
                <select id="d_bg" name="blood_group" required>
                    <?php foreach (BLOOD_GROUPS as $bg): ?>
                        <option value="<?= e($bg) ?>" <?= $oldBg === $bg ? 'selected' : '' ?>><?= e($bg) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="d_weight">Weight (kg, min 45)</label>
                <input type="number" id="d_weight" name="weight_kg" step="0.1" min="45" value="<?= e($old['weight_kg'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="d_hb">Hemoglobin g/dL (optional)</label>
                <input type="number" id="d_hb" name="hemoglobin" step="0.1" min="5" value="<?= e($old['hemoglobin'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label for="d_city">City</label>
                <input type="text" id="d_city" name="city" value="<?= e($old['city'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="d_addr">Address (optional)</label>
                <input type="text" id="d_addr" name="address" value="<?= e($old['address'] ?? '') ?>">
            </div>
            <div class="form-group full">
                <button type="submit" class="btn btn-primary">Send OTP to Email</button>
            </div>
        </form>
        <p style="margin-top: 0.9rem; margin-bottom: 0;">
            Already have an account? <a href="login.php">Sign In</a>
        </p>
    </div>

<?php elseif ($role === 'patient'): ?>
    <div class="card">
        <h2>Register as Patient (Request Blood)</h2>
        <p class="muted">Verify your email with a 6-digit OTP to create your patient account and submit blood requests.</p>
        <form method="post" action="register.php?role=patient" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="role" value="patient">
            <input type="hidden" name="action" value="send_otp">
            <div class="form-group">
                <label for="p_email">Email Address (used for login &amp; OTP)</label>
                <input type="email" id="p_email" name="email" value="<?= e($old['email'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="p_password">Password (min 6 chars)</label>
                <input type="password" id="p_password" name="password" minlength="6" required>
            </div>
            <div class="form-group">
                <label for="p_confirm">Confirm Password</label>
                <input type="password" id="p_confirm" name="confirm_password" minlength="6" required>
            </div>
            <div class="form-group">
                <label for="p_name">Full Name</label>
                <input type="text" id="p_name" name="full_name" value="<?= e($old['full_name'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="p_bg">Required Blood Group</label>
                <?php $oldBg = (string)($old['blood_group'] ?? 'O+'); ?>
                <select id="p_bg" name="blood_group" required>
                    <?php foreach (BLOOD_GROUPS as $bg): ?>
                        <option value="<?= e($bg) ?>" <?= $oldBg === $bg ? 'selected' : '' ?>><?= e($bg) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="p_phone">Phone (optional)</label>
                <input type="text" id="p_phone" name="phone" value="<?= e($old['phone'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label for="p_dob">Date of Birth (optional)</label>
                <input type="date" id="p_dob" name="date_of_birth" value="<?= e($old['date_of_birth'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label for="p_gender">Gender (optional)</label>
                <?php $oldGender = (string)($old['gender'] ?? ''); ?>
                <select id="p_gender" name="gender">
                    <option value="">Unspecified</option>
                    <option value="male" <?= $oldGender === 'male' ? 'selected' : '' ?>>Male</option>
                    <option value="female" <?= $oldGender === 'female' ? 'selected' : '' ?>>Female</option>
                    <option value="other" <?= $oldGender === 'other' ? 'selected' : '' ?>>Other</option>
                </select>
            </div>
            <div class="form-group">
                <label for="p_hosp">Admitting Hospital (optional)</label>
                <?php $oldHosp = (string)($old['hospital_id'] ?? ''); ?>
                <select id="p_hosp" name="hospital_id">
                    <option value="">-- Select Later --</option>
                    <?php foreach ($hospitals as $h): ?>
                        <option value="<?= e($h['id']) ?>" <?= $oldHosp === (string)$h['id'] ? 'selected' : '' ?>>
                            <?= e($h['hospital_code']) ?> - <?= e($h['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group full">
                <label for="p_notes">Medical Notes (optional)</label>
                <input type="text" id="p_notes" name="medical_notes" value="<?= e($old['medical_notes'] ?? '') ?>">
            </div>
            <div class="form-group full">
                <button type="submit" class="btn btn-primary">Send OTP to Email</button>
            </div>
        </form>
        <p style="margin-top: 0.9rem; margin-bottom: 0;">
            Already have an account? <a href="login.php">Sign In</a>
        </p>
    </div>

<?php else: ?>
    <div class="card">
        <h2>Register as Partner Hospital</h2>
        <p class="muted">Verify your email with a 6-digit OTP to create your hospital account, add patients, and submit blood requests.</p>
        <form method="post" action="register.php?role=hospital" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="role" value="hospital">
            <input type="hidden" name="action" value="send_otp">
            <div class="form-group">
                <label for="h_email">Hospital Email (used for login &amp; OTP)</label>
                <input type="email" id="h_email" name="email" value="<?= e($old['email'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="h_password">Password (min 6 chars)</label>
                <input type="password" id="h_password" name="password" minlength="6" required>
            </div>
            <div class="form-group">
                <label for="h_confirm">Confirm Password</label>
                <input type="password" id="h_confirm" name="confirm_password" minlength="6" required>
            </div>
            <div class="form-group">
                <label for="h_name">Hospital Name</label>
                <input type="text" id="h_name" name="name" value="<?= e($old['name'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="h_contact">Contact Person</label>
                <input type="text" id="h_contact" name="contact_person" value="<?= e($old['contact_person'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="h_phone">Phone</label>
                <input type="text" id="h_phone" name="phone" value="<?= e($old['phone'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="h_city">City</label>
                <input type="text" id="h_city" name="city" value="<?= e($old['city'] ?? '') ?>" required>
            </div>
            <div class="form-group">
                <label for="h_lic">License Number (optional)</label>
                <input type="text" id="h_lic" name="license_number" value="<?= e($old['license_number'] ?? '') ?>">
            </div>
            <div class="form-group full">
                <label for="h_addr">Address (optional)</label>
                <input type="text" id="h_addr" name="address" value="<?= e($old['address'] ?? '') ?>">
            </div>
            <div class="form-group full">
                <button type="submit" class="btn btn-primary">Send OTP to Email</button>
            </div>
        </form>
        <p style="margin-top: 0.9rem; margin-bottom: 0;">
            Already have an account? <a href="login.php">Sign In</a>
        </p>
    </div>
<?php endif; ?>

<?php renderFooter(); ?>
