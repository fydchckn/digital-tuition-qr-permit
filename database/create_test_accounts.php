<?php
declare(strict_types=1);

/**
 * LOCAL TEST ACCOUNT CREATOR (CLI only)
 * ------------------------------------------------------------------
 * Creates ready-to-use local test accounts for all system roles.
 *
 * Usage (PowerShell / CMD / XAMPP shell):
 *   C:\xampp\php\php.exe database\create_test_accounts.php
 *
 * One-time repair for an EXISTING local DB (resets ONLY these 4 test
 * accounts' passwords to test123 and ensures they are active; no other
 * users touched, no IDs/roles/names/emails/profiles changed):
 *   C:\xampp\php\php.exe database\create_test_accounts.php --repair-passwords
 *
 * Default test password: test123
 * Optional override (same terminal session only):
 *   PowerShell:  $env:TEST_ACCOUNT_PASSWORD = "your-password"
 *   CMD:         set TEST_ACCOUNT_PASSWORD=your-password
 *
 * Notes:
 * - CLI only (refuses browser access).
 * - Passwords are hashed with password_hash() before storage.
 * - Safe to run multiple times. Default mode NEVER overwrites existing
 *   accounts/passwords/profiles; it only creates missing ones.
 * - --repair-passwords is EXPLICIT and only affects admin_test, student_test,
 *   teacher_test, cashier_test (password_hash + status=active). It does NOT
 *   change IDs/roles/names/emails/profiles and does NOT touch any other user.
 * - For LOCAL TESTING ONLY. Do not use on production data.
 * ------------------------------------------------------------------
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$argvList = isset($argv) && is_array($argv) ? $argv : [];
$repairPasswords = in_array('--repair-passwords', $argvList, true);
$unknownArgs = array_values(array_filter($argvList, static function ($arg, $i): bool {
    return $i > 0 && !in_array($arg, ['--repair-passwords'], true);
}, ARRAY_FILTER_USE_BOTH));
if ($unknownArgs !== []) {
    fwrite(STDERR, "Unknown argument(s): " . implode(', ', $unknownArgs) . "\n");
    fwrite(STDERR, "Usage: php database/create_test_accounts.php [--repair-passwords]\n");
    exit(1);
}

$configFile = __DIR__ . '/../config/database.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "Missing config/database.php. Copy config/database.example.php and configure it first.\n");
    exit(1);
}

$envPassword = getenv('TEST_ACCOUNT_PASSWORD');
$testPassword = ($envPassword === false || trim((string) $envPassword) === '')
    ? 'test123'
    : (string) $envPassword;

if ($testPassword === '') {
    fwrite(STDERR, "Test password is empty.\n");
    exit(1);
}

require $configFile;

$testAccounts = [
    [
        'full_name' => 'Admin Test User',
        'username'  => 'admin_test',
        'email'     => 'admin.test@example.com',
        'role'      => 'admin',
        'staff'     => null, // admin dashboard does not require a staff profile
    ],
    [
        'full_name' => 'Student Test User',
        'username'  => 'student_test',
        'email'     => 'student.test@example.com',
        'role'      => 'student',
        'student'   => [
            'student_number' => 'TEST-STU-0001',
            'year_level'     => 1,
            'section'        => 'TEST-A',
            'contact_number' => '0000000000',
            'address'        => 'Local Test Address',
        ],
    ],
    [
        'full_name' => 'Teacher Test User',
        'username'  => 'teacher_test',
        'email'     => 'teacher.test@example.com',
        'role'      => 'teacher',
        'staff'     => [
            'employee_number' => 'TEST-TCH-0001',
            'position'        => 'Teacher',
            'department'      => 'Academics',
            'contact_number'  => '0000000000',
        ],
    ],
    [
        'full_name' => 'Cashier Test User',
        'username'  => 'cashier_test',
        'email'     => 'cashier.test@example.com',
        'role'      => 'cashier',
        'staff'     => [
            'employee_number' => 'TEST-CSH-0001',
            'position'        => 'Cashier',
            'department'      => 'Finance',
            'contact_number'  => '0000000000',
        ],
    ],
];

function tableHasColumn(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
    );
    $stmt->execute(['t' => $table, 'c' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

try {
    $pdo = getDatabaseConnection();
    $pdo->beginTransaction();

    $findUser = $pdo->prepare(
        'SELECT id, username, email, role, status FROM users WHERE username = :username OR email = :email LIMIT 1'
    );
    $insertUser = $pdo->prepare(
        'INSERT INTO users (full_name, username, email, password_hash, role, status)
         VALUES (:full_name, :username, :email, :password_hash, :role, :status)'
    );
    $repairUser = $pdo->prepare(
        'UPDATE users SET password_hash = :password_hash, status = :status WHERE id = :id'
    );

    $hasStudentProfiles = (function () use ($pdo): bool {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'student_profiles'");
        $stmt->execute();
        return (int) $stmt->fetchColumn() > 0;
    })();
    $hasStaffProfiles = (function () use ($pdo): bool {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'staff_profiles'");
        $stmt->execute();
        return (int) $stmt->fetchColumn() > 0;
    })();
    $hasPrograms = (function () use ($pdo): bool {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'programs'");
        $stmt->execute();
        return (int) $stmt->fetchColumn() > 0;
    })();

    $activeProgramId = null;
    if ($hasPrograms) {
        $prog = $pdo->query("SELECT id FROM programs WHERE is_active = 1 ORDER BY id ASC LIMIT 1")->fetchColumn();
        if ($prog === false) {
            $prog = $pdo->query("SELECT id FROM programs ORDER BY id ASC LIMIT 1")->fetchColumn();
        }
        $activeProgramId = $prog !== false ? (int) $prog : null;

        // Fresh DBs have no programs; create a clearly-labeled local test program
        // so the student_test profile can be linked. Never modifies existing programs.
        if ($activeProgramId === null) {
            $findProg = $pdo->prepare('SELECT id FROM programs WHERE code = :code LIMIT 1');
            $findProg->execute(['code' => 'TEST-PROG']);
            $existingProg = $findProg->fetchColumn();
            if ($existingProg !== false) {
                $activeProgramId = (int) $existingProg;
            } else {
                $insProg = $pdo->prepare(
                    'INSERT INTO programs (code, name, description, is_active) VALUES (:code, :name, :description, 1)'
                );
                $insProg->execute([
                    'code' => 'TEST-PROG',
                    'name' => 'Test Program (Local)',
                    'description' => 'Auto-created by database/create_test_accounts.php for local testing. Safe to remove if unused.',
                ]);
                $activeProgramId = (int) $pdo->lastInsertId();
                echo "CREATED PROGRAM: TEST-PROG (id={$activeProgramId}) for local testing\n";
            }
        }
    }

    $findStudentProfile = $pdo->prepare('SELECT id FROM student_profiles WHERE user_id = :user_id LIMIT 1');
    $findStaffProfile = $pdo->prepare('SELECT id FROM staff_profiles WHERE user_id = :user_id LIMIT 1');
    $findStudentNumber = $pdo->prepare('SELECT id, user_id FROM student_profiles WHERE student_number = :student_number LIMIT 1');
    $findEmployeeNumber = $pdo->prepare('SELECT id, user_id FROM staff_profiles WHERE employee_number = :employee_number LIMIT 1');

    $insertStudentProfile = $pdo->prepare(
        'INSERT INTO student_profiles (user_id, student_number, program_id, year_level, section, contact_number, address)
         VALUES (:user_id, :student_number, :program_id, :year_level, :section, :contact_number, :address)'
    );
    $insertStaffProfile = $pdo->prepare(
        'INSERT INTO staff_profiles (user_id, employee_number, position, department, contact_number)
         VALUES (:user_id, :employee_number, :position, :department, :contact_number)'
    );

    $createdUsers = 0;
    $existingUsers = 0;
    $repairedUsers = 0;
    $createdProfiles = 0;
    $skippedProfiles = 0;
    $warnings = [];

    foreach ($testAccounts as $account) {
        $findUser->execute([
            'username' => $account['username'],
            'email'    => $account['email'],
        ]);
        $existing = $findUser->fetch();

        if ($existing !== false) {
            $userId = (int) $existing['id'];
            $existingUsers++;
            if ($repairPasswords && (string) $existing['username'] === (string) $account['username']) {
                // EXPLICITLY REQUESTED repair mode only: reset password + ensure active for THIS test account.
                // Does not change id/role/name/email and does not touch any other user.
                $repairUser->execute([
                    'password_hash' => password_hash($testPassword, PASSWORD_DEFAULT),
                    'status'        => 'active',
                    'id'            => $userId,
                ]);
                $repairedUsers++;
                echo "REPAIRED (password reset, status=active): {$account['username']} (role={$existing['role']}, id={$userId})\n";
            } else {
                echo "EXISTS (no changes): {$account['username']} ({$existing['role']}, id={$userId}) - password NOT changed\n";
                if ($repairPasswords && (string) $existing['username'] !== (string) $account['username']) {
                    $warnings[] = "{$account['username']} matched by email but username differs; skipped password repair for safety.";
                } else {
                    $warnings[] = "{$account['username']} already existed; password left unchanged (script never overwrites existing passwords). Run with --repair-passwords to reset ONLY these 4 test accounts to test123.";
                }
            }
            if ((string) $existing['role'] !== (string) $account['role']) {
                $warnings[] = "Role mismatch for {$account['username']}: expected {$account['role']}, found {$existing['role']} (left unchanged).";
            }
        } else {
            $insertUser->execute([
                'full_name'     => $account['full_name'],
                'username'      => $account['username'],
                'email'         => $account['email'],
                'password_hash' => password_hash($testPassword, PASSWORD_DEFAULT),
                'role'          => $account['role'],
                'status'        => 'active',
            ]);
            $userId = (int) $pdo->lastInsertId();
            $createdUsers++;
            echo "CREATED USER: {$account['username']} ({$account['role']}, id={$userId})\n";
        }

        // Student profile (only create if missing; never overwrite)
        if ($account['role'] === 'student' && isset($account['student'])) {
            if (!$hasStudentProfiles) {
                $warnings[] = 'student_profiles table is missing; cannot create student profile.';
            } else {
                $findStudentProfile->execute(['user_id' => $userId]);
                $profileId = $findStudentProfile->fetchColumn();
                if ($profileId !== false) {
                    $skippedProfiles++;
                    echo "  PROFILE EXISTS (no changes): student_profiles id={$profileId}\n";
                } else {
                    if ($activeProgramId === null) {
                        $warnings[] = 'No program found. Create an active program first, then re-run to create the student profile.';
                    } else {
                        // Avoid collision with a student_number owned by another profile.
                        $studentNumber = $account['student']['student_number'];
                        $findStudentNumber->execute(['student_number' => $studentNumber]);
                        $numOwner = $findStudentNumber->fetch();
                        if ($numOwner !== false && (int) $numOwner['user_id'] !== $userId) {
                            $studentNumber = $studentNumber . '-U' . $userId;
                            $warnings[] = "Student number conflict; used {$studentNumber} for {$account['username']}.";
                        }
                        $insertStudentProfile->execute([
                            'user_id'        => $userId,
                            'student_number' => $studentNumber,
                            'program_id'     => $activeProgramId,
                            'year_level'     => $account['student']['year_level'],
                            'section'        => $account['student']['section'],
                            'contact_number' => $account['student']['contact_number'],
                            'address'        => $account['student']['address'],
                        ]);
                        $createdProfiles++;
                        echo "  CREATED PROFILE: student_profiles (student_number={$studentNumber}, program_id={$activeProgramId})\n";
                    }
                }
            }
        }

        // Staff profile (teacher/cashier; only create if missing; never overwrite)
        if (isset($account['staff']) && is_array($account['staff'])) {
            if (!$hasStaffProfiles) {
                $warnings[] = 'staff_profiles table is missing; cannot create staff profile for ' . $account['username'] . '.';
            } else {
                $findStaffProfile->execute(['user_id' => $userId]);
                $profileId = $findStaffProfile->fetchColumn();
                if ($profileId !== false) {
                    $skippedProfiles++;
                    echo "  PROFILE EXISTS (no changes): staff_profiles id={$profileId}\n";
                } else {
                    $employeeNumber = $account['staff']['employee_number'];
                    $findEmployeeNumber->execute(['employee_number' => $employeeNumber]);
                    $numOwner = $findEmployeeNumber->fetch();
                    if ($numOwner !== false && (int) $numOwner['user_id'] !== $userId) {
                        $employeeNumber = $employeeNumber . '-U' . $userId;
                        $warnings[] = "Employee number conflict; used {$employeeNumber} for {$account['username']}.";
                    }
                    $insertStaffProfile->execute([
                        'user_id'         => $userId,
                        'employee_number' => $employeeNumber,
                        'position'        => $account['staff']['position'],
                        'department'      => $account['staff']['department'],
                        'contact_number'  => $account['staff']['contact_number'],
                    ]);
                    $createdProfiles++;
                    echo "  CREATED PROFILE: staff_profiles (employee_number={$employeeNumber})\n";
                }
            }
        }
    }

    $pdo->commit();

    echo "\n=== Test accounts ready (local testing only) ===\n";
    echo "Mode: " . ($repairPasswords ? 'REPAIR PASSWORDS (explicitly requested)' : 'create-missing only (no overwrite)') . "\n";
    echo "Users created: {$createdUsers}, existing checked: {$existingUsers}, repaired: {$repairedUsers}\n";
    echo "Profiles created: {$createdProfiles}, existing unchanged: {$skippedProfiles}\n";
    echo "Password used: " . (($envPassword === false || trim((string) $envPassword) === '') ? 'default test123' : 'TEST_ACCOUNT_PASSWORD env var') . "\n";
    echo "Login with username or email.\n";
    echo "\nAccounts:\n";
    echo "  admin_test   / test123  (admin)\n";
    echo "  student_test / test123  (student)\n";
    echo "  teacher_test / test123  (teacher)\n";
    echo "  cashier_test / test123  (cashier)\n";
    if ($warnings !== []) {
        echo "\nWarnings:\n";
        foreach ($warnings as $w) {
            echo "  - {$w}\n";
        }
    }
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Error: " . $exception->getMessage() . "\n");
    exit(1);
}
