<?php
declare(strict_types=1);

/**
 * LOCAL TEST ACCOUNT CREATOR
 * ------------------------------------------------------------------
 * Run this file from the command line.
 *
 * PowerShell:
 *   $env:TEST_ACCOUNT_PASSWORD = "choose-a-long-local-password"
 *   C:\xampp\php\php.exe database\create_test_accounts.php
 *
 * Command Prompt:
 *   set TEST_ACCOUNT_PASSWORD=choose-a-long-local-password
 *   C:\xampp\php\php.exe database\create_test_accounts.php
 *
 * The password is read from the TEST_ACCOUNT_PASSWORD environment
 * variable so that no real password is stored in this repository.
 *
 * The value is hashed with password_hash() before it is saved.
 * Existing test accounts have their password refreshed to the
 * current environment variable value.
 *
 * These accounts are for local testing only. Change or remove them
 * before deploying the system.
 * ------------------------------------------------------------------
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$configFile = __DIR__ . '/../config/database.php';

if (!is_file($configFile)) {
    fwrite(STDERR, "Missing config/database.php. Copy config/database.example.php first.\n");
    exit(1);
}

$testPassword = trim((string) getenv('TEST_ACCOUNT_PASSWORD'));

if ($testPassword === '') {
    fwrite(STDERR, "TEST_ACCOUNT_PASSWORD is not set.\n");
    fwrite(STDERR, "Set it in this terminal before running the script.\n\n");
    fwrite(STDERR, "PowerShell:\n");
    fwrite(STDERR, "  \$env:TEST_ACCOUNT_PASSWORD = \"choose-a-long-local-password\"\n\n");
    fwrite(STDERR, "Command Prompt:\n");
    fwrite(STDERR, "  set TEST_ACCOUNT_PASSWORD=choose-a-long-local-password\n\n");
    fwrite(STDERR, "The value is read at run time and is never saved to Git.\n");
    exit(1);
}

if (strlen($testPassword) < 12) {
    fwrite(STDERR, "TEST_ACCOUNT_PASSWORD must be at least 12 characters long.\n");
    exit(1);
}

require $configFile;

$testAccounts = [
    [
        'full_name' => 'Admin Test User',
        'username'  => 'admin_test',
        'email'     => 'admin.test@example.com',
        'role'      => 'admin',
    ],
    [
        'full_name' => 'Student Test User',
        'username'  => 'student_test',
        'email'     => 'student.test@example.com',
        'role'      => 'student',
    ],
    [
        'full_name' => 'Teacher Test User',
        'username'  => 'teacher_test',
        'email'     => 'teacher.test@example.com',
        'role'      => 'teacher',
    ],
    [
        'full_name' => 'Cashier Test User',
        'username'  => 'cashier_test',
        'email'     => 'cashier.test@example.com',
        'role'      => 'cashier',
    ],
];

try {
    $pdo = getDatabaseConnection();
    $pdo->beginTransaction();

    $findUser = $pdo->prepare(
        'SELECT id FROM users WHERE username = :username OR email = :email LIMIT 1'
    );

    $insertUser = $pdo->prepare(
        'INSERT INTO users (full_name, username, email, password_hash, role, status)
         VALUES (:full_name, :username, :email, :password_hash, :role, :status)'
    );

    $updatePassword = $pdo->prepare(
        'UPDATE users SET password_hash = :password_hash WHERE id = :id'
    );

    foreach ($testAccounts as $account) {
        $findUser->execute([
            'username' => $account['username'],
            'email'    => $account['email'],
        ]);

        $existingId = $findUser->fetchColumn();

        if ($existingId !== false) {
            $updatePassword->execute([
                'password_hash' => password_hash($testPassword, PASSWORD_DEFAULT),
                'id'            => $existingId,
            ]);

            echo "UPDATED PASSWORD: {$account['username']} ({$account['role']})\n";
            continue;
        }

        $insertUser->execute([
            'full_name'     => $account['full_name'],
            'username'      => $account['username'],
            'email'         => $account['email'],
            'password_hash' => password_hash($testPassword, PASSWORD_DEFAULT),
            'role'          => $account['role'],
            'status'        => 'active',
        ]);

        echo "CREATED: {$account['username']} ({$account['role']})\n";
    }

    $pdo->commit();

    echo "\nTest accounts are ready.\n";
    echo "Password source: TEST_ACCOUNT_PASSWORD environment variable.\n";
    echo "Login with either the username or the email address.\n";
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Test account creation failed: ' . $exception->getMessage());
    fwrite(STDERR, "Test account creation failed. Check that MySQL is running and the schema is imported.\n");
    exit(1);
}
