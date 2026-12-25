<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo = ensureDatabaseReady();
if (currentUser()) {
    redirectTo('index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf('register.php');
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'cancel_otp') {
        unset($_SESSION['pending_reg_otp'], $_SESSION['reg_form_old']);
        setFlash('info', 'Registration reset. Enter your details to request a new OTP.');
        redirectTo('register.php');
    } elseif ($action === 'send_otp') {
        $_SESSION['reg_form_old'] = array_diff_key($_POST, array_flip(['password', 'confirm_password', 'csrf_token']));
        $res = initiateEmailOtpRegistration($pdo, 'user', $_POST);
        if (!empty($res['success'])) {
            $_SESSION['pending_reg_otp'] = [
                'otp_id'   => (int)$res['otp_id'],
                'email'    => (string)$res['email'],
                'role'     => 'user',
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
        redirectTo('register.php');
    } elseif ($action === 'verify_otp') {
        $pending = $_SESSION['pending_reg_otp'] ?? null;
        if (!is_array($pending) || empty($pending['otp_id']) || empty($pending['email'])) {
            setFlash('error', 'Verification session expired. Please submit your registration details again.');
            redirectTo('register.php');
        }

        $otpCode = (string)($_POST['otp_code'] ?? '');
        $res     = verifyEmailOtpRegistration($pdo, (int)$pending['otp_id'], (string)$pending['email'], $otpCode);
        if (!empty($res['success']) && !empty($res['user'])) {
            unset($_SESSION['pending_reg_otp'], $_SESSION['reg_form_old']);
            signInUser($res['user']);
            setFlash('success', 'Email verified! Welcome to Life Line Blood Bank. You can donate blood or submit a blood request below.');
            redirectTo('index.php');
        }

        setFlash('error', implode(' ', $res['errors'] ?? ['OTP verification failed.']));
        redirectTo('register.php');
    }
}

$pending    = $_SESSION['pending_reg_otp'] ?? null;
$hasPending = is_array($pending) && !empty($pending['otp_id']) && !empty($pending['email']);
$old        = $_SESSION['reg_form_old'] ?? [];
unset($_SESSION['reg_form_old']);

renderHeader('Register as User (Email & OTP)', 'register', null);
?>

<?php if ($hasPending): ?>
    <div class="card auth-box">
        <h2>Verify Your Email (OTP)</h2>
        <p class="muted">
            Email: <strong><?= e($pending['email']) ?></strong>
        </p>

        <?php if (!empty($pending['demo_otp'])): ?>
            <div class="alert alert-info">
                <strong>Demo OTP Preview (SMTP email is not configured on this server):</strong><br>
                Your 6-digit verification code is <strong style="font-size: 1.15rem; letter-spacing: 0.12em;"><?= e($pending['demo_otp']) ?></strong>
                (valid for 10 minutes).
            </div>
        <?php endif; ?>

        <form method="post" action="register.php" class="form-grid">
            <?= csrfField() ?>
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

        <form method="post" action="register.php" style="margin-top: 0.75rem;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="cancel_otp">
            <button type="submit" class="btn btn-sm btn-secondary">Use Different Details / Start Over</button>
        </form>
    </div>

<?php else: ?>
    <div class="card auth-box">
        <h2>Register as User</h2>
        <p class="muted">
            Create one user account using your email, password, and OTP verification. Once signed in, you can donate blood or request blood (as a patient or hospital).
        </p>
        <form method="post" action="register.php" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="send_otp">
            <div class="form-group full">
                <label for="u_full_name">Full Name</label>
                <input type="text" id="u_full_name" name="full_name" value="<?= e($old['full_name'] ?? '') ?>" required autofocus>
            </div>
            <div class="form-group full">
                <label for="u_email">Email Address (used for login &amp; OTP)</label>
                <input type="email" id="u_email" name="email" value="<?= e($old['email'] ?? '') ?>" required>
            </div>
            <div class="form-group full">
                <label for="u_phone">Phone (optional)</label>
                <input type="text" id="u_phone" name="phone" value="<?= e($old['phone'] ?? '') ?>">
            </div>
            <div class="form-group full">
                <label for="u_password">Password (min 6 chars)</label>
                <input type="password" id="u_password" name="password" minlength="6" required>
            </div>
            <div class="form-group full">
                <label for="u_confirm">Confirm Password</label>
                <input type="password" id="u_confirm" name="confirm_password" minlength="6" required>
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
