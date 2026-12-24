<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$user = currentUser();
$dbError = null;
$initialized = false;
$hasAdmins = false;
$pdo = null;

try {
    $pdo = appDb();
    $initialized = isDatabaseInitialized($pdo);
    if ($initialized) {
        $hasAdmins = (int)$pdo->query('SELECT COUNT(*) FROM admin')->fetchColumn() > 0;
    }
} catch (Throwable $e) {
    $dbError = $e->getMessage();
}

$lockedForNonAdmin = $initialized && $hasAdmins && (!$user || ($user['role'] ?? '') !== 'admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf('setup.php');

    if ($lockedForNonAdmin) {
        setFlash('error', 'An admin account already exists. Sign in as admin to run setup changes.');
        redirectTo('login.php');
    }

    try {
        $pdo = appDb();
        $adminUsername = trim((string)($_POST['admin_username'] ?? ''));
        $adminPassword = (string)($_POST['admin_password'] ?? '');
        $adminFullName = trim((string)($_POST['admin_full_name'] ?? 'System Administrator'));
        $adminEmail    = trim((string)($_POST['admin_email'] ?? ''));
        $seedSample    = !empty($_POST['seed_sample_data']);
        $threshold     = max(0, (int)($_POST['low_stock_threshold'] ?? 5));

        $hadAdminsBefore = $hasAdmins;
        $result = setupDonorProgram($pdo, [
            'low_stock_threshold' => $threshold,
            'admin_username'      => $adminUsername !== '' ? $adminUsername : null,
            'admin_password'      => $adminPassword !== '' ? $adminPassword : null,
            'admin_full_name'     => $adminFullName !== '' ? $adminFullName : 'System Administrator',
            'admin_email'         => $adminEmail !== '' ? $adminEmail : null,
            'seed_sample_data'    => $seedSample,
        ]);

        if (!$user && $adminUsername !== '' && $adminPassword !== '') {
            $auth = authenticateUser($pdo, $adminUsername, $adminPassword);
            if (!empty($auth['authenticated'])) {
                signInUser($auth['user']);
                setFlash('success', 'Setup completed across all 9 MySQL tables and signed in as ' . $adminUsername . '.');
                redirectTo('index.php');
            }
        }

        $msg = 'Database setup complete (' . count($result['tables']) . ' core tables verified).';
        if ($result['seeded']) {
            $msg .= ' Sample data seeded across all 9 tables.';
            if (!$result['admin_created'] && !$hadAdminsBefore) {
                $msg .= ' Demo admin account: bloodbank_admin / SeedAdmin!2026.';
            }
        }
        setFlash('success', $msg);
        redirectTo($user ? 'index.php' : 'login.php');
    } catch (Throwable $e) {
        setFlash('error', 'Setup failed: ' . $e->getMessage());
        redirectTo('setup.php');
    }
}

renderHeader('Program & Database Setup', 'setup', $user);
?>

<?php if ($dbError): ?>
    <div class="alert alert-error">
        Could not connect to MySQL: <?= e($dbError) ?>. Check <code>config/database.php</code> or environment variables (<code>DB_HOST</code>, <code>DB_NAME</code>, <code>DB_USER</code>, <code>DB_PASS</code>).
    </div>
<?php endif; ?>

<div class="card">
    <h2>MySQL 9-Table Schema Status</h2>
    <p class="muted">
        <code>setupDonorProgram(PDO $pdo)</code> creates and verifies all 9 tables:
        <code>users</code>, <code>admin</code>, <code>blood_groups</code>, <code>donors</code>,
        <code>hospitals</code>, <code>patients</code>, <code>donations</code>, <code>blood_stock</code>,
        and <code>blood_requests</code> (plus <code>unit_issues</code>).
    </p>
    <p>
        Current status:
        <?php if ($initialized): ?>
            <span class="badge badge-success">Initialized</span>
        <?php else: ?>
            <span class="badge badge-warning">Not initialized yet</span>
        <?php endif; ?>
    </p>
</div>

<?php if ($lockedForNonAdmin): ?>
    <div class="card">
        <h2>Administrator Sign-In Required</h2>
        <p>This database already has an administrator configured. Sign in as an admin to modify thresholds or seed data.</p>
        <a href="login.php" class="btn btn-primary">Go to Login</a>
    </div>
<?php else: ?>
    <div class="card">
        <h2>Run Setup &amp; Optional Seed</h2>
        <form method="post" action="setup.php" class="form-grid">
            <?= csrfField() ?>
            <div class="form-group">
                <label for="low_stock_threshold">Low-Stock Alert Threshold (units)</label>
                <input type="number" id="low_stock_threshold" name="low_stock_threshold" value="5" min="0" required>
            </div>
            <div class="form-group">
                <label for="admin_full_name">Initial Admin Full Name (optional)</label>
                <input type="text" id="admin_full_name" name="admin_full_name" placeholder="System Administrator">
            </div>
            <div class="form-group">
                <label for="admin_username">Initial Admin Username (optional)</label>
                <input type="text" id="admin_username" name="admin_username" placeholder="e.g. chief_admin">
            </div>
            <div class="form-group">
                <label for="admin_password">Initial Admin Password (min 6 chars)</label>
                <input type="password" id="admin_password" name="admin_password" minlength="6">
            </div>
            <div class="form-group">
                <label for="admin_email">Initial Admin Email (optional)</label>
                <input type="email" id="admin_email" name="admin_email" placeholder="admin@bloodbank.org">
            </div>
            <div class="form-group full">
                <label class="checkbox-row">
                    <input type="checkbox" name="seed_sample_data" value="1" <?= !$initialized ? 'checked' : '' ?>>
                    Seed initial sample records (admin, users, hospitals, patients, donors, donations, blood_stock, blood_requests)
                </label>
            </div>
            <div class="form-group full">
                <button type="submit" class="btn btn-primary">Initialize Blood Bank Database</button>
            </div>
        </form>
    </div>
<?php endif; ?>

<?php renderFooter(); ?>
