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

const ADMIN_YEAR_LEVELS = [1, 2, 3, 4, 5, 6];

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
    return ['admin', 'student', 'teacher', 'cashier'];
}

/**
 * Roles that belong in the staff module.
 *
 * @return string[]
 */
function staffRoleValues(): array
{
    return ['admin', 'teacher', 'cashier'];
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
        'cashier' => 'text-bg-info',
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

/**
 * Write one append-only audit log row.
 *
 * Password hashes must never be passed to this function.
 */
function writeAuditLog(
    PDO $pdo,
    ?int $userId,
    string $action,
    ?string $entityType = null,
    ?int $entityId = null,
    ?array $oldValues = null,
    ?array $newValues = null
): void {
    $statement = $pdo->prepare(
        'INSERT INTO audit_logs
            (user_id, action, entity_type, entity_id, old_values, new_values, ip_address, user_agent)
         VALUES
            (:user_id, :action, :entity_type, :entity_id, :old_values, :new_values, :ip_address, :user_agent)'
    );

    $ipAddress = substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

    $statement->execute([
        'user_id'     => $userId,
        'action'      => substr($action, 0, 50),
        'entity_type' => $entityType === null ? null : substr($entityType, 0, 50),
        'entity_id'   => $entityId,
        'old_values'  => $oldValues === null
            ? null
            : json_encode($oldValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        'new_values'  => $newValues === null
            ? null
            : json_encode($newValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        'ip_address'  => $ipAddress === '' ? null : $ipAddress,
        'user_agent'  => $userAgent === '' ? null : $userAgent,
    ]);
}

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
        $errors['year_level'] = 'Select a valid year level.';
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
        return '—';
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
