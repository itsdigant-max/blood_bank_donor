<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo  = ensureDatabaseReady();
$user = requireAuth($pdo);

if (!isStaffOrAdmin($user)) {
    require_once __DIR__ . '/includes/portal_views.php';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        handleSelfServicePortalPost($pdo, $user);
    }
    renderSelfServicePortal($pdo, $user);
    exit;
}

$stats = getDashboardStats($pdo);
$recentDonations = listDonations($pdo, 5);
$recentRequests  = array_slice(listBloodRequests($pdo), 0, 5);

$extraTiles = [
    [
        'value' => number_format((int)$stats['total_donors']),
        'label' => 'Registered Donors',
        'color' => '#dc2626',
        'icon'  => '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M9 11a4 4 0 1 0-4-4 4 4 0 0 0 4 4zm0 2c-3.31 0-6 1.79-6 4v2h12v-2c0-2.21-2.69-4-6-4zm8.5-2.5a3 3 0 1 0-3-3 3 3 0 0 0 3 3zm0 2a6.4 6.4 0 0 0-2.18.38A4.78 4.78 0 0 1 17 16.5V19h5v-2c0-1.88-2.11-4.5-4.5-4.5z"/></svg>',
    ],
    [
        'value' => number_format((int)$stats['issued_units']),
        'label' => 'Lives Saved',
        'color' => '#e11d48',
        'icon'  => '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M12 21.35l-1.45-1.32C5.4 15.36 2 12.28 2 8.5 2 5.42 4.42 3 7.5 3c1.74 0 3.41.81 4.5 2.09C13.09 3.81 14.76 3 16.5 3 19.58 3 22 5.42 22 8.5c0 3.78-3.4 6.86-8.55 11.54L12 21.35z"/><path fill="none" stroke="#fff0f1" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="M5.5 11.5h3l1.7-3.6 2.6 6.4 1.7-2.8h4"/></svg>',
    ],
    [
        'value' => number_format((int)$stats['total_requests']),
        'label' => 'Blood Requests',
        'color' => '#15803d',
        'icon'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4.5h6a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1z"/><path d="M7.5 13h2.2l1.4-3.2 2 5.4 1.3-2.2h2.1"/></svg>',
    ],
    [
        'value' => number_format((int)$stats['cities_covered']),
        'label' => 'Cities Covered',
        'color' => '#06b6d4',
        'icon'  => '<svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 2a7 7 0 0 0-7 7c0 5.25 7 13 7 13s7-7.75 7-13a7 7 0 0 0-7-7zm0 9.5A2.5 2.5 0 1 1 14.5 9 2.5 2.5 0 0 1 12 11.5z"/></svg>',
    ],
];

renderHeader('Life Line Blood Bank Dashboard', 'dashboard', $user);
?>

<div class="grid grid-4">
    <div class="stat-card">
        <div class="stat-label">Available Stock</div>
        <div class="stat-value"><?= e($stats['available_units']) ?> unit(s)</div>
        <div class="stat-sub"><?= e($stats['available_ml']) ?> mL total &middot; <?= e($stats['expiring_soon']) ?> expiring in 7d</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Registered Donors</div>
        <div class="stat-value"><?= e($stats['total_donors']) ?></div>
        <div class="stat-sub"><?= e($stats['total_donations']) ?> total donations logged</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Patients &amp; Hospitals</div>
        <div class="stat-value"><?= e($stats['total_patients']) ?> / <?= e($stats['total_hospitals']) ?></div>
        <div class="stat-sub">Patients / partner hospitals</div>
    </div>
    <div class="stat-card">
        <div class="stat-label">Blood Requests</div>
        <div class="stat-value"><?= e($stats['fulfilled_requests']) ?> fulfilled</div>
        <div class="stat-sub"><?= e($stats['pending_requests']) ?> pending/partial &middot; <?= e($stats['low_stock_groups']) ?> low-stock groups</div>
    </div>
</div>

<div class="grid grid-4 impact-grid">
    <?php foreach ($extraTiles as $tile): ?>
        <div class="impact-card">
            <div class="impact-icon" style="color: <?= e($tile['color']) ?>;">
                <?= $tile['icon'] ?>
            </div>
            <div class="impact-value"><?= e($tile['value']) ?></div>
            <div class="impact-label"><?= e($tile['label']) ?></div>
        </div>
    <?php endforeach; ?>
</div>

<section class="stock-overview-section" style="margin-top: 1.25rem;">
    <div class="page-head" style="margin-bottom: 1rem;">
        <h2 style="margin: 0;">Blood Stock by Group</h2>
    </div>
    <?php renderBloodGroupCards($stats['inventory']); ?>
</section>

<div class="grid grid-2">
    <div class="card">
        <h2>Recent Donations</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Donor</th>
                        <th>Group</th>
                        <th>Volume</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$recentDonations): ?>
                    <tr><td colspan="4" class="muted">No donations recorded yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($recentDonations as $dn): ?>
                    <tr>
                        <td><?= e($dn['donation_date']) ?></td>
                        <td><?= e($dn['donor_name']) ?></td>
                        <td><span class="badge badge-blood"><?= e($dn['blood_group']) ?></span></td>
                        <td><?= e($dn['volume_ml']) ?> mL</td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2>Recent Blood Requests</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Patient</th>
                        <th>Group</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (!$recentRequests): ?>
                    <tr><td colspan="4" class="muted">No blood requests submitted yet.</td></tr>
                <?php endif; ?>
                <?php foreach ($recentRequests as $req): ?>
                    <tr>
                        <td><?= e($req['request_code']) ?></td>
                        <td><?= e($req['patient_name']) ?></td>
                        <td><span class="badge badge-blood"><?= e($req['blood_group']) ?></span></td>
                        <td><span class="badge badge-<?= e($req['status']) ?>"><?= e($req['status']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<section class="cta-banner">
    <div class="cta-copy">
        <h2>Ready to Save Lives?</h2>
        <p>Join thousands of donors who are making a difference every day. Your donation can save up to three lives!</p>
    </div>
    <div class="cta-actions">
        <a href="donors.php" class="cta-btn cta-btn-gold">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M12 21s-7-4.35-9.33-8.36C.8 9.43 2.55 5 6.5 5c2.24 0 4.02 1.15 5.5 3 1.48-1.85 3.26-3 5.5-3 3.95 0 5.7 4.43 3.83 7.64C19 16.65 12 21 12 21z"/>
            </svg>
            <span>Become a Donor</span>
        </a>
        <a href="blood_requests.php" class="cta-btn cta-btn-outline">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="12" cy="12" r="9"/>
                <path d="M12 8v8M8 12h8"/>
            </svg>
            <span>Request Blood</span>
        </a>
    </div>
</section>

<?php renderFooter(); ?>
