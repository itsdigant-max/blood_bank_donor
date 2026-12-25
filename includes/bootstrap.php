<?php
/**
 * Shared application bootstrap: session, CSRF, escaping, flash messages, and auth guards.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/../donor_program.php';

function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['csrf_token'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

function verifyCsrfToken(): bool
{
    $posted = (string)($_POST['csrf_token'] ?? '');
    $stored = (string)($_SESSION['csrf_token'] ?? '');
    return $posted !== '' && $stored !== '' && hash_equals($stored, $posted);
}

function setFlash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function getFlash(): ?array
{
    if (empty($_SESSION['flash']) || !is_array($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

function redirectTo(string $location): never
{
    header('Location: ' . $location);
    exit;
}

function appDb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $pdo = getDB();
    return $pdo;
}

function ensureDatabaseReady(): PDO
{
    try {
        $pdo = appDb();
        if (!isDatabaseInitialized($pdo)) {
            redirectTo('setup.php');
        }
        ensurePortalSchema($pdo);
        return $pdo;
    } catch (Throwable $e) {
        setFlash('error', 'Database connection failed: ' . $e->getMessage());
        redirectTo('setup.php');
    }
}

function currentUser(): ?array
{
    return isset($_SESSION['user']) && is_array($_SESSION['user']) ? $_SESSION['user'] : null;
}

function signInUser(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user'] = [
        'id'        => (int)$user['id'],
        'user_code' => (string)$user['user_code'],
        'username'  => (string)$user['username'],
        'role'      => (string)$user['role'],
        'email'     => $user['email'] ?? null,
    ];
}

function signOutUser(): void
{
    unset($_SESSION['user']);
    session_regenerate_id(true);
}

function currentAdminId(PDO $pdo): ?int
{
    $user = currentUser();
    if (!$user) {
        return null;
    }
    $admin = getAdminByUserId($pdo, (int)$user['id']);
    return $admin ? (int)$admin['id'] : null;
}

function requireAuth(PDO $pdo, array $allowedRoles = []): array
{
    $user = currentUser();
    if (!$user) {
        setFlash('info', 'Please sign in to access the Blood Bank portal.');
        redirectTo('login.php');
    }

    // Re-verify account is still active in DB
    $stmt = $pdo->prepare('SELECT id, user_code, username, email, role, is_active FROM users WHERE id = ?');
    $stmt->execute([(int)$user['id']]);
    $fresh = $stmt->fetch();
    if (!$fresh || !(int)$fresh['is_active']) {
        signOutUser();
        setFlash('error', 'Your account session is no longer active.');
        redirectTo('login.php');
    }

    if ($allowedRoles && !in_array($fresh['role'], $allowedRoles, true)) {
        setFlash('error', 'You do not have permission to access that page.');
        redirectTo('index.php');
    }

    return $fresh;
}

function isAdminUser(?array $user): bool
{
    return $user !== null && ($user['role'] ?? '') === 'admin';
}

function isStaffOrAdmin(?array $user): bool
{
    return $user !== null && in_array(($user['role'] ?? ''), ['admin', 'staff'], true);
}

function requireAdminMutation(?array $user, string $redirectTarget): void
{
    if (!isAdminUser($user)) {
        setFlash('error', 'Only administrators can add, edit, or delete donor, patient, and hospital records.');
        redirectTo($redirectTarget);
    }
}

function requireValidCsrf(string $redirectTarget): void
{
    if (!verifyCsrfToken()) {
        setFlash('error', 'Invalid or expired security token. Please try again.');
        redirectTo($redirectTarget);
    }
}
