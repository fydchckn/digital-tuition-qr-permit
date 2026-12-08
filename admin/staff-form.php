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
$profile = null;
$errors = [];

$values = [
    'full_name'        => '',
    'username'         => '',
    'email'            => '',
    'role'             => 'teacher',
    'status'           => 'active',
    'password'         => '',
    'password_confirm' => '',
    'employee_number'  => '',
    'position'         => '',
    'department'       => '',
    'contact_number'   => '',
];

if ($isEdit) {
    $target = loadUser($pdo, $userId);

    if ($target === null || !in_array($target['role'], staffRoleValues(), true)) {
        setAdminFlash('danger', 'Staff account not found.');
        redirectAdmin('staff.php');
    }

    $statement = $pdo->prepare('SELECT * FROM staff_profiles WHERE user_id = :user_id LIMIT 1');
    $statement->execute(['user_id' => $userId]);
    $profile = $statement->fetch();
    $profile = $profile === false ? null : $profile;

    $values = [
        'full_name'        => (string) $target['full_name'],
        'username'         => (string) $target['username'],
        'email'            => (string) $target['email'],
        'role'             => (string) $target['role'],
        'status'           => (string) $target['status'],
        'password'         => '',
        'password_confirm' => '',
        'employee_number'  => (string) ($profile['employee_number'] ?? ''),
        'position'         => (string) ($profile['position'] ?? ''),
        'department'       => (string) ($profile['department'] ?? ''),
        'contact_number'   => (string) ($profile['contact_number'] ?? ''),
    ];
}

if (isAdminPost()) {
    requireAdminCsrf($isEdit ? 'staff-form.php?id=' . $userId : 'staff-form.php');

    $accountValidation = validateAccountData(
        $_POST,
        staffRoleValues(),
        !$isEdit,
        $pdo,
        $isEdit ? $userId : null
    );

    $profileValidation = validateStaffProfileData(
        $_POST,
        $pdo,
        $profile !== null ? (int) $profile['id'] : null
    );

    $values = array_merge($accountValidation['values'], $profileValidation['values']);
    $errors = array_merge($accountValidation['errors'], $profileValidation['errors']);
    $editingSelf = $isEdit && $userId === $actorId;

    if ($editingSelf) {
        $values['role'] = (string) $target['role'];
        $values['status'] = (string) $target['status'];
        unset($errors['role'], $errors['status']);
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();

            if ($isEdit) {
                $lockedTarget = lockUser($pdo, $userId);

                if ($lockedTarget === null || !in_array($lockedTarget['role'], staffRoleValues(), true)) {
                    $pdo->rollBack();
                    setAdminFlash('danger', 'Staff account not found.');
                    redirectAdmin('staff.php');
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
                    $oldUserValues = userAuditValues($lockedTarget);

                    $statement = $pdo->prepare('SELECT * FROM staff_profiles WHERE user_id = :user_id LIMIT 1 FOR UPDATE');
                    $statement->execute(['user_id' => $userId]);
                    $oldProfile = $statement->fetch();
                    $oldProfile = $oldProfile === false ? null : $oldProfile;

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

                    $newUserValues = userAuditValues(array_merge($lockedTarget, $values));

                    writeAuditLog($pdo, $actorId, 'user_updated', 'user', $userId, $oldUserValues, $newUserValues);

                    if ($oldUserValues['role'] !== $newUserValues['role']) {
                        writeAuditLog(
                            $pdo,
                            $actorId,
                            'user_role_changed',
                            'user',
                            $userId,
                            ['role' => $oldUserValues['role']],
                            ['role' => $newUserValues['role']]
                        );
                    }

                    if ($oldUserValues['status'] !== $newUserValues['status']) {
                        writeAuditLog(
                            $pdo,
                            $actorId,
                            'staff_status_changed',
                            'user',
                            $userId,
                            ['status' => $oldUserValues['status']],
                            ['status' => $newUserValues['status']]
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

                    $profileId = upsertStaffProfile($pdo, $userId, $values);
                    $action = $oldProfile === null ? 'staff_profile_created' : 'staff_updated';

                    writeAuditLog(
                        $pdo,
                        $actorId,
                        $action,
                        'staff_profile',
                        $profileId,
                        staffProfileAuditValues($oldProfile),
                        staffProfileAuditValues($values)
                    );

                    $pdo->commit();

                    if ($editingSelf) {
                        $_SESSION['full_name'] = $values['full_name'];
                        $_SESSION['username']  = $values['username'];
                        $_SESSION['email']     = $values['email'];
                    }

                    setAdminFlash('success', 'Staff record updated.');
                    redirectAdmin('staff.php');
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
                $profileId = upsertStaffProfile($pdo, $newUserId, $values);

                writeAuditLog(
                    $pdo,
                    $actorId,
                    'user_created',
                    'user',
                    $newUserId,
                    null,
                    userAuditValues(array_merge($values, ['role' => $values['role']]))
                );
                writeAuditLog(
                    $pdo,
                    $actorId,
                    'staff_created',
                    'staff_profile',
                    $profileId,
                    null,
                    staffProfileAuditValues($values)
                );

                $pdo->commit();
                setAdminFlash('success', 'Staff record created.');
                redirectAdmin('staff.php');
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Staff save failed: ' . $exception->getMessage());

            if ($exception->getCode() === '23000') {
                $errors['general'] = 'The username, email, or employee number is already in use.';
            } else {
                $errors['general'] = 'The staff record could not be saved.';
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Staff save failed: ' . $exception->getMessage());
            $errors['general'] = 'The staff record could not be saved.';
        }
    }
}

$editingSelf = $isEdit && $userId === $actorId;
$pageTitle = $isEdit ? 'Edit Staff Record' : 'Create Staff Record';
$activeAdminNav = 'staff';

adminLayoutStart($pageTitle, $activeAdminNav, $isEdit ? 'Update staff account and profile information.' : 'Create a staff login and linked profile.');
?>
<?php if (isset($errors['general'])): ?>
    <div class="alert alert-danger"><?= e((string) $errors['general']) ?></div>
<?php endif; ?>

<?php if ($editingSelf): ?>
    <div class="alert alert-info">
        This is your own account. Your role and status are locked to protect the last active administrator.
    </div>
<?php endif; ?>

<?php if ($isEdit && $profile === null): ?>
    <div class="alert alert-warning">
        This staff account does not have a profile yet. Complete the employee fields below to add it.
    </div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-body">
        <form method="post" action="<?= e(adminUrl('staff-form.php' . ($isEdit ? '?id=' . $userId : ''))) ?>" novalidate>
            <?= adminCsrfField() ?>
            <?php if ($isEdit): ?>
                <input type="hidden" name="user_id" value="<?= e((string) $userId) ?>">
            <?php endif; ?>

            <h2 class="h5 mb-3">Account Information</h2>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="full_name">Full Name</label>
                    <input class="<?= e(adminFieldClass($errors, 'full_name')) ?>" id="full_name" name="full_name" type="text" maxlength="150" required value="<?= e($values['full_name']) ?>">
                    <?= adminFieldError($errors, 'full_name') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="username">Username</label>
                    <input class="<?= e(adminFieldClass($errors, 'username')) ?>" id="username" name="username" type="text" maxlength="50" autocomplete="off" required value="<?= e($values['username']) ?>">
                    <?= adminFieldError($errors, 'username') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="email">Email Address</label>
                    <input class="<?= e(adminFieldClass($errors, 'email')) ?>" id="email" name="email" type="email" maxlength="150" required value="<?= e($values['email']) ?>">
                    <?= adminFieldError($errors, 'email') ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="role">Role</label>
                    <select class="form-select<?= isset($errors['role']) ? ' is-invalid' : '' ?>" id="role" name="role" <?= $editingSelf ? 'disabled' : '' ?>>
                        <?php foreach (staffRoleValues() as $role): ?>
                            <option value="<?= e($role) ?>" <?= $values['role'] === $role ? 'selected' : '' ?>><?= e(roleLabel($role)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($editingSelf): ?>
                        <input type="hidden" name="role" value="<?= e($values['role']) ?>">
                    <?php endif; ?>
                    <?= adminFieldError($errors, 'role') ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="status">Account Status</label>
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
                <div class="col-md-6">
                    <label class="form-label" for="password"><?= $isEdit ? 'New Password (optional)' : 'Initial Password' ?></label>
                    <input class="<?= e(adminFieldClass($errors, 'password')) ?>" id="password" name="password" type="password" autocomplete="new-password" <?= $isEdit ? '' : 'required' ?>>
                    <?= adminFieldError($errors, 'password') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="password_confirm">Confirm Password</label>
                    <input class="<?= e(adminFieldClass($errors, 'password_confirm')) ?>" id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" <?= $isEdit ? '' : 'required' ?>>
                    <?= adminFieldError($errors, 'password_confirm') ?>
                </div>
            </div>

            <hr class="my-4">
            <h2 class="h5 mb-3">Staff Profile</h2>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="employee_number">Employee Number</label>
                    <input class="<?= e(adminFieldClass($errors, 'employee_number')) ?>" id="employee_number" name="employee_number" type="text" maxlength="30" required value="<?= e($values['employee_number']) ?>">
                    <?= adminFieldError($errors, 'employee_number') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="contact_number">Contact Number (optional)</label>
                    <input class="<?= e(adminFieldClass($errors, 'contact_number')) ?>" id="contact_number" name="contact_number" type="text" maxlength="30" value="<?= e($values['contact_number']) ?>">
                    <?= adminFieldError($errors, 'contact_number') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="position">Position (optional)</label>
                    <input class="<?= e(adminFieldClass($errors, 'position')) ?>" id="position" name="position" type="text" maxlength="100" value="<?= e($values['position']) ?>">
                    <?= adminFieldError($errors, 'position') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="department">Department (optional)</label>
                    <input class="<?= e(adminFieldClass($errors, 'department')) ?>" id="department" name="department" type="text" maxlength="100" value="<?= e($values['department']) ?>">
                    <?= adminFieldError($errors, 'department') ?>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2 mt-4">
                <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Save Staff' : 'Create Staff' ?></button>
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('staff.php')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
<?php
adminLayoutEnd();
