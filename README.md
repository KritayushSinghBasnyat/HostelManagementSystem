# Hostel Management System

A server-rendered hostel operations application for students and administrators, with a multi-tier complaint escalation workflow.

## Technology

- Procedural PHP 8.2+, MySQL or MariaDB, HTML, CSS, and JavaScript
- Apache (XAMPP is the documented local setup)
- Bundled Bootstrap, jQuery, DataTables, and Chart.js assets
- QA tools: PHPUnit 11.5.57 and PHPStan 2.3.1

## Features

- Student registration, sign-in, profile, room availability and booking, leave applications, complaints, and fines
- Admin dashboards and management for rooms, courses, students, complaints, leaves, fines, and access logs
- Complaint escalation from Admin to Chief Warden to Principal, with overdue tracking, reopening, audit history, and notifications

## Security

- Passwords use `password_hash()` and `password_verify()`, with `password_needs_rehash()` upgrades. The existing login helper retains exact-match plaintext compatibility for legacy accounts; successful authentication upgrades those passwords to a hash.
- CSRF tokens use `random_bytes()` and `hash_equals()`.
- Complaint authority login rotates the session ID; student, admin, and complaint authority actions verify session roles and database accounts.
- Booking and complaint workflows use prepared statements. Request values are validated with integer filters, role/status allowlists, and length checks, and rendered values are escaped with `htmlspecialchars()`.

## Fresh-clone setup

1. Install PHP 8.2 or newer, Apache, and MySQL/MariaDB. With XAMPP, place the clone under `C:\xampp\htdocs\HostelManagementsystem`.
2. Copy `hostel/includes/config.example.php` to `hostel/includes/config.php` and `hostel/admin/includes/config.example.php` to `hostel/admin/includes/config.php`. Set local database credentials in each copy; these files are ignored by Git.
3. Create a database named `hostel` and import `qa/HostelManagementsystem/schema/hostel-tables.sql`.
4. Apply `migrations/complaint_escalation_migration.sql` once. It adds the two authority tables and the default deadline setting. The base schema plus this migration defines 15 tables total.
5. Start Apache and MySQL, then open `http://localhost/HostelManagementsystem/hostel/`.

The schema and migration define tables and a default setting only; they do not include student or admin accounts. Register accounts through the application or create authority accounts using the separate local CLI utility described in [COMPLAINT_WORKFLOW.md](COMPLAINT_WORKFLOW.md).

## QA and static analysis

The QA project is under `qa/HostelManagementsystem/`. It has eight active PHPUnit test files, 42 declared test methods, and 47 expanded test cases. The recorded PHPUnit 11.5.57 / PHP 8.2.12 run reports 413 assertions. Recorded post-BOM PHPStan 2.3.1 runs at level 0 report zero errors for the app and tests. These are stored run results, not a guarantee for a fresh environment.

QA helper scripts currently contain Windows `C:\xampp` paths, including paths to an isolated test copy. They may need local path updates before use on another machine. Integration tests expect a guarded test database and account; review `qa/HostelManagementsystem/tests/bootstrap.php` before running them.
