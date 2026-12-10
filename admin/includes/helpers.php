<?php
declare(strict_types=1);

/**
 * ADMIN MODULE HELPERS
 * ------------------------------------------------------------------
 * Shared functions used by the admin pages. This file expects the
 * existing global helpers from config/app.php and includes/auth.php
 * to be loaded already.
 * ------------------------------------------------------------------
 */

const ADMIN_YEAR_LEVELS = [1, 2, 3, 4];

/**
 * Build a URL inside the admin module.
 */
function adminUrl(string $path = ''): string
{
    return appUrl('admin/' . ltrim($path, '/'));
}

/**
 * Redirect inside the admin module.
 */
function redirectAdmin(string $path): never
{
    redirect('admin/' . ltrim($path, '/'));
}

/**
 * Store a message that will be shown after the next redirect.
 */
function setAdminFlash(string $type, string $message): void
{
    if (!in_array($type, ['success', 'danger', 'warning', 'info'], true)) {
        $type = 'info';
    }

    $_SESSION['admin_flashes'][] = [
        'type'    => $type,
        'message' => $message,
    ];
}

/**
 * Read and clear all queued admin messages.
 *
 * @return array<int, array{type: string, message: string}>
 */
function takeAdminFlashes(): array
{
    $flashes = $_SESSION['admin_flashes'] ?? [];
    unset($_SESSION['admin_flashes']);

    return is_array($flashes) ? $flashes : [];
}

/**
 * Is the current request a POST request?
 */
function isAdminPost(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/**
 * Reject a POST request that does not contain the session CSRF token.
 */
function requireAdminCsrf(string $redirectPath = 'index.php'): void
{
    if (!verifyCsrfToken((string) ($_POST['csrf_token'] ?? ''))) {
        setAdminFlash('danger', 'Your session expired. Please try again.');
        redirectAdmin($redirectPath);
    }
}

/**
 * Read a trimmed string from an input array.
 */
function adminInput(array $input, string $key): string
{
    return trim((string) ($input[$key] ?? ''));
}

/**
 * Print the validation message for one field, if there is one.
 */
function adminFieldError(array $errors, string $field): string
{
    return isset($errors[$field])
        ? '<div class="invalid-feedback d-block">' . e((string) $errors[$field]) . '</div>'
        : '';
}

/**
 * Add the "is-invalid" class to a form field with an error.
 */
function adminFieldClass(array $errors, string $field, string $base = 'form-control'): string
{
    return $base . (isset($errors[$field]) ? ' is-invalid' : '');
}

/**
 * Hidden CSRF input used by every admin form.
 */
function adminCsrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrfToken()) . '">';
}

/**
 * Every role value allowed by the users table.
 *
 * @return string[]
 */
function roleValues(): array
{
    return ['admin', 'student', 'teacher'];
}

/**
 * Roles that belong in the staff module.
 *
 * @return string[]
 */
function staffRoleValues(): array
{
    return ['admin', 'teacher'];
}

/**
 * Every status value allowed by the users table.
 *
 * @return string[]
 */
function statusValues(): array
{
    return ['active', 'inactive', 'suspended'];
}

/**
 * Year levels supported by the current schema.
 *
 * @return int[]
 */
function yearLevelOptions(): array
{
    return ADMIN_YEAR_LEVELS;
}

/**
 * Bootstrap badge color for a role.
 */
function roleBadgeClass(string $role): string
{
    return match ($role) {
        'admin'   => 'text-bg-danger',
        'student' => 'text-bg-success',
        'teacher' => 'text-bg-warning',
        default   => 'text-bg-secondary',
    };
}

/**
 * Bootstrap badge color for an account status.
 */
function statusBadgeClass(string $status): string
{
    return match ($status) {
        'active'    => 'text-bg-success',
        'inactive'  => 'text-bg-secondary',
        'suspended' => 'text-bg-danger',
        default     => 'text-bg-secondary',
    };
}

require_once __DIR__ . '/../../includes/audit.php';

/**
 * Pick the account fields that are safe to store in an audit log.
 */
function userAuditValues(array $user): array
{
    return [
        'full_name' => (string) ($user['full_name'] ?? ''),
        'username'  => (string) ($user['username'] ?? ''),
        'email'     => (string) ($user['email'] ?? ''),
        'role'      => (string) ($user['role'] ?? ''),
        'status'    => (string) ($user['status'] ?? ''),
    ];
}

/**
 * Pick the student profile fields that are safe to store in an audit log.
 */
function studentProfileAuditValues(?array $profile): array
{
    if ($profile === null) {
        return [];
    }

    return [
        'student_number' => (string) ($profile['student_number'] ?? ''),
        'program_id'     => (int) ($profile['program_id'] ?? 0),
        'year_level'     => (int) ($profile['year_level'] ?? 0),
        'section'        => (string) ($profile['section'] ?? ''),
        'contact_number' => (string) ($profile['contact_number'] ?? ''),
        'address'        => (string) ($profile['address'] ?? ''),
    ];
}

/**
 * Pick the staff profile fields that are safe to store in an audit log.
 */
function staffProfileAuditValues(?array $profile): array
{
    if ($profile === null) {
        return [];
    }

    return [
        'employee_number' => (string) ($profile['employee_number'] ?? ''),
        'position'        => (string) ($profile['position'] ?? ''),
        'department'      => (string) ($profile['department'] ?? ''),
        'contact_number'  => (string) ($profile['contact_number'] ?? ''),
    ];
}

/**
 * Validate a new password. Returns an error message or null.
 */
function validatePasswordStrength(string $password): ?string
{
    if (strlen($password) < 12) {
        return 'Password must be at least 12 characters long.';
    }

    if (strlen($password) > 72) {
        return 'Password must be 72 characters or fewer.';
    }

    if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
        return 'Password must include at least one letter and one number.';
    }

    return null;
}

/**
 * Validate the common account fields used by the user, student, and staff forms.
 *
 * @param array<string, mixed> $input
 * @param string[]             $allowedRoles
 * @return array{values: array<string, string>, errors: array<string, string>}
 */
function validateAccountData(
    array $input,
    array $allowedRoles,
    bool $requirePassword,
    PDO $pdo,
    ?int $excludeUserId = null
): array {
    $values = [
        'full_name'        => adminInput($input, 'full_name'),
        'username'         => adminInput($input, 'username'),
        'email'            => adminInput($input, 'email'),
        'role'             => adminInput($input, 'role'),
        'status'           => adminInput($input, 'status') ?: 'active',
        'password'         => (string) ($input['password'] ?? ''),
        'password_confirm' => (string) ($input['password_confirm'] ?? ''),
    ];

    $errors = [];

    if ($values['full_name'] === '') {
        $errors['full_name'] = 'Full name is required.';
    } elseif (strlen($values['full_name']) > 150) {
        $errors['full_name'] = 'Full name must be 150 characters or fewer.';
    }

    if ($values['username'] === '') {
        $errors['username'] = 'Username is required.';
    } elseif (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $values['username'])) {
        $errors['username'] = 'Use 3-50 letters, numbers, dots, underscores, or hyphens.';
    }

    if ($values['email'] === '') {
        $errors['email'] = 'Email address is required.';
    } elseif (strlen($values['email']) > 150 || filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false) {
        $errors['email'] = 'Enter a valid email address (150 characters or fewer).';
    }

    if (!in_array($values['role'], roleValues(), true) || !in_array($values['role'], $allowedRoles, true)) {
        $errors['role'] = 'Select a valid role for this module.';
    }

    if (!in_array($values['status'], statusValues(), true)) {
        $errors['status'] = 'Select a valid account status.';
    }

    if ($requirePassword && $values['password'] === '') {
        $errors['password'] = 'Password is required.';
    } elseif ($values['password'] !== '') {
        $passwordError = validatePasswordStrength($values['password']);

        if ($passwordError !== null) {
            $errors['password'] = $passwordError;
        }
    }

    if ($values['password'] !== $values['password_confirm']) {
        $errors['password_confirm'] = 'The password confirmation does not match.';
    }

    if ($values['username'] !== '') {
        $sql = 'SELECT id FROM users WHERE username = :username';
        $params = ['username' => $values['username']];

        if ($excludeUserId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $excludeUserId;
        }

        $statement = $pdo->prepare($sql . ' LIMIT 1');
        $statement->execute($params);

        if ($statement->fetchColumn() !== false) {
            $errors['username'] = 'That username is already taken.';
        }
    }

    if ($values['email'] !== '') {
        $sql = 'SELECT id FROM users WHERE email = :email';
        $params = ['email' => $values['email']];

        if ($excludeUserId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $excludeUserId;
        }

        $statement = $pdo->prepare($sql . ' LIMIT 1');
        $statement->execute($params);

        if ($statement->fetchColumn() !== false) {
            $errors['email'] = 'That email address is already registered.';
        }
    }

    return ['values' => $values, 'errors' => $errors];
}

/**
 * Load one account without selecting its password hash.
 */
function loadUser(PDO $pdo, int $userId): ?array
{
    $statement = $pdo->prepare(
        'SELECT id, full_name, username, email, role, status, last_login_at, created_at
         FROM users
         WHERE id = :id
         LIMIT 1'
    );
    $statement->execute(['id' => $userId]);
    $user = $statement->fetch();

    return $user === false ? null : $user;
}

/**
 * Load one account or redirect with a friendly message.
 */
function requireUserRecord(PDO $pdo, int $userId, string $redirectPath): array
{
    $user = loadUser($pdo, $userId);

    if ($user === null) {
        setAdminFlash('danger', 'Account not found.');
        redirectAdmin($redirectPath);
    }

    return $user;
}

/**
 * Lock one account row for the duration of a transaction.
 */
function lockUser(PDO $pdo, int $userId): ?array
{
    $statement = $pdo->prepare(
        'SELECT id, full_name, username, email, role, status
         FROM users
         WHERE id = :id
         LIMIT 1
         FOR UPDATE'
    );
    $statement->execute(['id' => $userId]);
    $user = $statement->fetch();

    return $user === false ? null : $user;
}

/**
 * Enforce the self-protection and last-active-administrator rules.
 *
 * Must be called inside a transaction because it uses SELECT ... FOR UPDATE.
 */
function adminSafetyError(
    PDO $pdo,
    array $target,
    int $actorId,
    string $newRole,
    string $newStatus
): ?string {
    if ((int) $target['id'] === $actorId) {
        if ($newRole !== 'admin' || $newStatus !== 'active') {
            return 'You cannot deactivate, suspend, or remove the administrator role from your own account.';
        }
    }

    $targetIsActiveAdmin = $target['role'] === 'admin' && $target['status'] === 'active';
    $staysActiveAdmin    = $newRole === 'admin' && $newStatus === 'active';

    if ($targetIsActiveAdmin && !$staysActiveAdmin) {
        $statement = $pdo->query(
            "SELECT id FROM users WHERE role = 'admin' AND status = 'active' FOR UPDATE"
        );
        $activeAdminIds = $statement->fetchAll(PDO::FETCH_COLUMN);

        if (count($activeAdminIds) <= 1) {
            return 'The last active administrator account cannot be deactivated, suspended, or demoted.';
        }
    }

    return null;
}

/**
 * Activate or deactivate one account with the safety rules applied.
 *
 * @param string[]|null $expectedRoles
 * @return array{ok: bool, message: string}
 */
function changeAccountStatus(
    PDO $pdo,
    int $actorId,
    int $targetId,
    string $newStatus,
    ?array $expectedRoles = null,
    string $auditAction = 'user_status_changed'
): array {
    if (!in_array($newStatus, ['active', 'inactive'], true)) {
        return ['ok' => false, 'message' => 'Invalid account status.'];
    }

    $pdo->beginTransaction();

    try {
        $target = lockUser($pdo, $targetId);

        if ($target === null) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'Account not found.'];
        }

        if ($expectedRoles !== null && !in_array($target['role'], $expectedRoles, true)) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => 'That account does not belong to this module.'];
        }

        $safetyError = adminSafetyError($pdo, $target, $actorId, (string) $target['role'], $newStatus);

        if ($safetyError !== null) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => $safetyError];
        }

        if ($target['status'] !== $newStatus) {
            $update = $pdo->prepare('UPDATE users SET status = :status WHERE id = :id');
            $update->execute([
                'status' => $newStatus,
                'id'     => $targetId,
            ]);

            writeAuditLog(
                $pdo,
                $actorId,
                $auditAction,
                'user',
                $targetId,
                ['status' => (string) $target['status']],
                ['status' => $newStatus]
            );
        }

        $pdo->commit();

        return ['ok' => true, 'message' => 'Account status updated.'];
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Account status update failed: ' . $exception->getMessage());

        return ['ok' => false, 'message' => 'The account status could not be updated.'];
    }
}

/**
 * Load programs for a select box.
 *
 * @return array<int, array<string, mixed>>
 */
function programOptions(PDO $pdo): array
{
    return $pdo->query(
        'SELECT id, code, name, is_active FROM programs ORDER BY is_active DESC, code'
    )->fetchAll();
}

/**
 * Generate a unique student number for a new student record.
 * Format: STU-YYYY-XXXXX (fits varchar(30)). Generated once at creation and
 * never regenerated on view/edit.
 */
function generateUniqueStudentNumber(PDO $pdo): string
{
    $year = gmdate('Y');
    for ($i = 0; $i < 20; $i++) {
        $candidate = substr('STU-' . $year . '-' . strtoupper(bin2hex(random_bytes(3))), 0, 30);
        $stmt = $pdo->prepare('SELECT id FROM student_profiles WHERE student_number = :n LIMIT 1');
        $stmt->execute(['n' => $candidate]);
        if ($stmt->fetchColumn() === false) {
            return $candidate;
        }
    }
    return substr('STU-' . $year . '-' . strtoupper(bin2hex(random_bytes(5))), 0, 30);
}

/**
 * Distinct sections already used by student profiles.
 *
 * @return string[]
 */
function sectionSuggestions(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT DISTINCT section
         FROM student_profiles
         WHERE section IS NOT NULL AND TRIM(section) <> ''
         ORDER BY section"
    )->fetchAll(PDO::FETCH_COLUMN);

    return array_map('strval', $rows);
}

/**
 * Validate the student profile fields.
 *
 * @return array{values: array<string, mixed>, errors: array<string, string>}
 */
function validateStudentProfileData(
    array $input,
    PDO $pdo,
    ?int $excludeProfileId = null,
    ?int $currentProgramId = null
): array {
    $values = [
        'student_number' => adminInput($input, 'student_number'),
        'program_id'     => (int) ($input['program_id'] ?? 0),
        'year_level'     => (int) ($input['year_level'] ?? 0),
        'section'        => adminInput($input, 'section'),
        'contact_number' => adminInput($input, 'contact_number'),
        'address'        => adminInput($input, 'address'),
    ];

    $errors = [];

    // Auto-generate on create when blank; existing numbers are preserved on edit.
    if ($values['student_number'] === '' && !empty($GLOBALS['__dtp_auto_student_number'])) {
        $values['student_number'] = generateUniqueStudentNumber($pdo);
    }
    if ($values['student_number'] === '') {
        $errors['student_number'] = 'Student number is required.';
    } elseif (!preg_match('/^[A-Za-z0-9-]{3,30}$/', $values['student_number'])) {
        $errors['student_number'] = 'Use 3-30 letters, numbers, or hyphens.';
    }

    $program = null;

    if ($values['program_id'] <= 0) {
        $errors['program_id'] = 'Select a program.';
    } else {
        $statement = $pdo->prepare('SELECT id, code, name, is_active FROM programs WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $values['program_id']]);
        $program = $statement->fetch();

        if ($program === false) {
            $errors['program_id'] = 'The selected program does not exist.';
        } elseif ((int) $program['is_active'] !== 1 && (int) $program['id'] !== $currentProgramId) {
            $errors['program_id'] = 'Choose an active program.';
        }
    }

    if (!in_array($values['year_level'], yearLevelOptions(), true)) {
        $errors['year_level'] = 'Select a valid year level (1st to 4th year only).';
    }

    if (strlen($values['section']) > 50) {
        $errors['section'] = 'Section must be 50 characters or fewer.';
    }

    if (strlen($values['contact_number']) > 30) {
        $errors['contact_number'] = 'Contact number must be 30 characters or fewer.';
    }

    if (strlen($values['address']) > 255) {
        $errors['address'] = 'Address must be 255 characters or fewer.';
    }

    if ($values['student_number'] !== '') {
        $sql = 'SELECT id FROM student_profiles WHERE student_number = :student_number';
        $params = ['student_number' => $values['student_number']];

        if ($excludeProfileId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $excludeProfileId;
        }

        $statement = $pdo->prepare($sql . ' LIMIT 1');
        $statement->execute($params);

        if ($statement->fetchColumn() !== false) {
            $errors['student_number'] = 'That student number is already in use.';
        }
    }

    return ['values' => $values, 'errors' => $errors];
}

/**
 * Create or update the student profile belonging to one user.
 *
 * The profile fields must already be validated.
 */
function upsertStudentProfile(PDO $pdo, int $userId, array $values): int
{
    $statement = $pdo->prepare('SELECT id FROM student_profiles WHERE user_id = :user_id LIMIT 1');
    $statement->execute(['user_id' => $userId]);
    $profileId = $statement->fetchColumn();

    $data = [
        'user_id'        => $userId,
        'student_number' => $values['student_number'],
        'program_id'     => $values['program_id'],
        'year_level'     => $values['year_level'],
        'section'        => $values['section'] === '' ? null : $values['section'],
        'contact_number' => $values['contact_number'] === '' ? null : $values['contact_number'],
        'address'        => $values['address'] === '' ? null : $values['address'],
    ];

    if ($profileId === false) {
        $insert = $pdo->prepare(
            'INSERT INTO student_profiles
                (user_id, student_number, program_id, year_level, section, contact_number, address)
             VALUES
                (:user_id, :student_number, :program_id, :year_level, :section, :contact_number, :address)'
        );
        $insert->execute($data);

        return (int) $pdo->lastInsertId();
    }

    unset($data['user_id']);
    $data['id'] = (int) $profileId;

    $update = $pdo->prepare(
        'UPDATE student_profiles
         SET student_number = :student_number,
             program_id = :program_id,
             year_level = :year_level,
             section = :section,
             contact_number = :contact_number,
             address = :address
         WHERE id = :id'
    );
    $update->execute($data);

    return (int) $profileId;
}

/**
 * Validate the staff profile fields.
 *
 * @return array{values: array<string, string>, errors: array<string, string>}
 */
function validateStaffProfileData(
    array $input,
    PDO $pdo,
    ?int $excludeProfileId = null
): array {
    $values = [
        'employee_number' => adminInput($input, 'employee_number'),
        'position'        => adminInput($input, 'position'),
        'department'      => adminInput($input, 'department'),
        'contact_number'  => adminInput($input, 'contact_number'),
    ];

    $errors = [];

    if ($values['employee_number'] === '') {
        $errors['employee_number'] = 'Employee number is required.';
    } elseif (!preg_match('/^[A-Za-z0-9-]{2,30}$/', $values['employee_number'])) {
        $errors['employee_number'] = 'Use 2-30 letters, numbers, or hyphens.';
    }

    if (strlen($values['position']) > 100) {
        $errors['position'] = 'Position must be 100 characters or fewer.';
    }

    if (strlen($values['department']) > 100) {
        $errors['department'] = 'Department must be 100 characters or fewer.';
    }

    if (strlen($values['contact_number']) > 30) {
        $errors['contact_number'] = 'Contact number must be 30 characters or fewer.';
    }

    if ($values['employee_number'] !== '') {
        $sql = 'SELECT id FROM staff_profiles WHERE employee_number = :employee_number';
        $params = ['employee_number' => $values['employee_number']];

        if ($excludeProfileId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $excludeProfileId;
        }

        $statement = $pdo->prepare($sql . ' LIMIT 1');
        $statement->execute($params);

        if ($statement->fetchColumn() !== false) {
            $errors['employee_number'] = 'That employee number is already in use.';
        }
    }

    return ['values' => $values, 'errors' => $errors];
}

/**
 * Create or update the staff profile belonging to one user.
 *
 * The profile fields must already be validated.
 */
function upsertStaffProfile(PDO $pdo, int $userId, array $values): int
{
    $statement = $pdo->prepare('SELECT id FROM staff_profiles WHERE user_id = :user_id LIMIT 1');
    $statement->execute(['user_id' => $userId]);
    $profileId = $statement->fetchColumn();

    $data = [
        'user_id'         => $userId,
        'employee_number' => $values['employee_number'],
        'position'        => $values['position'] === '' ? null : $values['position'],
        'department'      => $values['department'] === '' ? null : $values['department'],
        'contact_number'  => $values['contact_number'] === '' ? null : $values['contact_number'],
    ];

    if ($profileId === false) {
        $insert = $pdo->prepare(
            'INSERT INTO staff_profiles
                (user_id, employee_number, position, department, contact_number)
             VALUES
                (:user_id, :employee_number, :position, :department, :contact_number)'
        );
        $insert->execute($data);

        return (int) $pdo->lastInsertId();
    }

    unset($data['user_id']);
    $data['id'] = (int) $profileId;

    $update = $pdo->prepare(
        'UPDATE staff_profiles
         SET employee_number = :employee_number,
             position = :position,
             department = :department,
             contact_number = :contact_number
         WHERE id = :id'
    );
    $update->execute($data);

    return (int) $profileId;
}

/**
 * Validate the program form.
 *
 * @return array{values: array<string, mixed>, errors: array<string, string>}
 */
function validateProgramData(array $input, PDO $pdo, ?int $excludeProgramId = null): array
{
    $values = [
        'code'        => strtoupper(adminInput($input, 'code')),
        'name'        => adminInput($input, 'name'),
        'description' => adminInput($input, 'description'),
        'is_active'   => adminInput($input, 'is_active') ?: '1',
    ];

    $errors = [];

    if ($values['code'] === '') {
        $errors['code'] = 'Program code is required.';
    } elseif (!preg_match('/^[A-Z0-9-]{2,20}$/', $values['code'])) {
        $errors['code'] = 'Use 2-20 uppercase letters, numbers, or hyphens.';
    }

    if ($values['name'] === '') {
        $errors['name'] = 'Program name is required.';
    } elseif (strlen($values['name']) > 150) {
        $errors['name'] = 'Program name must be 150 characters or fewer.';
    }

    if (strlen($values['description']) > 2000) {
        $errors['description'] = 'Description must be 2000 characters or fewer.';
    }

    if (!in_array($values['is_active'], ['0', '1'], true)) {
        $errors['is_active'] = 'Select a valid program status.';
    }

    if ($values['code'] !== '') {
        $sql = 'SELECT id FROM programs WHERE code = :code';
        $params = ['code' => $values['code']];

        if ($excludeProgramId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $excludeProgramId;
        }

        $statement = $pdo->prepare($sql . ' LIMIT 1');
        $statement->execute($params);

        if ($statement->fetchColumn() !== false) {
            $errors['code'] = 'That program code is already in use.';
        }
    }

    return ['values' => $values, 'errors' => $errors];
}

/**
 * Format a UTC database timestamp for display.
 */
function adminDateTime(?string $value): string
{
    if ($value === null || $value === '') {
        return '-';
    }

    return $value . ' UTC';
}

/**
 * Turn an audit JSON snapshot into a short readable summary.
 */
function auditSummary(?string $json, int $maxLength = 140): string
{
    if ($json === null || $json === '') {
        return '—';
    }

    $decoded = json_decode($json, true);

    if (!is_array($decoded)) {
        return $json;
    }

    $parts = [];

    foreach ($decoded as $key => $value) {
        if (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } elseif (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        } elseif ($value === null) {
            $value = 'null';
        }

        $parts[] = $key . '=' . (string) $value;
    }

    $text = implode(', ', $parts);

    if (function_exists('mb_strimwidth')) {
        return mb_strimwidth($text, 0, $maxLength, '...');
    }

    return strlen($text) > $maxLength
        ? substr($text, 0, $maxLength - 3) . '...'
        : $text;
}

/**
 * Allowed examination period statuses.
 *
 * @return string[]
 */
function examPeriodStatusValues(): array
{
    return ['draft', 'open', 'closed', 'completed'];
}

/**
 * Human label for an examination period status.
 */
function examPeriodStatusLabel(string $status): string
{
    return match ($status) {
        'draft'     => 'Draft',
        'open'      => 'Open',
        'closed'    => 'Closed',
        'completed' => 'Completed',
        default     => ucfirst($status),
    };
}

/**
 * Badge class for examination period status.
 */
function examPeriodStatusBadgeClass(string $status): string
{
    return match ($status) {
        'draft'     => 'text-bg-secondary',
        'open'      => 'text-bg-success',
        'closed'    => 'text-bg-warning',
        'completed' => 'text-bg-primary',
        default     => 'text-bg-secondary',
    };
}

/**
 * Allowed semester/term values from the schema.
 *
 * @return string[]
 */
function semesterValues(): array
{
    return ['first', 'second', 'summer'];
}

function semesterLabel(string $semester): string
{
    return match ($semester) {
        'first'  => 'First Semester',
        'second' => 'Second Semester',
        'summer' => 'Summer',
        default  => ucfirst($semester),
    };
}

/**
 * Semester options for the new guided setup (Phase 1 focuses on First/Second).
 * Summer remains supported elsewhere for backward compatibility.
 */
function guidedSemesterValues(): array
{
    return ['first', 'second'];
}

/**
 * Canonical 4 examination period names per semester (display/default).
 */
function canonicalExamPeriodNames(): array
{
    return ['Preliminary Examination', 'Midterm Examination', 'Prefinal Examination', 'Final Examination'];
}

/**
 * Accept legacy/short names already present in DB and map them to canonical slots.
 * Prevents duplicate periods when existing records use names like "Prelim"/"Prefinal".
 *
 * @return string[]
 */
function examPeriodNameAliases(string $canonical): array
{
    return match ($canonical) {
        'Preliminary Examination' => ['Preliminary Examination', 'Prelim', 'Preliminary', 'Prelim Exam', 'Preliminary Exam'],
        'Midterm Examination' => ['Midterm Examination', 'Midterm', 'Midterm Exam'],
        'Prefinal Examination' => ['Prefinal Examination', 'Pre-Final Examination', 'Prefinal', 'Pre-Final', 'Semi-Final Examination', 'Semi Final Examination', 'Semi-final Examination'],
        'Final Examination' => ['Final Examination', 'Final', 'Finals', 'Final Exam'],
        default => [$canonical],
    };
}

function findExamPeriodByAliases(PDO $pdo, string $schoolYear, string $semester, string $canonicalName): ?array
{
    $aliases = examPeriodNameAliases($canonicalName);
    $placeholders = implode(',', array_fill(0, count($aliases), '?'));
    $sql = "SELECT * FROM examination_periods WHERE school_year = ? AND semester = ? AND name IN ($placeholders) ORDER BY id ASC LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_merge([$schoolYear, $semester], $aliases));
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

/**
 * Load existing semester setup for the guided setup page.
 *
 * @return array<string,array{period:?array,fees:array<int,array<string,mixed>>}>
 */
function loadSemesterPeriodSetup(PDO $pdo, string $schoolYear, string $semester): array
{
    $result = [];
    foreach (canonicalExamPeriodNames() as $name) {
        $period = findExamPeriodByAliases($pdo, $schoolYear, $semester, $name);
        $fees = [];
        if ($period !== null) {
            $st = $pdo->prepare('SELECT id, program_id, year_level, section, name, amount, is_active FROM fee_schedules WHERE examination_period_id = :ep ORDER BY program_id ASC, year_level IS NULL DESC, year_level ASC, section IS NULL DESC, section ASC, id ASC');
            $st->execute(['ep' => (int) $period['id']]);
            $fees = $st->fetchAll() ?: [];
        }
        $result[$name] = ['period' => $period, 'fees' => $fees];
    }
    return $result;
}

function semesterCalendarTableExists(PDO $pdo): bool
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    try {
        $stmt = $pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'semester_calendars' LIMIT 1");
        $stmt->execute();
        $cache = $stmt->fetchColumn() !== false;
    } catch (Throwable $e) {
        $cache = false; // backward compatible if migration not applied yet
    }
    return $cache;
}

/** @return array{school_year:string,semester:string,start_date:string,end_date:string}|null */
function loadSemesterCalendar(PDO $pdo, string $schoolYear, string $semester): ?array
{
    if (!semesterCalendarTableExists($pdo)) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT school_year, semester, start_date, end_date FROM semester_calendars WHERE school_year = :school_year AND semester = :semester LIMIT 1');
    $stmt->execute(['school_year' => $schoolYear, 'semester' => $semester]);
    $row = $stmt->fetch();
    if ($row === false) {
        return null;
    }
    return [
        'school_year' => (string) $row['school_year'],
        'semester' => (string) $row['semester'],
        'start_date' => (string) $row['start_date'],
        'end_date' => (string) $row['end_date'],
    ];
}

function upsertSemesterCalendar(PDO $pdo, string $schoolYear, string $semester, string $startDate, string $endDate): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO semester_calendars (school_year, semester, start_date, end_date)
         VALUES (:school_year, :semester, :start_date, :end_date)
         ON DUPLICATE KEY UPDATE start_date = VALUES(start_date), end_date = VALUES(end_date)'
    );
    $stmt->execute([
        'school_year' => $schoolYear,
        'semester' => $semester,
        'start_date' => $startDate,
        'end_date' => $endDate,
    ]);
}

/**
 * @return array{values:array<string,string>,errors:array<string,string>}
 */
function validateSemesterCalendarData(array $input, PDO $pdo): array
{
    $values = [
        'school_year' => adminInput($input, 'school_year'),
        'semester' => adminInput($input, 'semester'),
        'semester_start_date' => adminInput($input, 'semester_start_date'),
        'semester_end_date' => adminInput($input, 'semester_end_date'),
    ];
    $errors = [];

    if ($values['school_year'] === '' || !preg_match('/^\d{4}-\d{4}$/', $values['school_year'])) {
        $errors['school_year'] = 'Select a valid school year (YYYY-YYYY).';
    } else {
        [$syStart, $syEnd] = array_map('intval', explode('-', $values['school_year']));
        if ($syEnd !== $syStart + 1) {
            $errors['school_year'] = 'The school year end must be one year after the start (example: 2026-2027).';
        }
    }

    if (!in_array($values['semester'], semesterValues(), true)) {
        $errors['semester'] = 'Select a valid semester.';
    }

    $start = null;
    $end = null;
    if ($values['semester_start_date'] === '' || !isValidDate($values['semester_start_date'])) {
        $errors['semester_start_date'] = 'Enter a valid semester start date.';
    } else {
        $start = $values['semester_start_date'];
    }
    if ($values['semester_end_date'] === '' || !isValidDate($values['semester_end_date'])) {
        $errors['semester_end_date'] = 'Enter a valid semester end date.';
    } else {
        $end = $values['semester_end_date'];
    }
    if ($start !== null && $end !== null && $end < $start) {
        $errors['semester_end_date'] = 'Semester end date must be on or after the semester start date.';
    }

    // When school year is valid, keep semester dates within the school-year calendar years (reasonable guard, not hardcoded to current year).
    if (empty($errors['school_year']) && preg_match('/^\d{4}-\d{4}$/', $values['school_year'])) {
        [$syStart, $syEnd] = array_map('intval', explode('-', $values['school_year']));
        foreach (['semester_start_date' => $start, 'semester_end_date' => $end] as $field => $d) {
            if ($d !== null) {
                $yr = (int) substr($d, 0, 4);
                if ($yr < $syStart || $yr > $syEnd) {
                    $errors[$field] = 'Semester dates must fall within school year ' . $values['school_year'] . '.';
                }
            }
        }
    }

    return ['values' => $values, 'errors' => $errors];
}

/**
 * Format a date value for display.
 */
function adminDate(?string $value): string
{
    if ($value === null || $value === '') {
        return '-';
    }

    return $value;
}

/**
 * Format money for display.
 */
function formatMoney(string|int|float $amount): string
{
    return number_format((float) $amount, 2, '.', ',');
}

/**
 * Validate an examination period form.
 *
 * @return array{values: array<string, string>, errors: array<string, string>}
 */

/**
 * Controlled school-year options (current window) plus any existing values.
 *
 * @return string[]
 */
function schoolYearOptions(PDO $pdo): array
{
    $start = 2020;
    $end = 2035; // configurable range; not hardcoded to "current year only"
    $options = [];
    for ($y = $start; $y <= $end; $y++) {
        $options[] = $y . '-' . ($y + 1);
    }
    // Keep existing DB values selectable/editable even if outside the default window.
    $rows = $pdo->query("SELECT DISTINCT school_year FROM examination_periods WHERE school_year IS NOT NULL AND school_year <> '' ORDER BY school_year DESC")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $sy) {
        $sy = trim((string) $sy);
        if ($sy !== '' && !in_array($sy, $options, true)) {
            $options[] = $sy;
        }
    }
    rsort($options);
    return array_values(array_unique($options));
}

/**
 * Suggested examination-period name options.
 *
 * @return string[]
 */
function examPeriodNameOptions(): array
{
    return ['Preliminary Examination', 'Midterm Examination', 'Prefinal Examination', 'Final Examination'];
}
function validateExamPeriodData(array $input, PDO $pdo, ?int $excludeId = null): array
{
    $values = [
        'name'                      => adminInput($input, 'name'),
        'school_year'               => adminInput($input, 'school_year'),
        'semester'                  => adminInput($input, 'semester'),
        'assessment_due_date'       => adminInput($input, 'assessment_due_date'),
        'payment_cutoff_date'       => adminInput($input, 'payment_cutoff_date'),
        'exam_start_date'           => adminInput($input, 'exam_start_date'),
        'exam_end_date'             => adminInput($input, 'exam_end_date'),
        'permit_validity_start_date' => adminInput($input, 'permit_validity_start_date'),
        'permit_validity_end_date'  => adminInput($input, 'permit_validity_end_date'),
        'status'                    => adminInput($input, 'status') ?: 'draft',
    ];

    $errors = [];

    if ($values['name'] === '') {
        $errors['name'] = 'Examination period name is required.';
    } elseif (strlen($values['name']) > 150) {
        $errors['name'] = 'Name must be 150 characters or fewer.';
    }

    if ($values['school_year'] === '') {
        $errors['school_year'] = 'School year is required.';
    } elseif (!preg_match('/^\d{4}-\d{4}$/', $values['school_year'])) {
        $errors['school_year'] = 'Use the format YYYY-YYYY (for example 2026-2027).';
    } else {
        [$startYear, $endYear] = array_map('intval', explode('-', $values['school_year']));
        if ($endYear !== $startYear + 1) {
            $errors['school_year'] = 'The school year end must be one year after the start (example: 2026-2027).';
        } elseif ($startYear < 2000 || $startYear > 2100) {
            $errors['school_year'] = 'Enter a valid school year between 2000-2001 and 2100-2101.';
        }
    }

    // Exam dates must fall within the configured school-year calendar years.
    if (empty($errors['school_year']) && preg_match('/^\d{4}-\d{4}$/', $values['school_year'])) {
        [$syStart, $syEnd] = array_map('intval', explode('-', $values['school_year']));
        foreach (['exam_start_date' => 'Exam start date', 'exam_end_date' => 'Exam end date'] as $field => $label) {
            if ($values[$field] !== '' && isValidDate($values[$field])) {
                $yr = (int) substr($values[$field], 0, 4);
                if ($yr < $syStart || $yr > $syEnd) {
                    $errors[$field] = $label . ' must fall within school year ' . $values['school_year'] . '.';
                }
            }
        }
    }

    if (!in_array($values['semester'], semesterValues(), true)) {
        $errors['semester'] = 'Select a valid term/semester.';
    }

    if (!in_array($values['status'], examPeriodStatusValues(), true)) {
        $errors['status'] = 'Select a valid status.';
    }

    $startDate = null;
    $endDate = null;
    $dueDate = null;
    $cutoffDate = null;
    $permitStart = null;
    $permitEnd = null;

    if ($values['exam_start_date'] === '') {
        $errors['exam_start_date'] = 'Exam start date is required.';
    } elseif (!isValidDate($values['exam_start_date'])) {
        $errors['exam_start_date'] = 'Enter a valid exam start date.';
    } else {
        $startDate = $values['exam_start_date'];
    }

    if ($values['exam_end_date'] === '') {
        $errors['exam_end_date'] = 'Exam end date is required.';
    } elseif (!isValidDate($values['exam_end_date'])) {
        $errors['exam_end_date'] = 'Enter a valid exam end date.';
    } else {
        $endDate = $values['exam_end_date'];
    }

    if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
        $errors['exam_end_date'] = 'Exam end date must be on or after the exam start date.';
    }

    if ($values['assessment_due_date'] !== '') {
        if (!isValidDate($values['assessment_due_date'])) {
            $errors['assessment_due_date'] = 'Enter a valid payment due date.';
        } else {
            $dueDate = $values['assessment_due_date'];
            if ($endDate !== null && $dueDate > $endDate) {
                $errors['assessment_due_date'] = 'Payment due date must not be after the exam end date.';
            }
        }
    }

    if ($values['payment_cutoff_date'] !== '') {
        if (!isValidDate($values['payment_cutoff_date'])) {
            $errors['payment_cutoff_date'] = 'Enter a valid payment cutoff date.';
        } else {
            $cutoffDate = $values['payment_cutoff_date'];
            if ($dueDate !== null && $cutoffDate < $dueDate) {
                $errors['payment_cutoff_date'] = 'Payment cutoff date must be on or after the payment due date.';
            }
            if ($endDate !== null && $cutoffDate > $endDate) {
                $errors['payment_cutoff_date'] = 'Payment cutoff date must not be after the exam end date.';
            }
        }
    }

    if ($values['permit_validity_start_date'] !== '') {
        if (!isValidDate($values['permit_validity_start_date'])) {
            $errors['permit_validity_start_date'] = 'Enter a valid permit validity start date.';
        } else {
            $permitStart = $values['permit_validity_start_date'];
        }
    }

    if ($values['permit_validity_end_date'] !== '') {
        if (!isValidDate($values['permit_validity_end_date'])) {
            $errors['permit_validity_end_date'] = 'Enter a valid permit validity end date.';
        } else {
            $permitEnd = $values['permit_validity_end_date'];
        }
    }

    if (($permitStart === null) !== ($permitEnd === null)) {
        $errors['permit_validity_end_date'] = $errors['permit_validity_end_date'] ?? 'Set both permit validity start and end dates, or leave both blank.';
        $errors['permit_validity_start_date'] = $errors['permit_validity_start_date'] ?? 'Set both permit validity start and end dates, or leave both blank.';
    }

    if ($permitStart !== null && $permitEnd !== null) {
        if ($permitEnd < $permitStart) {
            $errors['permit_validity_end_date'] = 'Permit validity end date must be on or after the start date.';
        }
        if ($endDate !== null && $permitStart > $endDate) {
            $errors['permit_validity_start_date'] = 'Permit validity start date must not be after the exam end date.';
        }
        if ($startDate !== null && $permitEnd < $startDate) {
            $errors['permit_validity_end_date'] = 'Permit validity end date must not be before the exam start date.';
        }
    }

    // If a semester calendar is configured, exam period dates must fall within it (backward compatible).
    if ($startDate !== null && $endDate !== null && $values['school_year'] !== '' && $values['semester'] !== '' && semesterCalendarTableExists($pdo)) {
        $cal = loadSemesterCalendar($pdo, $values['school_year'], $values['semester']);
        if ($cal !== null) {
            if ($startDate < (string) $cal['start_date'] || $startDate > (string) $cal['end_date']) {
                $errors['exam_start_date'] = 'Exam start date must fall within the configured ' . semesterLabel($values['semester']) . ' dates (' . $cal['start_date'] . ' to ' . $cal['end_date'] . ').';
            }
            if ($endDate < (string) $cal['start_date'] || $endDate > (string) $cal['end_date']) {
                $errors['exam_end_date'] = 'Exam end date must fall within the configured ' . semesterLabel($values['semester']) . ' dates (' . $cal['start_date'] . ' to ' . $cal['end_date'] . ').';
            }
        }
    }

    if ($errors === []) {
        $sql = 'SELECT id FROM examination_periods
                WHERE name = :name AND school_year = :school_year AND semester = :semester';
        $params = [
            'name'        => $values['name'],
            'school_year' => $values['school_year'],
            'semester'    => $values['semester'],
        ];

        if ($excludeId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $excludeId;
        }

        $statement = $pdo->prepare($sql . ' LIMIT 1');
        $statement->execute($params);

        if ($statement->fetchColumn() !== false) {
            $errors['name'] = 'An examination period with the same name, school year, and term already exists.';
        }
    }

    return ['values' => $values, 'errors' => $errors];
}

/**
 * Check if a Y-m-d date string is valid.
 */
function isValidDate(string $value): bool
{
    $date = DateTimeImmutable::createFromFormat('Y-m-d', $value);
    $errors = DateTimeImmutable::getLastErrors();

    if ($date === false) {
        return false;
    }

    if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
        return false;
    }

    return $date->format('Y-m-d') === $value;
}

/**
 * Load examination periods for select boxes.
 *
 * @return array<int, array<string, mixed>>
 */
function examinationPeriodOptions(PDO $pdo, bool $activeOnly = false): array
{
    $sql = 'SELECT id, name, school_year, semester, status, exam_start_date, exam_end_date, assessment_due_date
            FROM examination_periods';

    if ($activeOnly) {
        $sql .= " WHERE status IN ('draft', 'open')";
    }

    $sql .= ' ORDER BY exam_start_date DESC, id DESC';

    return $pdo->query($sql)->fetchAll();
}

function examPeriodLabel(array $period): string
{
    return (string) $period['name']
        . ' (' . (string) $period['school_year'] . ', ' . semesterLabel((string) $period['semester']) . ')';
}

/**
 * Validate a fee schedule form.
 *
 * @return array{values: array<string, mixed>, errors: array<string, string>}
 */
function validateFeeScheduleData(
    array $input,
    PDO $pdo,
    ?int $excludeId = null,
    ?int $currentPeriodId = null,
    ?int $currentProgramId = null
): array {
    $yearLevelRaw = adminInput($input, 'year_level');
    $sectionRaw = adminInput($input, 'section');

    $values = [
        'examination_period_id' => (int) ($input['examination_period_id'] ?? 0),
        'program_id'            => (int) ($input['program_id'] ?? 0),
        'year_level'            => $yearLevelRaw === '' ? null : (int) $yearLevelRaw,
        'section'               => $sectionRaw === '' ? null : $sectionRaw,
        'name'                  => adminInput($input, 'name') ?: 'Examination Fee',
        'amount'                => adminInput($input, 'amount'),
        'is_active'             => adminInput($input, 'is_active') ?: '1',
    ];

    $errors = [];

    if ($values['examination_period_id'] <= 0) {
        $errors['examination_period_id'] = 'Select an examination period.';
    } else {
        $statement = $pdo->prepare('SELECT id, status FROM examination_periods WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $values['examination_period_id']]);
        $period = $statement->fetch();

        if ($period === false) {
            $errors['examination_period_id'] = 'The selected examination period does not exist.';
        } elseif ((int) $period['id'] !== (int) $currentPeriodId && in_array((string) $period['status'], ['closed', 'completed'], true)) {
            $errors['examination_period_id'] = 'Choose an examination period that is not closed or completed.';
        }
    }

    if ($values['program_id'] <= 0) {
        $errors['program_id'] = 'Select a program.';
    } else {
        $statement = $pdo->prepare('SELECT id, is_active FROM programs WHERE id = :id LIMIT 1');
        $statement->execute(['id' => $values['program_id']]);
        $program = $statement->fetch();

        if ($program === false) {
            $errors['program_id'] = 'The selected program does not exist.';
        } elseif ((int) $program['is_active'] !== 1 && (int) $program['id'] !== (int) $currentProgramId) {
            $errors['program_id'] = 'Choose an active program.';
        }
    }

    if ($yearLevelRaw !== '' && !in_array($values['year_level'], yearLevelOptions(), true)) {
        $errors['year_level'] = 'Select a valid year level, or leave blank for all year levels.';
    }

    if ($values['section'] !== null && strlen($values['section']) > 50) {
        $errors['section'] = 'Section must be 50 characters or fewer.';
    }

    if ($values['name'] === '') {
        $errors['name'] = 'Fee name is required.';
    } elseif (strlen($values['name']) > 100) {
        $errors['name'] = 'Fee name must be 100 characters or fewer.';
    }

    if ($values['amount'] === '') {
        $errors['amount'] = 'Amount is required.';
    } elseif (!preg_match('/^\d+(\.\d{1,2})?$/', $values['amount'])) {
        $errors['amount'] = 'Enter a valid amount with up to two decimal places.';
    } elseif ((float) $values['amount'] < 0) {
        $errors['amount'] = 'Amount cannot be negative.';
    } elseif ((float) $values['amount'] > 9999999999.99) {
        $errors['amount'] = 'Amount is too large.';
    }

    if (!in_array($values['is_active'], ['0', '1'], true)) {
        $errors['is_active'] = 'Select a valid status.';
    }

    if ($errors === [] && $values['examination_period_id'] > 0 && $values['program_id'] > 0) {
        $yearKey = $values['year_level'] ?? 0;
        $sectionKey = $values['section'] ?? '';
        $sql = 'SELECT id FROM fee_schedules
                WHERE examination_period_id = :period_id
                  AND program_id = :program_id
                  AND year_level_key = :year_level_key
                  AND section_key = :section_key';
        $params = [
            'period_id'      => $values['examination_period_id'],
            'program_id'     => $values['program_id'],
            'year_level_key' => $yearKey,
            'section_key'    => $sectionKey,
        ];

        if ($excludeId !== null) {
            $sql .= ' AND id <> :id';
            $params['id'] = $excludeId;
        }

        $statement = $pdo->prepare($sql . ' LIMIT 1');
        $statement->execute($params);

        if ($statement->fetchColumn() !== false) {
            $errors['program_id'] = 'A fee schedule for this examination period/program/year/section scope already exists.';
        }
    }

    return ['values' => $values, 'errors' => $errors];
}

function feeScheduleAuditValues(array $row): array
{
    $yearLevel = $row['year_level'] ?? null;
    $section = $row['section'] ?? null;

    return [
        'examination_period_id' => (int) ($row['examination_period_id'] ?? 0),
        'program_id'            => (int) ($row['program_id'] ?? 0),
        'year_level'            => $yearLevel === null || $yearLevel === '' ? null : (int) $yearLevel,
        'section'               => $section === null || $section === '' ? null : (string) $section,
        'name'                  => (string) ($row['name'] ?? ''),
        'amount'                => (string) ($row['amount'] ?? '0.00'),
        'is_active'             => (int) ($row['is_active'] ?? 0),
    ];
}

function examPeriodAuditValues(array $row): array
{
    return [
        'name'                       => (string) ($row['name'] ?? ''),
        'school_year'                => (string) ($row['school_year'] ?? ''),
        'semester'                   => (string) ($row['semester'] ?? ''),
        'assessment_due_date'        => $row['assessment_due_date'] ?? null,
        'payment_cutoff_date'        => $row['payment_cutoff_date'] ?? null,
        'exam_start_date'            => (string) ($row['exam_start_date'] ?? ''),
        'exam_end_date'              => (string) ($row['exam_end_date'] ?? ''),
        'permit_validity_start_date' => $row['permit_validity_start_date'] ?? null,
        'permit_validity_end_date'   => $row['permit_validity_end_date'] ?? null,
        'status'                     => (string) ($row['status'] ?? ''),
    ];
}

function assessmentStatusBadgeClass(string $status): string
{
    return match ($status) {
        'unpaid'    => 'text-bg-danger',
        'partial'   => 'text-bg-warning',
        'paid'      => 'text-bg-success',
        'cancelled' => 'text-bg-secondary',
        default     => 'text-bg-secondary',
    };
}

/**
 * Pick the most specific applicable fee schedule for a student.
 *
 * Priority (most specific first):
 * 1. Exact program + exact year level + exact section
 * 2. Exact program + exact year level + NULL section (all sections)
 * 3. Exact program + NULL year level + NULL section (program-wide)
 *
 * Among same-specificity matches, prefer an active schedule. The caller decides
 * whether an inactive match is usable.
 *
 * @param array<int, array<string, mixed>> $feeList
 */
function selectMatchingFeeSchedule(array $feeList, int $programId, int $yearLevel, string $section): ?array
{
    $best = null;
    $bestScore = -1;
    $bestActive = false;
    $bestActiveMatch = null;
    $bestActiveScore = -1;
    $sectionNorm = strtolower(trim($section));

    foreach ($feeList as $fee) {
        if ((int) $fee['program_id'] !== $programId) {
            continue;
        }

        $feeYear = $fee['year_level'] !== null && $fee['year_level'] !== '' ? (int) $fee['year_level'] : null;
        $feeSection = $fee['section'] !== null ? trim((string) $fee['section']) : '';
        $feeSectionNorm = strtolower($feeSection);

        if ($feeYear !== null && $feeYear !== $yearLevel) {
            continue;
        }
        if ($feeSection !== '' && $feeSectionNorm !== $sectionNorm) {
            continue;
        }

        // Specificity: year match (+2), section match (+1).
        // This yields: exact year+section=3, year+all sections=2, all years+all sections=0.
        $score = 0;
        if ($feeYear !== null) {
            $score += 2;
        }
        if ($feeSection !== '') {
            $score += 1;
        }

        $isActive = (int) ($fee['is_active'] ?? 0) === 1;
        $isBetter = false;
        if ($best === null) {
            $isBetter = true;
        } elseif ($score > $bestScore) {
            $isBetter = true;
        } elseif ($score === $bestScore && $isActive && !$bestActive) {
            $isBetter = true;
        }

        if ($isBetter) {
            $best = $fee;
            $bestScore = $score;
            $bestActive = $isActive;
        }

        // Prefer the best active applicable match when one exists (avoids incorrect skipped results).
        if ($isActive && ($bestActiveMatch === null || $score > $bestActiveScore)) {
            $bestActiveMatch = $fee;
            $bestActiveScore = $score;
        }
    }

    if ($bestActiveMatch !== null) {
        return $bestActiveMatch;
    }

    return $best;
}

function feeScheduleScopeLabel(array $fee): string
{
    $yearLevel = $fee['year_level'] ?? null;
    $section = trim((string) ($fee['section'] ?? ''));
    $hasYear = $yearLevel !== null && $yearLevel !== '';
    $hasSection = $section !== '';

    if ($hasYear && $hasSection) {
        return 'Section-specific (Year ' . (int) $yearLevel . ' / ' . $section . ')';
    }
    if ($hasYear) {
        return 'Year-level-wide (Year ' . (int) $yearLevel . ', all sections)';
    }
    if ($hasSection) {
        return 'Section-specific (All year levels / ' . $section . ')';
    }

    return 'Program-wide (all year levels/sections)';
}

/**
 * @return array<int,array<string,mixed>>
 */
function examSessionsForPeriod(PDO $pdo, int $periodId, bool $activeOnly = false): array
{
    if ($periodId <= 0) {
        return [];
    }
    $sql = 'SELECT id, examination_period_id, session_name, exam_date, start_time, end_time, is_active, created_at, updated_at
            FROM exam_sessions WHERE examination_period_id = :pid';
    if ($activeOnly) {
        $sql .= ' AND is_active = 1';
    }
    $sql .= ' ORDER BY exam_date ASC, start_time ASC, session_name ASC, id ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['pid' => $periodId]);
    $rows = $stmt->fetchAll();
    return is_array($rows) ? $rows : [];
}

function examSessionLabel(array $row): string
{
    $label = (string) ($row['session_name'] ?? 'Session');
    $date = trim((string) ($row['exam_date'] ?? ''));
    $start = trim((string) ($row['start_time'] ?? ''));
    $end = trim((string) ($row['end_time'] ?? ''));
    if ($date !== '') {
        $label .= ' (' . $date . ')';
    }
    if ($start !== '' && $end !== '') {
        $label .= ' ' . substr($start, 0, 5) . '-' . substr($end, 0, 5);
    } elseif ($start !== '') {
        $label .= ' ' . substr($start, 0, 5);
    }
    if ((int) ($row['is_active'] ?? 1) !== 1) {
        $label .= ' [Inactive]';
    }
    return $label;
}


/**
 * Resolve sort state from GET params using an allowlist.
 * @param array<string,string|array{asc:string,desc:string}> $allowed
 * @return array{sort:string,dir:string}
 */
function adminSortState(array $allowed, string $defaultSort, string $defaultDir = 'asc'): array
{
    $sort = adminInput($_GET, 'sort');
    $dir = strtolower(adminInput($_GET, 'dir'));
    if (!isset($allowed[$sort])) {
        $sort = $defaultSort;
    }
    if (!in_array($dir, ['asc', 'desc'], true)) {
        $dir = $defaultDir;
    }
    if (!isset($allowed[$sort])) {
        // fallback to first key
        $keys = array_keys($allowed);
        $sort = $keys[0] ?? $defaultSort;
    }
    return ['sort' => $sort, 'dir' => $dir];
}

/**
 * Build ORDER BY SQL from allowlist.
 * @param array<string,string|array{asc:string,desc:string}> $allowed
 */
function adminOrderBySql(array $allowed, string $sort, string $dir, string $tieBreaker = ''): string
{
    $expr = $allowed[$sort] ?? reset($allowed);
    if (is_array($expr)) {
        $sql = $dir === 'desc' ? $expr['desc'] : $expr['asc'];
    } else {
        $direction = $dir === 'desc' ? 'DESC' : 'ASC';
        $sql = $expr . ' ' . $direction;
    }
    if ($tieBreaker !== '') {
        $sql .= ', ' . $tieBreaker;
    }
    return $sql;
}

/**
 * Render a sortable table header link.
 * @param array<string,scalar|null> $params
 */
function adminSortTh(string $label, string $key, string $currentSort, string $currentDir, array $params, string $defaultDir = 'asc'): string
{
    $nextDir = ($currentSort === $key && $currentDir === 'asc') ? 'desc' : (($currentSort === $key && $currentDir === 'desc') ? 'asc' : $defaultDir);
    $params['sort'] = $key;
    $params['dir'] = $nextDir;
    $url = '?' . http_build_query($params);
    $indicator = '';
    $aria = 'none';
    if ($currentSort === $key) {
        $indicator = $currentDir === 'asc' ? ' <i class="bi bi-caret-up-fill" aria-hidden="true"></i>' : ' <i class="bi bi-caret-down-fill" aria-hidden="true"></i>';
        $aria = $currentDir === 'asc' ? 'ascending' : 'descending';
    } else {
        $indicator = ' <i class="bi bi-arrow-down-up text-muted" aria-hidden="true"></i>';
    }
    return '<a class="text-decoration-none text-reset d-inline-flex align-items-center gap-1" href="' . e($url) . '" aria-sort="' . e($aria) . '">' . e($label) . $indicator . '</a>';
}
