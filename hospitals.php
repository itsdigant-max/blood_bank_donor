<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo  = ensureDatabaseReady();
$user = requireAuth($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf('hospitals.php');
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'register') {
        $res = registerHospital($pdo, $_POST);
        if (!empty($res['success'])) {
            setFlash('success', 'Registered hospital ' . $res['hospital_code'] . '.');
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not register hospital.']));
        }
    } elseif ($action === 'toggle_verify') {
        $hospitalId = (int)($_POST['hospital_id'] ?? 0);
        $newState   = (bool)(int)($_POST['new_state'] ?? 0);
        verifyHospital($pdo, $hospitalId, $newState);
        setFlash('success', 'Hospital verification status updated.');
    }
    redirectTo('hospitals.php');
}

$hospitals = listHospitals($pdo);

renderHeader('Partner Hospitals', 'hospitals', $user);
?>

<div class="card">
    <h2>Register Hospital</h2>
    <form method="post" action="hospitals.php" class="form-grid">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="register">
        <div class="form-group">
            <label for="name">Hospital Name</label>
            <input type="text" id="name" name="name" required>
        </div>
        <div class="form-group">
            <label for="license_number">License Number (optional)</label>
            <input type="text" id="license_number" name="license_number">
        </div>
        <div class="form-group">
            <label for="contact_person">Contact Person</label>
            <input type="text" id="contact_person" name="contact_person" required>
        </div>
        <div class="form-group">
            <label for="phone">Phone</label>
            <input type="text" id="phone" name="phone" required>
        </div>
        <div class="form-group">
            <label for="email">Email (optional)</label>
            <input type="email" id="email" name="email">
        </div>
        <div class="form-group">
            <label for="city">City</label>
            <input type="text" id="city" name="city" required>
        </div>
        <div class="form-group full">
            <label for="address">Address (optional)</label>
            <input type="text" id="address" name="address">
        </div>
        <div class="form-group full">
            <button type="submit" class="btn btn-primary">Register Hospital</button>
        </div>
    </form>
</div>

<div class="card">
    <h2>Hospital Directory (<?= count($hospitals) ?>)</h2>
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Hospital</th>
                    <th>License</th>
                    <th>Contact</th>
                    <th>City</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$hospitals): ?>
                <tr><td colspan="7" class="muted">No hospitals registered yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($hospitals as $h): ?>
                <tr>
                    <td><strong><?= e($h['hospital_code']) ?></strong></td>
                    <td>
                        <?= e($h['name']) ?>
                        <?php if (!empty($h['email'])): ?>
                            <br><span class="muted"><?= e($h['email']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($h['license_number'] ?? '-') ?></td>
                    <td><?= e($h['contact_person']) ?><br><span class="muted"><?= e($h['phone']) ?></span></td>
                    <td><?= e($h['city']) ?></td>
                    <td>
                        <?php if ((int)$h['is_verified']): ?>
                            <span class="badge badge-success">Verified</span>
                        <?php else: ?>
                            <span class="badge badge-warning">Unverified</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <form method="post" action="hospitals.php" class="inline-form">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="toggle_verify">
                            <input type="hidden" name="hospital_id" value="<?= e($h['id']) ?>">
                            <input type="hidden" name="new_state" value="<?= (int)$h['is_verified'] ? '0' : '1' ?>">
                            <button type="submit" class="btn btn-sm btn-secondary">
                                <?= (int)$h['is_verified'] ? 'Unverify' : 'Verify' ?>
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php renderFooter(); ?>
