# Digital Tuition Payment and QR Exam Permit System

A capstone project for managing student tuition assessments, payment records,
receipts, and QR-coded examination permits. The system is built with **native
PHP**, **MySQL**, **PDO**, **HTML**, **CSS**, **JavaScript**, **Bootstrap**, and
**XAMPP**.

> This repository currently contains **Task 1: Project Foundation and Database
> Setup** only. Login, dashboards, payment processing, QR generation, and
> scanning are intentionally not implemented yet.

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
├── admin/                     # Admin module (future tasks)
├── student/                   # Student module (future tasks)
├── teacher/                   # Teacher QR scanner module (future tasks)
├── cashier/                   # Cashier module (future tasks)
│
├── config/
│   ├── database.php           # Real local DB credentials (ignored by Git)
│   └── database.example.php   # Safe example configuration (committed)
│
├── services/                  # Future business-logic classes/functions
├── includes/                  # Future shared layouts and partials
│
├── assets/
│   ├── css/
│   │   └── style.css          # Welcome-page styling
│   ├── js/
│   │   └── main.js            # Minimal shared JavaScript
│   └── images/                # Future images and icons
│
├── database/
│   └── schema.sql             # Complete MySQL schema for Task 1
│
├── index.php                  # Basic welcome page and DB status check
├── README.md                  # This file
└── .gitignore                 # Keeps local secrets and temp files out of Git
```

Empty module folders contain a `.gitkeep` file so Git can track the folder
before code is added in later tasks.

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
C:\xampp\mysql\bin\mysql.exe -u root < "D:\path\to\project\database\schema.sql"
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

## 10. What Is Not Implemented Yet

The following modules are for later tasks and are intentionally absent:

- Login and registration
- Student dashboard
- Admin dashboard
- Teacher QR scanner
- Cashier module
- Payment gateway integration
- QR code generation
- Notifications

---

## 11. What to Do Next

1. Confirm that the schema imports without errors.
2. Confirm that the welcome page shows **Database connected**.
3. Review the folder structure and table list with your team.
4. Wait for approval before starting **Task 2**. Do not build login, dashboards,
   payments, or QR features yet.
