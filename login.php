<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo = ensureDatabaseReady();
if (currentUser()) {
    redirectTo('index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf('login.php');

    $username = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $auth = authenticateUser($pdo, $username, $password);

    if (!empty($auth['authenticated'])) {
        signInUser($auth['user']);
        setFlash('success', 'Welcome back, ' . $auth['user']['username'] . '.');
        redirectTo('index.php');
    }

    setFlash('error', $auth['error'] ?? 'Login failed.');
    redirectTo('login.php');
}

$userCount    = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
$prefillUser  = trim((string)($_GET['username'] ?? ''));
$resetEnabled = getAdminResetKey() !== '';

renderHeader('Sign In', 'login', null);
?>

<div class="card auth-box">
    <h2>Sign In to Life Line Blood Bank</h2>
    <?php if ($userCount === 0): ?>
        <div class="alert alert-info">
            No user accounts exist yet. <a href="setup.php">Run Setup</a> to create an initial admin or seed sample users.
        </div>
    <?php endif; ?>
    <form method="post" action="login.php" class="form-grid">
        <?= csrfField() ?>
        <div class="form-group full">
            <label for="username">Username or Email</label>
            <input type="text" id="username" name="username" value="<?= e($prefillUser) ?>" required autofocus>
        </div>
        <div class="form-group full">
            <label for="password">Password</label>
            <input type="password" id="password" name="password" required>
        </div>
        <div class="form-group full">
            <button type="submit" class="btn btn-primary">Sign In</button>
        </div>
    </form>
    <?php if ($resetEnabled): ?>
        <p style="margin-top: 1rem; margin-bottom: 0;">
            <a href="reset_password.php">Forgot password? Reset Admin Password</a>
        </p>
    <?php endif; ?>
    <hr style="border: 0; border-top: 1px solid rgba(252, 165, 165, 0.55); margin: 1.1rem 0 0.9rem;">
    <div style="font-size: 0.9rem; font-weight: 600; margin-bottom: 0.55rem; color: #7f1d1d;">
        New Visitor? Register with Email &amp; OTP:
    </div>
    <div class="inline-form">
        <a href="register.php?role=donor" class="btn btn-sm btn-secondary">Register as Donor</a>
        <a href="register.php?role=patient" class="btn btn-sm btn-secondary">Register as Patient</a>
        <a href="register.php?role=hospital" class="btn btn-sm btn-secondary">Register as Hospital</a>
    </div>
</div>

<?php renderFooter(); ?>
