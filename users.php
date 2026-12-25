<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/layout.php';

$pdo  = ensureDatabaseReady();
$user = requireAuth($pdo, ['admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireValidCsrf('users.php');
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create_user') {
        $res = createUser($pdo, $_POST);
        if (!empty($res['success'])) {
            setFlash('success', 'Created user ' . $res['user_code'] . '.');
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not create user.']));
        }
    } elseif ($action === 'create_admin') {
        $res = createAdmin($pdo, $_POST);
        if (!empty($res['success'])) {
            setFlash('success', 'Created admin profile ' . $res['admin_code'] . '.');
        } else {
            setFlash('error', implode(' ', $res['errors'] ?? ['Could not create admin.']));
        }
    } elseif ($action === 'toggle_active') {
        $targetId = (int)($_POST['user_id'] ?? 0);
        $newState = (bool)(int)($_POST['new_state'] ?? 0);
        if ($targetId === (int)$user['id'] && !$newState) {
            setFlash('error', 'You cannot deactivate your own active admin account.');
        } else {
            setUserActive($pdo, $targetId, $newState);
            setFlash('success', 'User account status updated.');
        }
    } elseif ($action === 'change_password') {
        $targetId    = (int)($_POST['user_id'] ?? 0);
        $newPassword = (string)($_POST['new_password'] ?? '');
        $confirm     = (string)($_POST['confirm_password'] ?? '');
        if ($newPassword !== $confirm) {
            setFlash('error', 'New password and confirmation do not match.');
        } else {
            $res = updateUserPassword($pdo, $targetId, $newPassword);
            if (!empty($res['success'])) {
                setFlash('success', 'Updated password for user ' . $res['username'] . '.');
            } else {
                setFlash('error', implode(' ', $res['errors'] ?? ['Could not update password.']));
            }
        }
    }
    redirectTo('users.php');
}

$users  = listUsers($pdo);
$admins = listAdmins($pdo);

renderHeader('Users & Admin Management', 'users', $user);
?>

<div class="grid grid-2">
    <div class="card">
        <h2>Create System User</h2>
        <form method="post" action="users.php" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_user">
            <div class="form-group">
                <label for="u_username">Username</label>
                <input type="text" id="u_username" name="username" required>
            </div>
            <div class="form-group">
                <label for="u_password">Password (min 6 chars)</label>
                <input type="password" id="u_password" name="password" minlength="6" required>
            </div>
            <div class="form-group">
                <label for="u_role">Role</label>
                <select id="u_role" name="role">
                    <option value="user">User</option>
                    <option value="staff">Staff</option>
                    <option value="hospital">Hospital</option>
                    <option value="donor">Donor</option>
                    <option value="patient">Patient</option>
                    <option value="admin">Admin</option>
                </select>
            </div>
            <div class="form-group">
                <label for="u_email">Email (optional)</label>
                <input type="email" id="u_email" name="email">
            </div>
            <div class="form-group full">
                <button type="submit" class="btn btn-primary">Create User</button>
            </div>
        </form>
    </div>

    <div class="card">
        <h2>Create Admin Profile</h2>
        <form method="post" action="users.php" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_admin">
            <div class="form-group">
                <label for="a_name">Full Name</label>
                <input type="text" id="a_name" name="full_name" required>
            </div>
            <div class="form-group">
                <label for="a_username">Admin Username</label>
                <input type="text" id="a_username" name="username" required>
            </div>
            <div class="form-group">
                <label for="a_password">Password (min 6 chars)</label>
                <input type="password" id="a_password" name="password" minlength="6" required>
            </div>
            <div class="form-group">
                <label for="a_dept">Department (optional)</label>
                <input type="text" id="a_dept" name="department" placeholder="Operations">
            </div>
            <div class="form-group">
                <label for="a_phone">Phone (optional)</label>
                <input type="text" id="a_phone" name="phone">
            </div>
            <div class="form-group">
                <label for="a_email">Email (optional)</label>
                <input type="email" id="a_email" name="email">
            </div>
            <div class="form-group full">
                <label class="checkbox-row">
                    <input type="checkbox" name="is_super_admin" value="1">
                    Super Administrator
                </label>
            </div>
            <div class="form-group full">
                <button type="submit" class="btn btn-primary">Create Admin</button>
            </div>
        </form>
    </div>
</div>

<div class="grid grid-2">
    <div class="card">
        <h2>Users (<?= count($users) ?>)</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Username</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td><strong><?= e($u['user_code']) ?></strong></td>
                        <td>
                            <?= e($u['username']) ?>
                            <?php if (!empty($u['email'])): ?>
                                <br><span class="muted"><?= e($u['email']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge"><?= e($u['role']) ?></span></td>
                        <td>
                            <span class="badge <?= (int)$u['is_active'] ? 'badge-success' : 'badge-danger' ?>">
                                <?= (int)$u['is_active'] ? 'Active' : 'Inactive' ?>
                            </span>
                        </td>
                        <td>
                            <form method="post" action="users.php" class="inline-form">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="toggle_active">
                                <input type="hidden" name="user_id" value="<?= e($u['id']) ?>">
                                <input type="hidden" name="new_state" value="<?= (int)$u['is_active'] ? '0' : '1' ?>">
                                <button type="submit" class="btn btn-sm btn-secondary">
                                    <?= (int)$u['is_active'] ? 'Deactivate' : 'Activate' ?>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <h2>Change User Password</h2>
        <form method="post" action="users.php" class="form-grid">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="change_password">
            <div class="form-group">
                <label for="pw_user_id">Account</label>
                <select id="pw_user_id" name="user_id" required>
                    <?php foreach ($users as $u): ?>
                        <option value="<?= e($u['id']) ?>" <?= ((int)$u['id'] === (int)$user['id']) ? 'selected' : '' ?>>
                            <?= e($u['username']) ?> (<?= e($u['role']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="pw_new">New Password (min 6 chars)</label>
                <input type="password" id="pw_new" name="new_password" minlength="6" required>
            </div>
            <div class="form-group">
                <label for="pw_confirm">Confirm New Password</label>
                <input type="password" id="pw_confirm" name="confirm_password" minlength="6" required>
            </div>
            <div class="form-group full">
                <button type="submit" class="btn btn-primary">Update Password</button>
            </div>
        </form>
    </div>

    <div class="card">
        <h2>Admin Profiles (<?= count($admins) ?>)</h2>
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Full Name</th>
                        <th>Username</th>
                        <th>Department</th>
                        <th>Privilege</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($admins as $adm): ?>
                    <tr>
                        <td><strong><?= e($adm['admin_code']) ?></strong></td>
                        <td><?= e($adm['full_name']) ?></td>
                        <td><?= e($adm['username']) ?></td>
                        <td><?= e($adm['department'] ?? '-') ?></td>
                        <td>
                            <span class="badge <?= (int)$adm['is_super_admin'] ? 'badge-info' : '' ?>">
                                <?= (int)$adm['is_super_admin'] ? 'Super Admin' : 'Admin' ?>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php renderFooter(); ?>
