-- Blood Bank Donor Project - MySQL 8+ Schema (InnoDB, utf8mb4)
-- Covers all 9 core tables + unit_issues allocation join table.

CREATE DATABASE IF NOT EXISTS `bloodbank`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE `bloodbank`;

-- 1. users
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. admin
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. blood_groups
CREATE TABLE IF NOT EXISTS blood_groups (
    blood_group         VARCHAR(3) PRIMARY KEY,
    abo_group           ENUM('O','A','B','AB') NOT NULL,
    rh_factor           ENUM('+','-') NOT NULL,
    low_stock_threshold SMALLINT UNSIGNED NOT NULL DEFAULT 5,
    description         VARCHAR(150) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO blood_groups (blood_group, abo_group, rh_factor, low_stock_threshold, description) VALUES
    ('O-',  'O',  '-', 5, 'Universal RBC donor; can receive only O-'),
    ('O+',  'O',  '+', 5, 'Most common blood group; compatible with Rh+ recipients'),
    ('A-',  'A',  '-', 5, 'Can donate RBCs to A-, A+, AB-, AB+'),
    ('A+',  'A',  '+', 5, 'Can donate RBCs to A+, AB+'),
    ('B-',  'B',  '-', 5, 'Can donate RBCs to B-, B+, AB-, AB+'),
    ('B+',  'B',  '+', 5, 'Can donate RBCs to B+, AB+'),
    ('AB-', 'AB', '-', 5, 'Universal plasma donor; RBC donor to AB-, AB+'),
    ('AB+', 'AB', '+', 5, 'Universal RBC recipient; plasma donor');

-- 4. donors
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. hospitals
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. patients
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. donations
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. blood_stock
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. blood_requests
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. unit_issues (links blood_requests to issued blood_stock units)
CREATE TABLE IF NOT EXISTS unit_issues (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    request_id         INT UNSIGNED NOT NULL,
    stock_id           INT UNSIGNED NOT NULL UNIQUE,
    issued_by_admin_id INT UNSIGNED NULL,
    issued_at          TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (request_id) REFERENCES blood_requests(id) ON DELETE CASCADE,
    FOREIGN KEY (stock_id) REFERENCES blood_stock(id) ON DELETE CASCADE,
    FOREIGN KEY (issued_by_admin_id) REFERENCES admin(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. email_otps (self-registration OTP verification)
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
