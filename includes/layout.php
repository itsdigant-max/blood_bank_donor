<?php
/**
 * Shared HTML layout helpers (header, navigation, flash alerts, footer).
 */

function renderHeader(string $pageTitle, string $activeNav = '', ?array $user = null): void
{
    if ($user && !isStaffOrAdmin($user)) {
        $navItems = [
            'dashboard'   => ['label' => 'User Portal', 'href' => 'index.php'],
            'blood_stock' => ['label' => 'Blood Availability', 'href' => 'blood_stock.php'],
        ];
    } else {
        $navItems = [
            'dashboard'      => ['label' => 'Dashboard', 'href' => 'index.php'],
            'donors'         => ['label' => 'Donors', 'href' => 'donors.php'],
            'donations'      => ['label' => 'Donations', 'href' => 'donations.php'],
            'blood_stock'    => ['label' => 'Blood Stock', 'href' => 'blood_stock.php'],
            'patients'       => ['label' => 'Patients', 'href' => 'patients.php'],
            'hospitals'      => ['label' => 'Hospitals', 'href' => 'hospitals.php'],
            'blood_requests' => ['label' => 'Blood Requests', 'href' => 'blood_requests.php'],
        ];
        if (isAdminUser($user)) {
            $navItems['manage_records'] = ['label' => 'Manage Records', 'href' => 'manage_records.php'];
            $navItems['users'] = ['label' => 'Users & Admin', 'href' => 'users.php'];
        }
        $navItems['setup'] = ['label' => 'Setup', 'href' => 'setup.php'];
    }

    $flash = getFlash();
    $cssVersion = @filemtime(__DIR__ . '/../assets/style.css') ?: '1';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php $fullTitle = str_starts_with($pageTitle, 'Life Line Blood Bank') ? $pageTitle : ($pageTitle . ' - Life Line Blood Bank'); ?>
    <title><?= e($fullTitle) ?></title>
    <link rel="icon" type="image/png" href="assets/logo-icon.png">
    <link rel="stylesheet" href="assets/style.css?v=<?= e($cssVersion) ?>">
</head>
<body>
<div class="live-bg" aria-hidden="true">
    <div class="live-bg-orb live-bg-orb-tl"></div>
    <div class="live-bg-orb live-bg-orb-br"></div>
    <div class="live-bg-rings">
        <span class="pulse-ring ring-1"></span>
        <span class="pulse-ring ring-2"></span>
        <span class="pulse-ring ring-3"></span>
    </div>
    <div class="live-bg-monitor">
        <div class="monitor-bars">
            <span class="m-bar b1"></span>
            <span class="m-bar b2"></span>
            <span class="m-bar b3"></span>
            <span class="m-bar b4"></span>
        </div>
    </div>
    <div class="live-bg-elements">
        <svg class="bg-heart h1" viewBox="0 0 32 30"><path d="M16 28.5S3 20.1 3 10.6C3 6.2 6.4 3 10.5 3c2.4 0 4.5 1.2 5.5 3 1-1.8 3.1-3 5.5-3C25.6 3 29 6.2 29 10.6c0 9.5-13 17.9-13 17.9z"/></svg>
        <svg class="bg-heart h2" viewBox="0 0 32 30"><path d="M16 28.5S3 20.1 3 10.6C3 6.2 6.4 3 10.5 3c2.4 0 4.5 1.2 5.5 3 1-1.8 3.1-3 5.5-3C25.6 3 29 6.2 29 10.6c0 9.5-13 17.9-13 17.9z"/></svg>
        <svg class="bg-drop d1" viewBox="0 0 24 32"><path d="M12 1.5C12 1.5 3 12.2 3 19.5a9 9 0 0 0 18 0C21 12.2 12 1.5 12 1.5z"/></svg>
        <svg class="bg-drop d2" viewBox="0 0 24 32"><path d="M12 1.5C12 1.5 3 12.2 3 19.5a9 9 0 0 0 18 0C21 12.2 12 1.5 12 1.5z"/></svg>
        <span class="bg-cross c1">+</span>
        <span class="bg-cross c2">+</span>
    </div>
    <canvas id="live-ecg-canvas" class="live-ecg-canvas"></canvas>
</div>
<header class="topbar">
    <div class="topbar-inner">
        <a href="index.php" class="brand" aria-label="Life Line Blood Bank Home">
            <img src="assets/logo.png" alt="Life Line Blood Bank" class="brand-logo" width="110" height="38">
        </a>
        <?php if ($user): ?>
            <nav class="nav-links" aria-label="Main Navigation">
                <?php foreach ($navItems as $key => $item): ?>
                    <a href="<?= e($item['href']) ?>"
                       class="nav-link <?= $activeNav === $key ? 'active' : '' ?>">
                        <?= e($item['label']) ?>
                    </a>
                <?php endforeach; ?>
            </nav>
            <div class="user-box">
                <span class="user-pill">
                    <?= e($user['username']) ?> (<?= e($user['role']) ?>)
                </span>
                <a href="logout.php" class="btn btn-sm btn-outline-light">Logout</a>
            </div>
        <?php else: ?>
            <nav class="nav-links">
                <a href="login.php" class="nav-link <?= $activeNav === 'login' ? 'active' : '' ?>">Login</a>
                <a href="register.php" class="nav-link <?= $activeNav === 'register' ? 'active' : '' ?>">Register</a>
                <a href="setup.php" class="nav-link <?= $activeNav === 'setup' ? 'active' : '' ?>">Setup</a>
            </nav>
        <?php endif; ?>
    </div>
</header>
<main class="container">
    <div class="page-head">
        <h1><?= e($pageTitle) ?></h1>
    </div>
    <?php if ($flash): ?>
        <div class="alert alert-<?= e($flash['type']) ?>">
            <?= e($flash['message']) ?>
        </div>
    <?php endif; ?>
    <?php
}

function getBloodGroupStyleClass(string $bloodGroup): string
{
    static $map = [
        'O+'  => 'bg-o-pos',
        'O-'  => 'bg-o-neg',
        'A+'  => 'bg-a-pos',
        'A-'  => 'bg-a-neg',
        'B+'  => 'bg-b-pos',
        'B-'  => 'bg-b-neg',
        'AB+' => 'bg-ab-pos',
        'AB-' => 'bg-ab-neg',
    ];
    return $map[$bloodGroup] ?? 'bg-a-pos';
}

function renderBloodGroupCards(array $inventory, bool $showStatus = true, bool $showFindDonors = true): void
{
    ?>
    <div class="blood-grid">
        <?php foreach ($inventory as $row): ?>
            <?php
            $bg          = (string)$row['blood_group'];
            $units       = (int)$row['available_units'];
            $unitsMl     = (int)$row['units_ml'];
            $threshold   = (int)$row['low_stock_threshold'];
            $donorsAvail = (int)($row['available_donors'] ?? 0);
            $isLow       = $units < $threshold;
            $styleClass  = getBloodGroupStyleClass($bg);
            ?>
            <article class="blood-card <?= e($styleClass) ?>">
                <div class="blood-badge-circle" aria-hidden="true"><?= e($bg) ?></div>
                <h3 class="blood-card-title"><?= e($bg) ?> Blood Group</h3>
                <p class="blood-card-donors">
                    <strong><?= e($donorsAvail) ?></strong>
                    <?= $donorsAvail === 1 ? 'donor available' : 'donors available' ?>
                </p>
                <div class="blood-card-stock">
                    <span>Stock: <strong><?= e($units) ?></strong> <?= $units === 1 ? 'unit' : 'units' ?></span>
                    <span class="blood-stock-sep">&middot;</span>
                    <span><?= e($unitsMl) ?> mL</span>
                </div>
                <?php if ($showStatus): ?>
                    <div class="blood-card-status">
                        <?php if ($isLow): ?>
                            <span class="badge badge-danger">Low Stock (&lt;<?= e($threshold) ?>)</span>
                        <?php else: ?>
                            <span class="badge badge-success">Adequate</span>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php if ($showFindDonors): ?>
                    <a href="donors.php?blood_group=<?= urlencode($bg) ?>&amp;eligible_only=1" class="blood-card-btn">
                        Find Donors &rarr;
                    </a>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
    <?php
}

function renderFooter(): void
{
    ?>
</main>
<?php $jsVersion = @filemtime(__DIR__ . '/../assets/live-bg.js') ?: '1'; ?>
<footer class="footer">
    <div class="container">
        Life Line Blood Bank &middot; Donor Management System &middot; PHP 8+ &amp; MySQL PDO
    </div>
</footer>
<script src="assets/live-bg.js?v=<?= e($jsVersion) ?>" defer></script>
</body>
</html>
    <?php
}
