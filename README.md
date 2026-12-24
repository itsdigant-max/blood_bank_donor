# Blood Bank Donor Management System (PHP 8+ & MySQL)

A full-stack **PHP 8+ & MySQL PDO** Blood Bank Donor Management project built around `setupDonorProgram(PDO $pdo)` and a complete 9-table relational schema.

## Database Tables (MySQL InnoDB)

`setupDonorProgram()` (and `database/schema.sql`) initializes all 9 core tables plus `unit_issues`:

1. **`users`** — System accounts (`admin`, `staff`, `donor`, `hospital`) using `password_hash()` / `password_verify()`.
2. **`admin`** — Blood bank administrator profiles linked to `users`.
3. **`blood_groups`** — All 8 ABO/Rh groups (`O-`, `O+`, `A-`, `A+`, `B-`, `B+`, `AB-`, `AB+`), Rh/ABO metadata, and low-stock thresholds.
4. **`donors`** — Donor profiles, vitals, deferral flags, city, and last donation date.
5. **`hospitals`** — Partner/requesting hospitals with verification status and contact details.
6. **`patients`** — Recipient patients linked optionally to `hospitals`.
7. **`donations`** — Clinical donation records with volume, hemoglobin, and collector (`admin`).
8. **`blood_stock`** — Stored blood bags/units (`available`, `reserved`, `issued`, `expired`, `discarded`) with expiration dates and storage locations.
9. **`blood_requests`** — Transfusion requests linking `patients`, `hospitals`, `blood_groups`, requesting `users`, and approving `admin`, with issued unit links in `unit_issues`.

## Project Structure

- `config/database.php` — MySQL PDO config (`DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, defaulting to `localhost`, `3306`, `bloodbank`, `root`, `""`).
- `database/schema.sql` — Standalone MySQL 8+ SQL schema.
- `donor_program.php` — Core setup and service functions (`getDB()`, `setupDonorProgram()`, `createUser()`, `authenticateUser()`, `createAdmin()`, `registerDonor()`, `registerHospital()`, `registerPatient()`, `isEligibleToDonate()`, `recordDonation()`, `requestBlood()`, `findDonors()`, `getInventory()`, `refreshExpiredStock()`, `seedSampleData()`).
- `includes/bootstrap.php` — Session management, CSRF protection, escaping, flash alerts, and auth guards.
- `includes/layout.php` & `assets/style.css` — Shared UI layout and styles.
- Web pages:
  - `setup.php` — Browser database installer, initial admin creator, and sample data seeder
  - `login.php` / `logout.php` — Authentication pages
  - `index.php` — Dashboard with KPIs, 8-group stock matrix, and recent activity
  - `donors.php` — Donor registration, filtering, eligibility screening, and deferrals
  - `donations.php` — Whole-blood collection logging (`donations` + `blood_stock`)
  - `blood_stock.php` — Stock inspection, past-due expiration refresh, and discards
  - `hospitals.php` — Partner hospital registry and verification
  - `patients.php` — Patient registry
  - `blood_requests.php` — Request submission and FEFO / ABO-Rh compatible unit issuing
  - `users.php` — User and admin account management (`admin` role)

## Setup & Usage

1. Start MySQL (XAMPP, WAMP, Laragon, or MySQL Server) and adjust `config/database.php` if needed.
2. Start PHP's local web server from the project root:

```powershell
php -S localhost:8000
```

3. Open `http://localhost:8000/setup.php` in your browser to initialize the `bloodbank` database and all 9 tables, create your admin account (or seed sample data), and sign in.

### Programmatic Usage

```php
<?php
require 'donor_program.php';

$pdo = getDB();
setupDonorProgram($pdo, [
    'admin_username'   => 'chief_admin',
    'admin_password'   => 'ChangeMe!2026',
    'seed_sample_data' => true,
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
    recordDonation($pdo, $res['donor_id'], 450, 13.2, null, null, 'Fridge-O1');
}
```
