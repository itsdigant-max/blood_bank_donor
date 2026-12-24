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

$userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();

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
            <label for="username">Username</label>
            <input type="text" id="username" name="username" required autofocus>
        </div>
        <div class="form-group full">
            <label for="password">Password</label>
            <input type="password" id="password" name="password" required>
        </div>
        <div class="form-group full">
            <button type="submit" class="btn btn-primary">Sign In</button>
        </div>
    </form>
</div>

<?php renderFooter(); ?>
