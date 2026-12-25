<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo = ensureDatabaseReady();
if (currentUser()) {
    redirectTo('users.php');
}

$configuredKey = getAdminResetKey();
if ($configuredKey === '') {
    http_response_code(403);
    renderHeader('Password Reset Unavailable', 'login', null);
    ?>
    <div class="card auth-box">
        <h2>Password Reset Disabled</h2>
        <p class="muted">
            One-time admin password recovery is not currently enabled on this server.
        </p>
        <a href="login.php" class="btn btn-secondary">Back to Login</a>
    </div>
    <?php
    renderFooter();
    exit;
}

$expectedHash = hash('sha256', $configuredKey);
$isVerified   = isset($_SESSION['verified_reset_key_hash'])
    && hash_equals($expectedHash, (string)$_SESSION['verified_reset_key_hash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf('reset_password.php');
    $step = (string)($_POST['step'] ?? '');

    if ($step === 'verify_key') {
        $submittedKey = trim((string)($_POST['recovery_key'] ?? ''));
        if ($submittedKey !== '' && hash_equals($configuredKey, $submittedKey)) {
            $_SESSION['verified_reset_key_hash'] = $expectedHash;
            setFlash('success', 'Recovery key verified. Choose your account and enter a new password below.');
        } else {
            unset($_SESSION['verified_reset_key_hash']);
            setFlash('error', 'Invalid recovery key.');
        }
        redirectTo('reset_password.php');
    } elseif ($step === 'set_password') {
        if (!$isVerified) {
            setFlash('error', 'Please verify the recovery key first.');
            redirectTo('reset_password.php');
        }

        $targetId    = (int)($_POST['user_id'] ?? 0);
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirm     = (string)($_POST['confirm_password'] ?? '');

        if ($newPassword !== $confirm) {
            setFlash('error', 'New password and confirmation do not match.');
            redirectTo('reset_password.php');
        }

        $res = updateUserPassword($pdo, $targetId, $newPassword, true);
        if (!empty($res['success'])) {
            markAdminResetKeyUsed($configuredKey);
            unset($_SESSION['verified_reset_key_hash']);
            setFlash('success', 'Password updated for "' . $res['username'] . '". Sign in below with your new password.');
            redirectTo('login.php?username=' . urlencode((string)$res['username']));
        }

        setFlash('error', implode(' ', $res['errors'] ?? ['Could not update password.']));
        redirectTo('reset_password.php');
    }
}

$users = $isVerified ? listUsers($pdo) : [];

renderHeader('Reset Login Password', 'login', null);
?>

<div class="card auth-box">
    <?php if (!$isVerified): ?>
        <h2>Reset Admin Password</h2>
        <p class="muted">Enter the one-time recovery key to unlock password reset.</p>
        <form method="post" action="reset_password.php" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="step" value="verify_key">
            <div class="form-group full">
                <label for="recovery_key">Recovery Key</label>
                <input type="password" id="recovery_key" name="recovery_key" required autofocus>
            </div>
            <div class="form-group full">
                <button type="submit" class="btn btn-primary">Verify Recovery Key</button>
            </div>
        </form>
    <?php else: ?>
        <h2>Enter New Password</h2>
        <?php if (!$users): ?>
            <div class="alert alert-info">
                No accounts exist yet. <a href="setup.php">Run Setup</a> to create an admin account.
            </div>
        <?php else: ?>
            <?php
            $defaultUserId = (int)($users[0]['id'] ?? 0);
            foreach ($users as $u) {
                if (($u['role'] ?? '') === 'admin') {
                    $defaultUserId = (int)$u['id'];
                    break;
                }
            }
            ?>
            <form method="post" action="reset_password.php" class="form-grid">
                <?= csrfField() ?>
                <input type="hidden" name="step" value="set_password">
                <div class="form-group full">
                    <label for="user_id">Select Account (your exact username)</label>
                    <select id="user_id" name="user_id" required>
                        <?php foreach ($users as $u): ?>
                            <option value="<?= e($u['id']) ?>" <?= ((int)$u['id'] === $defaultUserId) ? 'selected' : '' ?>>
                                <?= e($u['username']) ?> (<?= e($u['role']) ?><?= !empty($u['email']) ? ' - ' . e($u['email']) : '' ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group full">
                    <label for="new_password">New Password (min 6 chars)</label>
                    <input type="password" id="new_password" name="new_password" minlength="6" required autofocus>
                </div>
                <div class="form-group full">
                    <label for="confirm_password">Confirm New Password</label>
                    <input type="password" id="confirm_password" name="confirm_password" minlength="6" required>
                </div>
                <div class="form-group full">
                    <button type="submit" class="btn btn-primary">Save New Password</button>
                </div>
            </form>
        <?php endif; ?>
    <?php endif; ?>
    <p style="margin-top: 1rem; margin-bottom: 0;">
        <a href="login.php">Back to Sign In</a>
    </p>
</div>

<?php renderFooter(); ?>
