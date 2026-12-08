# Digital Tuition Payment and QR Exam Permit System

A capstone project for managing student tuition assessments, payment records,
receipts, and QR-coded examination permits. The system is built with **native
PHP**, **MySQL**, **PDO**, **HTML**, **CSS**, **JavaScript**, **Bootstrap**, and
**XAMPP**.

> This repository currently contains **Task 1: Project Foundation and Database
> Setup**, **Task 2: Authentication and Role-Based Access Control**, and
> **Task 3A: Admin User and Academic Record Management**.
> Payment processing, QR generation, and scanning are intentionally not
> implemented yet.

---

## 1. Required Software

- [XAMPP](https://www.apachefriends.org/) (Apache, PHP, MySQL/MariaDB, phpMyAdmin)
- A web browser (Chrome, Edge, Firefox, etc.)
- A code editor such as Visual Studio Code
- Git (optional, for version control)

The project uses only native PHP and does not require Composer, Node.js, React,
Laravel, or any other framework.

---

## 2. How to Install XAMPP

1. Download XAMPP from <https://www.apachefriends.org/>.
2. Run the installer and keep the default installation folder (`C:\xampp`).
3. Open the **XAMPP Control Panel**.
4. Click **Start** beside **Apache**.
5. Click **Start** beside **MySQL**.
6. Open <http://localhost> in your browser. If the XAMPP welcome page appears,
   Apache is working.

> If Apache or MySQL will not start, check whether another program is already
> using port 80 or port 3306.

---

## 3. Project Structure

```text
digital-tuition-qr-permit/
│
├── admin/
│   ├── index.php              # Admin dashboard (Task 3A)
│   ├── users.php              # User account list, search, filter, activate/deactivate
│   ├── user-form.php          # Create/edit user account and role
│   ├── students.php           # Student list, search, filter, activate/deactivate
│   ├── student-form.php       # Create/edit student account and academic profile
│   ├── student-import.php     # Two-step CSV preview and import
│   ├── staff.php              # Staff list, search, filter, activate/deactivate
│   ├── staff-form.php         # Create/edit staff account and profile
│   ├── programs.php           # Program list and year/section breakdown
│   ├── program-form.php       # Create/edit program
│   ├── audit.php              # Read-only audit log viewer
│   └── includes/
│       ├── layout.php         # Admin sidebar and page layout
│       ├── helpers.php        # Validation, audit, profile, and UI helpers
│       ├── student_import.php # CSV parsing and row validation
│       └── .htaccess          # Blocks direct browser access
│
├── student/index.php          # Student placeholder page (Task 2)
├── teacher/index.php          # Teacher/Proctor placeholder page (Task 2)
├── cashier/index.php          # Cashier placeholder page (Task 2)
│
├── config/
│   ├── app.php                # Shared app settings and URL helpers
│   ├── database.php           # Real local DB credentials (ignored by Git)
│   ├── database.example.php   # Safe example configuration (committed)
│   └── .htaccess              # Blocks direct browser access
│
├── services/                  # Future business-logic classes/functions
├── includes/
│   ├── auth.php               # Session, login, role, and CSRF helpers
│   ├── header.php             # Shared page header and navigation
│   ├── footer.php             # Shared page footer
│   ├── access-denied.php      # HTTP 403 access-denied page
│   └── .htaccess              # Blocks direct browser access
│
├── assets/
│   ├── css/
│   │   └── style.css          # Shared page and admin styling
│   ├── js/
│   │   └── main.js            # Minimal shared JavaScript
│   ├── images/                # Future images and icons
│   └── samples/
│       └── student-import-sample.csv # Fictional CSV import sample
│
├── database/
│   ├── schema.sql             # Complete MySQL schema
│   ├── create_test_accounts.php # Local test accounts (CLI only)
│   ├── create_sample_programs.php # Local sample programs (CLI only)
│   └── .htaccess              # Blocks direct browser access
│
├── index.php                  # Home page and DB status check
├── login.php                  # Login page
├── logout.php                 # Logout handler
├── README.md                  # This file
└── .gitignore                 # Keeps local secrets and temp files out of Git
```

The admin folder now contains the Task 3A management module. The student,
teacher, and cashier folders still contain role-protected placeholder pages
whose features belong to later tasks.

---

## 4. Create the Database

The schema file creates the database automatically. You can import it directly.

### Option A: Import using phpMyAdmin (recommended)

1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Open <http://localhost/phpmyadmin>.
3. Click **Import** in the top menu.
4. Click **Choose File** and select:

   ```text
   database/schema.sql
   ```

5. Leave the format as **SQL**.
6. Click **Import**.
7. After it finishes, the database `digital_tuition_qr_permit` should appear in
   the left sidebar with 16 tables.

> If you already imported the schema and want a fresh copy, drop the
> `digital_tuition_qr_permit` database in phpMyAdmin first, then import
> `schema.sql` again.

### Option B: Import using the MySQL command line

Open **XAMPP Shell** or a Command Prompt, then run:

```bat
C:\xampp\mysql\bin\mysql.exe -u root < "C:\xampp\htdocs\digital-tuition-qr-permit\database\schema.sql"
```

If your MySQL root account has a password, add `-p` and enter it when prompted.

### Error: `Table 'programs' already exists`

If phpMyAdmin shows:

```text
#1050 - Table 'programs' already exists
```

the schema has **already been imported successfully**. You do not need to import
it again. Start MySQL and confirm that `digital_tuition_qr_permit` contains 16
tables.

To intentionally start from a clean database:

1. In phpMyAdmin, select `digital_tuition_qr_permit`.
2. Open the **Operations** tab.
3. Click **Drop the database**.
4. Import `database/schema.sql` again.

Only do this while the database has no real records. It deletes all data.

---

## 5. Configure the Database Connection

1. Open the `config` folder.
2. Copy `database.example.php`.
3. Rename the copy to `database.php`.
4. Edit the values:

> In this workspace, `config/database.php` is already present with the default
> XAMPP values. If you clone the project on another computer, the file will be
> missing because Git ignores it. Copy the example file again there.

```php
const DB_HOST = '127.0.0.1';
const DB_PORT = '3306';
const DB_NAME = 'digital_tuition_qr_permit';
const DB_USER = 'root';
const DB_PASS = ''; // Default XAMPP root password is empty
```

Default XAMPP credentials are:

| Setting | Value |
|---|---|
| Host | `127.0.0.1` |
| Port | `3306` |
| Database | `digital_tuition_qr_permit` |
| Username | `root` |
| Password | *(empty)* |

`config/database.php` is listed in `.gitignore`, so your real credentials are
not committed to GitHub. Commit only `config/database.example.php`.

---

## 6. Run the Project Locally

### Option A: Use XAMPP Apache (current setup)

The project is installed at:

```text
C:\xampp\htdocs\digital-tuition-qr-permit
```

1. Make sure Apache and MySQL are running.
2. Open:

   ```text
   http://localhost/digital-tuition-qr-permit/
   ```

If you copy the project to another computer, place the folder inside that
computer's `htdocs` folder using the same folder name.

### Option B: Use PHP's built-in server

Open a terminal in the project folder and run:

```bat
C:\xampp\php\php.exe -S localhost:8000
```

Then open <http://localhost:8000>.

> The PHP built-in server does **not** read `.htaccess` files. Use XAMPP Apache
> for the complete setup, including the rules that block direct access to
> `config/`, `database/`, and `includes/`.

---

## 7. Test the PHP Database Connection

### Test using the welcome page

Open the project in your browser. The **Setup status** card should show a green
**Database connected** badge.

- Gray badge: `config/database.php` is missing.
- Red badge: MySQL is stopped, the database is missing, or the credentials are
  wrong.
- Green badge: PHP successfully connected to MySQL using PDO.

You can also open phpMyAdmin and confirm that the
`digital_tuition_qr_permit` database contains the 16 tables listed below.

---

## 8. Database Tables and Relationships

The schema contains these 16 tables:

| Table | Purpose |
|---|---|
| `programs` | Academic programs offered by the school |
| `users` | Login accounts with roles: admin, student, teacher, cashier |
| `student_profiles` | Student number, program, year level, and contact details |
| `staff_profiles` | Employee number, position, and department |
| `examination_periods` | Exam schedule, school year, semester, and status |
| `fee_schedules` | Examination fee per program per examination period |
| `assessments` | Amount a student must pay for one examination period |
| `payments` | Individual full or partial payments |
| `payment_events` | Append-only history of payment actions |
| `receipts` | One unique receipt per payment |
| `permits` | One exam permit per fully paid assessment |
| `qr_tokens` | SHA-256 hashes of QR tokens (raw tokens are never stored) |
| `scan_logs` | Append-only record of QR scan attempts |
| `notifications` | In-system messages for users |
| `audit_logs` | Append-only record of important system actions |
| `settings` | Key/value system configuration |

### Main relationships

```text
users (1) ──── (1) student_profiles
users (1) ──── (1) staff_profiles
programs (1) ──── (N) student_profiles
programs (1) ──── (N) fee_schedules
examination_periods (1) ──── (N) fee_schedules
examination_periods (1) ──── (N) assessments
student_profiles (1) ──── (N) assessments
assessments (1) ──── (N) payments
payments (1) ──── (1) receipts
payments (1) ──── (N) payment_events
assessments (1) ──── (1) permits
permits (1) ──── (N) qr_tokens
qr_tokens (1) ──── (N) scan_logs
users (1) ──── (N) notifications
users (1) ──── (N) audit_logs
```

---

## 9. Important Database Rules

- Monetary columns use `DECIMAL(12,2)`.
- All timestamps use UTC. The PDO connection also sets the MySQL session time
  zone to `+00:00`.
- A student can have only **one assessment per examination period**. This is
  enforced by a unique constraint.
- Partial payments are stored as separate `payments` rows.
- A partial payment does **not** automatically create a permit.
- The default setting `permit_requires_full_payment` is `1`. Future permit
  code must check that the assessment is fully paid before issuing a permit.
- Receipt numbers, provider references, permit numbers, and QR token hashes
  are unique.
- QR tokens are stored as SHA-256 hashes only. Raw QR tokens are never stored.
- Foreign keys use `RESTRICT` to prevent accidental deletion of related data.
- Triggers block deletion or modification of financial records, receipts,
  permits, scan logs, and audit logs. Use status changes such as **voided**,
  **cancelled**, **revoked**, or **expired** instead.

---

## 10. Task 2: Authentication and Role-Based Access Control

### 10.1 How login works

1. The user opens `login.php`.
2. PHP starts a secure session and creates a CSRF token.
3. The user submits a **username or email**, a **password**, and the token.
4. `login.php` verifies the CSRF token and validates the input.
5. A PDO **prepared statement** looks up the account by username or email.
6. `password_verify()` compares the submitted password with the stored hash.
7. Only accounts with `status = 'active'` are allowed to log in.
8. On success:
   - the session ID is regenerated with `session_regenerate_id(true)`;
   - the user ID, role, name, username, and email are stored in the session;
   - `last_login_at` is updated;
   - a new CSRF token is issued;
   - the user is redirected to their role page.
9. On failure, the same generic message is shown:
   **"Invalid username/email or password."**
   This avoids revealing whether an account exists.

### 10.2 Role permissions

| Role | Home page | Allowed pages |
|---|---|---|
| `admin` | `admin/index.php` | Admin pages only |
| `student` | `student/index.php` | Student pages only |
| `teacher` | `teacher/index.php` | Teacher/Proctor pages only |
| `cashier` | `cashier/index.php` | Cashier pages only |

Every protected page calls `requireRole(...)` on the server. Hiding links in the
navigation is **not** used as security. A logged-in user who opens another
role's page receives an **HTTP 403 Access Denied** page.

### 10.3 Important authentication files

| File | Purpose |
|---|---|
| `config/app.php` | App name, timezone, base URL helper, redirect helper, and `e()` escaping helper |
| `includes/auth.php` | Session startup, `isLoggedIn()`, `currentUser()`, `loginUser()`, `logoutUser()`, `requireLogin()`, `requireRole()`, CSRF helpers |
| `includes/header.php` | Shared Bootstrap navigation bar |
| `includes/footer.php` | Shared footer and scripts |
| `includes/access-denied.php` | Safe 403 page |
| `login.php` | Login form and credential check |
| `logout.php` | Destroys the session and redirects to login |
| `database/create_test_accounts.php` | CLI script that creates hashed test accounts from `TEST_ACCOUNT_PASSWORD` |

The `.htaccess` files in `config/`, `database/`, and `includes/` block direct
browser access to those folders when the project runs under Apache.

### 10.4 Create the test accounts

The test password is **not stored in this repository**. The script reads it from
the `TEST_ACCOUNT_PASSWORD` environment variable. Set the variable in the same
terminal that runs the script.

**PowerShell:**

```powershell
$env:TEST_ACCOUNT_PASSWORD = "choose-a-long-local-password"
C:\xampp\php\php.exe database\create_test_accounts.php
```

**Command Prompt:**

```bat
set TEST_ACCOUNT_PASSWORD=choose-a-long-local-password
C:\xampp\php\php.exe database\create_test_accounts.php
```

Expected output:

```text
CREATED: admin_test (admin)
CREATED: student_test (student)
CREATED: teacher_test (teacher)
CREATED: cashier_test (cashier)

Test accounts are ready.
Password source: TEST_ACCOUNT_PASSWORD environment variable.
Login with either the username or the email address.
```

If the variable is missing, the script stops and prints the same setup
instructions. The value must be at least 12 characters long.

Running the script again is safe. Missing accounts are created, and existing
test accounts have their password refreshed to the current value of the
environment variable.

> The variable exists only in that terminal window. Open a new terminal and you
> must set it again. The script hashes the value with
> `password_hash(..., PASSWORD_DEFAULT)` before saving it, so the plain-text
> password is never written to the database or to Git.
>
> The script is CLI-only and refuses to run in a browser.

### 10.5 Test accounts

| Role | Username | Email | Password |
|---|---|---|---|
| Admin | `admin_test` | `admin.test@example.com` | the value of `TEST_ACCOUNT_PASSWORD` |
| Student | `student_test` | `student.test@example.com` | the value of `TEST_ACCOUNT_PASSWORD` |
| Teacher/Proctor | `teacher_test` | `teacher.test@example.com` | the value of `TEST_ACCOUNT_PASSWORD` |
| Cashier | `cashier_test` | `cashier.test@example.com` | the value of `TEST_ACCOUNT_PASSWORD` |

> These are local test accounts only. Change or delete them before deploying
> the system.

### 10.6 Testing checklist

Start **Apache** and **MySQL**, then open
<http://localhost/digital-tuition-qr-permit/>.

| # | Test | Expected result |
|---|---|---|
| 1 | Log in as `admin_test` with the password set in `TEST_ACCOUNT_PASSWORD` | Redirected to `admin/index.php` and sees **Admin Module** |
| 1b | Log in as `student.test@example.com` with the same password | Redirected to `student/index.php` (email login works) |
| 2 | Log in as `admin_test` with a wrong password | Stays on the login page and sees **Invalid username/email or password.** |
| 3 | Log in as `not_a_real_user` with any password | Same generic error; the page does not say the account is missing |
| 4 | While logged in as Admin, open `admin/index.php` | Page loads normally |
| 5 | While logged in as Student, open `admin/index.php` | **HTTP 403 Access Denied** page |
| 6 | While logged in as Teacher, open `cashier/index.php` | **HTTP 403 Access Denied** page |
| 7 | While logged in as Cashier, open `student/index.php` | **HTTP 403 Access Denied** page |
| 8 | Log out, then open `admin/index.php` directly | Redirected to `login.php` |
| 9 | Log out and press the browser Back button, then reload | Login page appears; protected page is not served from cache |
| 10 | Log in, note the session cookie, then log out | The old session cookie no longer works; a new login creates a new session ID |

Additional checks:

- Submit the login form with the CSRF token removed or changed → **Your session
  expired. Please refresh the page and try again.**
- Open `http://localhost/digital-tuition-qr-permit/config/database.php`
  directly → **403 Forbidden**.
- Open `http://localhost/digital-tuition-qr-permit/database/schema.sql`
  directly → **403 Forbidden**.

### 10.7 Security features implemented

- Passwords hashed with `password_hash(..., PASSWORD_DEFAULT)`.
- Passwords checked with `password_verify()`.
- Password fields include an eye icon to show or hide the entered value.
- PDO prepared statements for all database queries.
- Session ID regenerated after login to prevent session fixation.
- Session cookie uses `HttpOnly` and `SameSite=Lax`; `Secure` is enabled
  automatically under HTTPS.
- CSRF token required on the login form and compared with `hash_equals()`.
- Generic login error so account existence is not revealed.
- Server-side role checks on every protected page.
- Output escaped with `htmlspecialchars()` through the `e()` helper.
- Security headers: `X-Content-Type-Options`, `X-Frame-Options`, and
  `Referrer-Policy`.
- Protected pages send `Cache-Control: no-store` so they are not shown after
  logout.
- Direct browser access to `config/`, `database/`, and `includes/` is blocked
  under Apache.
- `config/database.php` remains ignored by Git and is never committed.

### 10.8 Known limitations

- The role is read from the session. If an admin changes a user's role in the
  database, that user must log out and log in again before the new role applies.
- There is no login rate limiting or account lockout yet.
- There is no password reset or "remember me" feature yet.
- Login attempts are not yet written to `audit_logs`; that table is ready for a
  later task.
- Sessions are stored in PHP's default session storage and may expire when the
  PHP session garbage collector runs.
- The PHP built-in server ignores `.htaccess`; use Apache for the full setup.

---

## 11. Task 3A: Admin User and Academic Record Management

### 11.1 Completed scope

The admin module now includes:

- Admin-only dashboard with real database counts.
- Sidebar navigation and logout.
- User account list, search, role/status filters, create, edit, role assignment,
  activation, and deactivation.
- Student account and academic profile management.
- Staff account and staff profile management.
- Program create/edit/activate/deactivate and year-level/section breakdown.
- Two-step student CSV import with validation preview and row results.
- Append-only audit logging and a read-only audit log viewer.

Task 3A does **not** include examination periods, fee schedules, assessments,
payments, QR generation, scanning, notifications, or reports.

### 11.2 Admin files

| File | Purpose |
|---|---|
| `admin/index.php` | Dashboard with active-user, student, staff, and program counts |
| `admin/users.php` | User list, search, role/status filters, activate/deactivate |
| `admin/user-form.php` | Create/edit any user account and assign its role |
| `admin/students.php` | Student list, search, program/status filters, activate/deactivate |
| `admin/student-form.php` | Create/edit student account and `student_profiles` row |
| `admin/student-import.php` | CSV upload, preview, confirmation, and import report |
| `admin/staff.php` | Staff list, search, role/status filters, activate/deactivate |
| `admin/staff-form.php` | Create/edit staff account and `staff_profiles` row |
| `admin/programs.php` | Program list plus year-level/section breakdown |
| `admin/program-form.php` | Create/edit program and its active status |
| `admin/audit.php` | Read-only audit log viewer |
| `admin/includes/layout.php` | Admin sidebar, flash messages, page start/end |
| `admin/includes/helpers.php` | Validation, role/status helpers, audit writer, profile upserts |
| `admin/includes/student_import.php` | CSV parsing, MIME checks, duplicate detection, row validation |
| `assets/samples/student-import-sample.csv` | Fictional sample file for development |

### 11.3 Database changes

**No schema changes were required for Task 3A.** The existing Task 1 schema already
supports every feature:

- `users` stores accounts, roles, statuses, and password hashes.
- `student_profiles` stores student number, program, year level, and section.
- `staff_profiles` stores employee number, position, department, and contact details.
- `programs` stores program code, name, description, and active status.
- `audit_logs` stores append-only audit records.

Year level is stored as a number on `student_profiles`. Section is stored as
free text on `student_profiles`; there is intentionally **no separate section
table**. Section suggestions come from values already used by students.

### 11.4 Security and data rules

- Every admin page starts with `requireRole('admin')`.
- All forms use the existing session CSRF token.
- All database queries use PDO prepared statements.
- All displayed values pass through the existing `e()` escaping helper.
- New passwords use `password_hash(..., PASSWORD_DEFAULT)` and are never displayed.
- The admin cannot deactivate, suspend, or remove the admin role from their own account.
- The last active administrator cannot be deactivated, suspended, or demoted.
- Accounts and academic records are never hard-deleted by the application.
- Program deactivation keeps all existing student profiles and history.
- Staff and student profiles are linked one-to-one with the existing `users` row.
- Audit rows are append-only; the database triggers block updates and deletes.
- Direct browser access to `admin/includes/` is blocked by `.htaccess`.

### 11.5 How to use the admin module

1. Log in as an administrator.
2. Open `admin/index.php`.
3. Use the sidebar to open **User Accounts**, **Student Records**,
   **Staff Records**, **Programs & Sections**, **Student CSV Import**, or
   **Audit Log**.

**User Accounts:** create an account, assign one of the four roles, set an initial
password, and use the Activate/Deactivate button in the list. Editing an account
with a blank password keeps the existing password.

**Student Records:** use **Add Student** to create the login and academic profile
together. Use **Add Profile** when an existing student account has no profile.
Student numbers must be unique. The edit form updates the profile in place, so
assessment and payment history is preserved.

**Staff Records:** create teacher/proctor, cashier, or administrator staff. Each
staff profile uses the existing employee number uniqueness rule and remains linked
to its single user account. **Add Profile** is available for staff accounts created
before Task 3A.

**Programs & Sections:** add or edit programs, activate/deactivate them, and review
student counts by year level and section. Inactive programs can still be viewed,
but new student profiles must use an active program.

If the Program dropdown is empty, no programs have been created yet. Create one
under **Programs & Sections → Add Program**. For local development, you can also
seed a small set of fictional programs:

```powershell
C:\xampp\php\php.exe database\create_sample_programs.php
```

The script is safe to run more than once; it skips program codes that already exist.

**Student CSV Import:** upload a `.csv` file, review the validation summary, then
confirm the import. Valid rows are inserted in one transaction with savepoints;
rejected rows are listed with reasons. Imported accounts start **inactive** with an
unknown placeholder password, so the administrator must edit each imported student,
set a password, and activate the account before login is possible.

**Audit Log:** read-only list of administrator actions. Use the filters to find an
action, actor, or entity. There are no edit or delete controls.

### 11.6 CSV import format

Required columns:

```text
full_name,username,email,student_number,program_code,year_level
```

Optional columns:

```text
section,contact_number,address
```

Complete example:

```csv
full_name,username,email,student_number,program_code,year_level,section,contact_number,address
Sample Student One,student.sample01,student.sample01@example.com,2026-0001,BSIT,1,1-A,09170000001,Sample City
Sample Student Two,student.sample02,student.sample02@example.com,2026-0002,BSIT,2,2-B,09170000002,Sample City
```

A downloadable fictional sample is included at
`assets/samples/student-import-sample.csv`.

**Before importing:** create the referenced program code (for example `BSIT`) and
make sure it is active. Use fictional students only during development.

Import rules:

- Only `.csv` files up to 2 MB and up to 300 data rows are accepted.
- Required columns are checked before any row is imported.
- Student numbers, usernames, and emails must be unique in the file and database.
- Program codes must exist and be active.
- Year level must be 1–6.
- Invalid and duplicate rows are shown in the preview and cannot be silently skipped.
- Confirming the import revalidates every row before inserting.
- The whole import uses a database transaction; each row uses a savepoint.
- Successful and rejected row counts are reported after import.
- The import is written to `audit_logs`.

### 11.7 Task 3A testing checklist

Start Apache and MySQL, then open
<http://localhost/digital-tuition-qr-permit/>.

| # | Test | Expected result |
|---|---|---|
| 1 | Log in as Admin and open `admin/index.php` | Dashboard loads with summary cards and sidebar |
| 2 | While logged in as Student, open `admin/index.php` | HTTP 403 Access Denied |
| 3 | While logged in as Teacher, open `admin/index.php` | HTTP 403 Access Denied |
| 4 | While logged in as Cashier, open `admin/index.php` | HTTP 403 Access Denied |
| 5 | **User Accounts → Create User** | New account appears in the list |
| 6 | Edit that account and change its role | New role is shown and saved |
| 7 | Use **Deactivate** then **Activate** on the account | Status changes in the list and database |
| 8 | **Student Records → Add Student**, then edit it | Account and profile are created/updated; history remains |
| 9 | Try to create another student with the same student number | Validation error; no duplicate profile is created |
| 10 | **Staff Records → Create Staff**, then edit it | Account and staff profile are created/updated |
| 11 | **Programs & Sections → Add Program**, edit it, deactivate/reactivate it | Program changes and status are saved |
| 12 | **Student CSV Import** with valid sample rows | Preview shows valid rows; confirm imports them |
| 13 | Import a file with a duplicate number and an invalid program code | Both rows are rejected with reasons; valid rows still import |
| 14 | Open **Audit Log** after making changes | New entries show the actor, action, entity, and old/new values |
| 15 | Log out, then open `admin/index.php` directly | Redirected to `login.php`; login still works normally |

Additional checks:

- Try to deactivate your own admin account → blocked with a message.
- Try to remove the last active administrator → blocked with a message.
- Submit an admin form with the CSRF token removed → rejected.
- Upload a `.txt` file or a CSV missing required columns → rejected with a message.
- Open `admin/includes/helpers.php` directly → **403 Forbidden** under Apache.

### 11.8 Known limitations

- Lists show up to 200 matching records; pagination is not implemented yet.
- Role changes require the affected user to log out and log in again because the
  current role is stored in the session.
- Passwords for imported CSV accounts must be set manually, one student at a time,
  through the edit form.
- CSV import intentionally supports only the documented columns and 300 rows.
- There is no password reset, email notification, login rate limiting, or lockout.
- There is no undo action. Deactivation is used instead of hard deletion.
- The PHP built-in server ignores `.htaccess`; use Apache for the complete setup.

---

## 12. What Is Not Implemented Yet

The following modules are for later tasks and are intentionally absent:

- Student dashboard features
- Teacher QR scanner
- Cashier payment processing
- Payment gateway integration
- QR code generation
- Examination period management
- Fee schedule and assessment management
- Notifications
- Reports and exports beyond the CSV student import
- Refund processing

---

## 13. What to Do Next

1. Run `C:\xampp\php\php.exe database\create_test_accounts.php` if the test accounts
   were removed or need a password refresh.
2. Test all four roles using the checklists in sections 10.6 and 11.7.
3. Confirm that cross-role pages return **HTTP 403**.
4. Review the admin module and audit log with your team.
5. Wait for approval before starting **Task 3B**.
