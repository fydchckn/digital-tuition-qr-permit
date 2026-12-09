<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';

$pdo = getDatabaseConnection();
$actor = currentUser();
$actorId = (int) ($actor['id'] ?? 0);

$userId = (int) ($_POST['user_id'] ?? $_GET['id'] ?? 0);
$isEdit = $userId > 0;
$target = null;
$errors = [];
$values = [
    'full_name'        => '',
    'username'         => '',
    'email'            => '',
    'role'             => 'student',
    'status'           => 'active',
    'password'         => '',
    'password_confirm' => '',
];

if ($isEdit) {
    $target = loadUser($pdo, $userId);

    if ($target === null) {
        setAdminFlash('danger', 'Account not found.');
        redirectAdmin('users.php');
    }

    $values = [
        'full_name'        => (string) $target['full_name'],
        'username'         => (string) $target['username'],
        'email'            => (string) $target['email'],
        'role'             => (string) $target['role'],
        'status'           => (string) $target['status'],
        'password'         => '',
        'password_confirm' => '',
    ];
}

if (isAdminPost()) {
    requireAdminCsrf($isEdit ? 'user-form.php?id=' . $userId : 'user-form.php');

    $validation = validateAccountData($_POST, roleValues(), !$isEdit, $pdo, $isEdit ? $userId : null);
    $values = $validation['values'];
    $errors = $validation['errors'];

    // Student accounts must be created/managed in Student Records so a linked student profile is maintained.
    $requestedRole = (string) ($values['role'] ?? '');
    if (!$isEdit && $requestedRole === 'student') {
        $errors['role'] = 'Student accounts must be created in Student Records so the required student profile is created.';
    }
    if ($isEdit && $target !== null) {
        $existingRole = (string) ($target['role'] ?? '');
        if ($existingRole === 'student' || $requestedRole === 'student') {
            if ($existingRole !== $requestedRole) {
                $errors['role'] = 'Changing an account into or out of the student role is not allowed in User Accounts. Use Student Records for student account operations.';
            } elseif ($existingRole === 'student') {
                // Keep student-role edits in Student Records to avoid account/profile inconsistency.
                $errors['role'] = 'Student accounts must be edited in Student Records.';
            }
        }
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();

            if ($isEdit) {
                $lockedTarget = lockUser($pdo, $userId);

                if ($lockedTarget === null) {
                    $pdo->rollBack();
                    setAdminFlash('danger', 'Account not found.');
                    redirectAdmin('users.php');
                }

                $safetyError = adminSafetyError(
                    $pdo,
                    $lockedTarget,
                    $actorId,
                    (string) $values['role'],
                    (string) $values['status']
                );

                if ($safetyError !== null) {
                    $pdo->rollBack();
                    $errors['role'] = $safetyError;
                } else {
                    $oldValues = userAuditValues($lockedTarget);
                    $newValues = userAuditValues($values);

                    $sql = 'UPDATE users
                            SET full_name = :full_name,
                                username = :username,
                                email = :email,
                                role = :role,
                                status = :status';
                    $params = [
                        'full_name' => $values['full_name'],
                        'username'  => $values['username'],
                        'email'     => $values['email'],
                        'role'      => $values['role'],
                        'status'    => $values['status'],
                        'id'        => $userId,
                    ];

                    $passwordChanged = $values['password'] !== '';

                    if ($passwordChanged) {
                        $sql .= ', password_hash = :password_hash';
                        $params['password_hash'] = password_hash($values['password'], PASSWORD_DEFAULT);
                    }

                    $sql .= ' WHERE id = :id';
                    $update = $pdo->prepare($sql);
                    $update->execute($params);

                    writeAuditLog(
                        $pdo,
                        $actorId,
                        'user_updated',
                        'user',
                        $userId,
                        $oldValues,
                        $newValues
                    );

                    if ($oldValues['role'] !== $newValues['role']) {
                        writeAuditLog(
                            $pdo,
                            $actorId,
                            'user_role_changed',
                            'user',
                            $userId,
                            ['role' => $oldValues['role']],
                            ['role' => $newValues['role']]
                        );
                    }

                    if ($oldValues['status'] !== $newValues['status']) {
                        writeAuditLog(
                            $pdo,
                            $actorId,
                            'user_status_changed',
                            'user',
                            $userId,
                            ['status' => $oldValues['status']],
                            ['status' => $newValues['status']]
                        );
                    }

                    if ($passwordChanged) {
                        writeAuditLog(
                            $pdo,
                            $actorId,
                            'user_password_reset',
                            'user',
                            $userId,
                            null,
                            ['password_changed' => true]
                        );
                    }

                    $pdo->commit();

                    // Keep the current session in sync when the admin edits
                    // their own name, username, or email.
                    if ($userId === $actorId) {
                        $_SESSION['full_name'] = $values['full_name'];
                        $_SESSION['username']  = $values['username'];
                        $_SESSION['email']     = $values['email'];
                    }

                    setAdminFlash('success', 'User account updated.');
                    redirectAdmin('users.php');
                }
            } else {
                $insert = $pdo->prepare(
                    'INSERT INTO users (full_name, username, email, password_hash, role, status)
                     VALUES (:full_name, :username, :email, :password_hash, :role, :status)'
                );
                $insert->execute([
                    'full_name'     => $values['full_name'],
                    'username'      => $values['username'],
                    'email'         => $values['email'],
                    'password_hash' => password_hash($values['password'], PASSWORD_DEFAULT),
                    'role'          => $values['role'],
                    'status'        => $values['status'],
                ]);

                $newUserId = (int) $pdo->lastInsertId();

                writeAuditLog(
                    $pdo,
                    $actorId,
                    'user_created',
                    'user',
                    $newUserId,
                    null,
                    userAuditValues($values)
                );

                $pdo->commit();

                setAdminFlash('success', 'User account created.');
                redirectAdmin('users.php');
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('User save failed: ' . $exception->getMessage());

            if ($exception->getCode() === '23000') {
                $errors['username'] = 'That username or email address is already in use.';
            } else {
                $errors['general'] = 'The user account could not be saved.';
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('User save failed: ' . $exception->getMessage());
            $errors['general'] = 'The user account could not be saved.';
        }
    }
}

$editingSelf = $isEdit && $userId === $actorId;
$pageTitle = $isEdit ? 'Edit User Account' : 'Create User Account';
$activeAdminNav = 'users';

adminLayoutStart($pageTitle, $activeAdminNav, $isEdit ? 'Update account information, role, or status.' : 'Add a new account and set its role.');
?>
<?php if (isset($errors['general'])): ?>
    <div class="alert alert-danger"><?= e((string) $errors['general']) ?></div>
<?php endif; ?>

<?php if ($editingSelf): ?>
    <div class="alert alert-info">
        This is your own account. You can update your name, username, email, and password,
        but your role and status are locked so you cannot accidentally lose administrator access.
    </div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-body">
        <form method="post" action="<?= e(adminUrl('user-form.php' . ($isEdit ? '?id=' . $userId : ''))) ?>" novalidate>
            <?= adminCsrfField() ?>
            <?php if ($isEdit): ?>
                <input type="hidden" name="user_id" value="<?= e((string) $userId) ?>">
            <?php endif; ?>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="full_name">Full Name</label>
                    <input
                        class="<?= e(adminFieldClass($errors, 'full_name')) ?>"
                        id="full_name"
                        name="full_name"
                        type="text"
                        maxlength="150"
                        required
                        value="<?= e($values['full_name']) ?>"
                    >
                    <?= adminFieldError($errors, 'full_name') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="username">Username</label>
                    <input
                        class="<?= e(adminFieldClass($errors, 'username')) ?>"
                        id="username"
                        name="username"
                        type="text"
                        maxlength="50"
                        autocomplete="off"
                        required
                        value="<?= e($values['username']) ?>"
                    >
                    <?= adminFieldError($errors, 'username') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="email">Email Address</label>
                    <input
                        class="<?= e(adminFieldClass($errors, 'email')) ?>"
                        id="email"
                        name="email"
                        type="email"
                        maxlength="150"
                        required
                        value="<?= e($values['email']) ?>"
                    >
                    <?= adminFieldError($errors, 'email') ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="role">Role</label>
                    <select class="form-select<?= isset($errors['role']) ? ' is-invalid' : '' ?>" id="role" name="role" <?= $editingSelf ? 'disabled' : '' ?>>
                        <?php foreach (roleValues() as $role): ?>
                            <option value="<?= e($role) ?>" <?= $values['role'] === $role ? 'selected' : '' ?>><?= e(roleLabel($role)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($editingSelf): ?>
                        <input type="hidden" name="role" value="<?= e($values['role']) ?>">
                    <?php endif; ?>
                    <?= adminFieldError($errors, 'role') ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="status">Status</label>
                    <select class="form-select<?= isset($errors['status']) ? ' is-invalid' : '' ?>" id="status" name="status" <?= $editingSelf ? 'disabled' : '' ?>>
                        <?php foreach (statusValues() as $status): ?>
                            <option value="<?= e($status) ?>" <?= $values['status'] === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($editingSelf): ?>
                        <input type="hidden" name="status" value="<?= e($values['status']) ?>">
                    <?php endif; ?>
                    <?= adminFieldError($errors, 'status') ?>
                </div>

                <div class="col-12">
                    <hr>
                    <h2 class="h6"><?= $isEdit ? 'Change Password (optional)' : 'Initial Password' ?></h2>
                    <p class="small text-muted mb-3">
                        Use at least 12 characters with at least one letter and one number.
                        Existing password hashes are never shown.
                    </p>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="password">Password</label>
                    <input
                        class="<?= e(adminFieldClass($errors, 'password')) ?>"
                        id="password"
                        name="password"
                        type="password"
                        autocomplete="new-password"
                        <?= $isEdit ? '' : 'required' ?>
                    >
                    <?= adminFieldError($errors, 'password') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="password_confirm">Confirm Password</label>
                    <input
                        class="<?= e(adminFieldClass($errors, 'password_confirm')) ?>"
                        id="password_confirm"
                        name="password_confirm"
                        type="password"
                        autocomplete="new-password"
                        <?= $isEdit ? '' : 'required' ?>
                    >
                    <?= adminFieldError($errors, 'password_confirm') ?>
                </div>
            </div>

            <div class="alert alert-light border mt-4 mb-3 small">
                Student accounts (including student profile details such as student number, program, year level, and section)
                must be created and edited in <a href="<?= e(adminUrl('students.php')) ?>">Student Records</a>.
                This page is for admin, teacher, and cashier account management.
                Staff profile details are maintained in <a href="<?= e(adminUrl('staff.php')) ?>">Staff Records</a>.
            </div>

            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Save Changes' : 'Create Account' ?></button>
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('users.php')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
<?php
adminLayoutEnd();
