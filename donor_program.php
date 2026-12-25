<?php
/**
 * Blood Bank - Donor Program Setup & Service Functions (PHP 8+, MySQL, PDO)
 *
 * Covers all 9 core tables:
 *   users, admin, blood_groups, donors, hospitals, patients,
 *   donations, blood_stock, blood_requests (plus unit_issues).
 *
 * Usage:
 *   require 'donor_program.php';
 *   $pdo = getDB();
 *   setupDonorProgram($pdo, [
 *       'admin_username'   => 'chief_admin',
 *       'admin_password'   => 'ChangeMe!2026',
 *       'seed_sample_data' => true,
 *   ]);
 *   $result = registerDonor($pdo, [...]);
 */

const BLOOD_GROUPS = ['O-', 'O+', 'A-', 'A+', 'B-', 'B+', 'AB-', 'AB+'];

const COMPATIBLE_DONOR_TYPES = [
    'O-'  => ['O-'],
    'O+'  => ['O+', 'O-'],
    'A-'  => ['A-', 'O-'],
    'A+'  => ['A+', 'A-', 'O+', 'O-'],
    'B-'  => ['B-', 'O-'],
    'B+'  => ['B+', 'B-', 'O+', 'O-'],
    'AB-' => ['AB-', 'A-', 'B-', 'O-'],
    'AB+' => ['AB+', 'AB-', 'A+', 'A-', 'B+', 'B-', 'O+', 'O-'],
];

const DEFAULT_SHELF_LIFE_DAYS = 42;
const DEFAULT_LOW_STOCK_THRESHOLD = 5;

// ---------- 1. Database connection ----------
function getDB(array $config = []): PDO
{
    $fileConfig = [];
    $configPath = __DIR__ . '/config/database.php';
    if (is_file($configPath)) {
        $loaded = require $configPath;
        if (is_array($loaded)) {
            $fileConfig = $loaded;
        }
    }

    $merged  = array_merge($fileConfig, $config);
    $host    = (string)($merged['host'] ?? (getenv('DB_HOST') ?: 'localhost'));
    $port    = (int)($merged['port'] ?? (getenv('DB_PORT') ?: 3306));
    $db      = (string)($merged['db'] ?? (getenv('DB_NAME') ?: 'bloodbank'));
    $user    = (string)($merged['user'] ?? (getenv('DB_USER') ?: 'root'));
    $pass    = (string)($merged['pass'] ?? (getenv('DB_PASS') !== false ? getenv('DB_PASS') : ''));
    $charset = (string)($merged['charset'] ?? 'utf8mb4');

    if (!preg_match('/^[A-Za-z0-9_-]+$/', $db)) {
        throw new InvalidArgumentException('Invalid database name.');
    }

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    try {
        return new PDO("mysql:host=$host;port=$port;dbname=$db;charset=$charset", $user, $pass, $options);
    } catch (PDOException $e) {
        $driverCode  = $e->errorInfo[1] ?? null;
        $isUnknownDb = $driverCode === 1049 || str_contains($e->getMessage(), '[1049]');
        if (!$isUnknownDb) {
            throw $e;
        }

        // Fall back to creating the schema on fresh local setups (e.g., XAMPP) with CREATE DATABASE rights.
        $root = new PDO("mysql:host=$host;port=$port;charset=$charset", $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $root->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

        return new PDO("mysql:host=$host;port=$port;dbname=$db;charset=$charset", $user, $pass, $options);
    }
}

function isDatabaseInitialized(PDO $pdo): bool
{
    $required = ['users', 'admin', 'blood_groups', 'donors', 'hospitals', 'patients', 'donations', 'blood_stock', 'blood_requests'];
    $placeholders = implode(',', array_fill(0, count($required), '?'));
    $stmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name IN ($placeholders)
    ");
    $stmt->execute($required);
    return (int)$stmt->fetchColumn() === count($required);
}

function ensurePortalSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS email_otps (
            id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            email        VARCHAR(150) NOT NULL,
            role         ENUM('user','donor','patient','hospital') NOT NULL DEFAULT 'user',
            otp_hash     VARCHAR(255) NOT NULL,
            payload_json MEDIUMTEXT   NOT NULL,
            attempts     TINYINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at   DATETIME NOT NULL,
            verified_at  DATETIME NULL,
            created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_otp_email_role (email, role, expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $otpRoleCol = $pdo->query("
        SELECT COLUMN_TYPE
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'email_otps'
          AND column_name = 'role'
    ")->fetchColumn();
    if (is_string($otpRoleCol) && !str_contains($otpRoleCol, "'user'")) {
        $pdo->exec("
            ALTER TABLE email_otps
            MODIFY COLUMN role ENUM('user','donor','patient','hospital') NOT NULL DEFAULT 'user'
        ");
    }

    $roleCol = $pdo->query("
        SELECT COLUMN_TYPE
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'users'
          AND column_name = 'role'
    ")->fetchColumn();
    if (is_string($roleCol) && (!str_contains($roleCol, "'patient'") || !str_contains($roleCol, "'user'"))) {
        $pdo->exec("
            ALTER TABLE users
            MODIFY COLUMN role ENUM('admin','staff','user','donor','patient','hospital') NOT NULL DEFAULT 'user'
        ");
    }

    $patientUserCol = $pdo->query("
        SELECT COUNT(*)
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'patients'
          AND column_name = 'user_id'
    ")->fetchColumn();
    if ((int)$patientUserCol === 0) {
        $pdo->exec("
            ALTER TABLE patients
            ADD COLUMN user_id INT UNSIGNED NULL UNIQUE AFTER patient_code,
            ADD CONSTRAINT fk_patients_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        ");
    }

    $done = true;
}

// ---------- Internal helpers ----------
function normalizeBloodGroup(string $bloodGroup): ?string
{
    $normalized = strtoupper(str_replace(' ', '', trim($bloodGroup)));
    return in_array($normalized, BLOOD_GROUPS, true) ? $normalized : null;
}

function parseStrictIsoDate(string $value): ?DateTimeImmutable
{
    $trimmed = trim($value);
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
    if (!$dt || $dt->format('Y-m-d') !== $trimmed) {
        return null;
    }
    return $dt;
}

function runInTransaction(PDO $pdo, callable $fn): mixed
{
    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    try {
        $result = $fn();
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->commit();
        }
        return $result;
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function generateTempCode(): string
{
    return 'TMP-' . bin2hex(random_bytes(6));
}

function evaluateDonorRowEligibility(array $donor, ?DateTimeImmutable $asOf = null): array
{
    if (!(int)$donor['is_active']) {
        return ['eligible' => false, 'reason' => 'Donor account is inactive.'];
    }
    if ((int)($donor['is_deferred'] ?? 0) === 1) {
        $detail = !empty($donor['deferral_reason']) ? ' (' . $donor['deferral_reason'] . ')' : '';
        return ['eligible' => false, 'reason' => 'Donor is currently deferred' . $detail . '.'];
    }

    $today = $asOf ?? new DateTimeImmutable('today');

    if (!empty($donor['date_of_birth'])) {
        $dob = parseStrictIsoDate((string)$donor['date_of_birth']);
        if ($dob !== null) {
            $age = $dob->diff($today)->y;
            if ($age < 18 || $age > 65) {
                return ['eligible' => false, 'reason' => 'Donor must be between 18 and 65 years old.'];
            }
        }
    }

    if (empty($donor['last_donation_date'])) {
        return ['eligible' => true, 'reason' => 'First-time donor.'];
    }

    // Standard guideline: 90 days (3 months) for men/other, 120 days (4 months) for women
    $gapDays  = ($donor['gender'] ?? '') === 'female' ? 120 : 90;
    $nextDate = (new DateTimeImmutable((string)$donor['last_donation_date']))->modify("+$gapDays days");

    if ($today >= $nextDate) {
        return ['eligible' => true, 'reason' => 'Minimum gap satisfied.'];
    }

    return [
        'eligible'           => false,
        'reason'             => 'Too soon since last donation.',
        'next_eligible_date' => $nextDate->format('Y-m-d'),
    ];
}

// ---------- 2. Program setup: create all 9 tables + seed reference data ----------
function setupDonorProgram(PDO $pdo, array $options = []): array
{
    $lowStockThreshold = max(0, (int)($options['low_stock_threshold'] ?? DEFAULT_LOW_STOCK_THRESHOLD));

    // 1. users
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_code     VARCHAR(24)  NOT NULL UNIQUE,
            username      VARCHAR(50)  NOT NULL UNIQUE,
            email         VARCHAR(150) NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role          ENUM('admin','staff','user','donor','patient','hospital') NOT NULL DEFAULT 'user',
            is_active     TINYINT(1)   NOT NULL DEFAULT 1,
            created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_users_role (role, is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 2. admin
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS admin (
            id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            admin_code     VARCHAR(24)  NOT NULL UNIQUE,
            user_id        INT UNSIGNED NOT NULL UNIQUE,
            full_name      VARCHAR(100) NOT NULL,
            department     VARCHAR(80)  NULL,
            phone          VARCHAR(20)  NULL,
            is_super_admin TINYINT(1)   NOT NULL DEFAULT 0,
            created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 3. blood_groups
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS blood_groups (
            blood_group         VARCHAR(3) PRIMARY KEY,
            abo_group           ENUM('O','A','B','AB') NOT NULL,
            rh_factor           ENUM('+','-') NOT NULL,
            low_stock_threshold SMALLINT UNSIGNED NOT NULL DEFAULT 5,
            description         VARCHAR(150) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 4. donors
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS donors (
            id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id            INT UNSIGNED NULL UNIQUE,
            full_name          VARCHAR(100) NOT NULL,
            email              VARCHAR(150) NOT NULL UNIQUE,
            phone              VARCHAR(20)  NOT NULL,
            date_of_birth      DATE NOT NULL,
            gender             ENUM('male','female','other') NOT NULL,
            blood_group        VARCHAR(3)   NOT NULL,
            weight_kg          DECIMAL(5,2) NOT NULL,
            hemoglobin         DECIMAL(4,1) NULL,
            city               VARCHAR(80)  NOT NULL,
            address            VARCHAR(255) NULL,
            is_deferred        TINYINT(1)   NOT NULL DEFAULT 0,
            deferral_reason    VARCHAR(255) NULL,
            last_donation_date DATE NULL,
            is_active          TINYINT(1)   NOT NULL DEFAULT 1,
            created_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
            FOREIGN KEY (blood_group) REFERENCES blood_groups(blood_group),
            INDEX idx_group_city (blood_group, city)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 5. hospitals
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS hospitals (
            id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            hospital_code  VARCHAR(24)  NOT NULL UNIQUE,
            user_id        INT UNSIGNED NULL UNIQUE,
            name           VARCHAR(150) NOT NULL,
            license_number VARCHAR(60)  NULL UNIQUE,
            contact_person VARCHAR(100) NOT NULL,
            phone          VARCHAR(20)  NOT NULL,
            email          VARCHAR(150) NULL,
            address        VARCHAR(255) NULL,
            city           VARCHAR(80)  NOT NULL,
            is_verified    TINYINT(1)   NOT NULL DEFAULT 1,
            created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
            INDEX idx_hospitals_city (city)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 6. patients
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS patients (
            id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            patient_code  VARCHAR(24)  NOT NULL UNIQUE,
            user_id       INT UNSIGNED NULL UNIQUE,
            full_name     VARCHAR(100) NOT NULL,
            blood_group   VARCHAR(3)   NOT NULL,
            date_of_birth DATE NULL,
            gender        ENUM('male','female','other') NULL,
            phone         VARCHAR(20)  NULL,
            hospital_id   INT UNSIGNED NULL,
            medical_notes VARCHAR(255) NULL,
            created_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
            FOREIGN KEY (blood_group) REFERENCES blood_groups(blood_group),
            FOREIGN KEY (hospital_id) REFERENCES hospitals(id) ON DELETE SET NULL,
            INDEX idx_patients_group (blood_group)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 7. donations
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS donations (
            id                    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            donor_id              INT UNSIGNED NOT NULL,
            blood_group           VARCHAR(3)   NOT NULL,
            donation_date         DATE NOT NULL,
            volume_ml             SMALLINT UNSIGNED NOT NULL DEFAULT 350,
            hemoglobin            DECIMAL(4,1) NULL,
            collected_by_admin_id INT UNSIGNED NULL,
            notes                 VARCHAR(255) NULL,
            created_at            TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (donor_id) REFERENCES donors(id) ON DELETE CASCADE,
            FOREIGN KEY (blood_group) REFERENCES blood_groups(blood_group),
            FOREIGN KEY (collected_by_admin_id) REFERENCES admin(id) ON DELETE SET NULL,
            INDEX idx_donor_date (donor_id, donation_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 8. blood_stock
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS blood_stock (
            id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            unit_code        VARCHAR(24)  NOT NULL UNIQUE,
            donation_id      INT UNSIGNED NOT NULL UNIQUE,
            donor_id         INT UNSIGNED NOT NULL,
            blood_group      VARCHAR(3)   NOT NULL,
            volume_ml        SMALLINT UNSIGNED NOT NULL DEFAULT 350,
            collected_on     DATE NOT NULL,
            expires_on       DATE NOT NULL,
            storage_location VARCHAR(80)  NULL,
            status           ENUM('available','reserved','issued','expired','discarded') NOT NULL DEFAULT 'available',
            notes            VARCHAR(255) NULL,
            created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (donation_id) REFERENCES donations(id) ON DELETE CASCADE,
            FOREIGN KEY (donor_id) REFERENCES donors(id) ON DELETE CASCADE,
            FOREIGN KEY (blood_group) REFERENCES blood_groups(blood_group),
            INDEX idx_stock_avail (blood_group, status, expires_on)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 9. blood_requests (+ unit_issues allocation join table)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS blood_requests (
            id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            request_code         VARCHAR(24)  NOT NULL UNIQUE,
            patient_id           INT UNSIGNED NOT NULL,
            hospital_id          INT UNSIGNED NOT NULL,
            blood_group          VARCHAR(3)   NOT NULL,
            units_requested      SMALLINT UNSIGNED NOT NULL,
            units_fulfilled      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            urgency              ENUM('routine','urgent','emergency') NOT NULL DEFAULT 'routine',
            status               ENUM('pending','partially_fulfilled','fulfilled','cancelled') NOT NULL DEFAULT 'pending',
            requested_by_user_id INT UNSIGNED NULL,
            approved_by_admin_id INT UNSIGNED NULL,
            notes                VARCHAR(255) NULL,
            requested_at         TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
            FOREIGN KEY (hospital_id) REFERENCES hospitals(id) ON DELETE CASCADE,
            FOREIGN KEY (blood_group) REFERENCES blood_groups(blood_group),
            FOREIGN KEY (requested_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
            FOREIGN KEY (approved_by_admin_id) REFERENCES admin(id) ON DELETE SET NULL,
            INDEX idx_req_status (status, requested_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS unit_issues (
            id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            request_id         INT UNSIGNED NOT NULL,
            stock_id           INT UNSIGNED NOT NULL UNIQUE,
            issued_by_admin_id INT UNSIGNED NULL,
            issued_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (request_id) REFERENCES blood_requests(id) ON DELETE CASCADE,
            FOREIGN KEY (stock_id) REFERENCES blood_stock(id) ON DELETE CASCADE,
            FOREIGN KEY (issued_by_admin_id) REFERENCES admin(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Seed blood_groups idempotently
    $descriptions = [
        'O-'  => 'Universal RBC donor; can receive only O-',
        'O+'  => 'Most common blood group; compatible with Rh+ recipients',
        'A-'  => 'Can donate RBCs to A-, A+, AB-, AB+',
        'A+'  => 'Can donate RBCs to A+, AB+',
        'B-'  => 'Can donate RBCs to B-, B+, AB-, AB+',
        'B+'  => 'Can donate RBCs to B+, AB+',
        'AB-' => 'Universal plasma donor; RBC donor to AB-, AB+',
        'AB+' => 'Universal RBC recipient; plasma donor',
    ];
    $groupStmt = $pdo->prepare("
        INSERT IGNORE INTO blood_groups (blood_group, abo_group, rh_factor, low_stock_threshold, description)
        VALUES (?, ?, ?, ?, ?)
    ");
    foreach (BLOOD_GROUPS as $group) {
        $abo = substr($group, 0, -1);
        $rh  = substr($group, -1);
        $groupStmt->execute([$group, $abo, $rh, $lowStockThreshold, $descriptions[$group]]);
    }

    // Optional initial super-admin setup
    $adminCreated = false;
    $adminUser = trim((string)($options['admin_username'] ?? ''));
    $adminPass = (string)($options['admin_password'] ?? '');
    if ($adminUser !== '' || $adminPass !== '') {
        if ($adminUser === '' || $adminPass === '') {
            throw new InvalidArgumentException('Both admin_username and admin_password must be provided together.');
        }
        $check = $pdo->prepare('SELECT id FROM users WHERE username = ?');
        $check->execute([strtolower($adminUser)]);
        if (!$check->fetch()) {
            $res = createAdmin($pdo, [
                'full_name'      => (string)($options['admin_full_name'] ?? 'System Administrator'),
                'username'       => $adminUser,
                'password'       => $adminPass,
                'email'          => $options['admin_email'] ?? null,
                'department'     => 'Administration',
                'is_super_admin' => true,
            ]);
            if (!$res['success']) {
                throw new RuntimeException(implode(' ', $res['errors'] ?? ['Failed to create initial admin.']));
            }
            $adminCreated = true;
        }
    }

    // Optional sample seed data across all 9 tables
    $seeded = false;
    if (!empty($options['seed_sample_data'])) {
        $seeded = seedSampleData($pdo);
    }

    ensurePortalSchema($pdo);

    return [
        'success'       => true,
        'tables'        => ['users', 'admin', 'blood_groups', 'donors', 'hospitals', 'patients', 'donations', 'blood_stock', 'blood_requests'],
        'blood_groups'  => count(BLOOD_GROUPS),
        'admin_created' => $adminCreated,
        'seeded'        => $seeded,
    ];
}

// ---------- 3. Users & Admin management ----------
function createUser(PDO $pdo, array $d): array
{
    $username = strtolower(trim((string)($d['username'] ?? '')));
    $password = (string)($d['password'] ?? '');
    $role     = strtolower(trim((string)($d['role'] ?? 'donor')));
    $emailRaw = trim((string)($d['email'] ?? ''));
    $email    = $emailRaw !== '' ? strtolower($emailRaw) : null;

    $errors = [];
    if (!preg_match('/^[a-z0-9_.-]{3,50}$/', $username)) {
        $errors[] = 'username must be 3-50 characters (letters, digits, ., _, -).';
    }
    if (strlen($password) < 6 || trim($password) === '') {
        $errors[] = 'password must be at least 6 characters.';
    }
    if (!in_array($role, ['admin', 'staff', 'user', 'donor', 'patient', 'hospital'], true)) {
        $errors[] = 'Invalid role.';
    }
    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Invalid email address.';
    }
    if ($errors) {
        return ['success' => false, 'errors' => $errors];
    }

    return runInTransaction($pdo, function () use ($pdo, $username, $password, $role, $email): array {
        $dup = $pdo->prepare('SELECT id FROM users WHERE username = ?');
        $dup->execute([$username]);
        if ($dup->fetch()) {
            return ['success' => false, 'errors' => ['Username already exists.']];
        }
        if ($email !== null) {
            $dupEmail = $pdo->prepare('SELECT id FROM users WHERE email = ?');
            $dupEmail->execute([$email]);
            if ($dupEmail->fetch()) {
                return ['success' => false, 'errors' => ['Email already exists.']];
            }
        }

        $hash = password_hash($password, PASSWORD_DEFAULT);
        $pdo->prepare('INSERT INTO users (user_code, username, email, password_hash, role) VALUES (?, ?, ?, ?, ?)')
            ->execute([generateTempCode(), $username, $email, $hash, $role]);
        $userId = (int)$pdo->lastInsertId();
        $userCode = sprintf('USR-%04d', $userId);
        $pdo->prepare('UPDATE users SET user_code = ? WHERE id = ?')->execute([$userCode, $userId]);

        return ['success' => true, 'user_id' => $userId, 'user_code' => $userCode];
    });
}

function authenticateUser(PDO $pdo, string $username, string $password): array
{
    $normalized = strtolower(trim($username));
    if ($normalized === '' || $password === '') {
        return ['authenticated' => false, 'error' => 'Invalid username or password.'];
    }
    $stmt = $pdo->prepare('SELECT id, user_code, username, email, password_hash, role, is_active FROM users WHERE username = ? OR email = ? LIMIT 1');
    $stmt->execute([$normalized, $normalized]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, (string)$user['password_hash'])) {
        return ['authenticated' => false, 'error' => 'Invalid username or password.'];
    }
    if (!(int)$user['is_active']) {
        return ['authenticated' => false, 'error' => 'User account is inactive.'];
    }
    unset($user['password_hash']);
    return ['authenticated' => true, 'user' => $user];
}

function createAdmin(PDO $pdo, array $d): array
{
    $fullName = trim((string)($d['full_name'] ?? ''));
    if ($fullName === '') {
        return ['success' => false, 'errors' => ['full_name is required.']];
    }

    return runInTransaction($pdo, function () use ($pdo, $d, $fullName): array {
        $userId = isset($d['user_id']) ? (int)$d['user_id'] : 0;
        if ($userId > 0) {
            $u = $pdo->prepare('SELECT id, role FROM users WHERE id = ?');
            $u->execute([$userId]);
            $userRow = $u->fetch();
            if (!$userRow) {
                return ['success' => false, 'errors' => ['Referenced user not found.']];
            }
            if ($userRow['role'] !== 'admin') {
                return ['success' => false, 'errors' => ['User must have role admin.']];
            }
            $dupAdmin = $pdo->prepare('SELECT id FROM admin WHERE user_id = ?');
            $dupAdmin->execute([$userId]);
            if ($dupAdmin->fetch()) {
                return ['success' => false, 'errors' => ['Admin profile already exists for this user.']];
            }
        } else {
            $userRes = createUser($pdo, [
                'username' => $d['username'] ?? '',
                'password' => $d['password'] ?? '',
                'role'     => 'admin',
                'email'    => $d['email'] ?? null,
            ]);
            if (!$userRes['success']) {
                return $userRes;
            }
            $userId = (int)$userRes['user_id'];
        }

        $pdo->prepare('INSERT INTO admin (admin_code, user_id, full_name, department, phone, is_super_admin) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([
                generateTempCode(),
                $userId,
                $fullName,
                isset($d['department']) && trim((string)$d['department']) !== '' ? trim((string)$d['department']) : null,
                isset($d['phone']) && trim((string)$d['phone']) !== '' ? trim((string)$d['phone']) : null,
                !empty($d['is_super_admin']) ? 1 : 0,
            ]);
        $adminId = (int)$pdo->lastInsertId();
        $adminCode = sprintf('ADM-%04d', $adminId);
        $pdo->prepare('UPDATE admin SET admin_code = ? WHERE id = ?')->execute([$adminCode, $adminId]);

        return ['success' => true, 'admin_id' => $adminId, 'admin_code' => $adminCode, 'user_id' => $userId];
    });
}

// ---------- 4. Donors CRUD & screening ----------
function validateDonorInput(array $d): array
{
    $errors   = [];
    $required = ['full_name', 'email', 'phone', 'date_of_birth', 'gender', 'blood_group', 'weight_kg', 'city'];
    foreach ($required as $f) {
        if (trim((string)($d[$f] ?? '')) === '') {
            $errors[] = "$f is required.";
        }
    }
    if ($errors) {
        return ['errors' => $errors];
    }

    $email      = strtolower(trim((string)$d['email']));
    $gender     = strtolower(trim((string)$d['gender']));
    $bloodGroup = normalizeBloodGroup((string)$d['blood_group']);
    $weightKg   = (float)$d['weight_kg'];

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Invalid email address.';
    }
    if (!in_array($gender, ['male', 'female', 'other'], true)) {
        $errors[] = 'Invalid gender. Must be male, female, or other.';
    }
    if ($bloodGroup === null) {
        $errors[] = 'Invalid blood group.';
    }

    $dob   = parseStrictIsoDate((string)$d['date_of_birth']);
    $today = new DateTimeImmutable('today');
    if (!$dob) {
        $errors[] = 'Invalid date of birth (expected YYYY-MM-DD).';
    } elseif ($dob > $today) {
        $errors[] = 'Date of birth cannot be in the future.';
    } else {
        $age = $dob->diff($today)->y;
        if ($age < 18 || $age > 65) {
            $errors[] = 'Donor must be between 18 and 65 years old.';
        }
    }

    if ($weightKg < 45.0) {
        $errors[] = 'Minimum weight to donate is 45 kg.';
    }

    $hemoglobin = isset($d['hemoglobin']) && $d['hemoglobin'] !== '' ? (float)$d['hemoglobin'] : null;
    if ($hemoglobin !== null && $hemoglobin <= 0) {
        $errors[] = 'Hemoglobin must be greater than 0.';
    }

    if ($errors) {
        return ['errors' => $errors];
    }

    return [
        'errors' => [],
        'data'   => [
            'full_name'     => trim((string)$d['full_name']),
            'email'         => $email,
            'phone'         => trim((string)$d['phone']),
            'date_of_birth' => $dob->format('Y-m-d'),
            'gender'        => $gender,
            'blood_group'   => $bloodGroup,
            'weight_kg'     => $weightKg,
            'hemoglobin'    => $hemoglobin,
            'city'          => trim((string)$d['city']),
            'address'       => isset($d['address']) && trim((string)$d['address']) !== '' ? trim((string)$d['address']) : null,
            'user_id'       => isset($d['user_id']) && $d['user_id'] !== '' ? (int)$d['user_id'] : null,
        ],
    ];
}

function registerDonor(PDO $pdo, array $d): array
{
    $validated = validateDonorInput($d);
    if ($validated['errors']) {
        return ['success' => false, 'errors' => $validated['errors']];
    }
    $data = $validated['data'];

    $check = $pdo->prepare('SELECT id FROM donors WHERE email = ?');
    $check->execute([$data['email']]);
    if ($check->fetch()) {
        return ['success' => false, 'errors' => ['A donor with this email already exists.']];
    }

    $stmt = $pdo->prepare("
        INSERT INTO donors
            (user_id, full_name, email, phone, date_of_birth, gender, blood_group, weight_kg, hemoglobin, city, address)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $data['user_id'],
        $data['full_name'],
        $data['email'],
        $data['phone'],
        $data['date_of_birth'],
        $data['gender'],
        $data['blood_group'],
        $data['weight_kg'],
        $data['hemoglobin'],
        $data['city'],
        $data['address'],
    ]);

    return ['success' => true, 'donor_id' => (int)$pdo->lastInsertId()];
}

function getDonorById(PDO $pdo, int $donorId): ?array
{
    if ($donorId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM donors WHERE id = ?');
    $stmt->execute([$donorId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function updateDonor(PDO $pdo, int $donorId, array $d): array
{
    $existing = getDonorById($pdo, $donorId);
    if (!$existing) {
        return ['success' => false, 'errors' => ['Donor not found.']];
    }

    $validated = validateDonorInput($d);
    if ($validated['errors']) {
        return ['success' => false, 'errors' => $validated['errors']];
    }
    $data = $validated['data'];

    $check = $pdo->prepare('SELECT id FROM donors WHERE email = ? AND id <> ?');
    $check->execute([$data['email'], $donorId]);
    if ($check->fetch()) {
        return ['success' => false, 'errors' => ['Another donor with this email already exists.']];
    }

    $isActive = array_key_exists('is_active', $d) ? ((int)(bool)$d['is_active']) : (int)$existing['is_active'];

    $pdo->prepare("
        UPDATE donors
        SET full_name = ?, email = ?, phone = ?, date_of_birth = ?, gender = ?,
            blood_group = ?, weight_kg = ?, hemoglobin = ?, city = ?, address = ?, is_active = ?
        WHERE id = ?
    ")->execute([
        $data['full_name'],
        $data['email'],
        $data['phone'],
        $data['date_of_birth'],
        $data['gender'],
        $data['blood_group'],
        $data['weight_kg'],
        $data['hemoglobin'],
        $data['city'],
        $data['address'],
        $isActive,
        $donorId,
    ]);

    return ['success' => true, 'donor_id' => $donorId];
}

function deleteDonor(PDO $pdo, int $donorId): array
{
    $existing = getDonorById($pdo, $donorId);
    if (!$existing) {
        return ['success' => false, 'errors' => ['Donor not found.']];
    }

    return runInTransaction($pdo, function () use ($pdo, $donorId, $existing): array {
        $stmt = $pdo->prepare('DELETE FROM donors WHERE id = ?');
        $stmt->execute([$donorId]);
        return ['success' => true, 'deleted_id' => $donorId, 'full_name' => $existing['full_name']];
    });
}

// ---------- 5. Hospitals & Patients ----------
function validateHospitalInput(array $d): array
{
    $errors = [];
    foreach (['name', 'contact_person', 'phone', 'city'] as $f) {
        if (trim((string)($d[$f] ?? '')) === '') {
            $errors[] = "$f is required.";
        }
    }
    $email = isset($d['email']) && trim((string)$d['email']) !== '' ? strtolower(trim((string)$d['email'])) : null;
    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Invalid email address.';
    }
    if ($errors) {
        return ['errors' => $errors];
    }

    return [
        'errors' => [],
        'data'   => [
            'user_id'        => isset($d['user_id']) && $d['user_id'] !== '' ? (int)$d['user_id'] : null,
            'name'           => trim((string)$d['name']),
            'license_number' => isset($d['license_number']) && trim((string)$d['license_number']) !== '' ? trim((string)$d['license_number']) : null,
            'contact_person' => trim((string)$d['contact_person']),
            'phone'          => trim((string)$d['phone']),
            'email'          => $email,
            'address'        => isset($d['address']) && trim((string)$d['address']) !== '' ? trim((string)$d['address']) : null,
            'city'           => trim((string)$d['city']),
            'is_verified'    => isset($d['is_verified']) ? ((int)(bool)$d['is_verified']) : 1,
        ],
    ];
}

function registerHospital(PDO $pdo, array $d): array
{
    $validated = validateHospitalInput($d);
    if ($validated['errors']) {
        return ['success' => false, 'errors' => $validated['errors']];
    }
    $data = $validated['data'];

    if ($data['license_number'] !== null) {
        $dup = $pdo->prepare('SELECT id FROM hospitals WHERE license_number = ?');
        $dup->execute([$data['license_number']]);
        if ($dup->fetch()) {
            return ['success' => false, 'errors' => ['A hospital with this license_number already exists.']];
        }
    }

    return runInTransaction($pdo, function () use ($pdo, $data): array {
        $pdo->prepare("
            INSERT INTO hospitals
                (hospital_code, user_id, name, license_number, contact_person, phone, email, address, city, is_verified)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            generateTempCode(),
            $data['user_id'],
            $data['name'],
            $data['license_number'],
            $data['contact_person'],
            $data['phone'],
            $data['email'],
            $data['address'],
            $data['city'],
            $data['is_verified'],
        ]);
        $hospitalId = (int)$pdo->lastInsertId();
        $hospitalCode = sprintf('HSP-%04d', $hospitalId);
        $pdo->prepare('UPDATE hospitals SET hospital_code = ? WHERE id = ?')->execute([$hospitalCode, $hospitalId]);

        return ['success' => true, 'hospital_id' => $hospitalId, 'hospital_code' => $hospitalCode];
    });
}

function getHospitalById(PDO $pdo, int $hospitalId): ?array
{
    if ($hospitalId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM hospitals WHERE id = ?');
    $stmt->execute([$hospitalId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function updateHospital(PDO $pdo, int $hospitalId, array $d): array
{
    $existing = getHospitalById($pdo, $hospitalId);
    if (!$existing) {
        return ['success' => false, 'errors' => ['Hospital not found.']];
    }

    $validated = validateHospitalInput($d);
    if ($validated['errors']) {
        return ['success' => false, 'errors' => $validated['errors']];
    }
    $data = $validated['data'];

    if ($data['license_number'] !== null) {
        $dup = $pdo->prepare('SELECT id FROM hospitals WHERE license_number = ? AND id <> ?');
        $dup->execute([$data['license_number'], $hospitalId]);
        if ($dup->fetch()) {
            return ['success' => false, 'errors' => ['Another hospital with this license_number already exists.']];
        }
    }

    $isVerified = array_key_exists('is_verified', $d) ? ((int)(bool)$d['is_verified']) : (int)$existing['is_verified'];

    $pdo->prepare("
        UPDATE hospitals
        SET name = ?, license_number = ?, contact_person = ?, phone = ?,
            email = ?, address = ?, city = ?, is_verified = ?
        WHERE id = ?
    ")->execute([
        $data['name'],
        $data['license_number'],
        $data['contact_person'],
        $data['phone'],
        $data['email'],
        $data['address'],
        $data['city'],
        $isVerified,
        $hospitalId,
    ]);

    return ['success' => true, 'hospital_id' => $hospitalId, 'hospital_code' => $existing['hospital_code']];
}

function deleteHospital(PDO $pdo, int $hospitalId): array
{
    $existing = getHospitalById($pdo, $hospitalId);
    if (!$existing) {
        return ['success' => false, 'errors' => ['Hospital not found.']];
    }

    return runInTransaction($pdo, function () use ($pdo, $hospitalId, $existing): array {
        $stmt = $pdo->prepare('DELETE FROM hospitals WHERE id = ?');
        $stmt->execute([$hospitalId]);
        return ['success' => true, 'deleted_id' => $hospitalId, 'hospital_code' => $existing['hospital_code'], 'name' => $existing['name']];
    });
}

function validatePatientInput(PDO $pdo, array $d): array
{
    $errors = [];
    if (trim((string)($d['full_name'] ?? '')) === '') {
        $errors[] = 'full_name is required.';
    }
    $bloodGroup = normalizeBloodGroup((string)($d['blood_group'] ?? ''));
    if ($bloodGroup === null) {
        $errors[] = 'Invalid blood group.';
    }

    $dobFormatted = null;
    if (isset($d['date_of_birth']) && trim((string)$d['date_of_birth']) !== '') {
        $dob = parseStrictIsoDate((string)$d['date_of_birth']);
        if (!$dob || $dob > new DateTimeImmutable('today')) {
            $errors[] = 'Invalid date_of_birth.';
        } else {
            $dobFormatted = $dob->format('Y-m-d');
        }
    }

    $gender = null;
    if (isset($d['gender']) && trim((string)$d['gender']) !== '') {
        $gender = strtolower(trim((string)$d['gender']));
        if (!in_array($gender, ['male', 'female', 'other'], true)) {
            $errors[] = 'Invalid gender.';
        }
    }

    $hospitalId = isset($d['hospital_id']) && trim((string)$d['hospital_id']) !== '' ? (int)$d['hospital_id'] : null;
    if ($hospitalId !== null) {
        $hCheck = $pdo->prepare('SELECT id FROM hospitals WHERE id = ?');
        $hCheck->execute([$hospitalId]);
        if (!$hCheck->fetch()) {
            $errors[] = 'Selected hospital was not found.';
        }
    }

    if ($errors) {
        return ['errors' => $errors];
    }

    return [
        'errors' => [],
        'data'   => [
            'user_id'       => isset($d['user_id']) && $d['user_id'] !== '' ? (int)$d['user_id'] : null,
            'full_name'     => trim((string)$d['full_name']),
            'blood_group'   => $bloodGroup,
            'date_of_birth' => $dobFormatted,
            'gender'        => $gender,
            'phone'         => isset($d['phone']) && trim((string)$d['phone']) !== '' ? trim((string)$d['phone']) : null,
            'hospital_id'   => $hospitalId,
            'medical_notes' => isset($d['medical_notes']) && trim((string)$d['medical_notes']) !== '' ? trim((string)$d['medical_notes']) : null,
        ],
    ];
}

function registerPatient(PDO $pdo, array $d): array
{
    $validated = validatePatientInput($pdo, $d);
    if ($validated['errors']) {
        return ['success' => false, 'errors' => $validated['errors']];
    }
    $data = $validated['data'];

    return runInTransaction($pdo, function () use ($pdo, $data): array {
        $pdo->prepare("
            INSERT INTO patients
                (patient_code, user_id, full_name, blood_group, date_of_birth, gender, phone, hospital_id, medical_notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            generateTempCode(),
            $data['user_id'],
            $data['full_name'],
            $data['blood_group'],
            $data['date_of_birth'],
            $data['gender'],
            $data['phone'],
            $data['hospital_id'],
            $data['medical_notes'],
        ]);
        $patientId = (int)$pdo->lastInsertId();
        $patientCode = sprintf('PAT-%04d', $patientId);
        $pdo->prepare('UPDATE patients SET patient_code = ? WHERE id = ?')->execute([$patientCode, $patientId]);

        return ['success' => true, 'patient_id' => $patientId, 'patient_code' => $patientCode];
    });
}

function getPatientById(PDO $pdo, int $patientId): ?array
{
    if ($patientId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM patients WHERE id = ?');
    $stmt->execute([$patientId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function updatePatient(PDO $pdo, int $patientId, array $d): array
{
    $existing = getPatientById($pdo, $patientId);
    if (!$existing) {
        return ['success' => false, 'errors' => ['Patient not found.']];
    }

    $validated = validatePatientInput($pdo, $d);
    if ($validated['errors']) {
        return ['success' => false, 'errors' => $validated['errors']];
    }
    $data = $validated['data'];

    $pdo->prepare("
        UPDATE patients
        SET full_name = ?, blood_group = ?, date_of_birth = ?, gender = ?,
            phone = ?, hospital_id = ?, medical_notes = ?
        WHERE id = ?
    ")->execute([
        $data['full_name'],
        $data['blood_group'],
        $data['date_of_birth'],
        $data['gender'],
        $data['phone'],
        $data['hospital_id'],
        $data['medical_notes'],
        $patientId,
    ]);

    return ['success' => true, 'patient_id' => $patientId, 'patient_code' => $existing['patient_code']];
}

function deletePatient(PDO $pdo, int $patientId): array
{
    $existing = getPatientById($pdo, $patientId);
    if (!$existing) {
        return ['success' => false, 'errors' => ['Patient not found.']];
    }

    return runInTransaction($pdo, function () use ($pdo, $patientId, $existing): array {
        $stmt = $pdo->prepare('DELETE FROM patients WHERE id = ?');
        $stmt->execute([$patientId]);
        return ['success' => true, 'deleted_id' => $patientId, 'patient_code' => $existing['patient_code'], 'full_name' => $existing['full_name']];
    });
}

// ---------- 6. Eligibility check (gap between donations) ----------
function isEligibleToDonate(PDO $pdo, int $donorId): array
{
    $stmt = $pdo->prepare('
        SELECT date_of_birth, gender, last_donation_date, is_active, is_deferred, deferral_reason
        FROM donors
        WHERE id = ?
    ');
    $stmt->execute([$donorId]);
    $donor = $stmt->fetch();

    if (!$donor) {
        return ['eligible' => false, 'reason' => 'Donor not found.'];
    }
    return evaluateDonorRowEligibility($donor);
}

// ---------- 7. Record a donation (transaction: donations + blood_stock + donor update) ----------
function recordDonation(
    PDO $pdo,
    int $donorId,
    int $volumeMl = 350,
    ?float $hemoglobin = null,
    ?string $notes = null,
    ?int $collectedByAdminId = null,
    ?string $storageLocation = null,
    ?string $collectedOn = null
): array {
    if ($volumeMl <= 0) {
        return ['success' => false, 'errors' => ['Volume must be greater than 0 mL.']];
    }
    if ($hemoglobin !== null && $hemoglobin < 12.5) {
        return ['success' => false, 'errors' => ['Hemoglobin below the 12.5 g/dL minimum.']];
    }

    $donationDate = $collectedOn !== null
        ? parseStrictIsoDate($collectedOn)
        : new DateTimeImmutable('today');
    if (!$donationDate) {
        return ['success' => false, 'errors' => ['Invalid collection date (expected YYYY-MM-DD).']];
    }

    try {
        return runInTransaction($pdo, function () use (
            $pdo,
            $donorId,
            $volumeMl,
            $hemoglobin,
            $notes,
            $collectedByAdminId,
            $storageLocation,
            $donationDate
        ): array {
            $stmt = $pdo->prepare('
                SELECT id, blood_group, date_of_birth, gender, last_donation_date, is_active, is_deferred, deferral_reason
                FROM donors
                WHERE id = ?
                FOR UPDATE
            ');
            $stmt->execute([$donorId]);
            $donor = $stmt->fetch();

            if (!$donor) {
                return ['success' => false, 'errors' => ['Donor not found.']];
            }

            $eligibility = evaluateDonorRowEligibility($donor, $donationDate);
            if (!$eligibility['eligible']) {
                return ['success' => false, 'errors' => [$eligibility['reason']]] + $eligibility;
            }

            $donationDateStr = $donationDate->format('Y-m-d');
            $expiresOnStr    = $donationDate->modify('+' . DEFAULT_SHELF_LIFE_DAYS . ' days')->format('Y-m-d');
            $cleanNotes      = $notes !== null && trim($notes) !== '' ? trim($notes) : null;
            $cleanLocation   = $storageLocation !== null && trim($storageLocation) !== '' ? trim($storageLocation) : null;

            $pdo->prepare('
                INSERT INTO donations (donor_id, blood_group, donation_date, volume_ml, hemoglobin, collected_by_admin_id, notes)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ')->execute([
                $donorId,
                $donor['blood_group'],
                $donationDateStr,
                $volumeMl,
                $hemoglobin,
                $collectedByAdminId,
                $cleanNotes,
            ]);
            $donationId = (int)$pdo->lastInsertId();

            $pdo->prepare("
                INSERT INTO blood_stock
                    (unit_code, donation_id, donor_id, blood_group, volume_ml, collected_on, expires_on, storage_location, status, notes)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'available', ?)
            ")->execute([
                generateTempCode(),
                $donationId,
                $donorId,
                $donor['blood_group'],
                $volumeMl,
                $donationDateStr,
                $expiresOnStr,
                $cleanLocation,
                $cleanNotes,
            ]);
            $stockId  = (int)$pdo->lastInsertId();
            $unitCode = sprintf('UNT-%04d', $stockId);
            $pdo->prepare('UPDATE blood_stock SET unit_code = ? WHERE id = ?')->execute([$unitCode, $stockId]);

            $pdo->prepare('
                UPDATE donors
                SET last_donation_date = GREATEST(COALESCE(last_donation_date, ?), ?),
                    hemoglobin = COALESCE(?, hemoglobin)
                WHERE id = ?
            ')->execute([$donationDateStr, $donationDateStr, $hemoglobin, $donorId]);

            return [
                'success'     => true,
                'donation_id' => $donationId,
                'stock_id'    => $stockId,
                'unit_code'   => $unitCode,
                'expires_on'  => $expiresOnStr,
            ];
        });
    } catch (Throwable $e) {
        return ['success' => false, 'errors' => ['Could not record donation.']];
    }
}

// ---------- 8. Blood requests & FEFO compatible stock allocation ----------
function requestBlood(PDO $pdo, array $d): array
{
    $bloodGroup = normalizeBloodGroup((string)($d['blood_group'] ?? ''));
    $unitsReq   = (int)($d['units_requested'] ?? 0);
    $urgency    = strtolower(trim((string)($d['urgency'] ?? 'routine')));
    $patientId  = (int)($d['patient_id'] ?? 0);
    $hospitalId = (int)($d['hospital_id'] ?? 0);

    $errors = [];
    if ($patientId <= 0) {
        $errors[] = 'Valid patient_id is required.';
    }
    if ($hospitalId <= 0) {
        $errors[] = 'Valid hospital_id is required.';
    }
    if ($bloodGroup === null) {
        $errors[] = 'Invalid blood group.';
    }
    if ($unitsReq <= 0) {
        $errors[] = 'units_requested must be at least 1.';
    }
    if (!in_array($urgency, ['routine', 'urgent', 'emergency'], true)) {
        $errors[] = 'Invalid urgency level.';
    }
    if ($errors) {
        return ['success' => false, 'errors' => $errors];
    }

    $allowCompatible = array_key_exists('allow_compatible', $d) ? (bool)$d['allow_compatible'] : true;
    $allowPartial    = !empty($d['allow_partial']);
    $requestedBy     = isset($d['requested_by_user_id']) ? (int)$d['requested_by_user_id'] : null;
    $approvedBy      = isset($d['approved_by_admin_id']) ? (int)$d['approved_by_admin_id'] : null;
    $notes           = isset($d['notes']) && trim((string)$d['notes']) !== '' ? trim((string)$d['notes']) : null;

    $candidates = $allowCompatible ? COMPATIBLE_DONOR_TYPES[$bloodGroup] : [$bloodGroup];
    $priority   = array_flip($candidates);
    $inClause   = implode(',', array_fill(0, count($candidates), '?'));

    return runInTransaction($pdo, function () use (
        $pdo,
        $patientId,
        $hospitalId,
        $bloodGroup,
        $unitsReq,
        $urgency,
        $allowPartial,
        $requestedBy,
        $approvedBy,
        $notes,
        $candidates,
        $priority,
        $inClause
    ): array {
        $checkPatient = $pdo->prepare('SELECT id FROM patients WHERE id = ?');
        $checkPatient->execute([$patientId]);
        if (!$checkPatient->fetch()) {
            return ['success' => false, 'errors' => ['Patient not found.']];
        }

        $checkHospital = $pdo->prepare('SELECT id FROM hospitals WHERE id = ?');
        $checkHospital->execute([$hospitalId]);
        if (!$checkHospital->fetch()) {
            return ['success' => false, 'errors' => ['Hospital not found.']];
        }

        $stmt = $pdo->prepare("
            SELECT id, unit_code, blood_group, expires_on
            FROM blood_stock
            WHERE status = 'available'
              AND expires_on >= CURDATE()
              AND blood_group IN ($inClause)
            ORDER BY expires_on ASC, id ASC
            FOR UPDATE
        ");
        $stmt->execute($candidates);
        $rows = $stmt->fetchAll();

        usort($rows, static function (array $a, array $b) use ($priority): int {
            $pa = $priority[$a['blood_group']] ?? 99;
            $pb = $priority[$b['blood_group']] ?? 99;
            if ($pa !== $pb) {
                return $pa <=> $pb;
            }
            $expCmp = strcmp((string)$a['expires_on'], (string)$b['expires_on']);
            return $expCmp !== 0 ? $expCmp : ((int)$a['id'] <=> (int)$b['id']);
        });

        $selected = array_slice($rows, 0, $unitsReq);
        if (count($selected) < $unitsReq && !$allowPartial) {
            return [
                'success' => false,
                'errors'  => [
                    sprintf(
                        'Insufficient compatible stock for %s: requested %d, found %d.',
                        $bloodGroup,
                        $unitsReq,
                        count($selected)
                    ),
                ],
            ];
        }

        $fulfilled = count($selected);
        $status = $fulfilled === $unitsReq
            ? 'fulfilled'
            : ($fulfilled > 0 ? 'partially_fulfilled' : 'pending');

        $pdo->prepare("
            INSERT INTO blood_requests
                (request_code, patient_id, hospital_id, blood_group, units_requested, units_fulfilled, urgency, status, requested_by_user_id, approved_by_admin_id, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            generateTempCode(),
            $patientId,
            $hospitalId,
            $bloodGroup,
            $unitsReq,
            $fulfilled,
            $urgency,
            $status,
            $requestedBy,
            $approvedBy,
            $notes,
        ]);
        $requestId   = (int)$pdo->lastInsertId();
        $requestCode = sprintf('REQ-%04d', $requestId);
        $pdo->prepare('UPDATE blood_requests SET request_code = ? WHERE id = ?')->execute([$requestCode, $requestId]);

        $issueStockStmt = $pdo->prepare("UPDATE blood_stock SET status = 'issued' WHERE id = ?");
        $issueLogStmt   = $pdo->prepare('INSERT INTO unit_issues (request_id, stock_id, issued_by_admin_id) VALUES (?, ?, ?)');
        $issuedUnits    = [];
        foreach ($selected as $unit) {
            $stockId = (int)$unit['id'];
            $issueStockStmt->execute([$stockId]);
            $issueLogStmt->execute([$requestId, $stockId, $approvedBy]);
            $issuedUnits[] = $unit['unit_code'];
        }

        return [
            'success'         => true,
            'request_id'      => $requestId,
            'request_code'    => $requestCode,
            'status'          => $status,
            'units_fulfilled' => $fulfilled,
            'issued_units'    => $issuedUnits,
        ];
    });
}

// ---------- 9. Find eligible donors by blood group / city ----------
function findDonors(PDO $pdo, string $bloodGroup, ?string $city = null): array
{
    $normalized = normalizeBloodGroup($bloodGroup);
    if ($normalized === null) {
        return [];
    }

    $sql = "
        SELECT id, full_name, phone, city, blood_group, last_donation_date
        FROM donors
        WHERE blood_group = :bg
          AND is_active = 1
          AND is_deferred = 0
          AND date_of_birth BETWEEN DATE_SUB(CURDATE(), INTERVAL 65 YEAR)
                                AND DATE_SUB(CURDATE(), INTERVAL 18 YEAR)
          AND (last_donation_date IS NULL
               OR last_donation_date <= DATE_SUB(CURDATE(),
                    INTERVAL IF(gender = 'female', 120, 90) DAY))
    ";
    $params = [':bg' => $normalized];

    if ($city !== null && trim($city) !== '') {
        $sql .= ' AND city = :city';
        $params[':city'] = trim($city);
    }
    $sql .= ' ORDER BY last_donation_date IS NULL DESC, last_donation_date ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

// ---------- 10. Live inventory / blood_stock snapshot ----------
function getInventory(PDO $pdo): array
{
    $rows = $pdo->query("
        SELECT
            bg.blood_group,
            COALESCE(SUM(CASE WHEN bs.status = 'available' AND bs.expires_on >= CURDATE() THEN bs.volume_ml ELSE 0 END), 0) AS units_ml,
            COUNT(CASE WHEN bs.status = 'available' AND bs.expires_on >= CURDATE() THEN 1 END) AS available_units,
            bg.low_stock_threshold
        FROM blood_groups bg
        LEFT JOIN blood_stock bs ON bs.blood_group = bg.blood_group
        GROUP BY bg.blood_group, bg.low_stock_threshold
        ORDER BY FIELD(bg.blood_group, 'O+', 'A+', 'B+', 'AB+', 'O-', 'A-', 'B-', 'AB-'), bg.blood_group
    ")->fetchAll();

    $donorCounts = array_fill_keys(BLOOD_GROUPS, 0);
    $donorRows   = $pdo->query("
        SELECT blood_group, is_active, is_deferred, deferral_reason, date_of_birth, gender, last_donation_date
        FROM donors
        WHERE is_active = 1 AND is_deferred = 0
    ")->fetchAll();

    $today = new DateTimeImmutable('today');
    foreach ($donorRows as $donor) {
        $bg = (string)($donor['blood_group'] ?? '');
        if (!isset($donorCounts[$bg])) {
            continue;
        }
        $elig = evaluateDonorRowEligibility($donor, $today);
        if (!empty($elig['eligible'])) {
            $donorCounts[$bg]++;
        }
    }

    foreach ($rows as &$row) {
        $bg = (string)$row['blood_group'];
        $row['available_donors'] = $donorCounts[$bg] ?? 0;
    }
    unset($row);

    return $rows;
}

function refreshExpiredStock(PDO $pdo): int
{
    $stmt = $pdo->prepare("
        UPDATE blood_stock
        SET status = 'expired'
        WHERE status IN ('available', 'reserved')
          AND expires_on < CURDATE()
    ");
    $stmt->execute();
    return $stmt->rowCount();
}

// ---------- 10b. Query & management helpers for web application ----------
function listDonors(PDO $pdo, array $filters = []): array
{
    $clauses = [];
    $params  = [];

    if (!empty($filters['blood_group'])) {
        $bg = normalizeBloodGroup((string)$filters['blood_group']);
        if ($bg !== null) {
            $clauses[] = 'blood_group = ?';
            $params[]  = $bg;
        }
    }
    if (!empty($filters['city'])) {
        $clauses[] = 'city LIKE ?';
        $params[]  = '%' . trim((string)$filters['city']) . '%';
    }
    if (!empty($filters['search'])) {
        $term      = '%' . trim((string)$filters['search']) . '%';
        $clauses[] = '(full_name LIKE ? OR email LIKE ? OR phone LIKE ?)';
        $params[]  = $term;
        $params[]  = $term;
        $params[]  = $term;
    }

    $where = $clauses ? 'WHERE ' . implode(' AND ', $clauses) : '';
    $stmt  = $pdo->prepare("SELECT * FROM donors $where ORDER BY id DESC");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $onlyEligible = !empty($filters['eligible_only']);
    $result = [];
    foreach ($rows as $row) {
        $elig = evaluateDonorRowEligibility($row);
        $row['eligibility'] = $elig;
        if ($onlyEligible && !$elig['eligible']) {
            continue;
        }
        $result[] = $row;
    }
    return $result;
}

function setDonorDeferral(PDO $pdo, int $donorId, bool $isDeferred, ?string $reason = null): array
{
    $cleanReason = $isDeferred ? trim((string)$reason) : null;
    if ($isDeferred && ($cleanReason === null || $cleanReason === '')) {
        return ['success' => false, 'errors' => ['Deferral reason is required.']];
    }
    $stmt = $pdo->prepare('UPDATE donors SET is_deferred = ?, deferral_reason = ? WHERE id = ?');
    $stmt->execute([$isDeferred ? 1 : 0, $cleanReason, $donorId]);
    if ($stmt->rowCount() === 0) {
        $check = $pdo->prepare('SELECT id FROM donors WHERE id = ?');
        $check->execute([$donorId]);
        if (!$check->fetch()) {
            return ['success' => false, 'errors' => ['Donor not found.']];
        }
    }
    return ['success' => true];
}

function listHospitals(PDO $pdo, array $filters = []): array
{
    $clauses = [];
    $params  = [];
    if (!empty($filters['city'])) {
        $clauses[] = 'city LIKE ?';
        $params[]  = '%' . trim((string)$filters['city']) . '%';
    }
    if (!empty($filters['search'])) {
        $term      = '%' . trim((string)$filters['search']) . '%';
        $clauses[] = '(name LIKE ? OR hospital_code LIKE ? OR contact_person LIKE ? OR email LIKE ? OR city LIKE ? OR license_number LIKE ?)';
        array_push($params, $term, $term, $term, $term, $term, $term);
    }
    if (!empty($filters['verified_only'])) {
        $clauses[] = 'is_verified = 1';
    }
    $where = $clauses ? 'WHERE ' . implode(' AND ', $clauses) : '';
    $stmt  = $pdo->prepare("SELECT * FROM hospitals $where ORDER BY id DESC");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function verifyHospital(PDO $pdo, int $hospitalId, bool $isVerified): array
{
    $stmt = $pdo->prepare('UPDATE hospitals SET is_verified = ? WHERE id = ?');
    $stmt->execute([$isVerified ? 1 : 0, $hospitalId]);
    return ['success' => true];
}

function listPatients(PDO $pdo, array $filters = []): array
{
    $clauses = [];
    $params  = [];
    if (!empty($filters['blood_group'])) {
        $bg = normalizeBloodGroup((string)$filters['blood_group']);
        if ($bg !== null) {
            $clauses[] = 'p.blood_group = ?';
            $params[]  = $bg;
        }
    }
    if (!empty($filters['hospital_id'])) {
        $clauses[] = 'p.hospital_id = ?';
        $params[]  = (int)$filters['hospital_id'];
    }
    if (!empty($filters['search'])) {
        $term      = '%' . trim((string)$filters['search']) . '%';
        $clauses[] = '(p.full_name LIKE ? OR p.patient_code LIKE ? OR p.phone LIKE ? OR h.name LIKE ? OR p.medical_notes LIKE ?)';
        array_push($params, $term, $term, $term, $term, $term);
    }
    $where = $clauses ? 'WHERE ' . implode(' AND ', $clauses) : '';
    $stmt  = $pdo->prepare("
        SELECT p.*, h.name AS hospital_name, h.hospital_code
        FROM patients p
        LEFT JOIN hospitals h ON h.id = p.hospital_id
        $where
        ORDER BY p.id DESC
    ");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function listDonations(PDO $pdo, int $limit = 100, ?int $donorId = null): array
{
    $where = '';
    if ($donorId !== null && $donorId > 0) {
        $where = 'WHERE dn.donor_id = ?';
    }
    $stmt = $pdo->prepare("
        SELECT dn.*, d.full_name AS donor_name, d.email AS donor_email,
               a.full_name AS collected_by_name, a.admin_code
        FROM donations dn
        INNER JOIN donors d ON d.id = dn.donor_id
        LEFT JOIN admin a ON a.id = dn.collected_by_admin_id
        $where
        ORDER BY dn.donation_date DESC, dn.id DESC
        LIMIT ?
    ");
    $idx = 1;
    if ($donorId !== null && $donorId > 0) {
        $stmt->bindValue($idx++, $donorId, PDO::PARAM_INT);
    }
    $stmt->bindValue($idx, max(1, $limit), PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function listBloodStock(PDO $pdo, array $filters = []): array
{
    $clauses = [];
    $params  = [];
    if (!empty($filters['blood_group'])) {
        $bg = normalizeBloodGroup((string)$filters['blood_group']);
        if ($bg !== null) {
            $clauses[] = 'bs.blood_group = ?';
            $params[]  = $bg;
        }
    }
    if (!empty($filters['status']) && in_array($filters['status'], ['available', 'reserved', 'issued', 'expired', 'discarded'], true)) {
        $clauses[] = 'bs.status = ?';
        $params[]  = $filters['status'];
    }
    $where = $clauses ? 'WHERE ' . implode(' AND ', $clauses) : '';
    $stmt  = $pdo->prepare("
        SELECT bs.*, d.full_name AS donor_name
        FROM blood_stock bs
        INNER JOIN donors d ON d.id = bs.donor_id
        $where
        ORDER BY bs.expires_on ASC, bs.id DESC
    ");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function discardStockUnit(PDO $pdo, int $stockId, ?string $reason = null): array
{
    $stmt = $pdo->prepare('SELECT id, unit_code, status, notes FROM blood_stock WHERE id = ?');
    $stmt->execute([$stockId]);
    $unit = $stmt->fetch();
    if (!$unit) {
        return ['success' => false, 'errors' => ['Blood stock unit not found.']];
    }
    if ($unit['status'] === 'issued') {
        return ['success' => false, 'errors' => ['Issued units cannot be discarded.']];
    }
    $cleanReason = trim((string)$reason);
    $notes = $unit['notes'];
    if ($cleanReason !== '') {
        $notes = $notes ? ($notes . ' | Discarded: ' . $cleanReason) : ('Discarded: ' . $cleanReason);
    }
    $pdo->prepare("UPDATE blood_stock SET status = 'discarded', notes = ? WHERE id = ?")
        ->execute([$notes, $stockId]);
    return ['success' => true];
}

function listBloodRequests(PDO $pdo, array $filters = []): array
{
    $clauses = [];
    $params  = [];
    if (!empty($filters['status']) && in_array($filters['status'], ['pending', 'partially_fulfilled', 'fulfilled', 'cancelled'], true)) {
        $clauses[] = 'br.status = ?';
        $params[]  = $filters['status'];
    }
    if (!empty($filters['patient_id'])) {
        $clauses[] = 'br.patient_id = ?';
        $params[]  = (int)$filters['patient_id'];
    }
    if (!empty($filters['hospital_id'])) {
        $clauses[] = 'br.hospital_id = ?';
        $params[]  = (int)$filters['hospital_id'];
    }
    if (!empty($filters['requested_by_user_id'])) {
        $clauses[] = 'br.requested_by_user_id = ?';
        $params[]  = (int)$filters['requested_by_user_id'];
    }
    $where = $clauses ? 'WHERE ' . implode(' AND ', $clauses) : '';
    $stmt  = $pdo->prepare("
        SELECT br.*,
               p.full_name AS patient_name,
               p.patient_code,
               h.name AS hospital_name,
               h.hospital_code,
               a.full_name AS approved_by_name,
               (
                   SELECT GROUP_CONCAT(bs.unit_code ORDER BY ui.id SEPARATOR ', ')
                   FROM unit_issues ui
                   INNER JOIN blood_stock bs ON bs.id = ui.stock_id
                   WHERE ui.request_id = br.id
               ) AS issued_unit_codes
        FROM blood_requests br
        INNER JOIN patients p ON p.id = br.patient_id
        INNER JOIN hospitals h ON h.id = br.hospital_id
        LEFT JOIN admin a ON a.id = br.approved_by_admin_id
        $where
        ORDER BY br.id DESC
    ");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function listUsers(PDO $pdo): array
{
    return $pdo->query('
        SELECT id, user_code, username, email, role, is_active, created_at
        FROM users
        ORDER BY id ASC
    ')->fetchAll();
}

function setUserActive(PDO $pdo, int $userId, bool $isActive): array
{
    $pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([$isActive ? 1 : 0, $userId]);
    return ['success' => true];
}

function updateUserPassword(PDO $pdo, int $userId, string $newPassword, bool $activate = false): array
{
    if ($userId <= 0) {
        return ['success' => false, 'errors' => ['Valid user is required.']];
    }
    if (strlen($newPassword) < 6 || trim($newPassword) === '') {
        return ['success' => false, 'errors' => ['Password must be at least 6 characters.']];
    }

    $stmt = $pdo->prepare('SELECT id, username FROM users WHERE id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row) {
        return ['success' => false, 'errors' => ['User account not found.']];
    }

    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    if ($activate) {
        $pdo->prepare('UPDATE users SET password_hash = ?, is_active = 1 WHERE id = ?')->execute([$hash, $userId]);
    } else {
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$hash, $userId]);
    }

    return [
        'success'  => true,
        'user_id'  => (int)$row['id'],
        'username' => (string)$row['username'],
    ];
}

function getAdminResetKey(): string
{
    $val = getenv('ADMIN_RESET_KEY');
    if ($val === false && isset($_ENV['ADMIN_RESET_KEY'])) {
        $val = (string)$_ENV['ADMIN_RESET_KEY'];
    }
    if ($val === false && isset($_SERVER['ADMIN_RESET_KEY'])) {
        $val = (string)$_SERVER['ADMIN_RESET_KEY'];
    }
    $key = trim((string)($val === false ? '' : $val));
    if (strlen($key) < 16) {
        return '';
    }
    $marker = sys_get_temp_dir() . '/bb_admin_reset_' . hash('sha256', $key) . '.used';
    if (is_file($marker)) {
        return '';
    }
    return $key;
}

function markAdminResetKeyUsed(string $key): void
{
    if ($key === '') {
        return;
    }
    $marker = sys_get_temp_dir() . '/bb_admin_reset_' . hash('sha256', $key) . '.used';
    @file_put_contents($marker, (string)time(), LOCK_EX);
}

function listAdmins(PDO $pdo): array
{
    return $pdo->query('
        SELECT a.*, u.username, u.email, u.is_active
        FROM admin a
        INNER JOIN users u ON u.id = a.user_id
        ORDER BY a.id ASC
    ')->fetchAll();
}

function getAdminByUserId(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM admin WHERE user_id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function getDonorByUserId(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM donors WHERE user_id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function getPatientByUserId(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare('
        SELECT p.*, h.name AS hospital_name, h.hospital_code
        FROM patients p
        LEFT JOIN hospitals h ON h.id = p.hospital_id
        WHERE p.user_id = ?
    ');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function getHospitalByUserId(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM hospitals WHERE user_id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function generateUniqueUsernameFromEmail(PDO $pdo, string $email): string
{
    $local = strtolower((string)strtok($email, '@'));
    $base  = preg_replace('/[^a-z0-9_.-]/', '_', $local);
    $base  = trim((string)$base, '._-');
    if (strlen($base) < 3) {
        $base = 'user_' . substr(bin2hex(random_bytes(3)), 0, 6);
    }
    $base = substr($base, 0, 42);

    $stmt = $pdo->prepare('SELECT id FROM users WHERE username = ?');
    $candidate = $base;
    $suffix = 1;
    while (true) {
        $stmt->execute([$candidate]);
        if (!$stmt->fetch()) {
            return $candidate;
        }
        $candidate = substr($base, 0, 40) . '_' . (++$suffix);
    }
}

function initiateEmailOtpRegistration(PDO $pdo, string $role, array $input): array
{
    ensurePortalSchema($pdo);

    $role = strtolower(trim($role));
    if (!in_array($role, ['user', 'donor', 'patient', 'hospital'], true)) {
        return ['success' => false, 'errors' => ['Invalid account type.']];
    }

    $email           = strtolower(trim((string)($input['email'] ?? '')));
    $password        = (string)($input['password'] ?? '');
    $confirmPassword = (string)($input['confirm_password'] ?? '');

    $errors = [];
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Valid email address is required.';
    }
    if (strlen($password) < 6 || trim($password) === '') {
        $errors[] = 'Password must be at least 6 characters.';
    } elseif ($password !== $confirmPassword) {
        $errors[] = 'Password and confirmation do not match.';
    }

    if ($errors) {
        return ['success' => false, 'errors' => $errors];
    }

    $dupUser = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $dupUser->execute([$email]);
    if ($dupUser->fetch()) {
        return ['success' => false, 'errors' => ['An account with this email already exists. Please sign in instead.']];
    }

    $profileData   = [];
    $recipientName = 'Member';

    if ($role === 'user') {
        $fullName = trim((string)($input['full_name'] ?? ''));
        if ($fullName === '') {
            return ['success' => false, 'errors' => ['Full name is required.']];
        }
        $profileData = [
            'full_name' => $fullName,
            'phone'     => trim((string)($input['phone'] ?? '')) !== '' ? trim((string)$input['phone']) : null,
        ];
        $recipientName = $fullName;
    } elseif ($role === 'donor') {
        $input['email'] = $email;
        $validated = validateDonorInput($input);
        if ($validated['errors']) {
            return ['success' => false, 'errors' => $validated['errors']];
        }
        $dupDonor = $pdo->prepare('SELECT id FROM donors WHERE email = ?');
        $dupDonor->execute([$email]);
        if ($dupDonor->fetch()) {
            return ['success' => false, 'errors' => ['A donor record with this email already exists. Please contact an administrator.']];
        }
        $profileData   = $validated['data'];
        $recipientName = (string)$profileData['full_name'];
    } elseif ($role === 'patient') {
        $validated = validatePatientInput($pdo, $input);
        if ($validated['errors']) {
            return ['success' => false, 'errors' => $validated['errors']];
        }
        $profileData   = $validated['data'];
        $recipientName = (string)$profileData['full_name'];
    } else {
        $input['email'] = $email;
        $validated = validateHospitalInput($input);
        if ($validated['errors']) {
            return ['success' => false, 'errors' => $validated['errors']];
        }
        $profileData = $validated['data'];
        if ($profileData['license_number'] !== null) {
            $dupLic = $pdo->prepare('SELECT id FROM hospitals WHERE license_number = ?');
            $dupLic->execute([$profileData['license_number']]);
            if ($dupLic->fetch()) {
                return ['success' => false, 'errors' => ['A hospital with this license number already exists.']];
            }
        }
        $recipientName = (string)$profileData['name'];
    }

    $otpCode   = (string)random_int(100000, 999999);
    $otpHash   = password_hash($otpCode, PASSWORD_DEFAULT);
    $expiresAt = (new DateTimeImmutable('+10 minutes'))->format('Y-m-d H:i:s');

    $payloadJson = json_encode([
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
        'profile'       => $profileData,
    ], JSON_THROW_ON_ERROR);

    $pdo->prepare('DELETE FROM email_otps WHERE email = ? AND role = ? AND verified_at IS NULL')
        ->execute([$email, $role]);

    $pdo->prepare('
        INSERT INTO email_otps (email, role, otp_hash, payload_json, attempts, expires_at)
        VALUES (?, ?, ?, ?, 0, ?)
    ')->execute([$email, $role, $otpHash, $payloadJson, $expiresAt]);
    $otpId = (int)$pdo->lastInsertId();

    require_once __DIR__ . '/includes/mailer.php';
    $mailResult = sendOtpEmail($email, $otpCode, $role, $recipientName);
    if ($mailResult['mode'] === 'error') {
        $pdo->prepare('DELETE FROM email_otps WHERE id = ?')->execute([$otpId]);
        return ['success' => false, 'errors' => ['Could not send verification email: ' . ($mailResult['error'] ?? 'SMTP error.')]];
    }

    return [
        'success'  => true,
        'otp_id'   => $otpId,
        'email'    => $email,
        'role'     => $role,
        'mail'     => $mailResult,
        'demo_otp' => $mailResult['mode'] === 'demo' ? $otpCode : null,
    ];
}

function verifyEmailOtpRegistration(PDO $pdo, int $otpId, string $email, string $otpCode): array
{
    ensurePortalSchema($pdo);

    $normalizedEmail = strtolower(trim($email));
    $cleanOtp        = preg_replace('/\s+/', '', trim($otpCode));
    if ($otpId <= 0 || $normalizedEmail === '' || !preg_match('/^\d{6}$/', (string)$cleanOtp)) {
        return ['success' => false, 'errors' => ['Please enter the valid 6-digit OTP sent to your email.']];
    }

    $stmt = $pdo->prepare('SELECT * FROM email_otps WHERE id = ? AND email = ? AND verified_at IS NULL');
    $stmt->execute([$otpId, $normalizedEmail]);
    $otpRow = $stmt->fetch();
    if (!$otpRow) {
        return ['success' => false, 'errors' => ['Verification session not found or already used. Please request a new OTP.']];
    }

    if ((int)$otpRow['attempts'] >= 5) {
        return ['success' => false, 'errors' => ['Too many invalid OTP attempts. Please request a new OTP.']];
    }

    $nowStr = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
    if ((string)$otpRow['expires_at'] < $nowStr) {
        return ['success' => false, 'errors' => ['This OTP has expired. Please request a new OTP.']];
    }

    if (!password_verify((string)$cleanOtp, (string)$otpRow['otp_hash'])) {
        $nextAttempts = (int)$otpRow['attempts'] + 1;
        $pdo->prepare('UPDATE email_otps SET attempts = ? WHERE id = ?')->execute([$nextAttempts, $otpId]);
        $remaining = max(0, 5 - $nextAttempts);
        return ['success' => false, 'errors' => ["Incorrect OTP code ($remaining attempt(s) remaining)."]];
    }

    $payload = json_decode((string)$otpRow['payload_json'], true);
    if (!is_array($payload) || empty($payload['password_hash']) || empty($payload['profile']) || !is_array($payload['profile'])) {
        return ['success' => false, 'errors' => ['Corrupted registration payload. Please start again.']];
    }

    $role         = (string)$otpRow['role'];
    $passwordHash = (string)$payload['password_hash'];
    $profile      = $payload['profile'];

    try {
        return runInTransaction($pdo, function () use ($pdo, $otpId, $normalizedEmail, $role, $passwordHash, $profile): array {
            $dupUser = $pdo->prepare('SELECT id FROM users WHERE email = ?');
            $dupUser->execute([$normalizedEmail]);
            if ($dupUser->fetch()) {
                return ['success' => false, 'errors' => ['An account with this email already exists.']];
            }

            $username = generateUniqueUsernameFromEmail($pdo, $normalizedEmail);
            $pdo->prepare('INSERT INTO users (user_code, username, email, password_hash, role, is_active) VALUES (?, ?, ?, ?, ?, 1)')
                ->execute([generateTempCode(), $username, $normalizedEmail, $passwordHash, $role]);
            $userId   = (int)$pdo->lastInsertId();
            $userCode = sprintf('USR-%04d', $userId);
            $pdo->prepare('UPDATE users SET user_code = ? WHERE id = ?')->execute([$userCode, $userId]);

            $profile['user_id'] = $userId;
            if ($role === 'donor') {
                $profile['email'] = $normalizedEmail;
                $res = registerDonor($pdo, $profile);
                if (empty($res['success'])) {
                    throw new RuntimeException(implode(' ', $res['errors'] ?? ['Could not create donor profile.']));
                }
            } elseif ($role === 'patient') {
                $res = registerPatient($pdo, $profile);
                if (empty($res['success'])) {
                    throw new RuntimeException(implode(' ', $res['errors'] ?? ['Could not create patient profile.']));
                }
            } elseif ($role === 'hospital') {
                $profile['email']       = $normalizedEmail;
                $profile['is_verified'] = 0;
                $res = registerHospital($pdo, $profile);
                if (empty($res['success'])) {
                    throw new RuntimeException(implode(' ', $res['errors'] ?? ['Could not create hospital profile.']));
                }
            }

            $pdo->prepare('UPDATE email_otps SET verified_at = NOW() WHERE id = ?')->execute([$otpId]);

            $userStmt = $pdo->prepare('SELECT id, user_code, username, email, role, is_active FROM users WHERE id = ?');
            $userStmt->execute([$userId]);
            $createdUser = $userStmt->fetch();

            return ['success' => true, 'user' => $createdUser];
        });
    } catch (Throwable $e) {
        return ['success' => false, 'errors' => [$e->getMessage()]];
    }
}

function submitUserBloodDonation(PDO $pdo, array $user, array $input): array
{
    $userId = (int)($user['id'] ?? 0);
    if ($userId <= 0) {
        return ['success' => false, 'errors' => ['User session not found.']];
    }

    $volumeMl = (int)($input['volume_ml'] ?? 450);
    $hbRaw    = trim((string)($input['hemoglobin'] ?? ''));
    $hb       = $hbRaw !== '' ? (float)$hbRaw : null;
    $dateRaw  = trim((string)($input['collected_on'] ?? ''));
    $location = trim((string)($input['storage_location'] ?? ''));
    $notes    = trim((string)($input['notes'] ?? ''));

    try {
        return runInTransaction($pdo, function () use ($pdo, $user, $userId, $input, $volumeMl, $hb, $dateRaw, $location, $notes): array {
            $donor = getDonorByUserId($pdo, $userId);
            if (!$donor) {
                $userEmail = strtolower(trim((string)($user['email'] ?? '')));
                if ($userEmail === '') {
                    throw new RuntimeException('Your user account must have an email address to register as a donor.');
                }
                $donorInput            = $input;
                $donorInput['email']   = $userEmail;
                $donorInput['user_id'] = $userId;
                $regRes                = registerDonor($pdo, $donorInput);
                if (empty($regRes['success'])) {
                    throw new RuntimeException(implode(' ', $regRes['errors'] ?? ['Could not create donor profile.']));
                }
                $donorId = (int)$regRes['donor_id'];
            } else {
                $donorId = (int)$donor['id'];
            }

            $donRes = recordDonation(
                $pdo,
                $donorId,
                $volumeMl,
                $hb,
                $notes !== '' ? $notes : null,
                null,
                $location !== '' ? $location : 'User Self-Logged',
                $dateRaw !== '' ? $dateRaw : null
            );
            if (empty($donRes['success'])) {
                throw new RuntimeException(implode(' ', $donRes['errors'] ?? ['Could not record donation.']));
            }
            return $donRes;
        });
    } catch (RuntimeException $e) {
        return ['success' => false, 'errors' => [$e->getMessage()]];
    }
}

function submitUserBloodRequest(PDO $pdo, array $user, string $mode, array $input): array
{
    $userId = (int)($user['id'] ?? 0);
    if ($userId <= 0) {
        return ['success' => false, 'errors' => ['User session not found.']];
    }

    try {
        return runInTransaction($pdo, function () use ($pdo, $user, $userId, $mode, $input): array {
            if ($mode === 'patient') {
                $patient = getPatientByUserId($pdo, $userId);
                if (!$patient) {
                    $patInput                = $input;
                    $patInput['user_id']     = $userId;
                    $patInput['full_name']   = trim((string)($input['patient_name'] ?? ($input['full_name'] ?? '')));
                    $patInput['blood_group'] = (string)($input['patient_blood_group'] ?? ($input['blood_group'] ?? ''));
                    $patRes                  = registerPatient($pdo, $patInput);
                    if (empty($patRes['success'])) {
                        throw new RuntimeException(implode(' ', $patRes['errors'] ?? ['Could not save patient details.']));
                    }
                    $patientId = (int)$patRes['patient_id'];
                    $patientBg = (string)$patInput['blood_group'];
                } else {
                    $patientId = (int)$patient['id'];
                    $patientBg = (string)$patient['blood_group'];
                }

                $reqRes = requestBlood($pdo, [
                    'patient_id'           => $patientId,
                    'hospital_id'          => (int)($input['hospital_id'] ?? 0),
                    'blood_group'          => (string)($input['blood_group'] ?? $patientBg),
                    'units_requested'      => (int)($input['units_requested'] ?? 1),
                    'urgency'              => (string)($input['urgency'] ?? 'routine'),
                    'allow_compatible'     => !empty($input['allow_compatible']),
                    'allow_partial'        => !empty($input['allow_partial']),
                    'requested_by_user_id' => $userId,
                    'notes'                => $input['notes'] ?? null,
                ]);
                if (empty($reqRes['success'])) {
                    throw new RuntimeException(implode(' ', $reqRes['errors'] ?? ['Could not submit blood request.']));
                }
                return $reqRes;
            }

            if ($mode === 'hospital') {
                $hospital = getHospitalByUserId($pdo, $userId);
                if (!$hospital) {
                    $hospRes = registerHospital($pdo, [
                        'user_id'        => $userId,
                        'name'           => $input['hospital_name'] ?? '',
                        'license_number' => $input['license_number'] ?? null,
                        'contact_person' => $input['contact_person'] ?? '',
                        'phone'          => $input['hospital_phone'] ?? ($input['phone'] ?? ''),
                        'email'          => $user['email'] ?? null,
                        'city'           => $input['city'] ?? '',
                        'address'        => $input['address'] ?? null,
                        'is_verified'    => 0,
                    ]);
                    if (empty($hospRes['success'])) {
                        throw new RuntimeException(implode(' ', $hospRes['errors'] ?? ['Could not save hospital details.']));
                    }
                    $hospitalId = (int)$hospRes['hospital_id'];
                } else {
                    $hospitalId = (int)$hospital['id'];
                }

                $patientId = (int)($input['patient_id'] ?? 0);
                if ($patientId > 0) {
                    $pat = getPatientById($pdo, $patientId);
                    if (!$pat || (int)($pat['hospital_id'] ?? 0) !== $hospitalId) {
                        throw new RuntimeException('Selected patient does not belong to your hospital.');
                    }
                    $reqBg = (string)($input['blood_group'] ?? $pat['blood_group']);
                } else {
                    $patInput = [
                        'full_name'     => trim((string)($input['patient_name'] ?? '')),
                        'blood_group'   => (string)($input['blood_group'] ?? ''),
                        'phone'         => $input['patient_phone'] ?? null,
                        'hospital_id'   => $hospitalId,
                        'medical_notes' => $input['medical_notes'] ?? null,
                    ];
                    $patRes = registerPatient($pdo, $patInput);
                    if (empty($patRes['success'])) {
                        throw new RuntimeException(implode(' ', $patRes['errors'] ?? ['Please enter the patient name and blood group for this request.']));
                    }
                    $patientId = (int)$patRes['patient_id'];
                    $reqBg     = (string)$patInput['blood_group'];
                }

                $reqRes = requestBlood($pdo, [
                    'patient_id'           => $patientId,
                    'hospital_id'          => $hospitalId,
                    'blood_group'          => $reqBg,
                    'units_requested'      => (int)($input['units_requested'] ?? 1),
                    'urgency'              => (string)($input['urgency'] ?? 'routine'),
                    'allow_compatible'     => !empty($input['allow_compatible']),
                    'allow_partial'        => !empty($input['allow_partial']),
                    'requested_by_user_id' => $userId,
                    'notes'                => $input['notes'] ?? null,
                ]);
                if (empty($reqRes['success'])) {
                    throw new RuntimeException(implode(' ', $reqRes['errors'] ?? ['Could not submit blood request.']));
                }
                return $reqRes;
            }

            throw new RuntimeException('Unsupported request mode.');
        });
    } catch (RuntimeException $e) {
        return ['success' => false, 'errors' => [$e->getMessage()]];
    }
}

function getDashboardStats(PDO $pdo): array
{
    $inventory = getInventory($pdo);
    $totalUnits = 0;
    $totalMl = 0;
    $lowStockGroups = 0;
    foreach ($inventory as $row) {
        $units = (int)$row['available_units'];
        $totalUnits += $units;
        $totalMl += (int)$row['units_ml'];
        if ($units < (int)$row['low_stock_threshold']) {
            $lowStockGroups++;
        }
    }

    $expiringSoon = (int)$pdo->query("
        SELECT COUNT(*)
        FROM blood_stock
        WHERE status = 'available'
          AND expires_on BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
    ")->fetchColumn();

    return [
        'total_donors'       => (int)$pdo->query('SELECT COUNT(*) FROM donors')->fetchColumn(),
        'total_hospitals'    => (int)$pdo->query('SELECT COUNT(*) FROM hospitals')->fetchColumn(),
        'total_patients'     => (int)$pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn(),
        'total_donations'    => (int)$pdo->query('SELECT COUNT(*) FROM donations')->fetchColumn(),
        'available_units'    => $totalUnits,
        'available_ml'       => $totalMl,
        'expiring_soon'      => $expiringSoon,
        'low_stock_groups'   => $lowStockGroups,
        'pending_requests'   => (int)$pdo->query("SELECT COUNT(*) FROM blood_requests WHERE status IN ('pending','partially_fulfilled')")->fetchColumn(),
        'fulfilled_requests' => (int)$pdo->query("SELECT COUNT(*) FROM blood_requests WHERE status = 'fulfilled'")->fetchColumn(),
        'total_requests'     => (int)$pdo->query('SELECT COUNT(*) FROM blood_requests')->fetchColumn(),
        'issued_units'       => (int)$pdo->query("SELECT COUNT(*) FROM blood_stock WHERE status = 'issued'")->fetchColumn(),
        'cities_covered'     => (int)$pdo->query("
            SELECT COUNT(DISTINCT LOWER(TRIM(city)))
            FROM (
                SELECT city FROM donors WHERE city IS NOT NULL AND TRIM(city) <> ''
                UNION ALL
                SELECT city FROM hospitals WHERE city IS NOT NULL AND TRIM(city) <> ''
            ) AS all_cities
        ")->fetchColumn(),
        'inventory'          => $inventory,
    ];
}

// ---------- 11. Idempotent sample seed data across all 9 tables ----------
function seedSampleData(PDO $pdo): bool
{
    $hasDonors = (int)$pdo->query('SELECT COUNT(*) FROM donors')->fetchColumn() > 0;
    if ($hasDonors) {
        return false;
    }

    $adminId = $pdo->query('SELECT id FROM admin ORDER BY id ASC LIMIT 1')->fetchColumn();
    if (!$adminId) {
        $admRes = createAdmin($pdo, [
            'full_name'      => 'Dr. Elena Vance',
            'username'       => 'bloodbank_admin',
            'password'       => 'SeedAdmin!2026',
            'email'          => 'admin@bloodbank.example.org',
            'department'     => 'Operations',
            'phone'          => '9800000001',
            'is_super_admin' => true,
        ]);
        $adminId = $admRes['admin_id'] ?? null;
    }

    $hospRes = registerHospital($pdo, [
        'name'           => 'Metro General Hospital',
        'license_number' => 'LIC-HOSP-101',
        'contact_person' => 'Dr. Marcus Lin',
        'phone'          => '9800000101',
        'email'          => 'blooddesk@metrogeneral.example.org',
        'city'           => 'Ahmedabad',
    ]);
    $hospitalId = (int)($hospRes['hospital_id'] ?? 0);

    $patRes = registerPatient($pdo, [
        'full_name'     => 'Samuel Brooks',
        'blood_group'   => 'O+',
        'date_of_birth' => '1982-06-15',
        'gender'        => 'male',
        'phone'         => '9800000201',
        'hospital_id'   => $hospitalId ?: null,
        'medical_notes' => 'Scheduled surgical reserve',
    ]);
    $patientId = (int)($patRes['patient_id'] ?? 0);

    $donorRes = registerDonor($pdo, [
        'full_name'     => 'Riya Patel',
        'email'         => 'riya@example.com',
        'phone'         => '9876543210',
        'date_of_birth' => '1998-04-12',
        'gender'        => 'female',
        'blood_group'   => 'O+',
        'weight_kg'     => 58,
        'hemoglobin'    => 13.2,
        'city'          => 'Ahmedabad',
    ]);
    if (!empty($donorRes['success'])) {
        recordDonation(
            $pdo,
            (int)$donorRes['donor_id'],
            350,
            13.2,
            'Initial seed unit',
            $adminId ? (int)$adminId : null,
            'Fridge-O1'
        );
    }

    $donor2Res = registerDonor($pdo, [
        'full_name'     => 'Aarav Sharma',
        'email'         => 'aarav@example.com',
        'phone'         => '9876543211',
        'date_of_birth' => '1995-08-20',
        'gender'        => 'male',
        'blood_group'   => 'O-',
        'weight_kg'     => 72,
        'hemoglobin'    => 14.5,
        'city'          => 'Ahmedabad',
    ]);
    if (!empty($donor2Res['success'])) {
        recordDonation(
            $pdo,
            (int)$donor2Res['donor_id'],
            450,
            14.5,
            'Universal O- seed unit',
            $adminId ? (int)$adminId : null,
            'Fridge-O2'
        );
    }

    if ($patientId > 0 && $hospitalId > 0) {
        requestBlood($pdo, [
            'patient_id'           => $patientId,
            'hospital_id'          => $hospitalId,
            'blood_group'          => 'O+',
            'units_requested'      => 1,
            'urgency'              => 'routine',
            'approved_by_admin_id' => $adminId ? (int)$adminId : null,
            'notes'                => 'Initial seeded blood request',
        ]);
    }

    return true;
}

// ---------- Example usage (remove in production) ----------
/*
$pdo = getDB();
setupDonorProgram($pdo, [
    'admin_username'   => 'chief_admin',
    'admin_password'   => 'ChangeMe!2026',
    'seed_sample_data' => false,
]);

$res = registerDonor($pdo, [
    'full_name'     => 'Riya Patel',
    'email'         => 'riya@example.com',
    'phone'         => '9876543210',
    'date_of_birth' => '1998-04-12',
    'gender'        => 'female',
    'blood_group'   => 'O+',
    'weight_kg'     => 58,
    'city'          => 'Ahmedabad',
]);

if ($res['success']) {
    print_r(recordDonation($pdo, $res['donor_id'], 350, 13.2, null, null, 'Fridge-O1'));
}
print_r(findDonors($pdo, 'O+', 'Ahmedabad'));
print_r(getInventory($pdo));
*/
