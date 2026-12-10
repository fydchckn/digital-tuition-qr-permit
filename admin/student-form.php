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
    'role'             => 'student',
    'status'           => 'active',
    'password'         => '',
    'password_confirm' => '',
    'student_number'   => '',
    'program_id'       => 0,
    'year_level'       => 1,
    'section'          => '',
    'contact_number'   => '',
    'address'          => '',
];

if ($isEdit) {
    $target = loadUser($pdo, $userId);

    if ($target === null || $target['role'] !== 'student') {
        setAdminFlash('danger', 'Student account not found.');
        redirectAdmin('students.php');
    }

    $statement = $pdo->prepare('SELECT * FROM student_profiles WHERE user_id = :user_id LIMIT 1');
    $statement->execute(['user_id' => $userId]);
    $profile = $statement->fetch();
    $profile = $profile === false ? null : $profile;

    $values = [
        'full_name'        => (string) $target['full_name'],
        'username'         => (string) $target['username'],
        'email'            => (string) $target['email'],
        'role'             => 'student',
        'status'           => (string) $target['status'],
        'password'         => '',
        'password_confirm' => '',
        'student_number'   => (string) ($profile['student_number'] ?? ''),
        'program_id'       => (int) ($profile['program_id'] ?? 0),
        'year_level'       => (int) ($profile['year_level'] ?? 1),
        'section'          => (string) ($profile['section'] ?? ''),
        'contact_number'   => (string) ($profile['contact_number'] ?? ''),
        'address'          => (string) ($profile['address'] ?? ''),
    ];
}

if (isAdminPost()) {
    requireAdminCsrf($isEdit ? 'student-form.php?id=' . $userId : 'student-form.php');

    // Auto-generate student number and username on CREATE only.
    // Existing username/student number are preserved on edit.
    $postData = $_POST;
    $generatedUsername = null;
    if (!$isEdit) {
        $generatedStudentNumber = generateUniqueStudentNumber($pdo);
        $postData['student_number'] = $generatedStudentNumber;
        // Username is derived from the generated student number (unique, stable). Admin does not type it.
        $generatedUsername = strtolower($generatedStudentNumber);
        $postData['username'] = $generatedUsername;
    } elseif ($profile !== null) {
        $postData['student_number'] = (string) $profile['student_number']; // immutable
        $postData['username'] = (string) ($target['username'] ?? $values['username']); // preserve
    }

    $accountValidation = validateAccountData(
        $postData,
        ['student'],
        !$isEdit,
        $pdo,
        $isEdit ? $userId : null
    );

    $profileValidation = validateStudentProfileData(
        $postData,
        $pdo,
        $profile !== null ? (int) $profile['id'] : null,
        $profile !== null ? (int) $profile['program_id'] : null
    );

    $values = array_merge($profileValidation['values'], $accountValidation['values']);
    $values['role'] = 'student';
    $errors = array_merge($accountValidation['errors'], $profileValidation['errors']);
    // System-generated on create; not manual form fields.
    if (!$isEdit) {
        unset($errors['username']);
    }

    if ($errors === []) {
        try {
            $pdo->beginTransaction();

            if ($isEdit) {
                $lockedTarget = lockUser($pdo, $userId);

                if ($lockedTarget === null || $lockedTarget['role'] !== 'student') {
                    $pdo->rollBack();
                    setAdminFlash('danger', 'Student account not found.');
                    redirectAdmin('students.php');
                }

                $oldUserValues = userAuditValues($lockedTarget);

                $statement = $pdo->prepare('SELECT * FROM student_profiles WHERE user_id = :user_id LIMIT 1 FOR UPDATE');
                $statement->execute(['user_id' => $userId]);
                $oldProfile = $statement->fetch();
                $oldProfile = $oldProfile === false ? null : $oldProfile;

                $sql = 'UPDATE users
                        SET full_name = :full_name,
                            username = :username,
                            email = :email,
                            status = :status';
                $params = [
                    'full_name' => $values['full_name'],
                    'username'  => $values['username'],
                    'email'     => $values['email'],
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

                $newUserValues = userAuditValues(array_merge($lockedTarget, $values, ['role' => 'student']));

                writeAuditLog($pdo, $actorId, 'user_updated', 'user', $userId, $oldUserValues, $newUserValues);

                if ($oldUserValues['status'] !== $newUserValues['status']) {
                    writeAuditLog(
                        $pdo,
                        $actorId,
                        'student_status_changed',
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

                $profileId = upsertStudentProfile($pdo, $userId, $values);
                $action = $oldProfile === null ? 'student_profile_created' : 'student_updated';

                writeAuditLog(
                    $pdo,
                    $actorId,
                    $action,
                    'student_profile',
                    $profileId,
                    studentProfileAuditValues($oldProfile),
                    studentProfileAuditValues($values + ['student_number' => $values['student_number']])
                );

                $pdo->commit();
                setAdminFlash('success', 'Student record updated.');
                redirectAdmin('students.php');
            }

            $insert = $pdo->prepare(
                'INSERT INTO users (full_name, username, email, password_hash, role, status)
                 VALUES (:full_name, :username, :email, :password_hash, :role, :status)'
            );
            $insert->execute([
                'full_name'     => $values['full_name'],
                'username'      => $values['username'],
                'email'         => $values['email'],
                'password_hash' => password_hash($values['password'], PASSWORD_DEFAULT),
                'role'          => 'student',
                'status'        => $values['status'],
            ]);

            $newUserId = (int) $pdo->lastInsertId();
            $profileId = upsertStudentProfile($pdo, $newUserId, $values);

            writeAuditLog(
                $pdo,
                $actorId,
                'user_created',
                'user',
                $newUserId,
                null,
                userAuditValues($values + ['role' => 'student'])
            );
            writeAuditLog(
                $pdo,
                $actorId,
                'student_created',
                'student_profile',
                $profileId,
                null,
                studentProfileAuditValues($values)
            );

            $pdo->commit();
            $msg = 'Student record created. Student Number: ' . (string) $values['student_number']
                . ' | Username: ' . (string) $values['username']
                . ' - Password was saved securely (hashed).';
            setAdminFlash('success', $msg);
            redirectAdmin('students.php');
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Student save failed: ' . $exception->getMessage());

            if ($exception->getCode() === '23000') {
                $errors['general'] = 'The username, email, or student number is already in use.';
            } else {
                $errors['general'] = 'The student record could not be saved.';
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Student save failed: ' . $exception->getMessage());
            $errors['general'] = 'The student record could not be saved.';
        }
    }
}

$programs = programOptions($pdo);
$sections = sectionSuggestions($pdo);
$pageTitle = $isEdit ? 'Edit Student Record' : 'Add Student Record';
$activeAdminNav = 'students';

adminLayoutStart($pageTitle, $activeAdminNav, $isEdit ? 'Update the account and academic profile without deleting history.' : 'Create a student login and academic profile together.');
?>
<?php if (isset($errors['general'])): ?>
    <div class="alert alert-danger"><?= e((string) $errors['general']) ?></div>
<?php endif; ?>

<?php if ($isEdit && $profile === null): ?>
    <div class="alert alert-warning">
        This student account does not have a profile yet. Complete the academic fields below to add it.
    </div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-body">
        <form method="post" action="<?= e(adminUrl('student-form.php' . ($isEdit ? '?id=' . $userId : ''))) ?>" novalidate>
            <?= adminCsrfField() ?>
            <input type="hidden" name="role" value="student">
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
                    <label class="form-label" for="username"><?= $isEdit ? 'Username' : 'Username (auto)' ?></label>
                    <?php if ($isEdit): ?>
                        <input class="form-control bg-light" id="username" type="text" maxlength="50" readonly value="<?= e($values['username']) ?>">
                        <input type="hidden" name="username" value="<?= e($values['username']) ?>">
                        <div class="form-text">Existing login username is preserved.</div>
                    <?php else: ?>
                        <input class="form-control bg-light" id="username" type="text" readonly value="Auto-generate on save (from student number)">
                        <div class="form-text">The login username is generated automatically when the student record is created.</div>
                    <?php endif; ?>
                    <?= adminFieldError($errors, 'username') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="email">Email Address</label>
                    <input class="<?= e(adminFieldClass($errors, 'email')) ?>" id="email" name="email" type="email" maxlength="150" required value="<?= e($values['email']) ?>">
                    <?= adminFieldError($errors, 'email') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="status">Account Status</label>
                    <select class="form-select<?= isset($errors['status']) ? ' is-invalid' : '' ?>" id="status" name="status">
                        <?php foreach (statusValues() as $status): ?>
                            <option value="<?= e($status) ?>" <?= $values['status'] === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= adminFieldError($errors, 'status') ?>
                </div>
                <?php if ($isEdit): ?>
                <div class="col-md-6">
                    <label class="form-label" for="password">New Password (optional)</label>
                    <input class="<?= e(adminFieldClass($errors, 'password')) ?>" id="password" name="password" type="password" autocomplete="new-password">
                    <?= adminFieldError($errors, 'password') ?>
                    <div class="form-text">Leave blank to keep the current password. Hashes are never displayed.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="password_confirm">Confirm New Password</label>
                    <input class="<?= e(adminFieldClass($errors, 'password_confirm')) ?>" id="password_confirm" name="password_confirm" type="password" autocomplete="new-password">
                    <?= adminFieldError($errors, 'password_confirm') ?>
                </div>
                <?php else: ?>
                <div class="col-md-6">
                    <label class="form-label" for="password">Password <span class="text-danger">*</span></label>
                    <input class="<?= e(adminFieldClass($errors, 'password')) ?>" id="password" name="password" type="password" autocomplete="new-password" required>
                    <?= adminFieldError($errors, 'password') ?>
                    <div class="form-text">Required. Minimum 12 characters with letters and numbers. Stored as a secure hash.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="password_confirm">Confirm Password <span class="text-danger">*</span></label>
                    <input class="<?= e(adminFieldClass($errors, 'password_confirm')) ?>" id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" required>
                    <?= adminFieldError($errors, 'password_confirm') ?>
                </div>
                <?php endif; ?>
            </div>

            <hr class="my-4">
            <h2 class="h5 mb-3">Academic Profile</h2>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="student_number">Student Number</label>
                    <?php if ($isEdit): ?>
                        <input class="<?= e(adminFieldClass($errors, 'student_number', 'form-control bg-light')) ?>" id="student_number" type="text" maxlength="30" readonly value="<?= e($values['student_number']) ?>">
                        <input type="hidden" name="student_number" value="<?= e($values['student_number']) ?>">
                        <div class="form-text">Assigned automatically and cannot be changed.</div>
                    <?php else: ?>
                        <input class="form-control bg-light" id="student_number_display" type="text" maxlength="30" readonly value="<?= e($values['student_number'] !== '' ? $values['student_number'] : 'Auto-generate on save') ?>">
                        <input type="hidden" name="student_number" value="">
                        <div class="form-text">Generated/randomized automatically on save (unique). You do not need to type it.</div>
                    <?php endif; ?>
                    <?= adminFieldError($errors, 'student_number') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="program_id">Program</label>
                    <select class="form-select<?= isset($errors['program_id']) ? ' is-invalid' : '' ?>" id="program_id" name="program_id" required>
                        <option value=""><?= $programs === [] ? 'No programs available' : 'Select a program' ?></option>
                        <?php foreach ($programs as $program): ?>
                            <option value="<?= e((string) $program['id']) ?>" <?= $values['program_id'] === (int) $program['id'] ? 'selected' : '' ?>>
                                <?= e((string) $program['code']) ?> - <?= e((string) $program['name']) ?><?= (int) $program['is_active'] === 0 ? ' (inactive)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?= adminFieldError($errors, 'program_id') ?>
                    <?php if ($programs === []): ?>
                        <div class="alert alert-warning small mt-2 mb-0">
                            No programs exist yet. <a href="<?= e(adminUrl('program-form.php')) ?>">Create a program</a> first, then return to this form.
                        </div>
                    <?php endif; ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="year_level">Year Level</label>
                    <select class="form-select<?= isset($errors['year_level']) ? ' is-invalid' : '' ?>" id="year_level" name="year_level">
                        <?php foreach (yearLevelOptions() as $year): ?>
                            <option value="<?= e((string) $year) ?>" <?= $values['year_level'] === $year ? 'selected' : '' ?>>Year <?= e((string) $year) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= adminFieldError($errors, 'year_level') ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="section">Section</label>
                    <input class="<?= e(adminFieldClass($errors, 'section')) ?>" id="section" name="section" type="text" maxlength="50" list="section-suggestions" value="<?= e($values['section']) ?>">
                    <datalist id="section-suggestions">
                        <?php foreach ($sections as $section): ?>
                            <option value="<?= e($section) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                    <?= adminFieldError($errors, 'section') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="contact_number">Contact Number (optional)</label>
                    <input class="<?= e(adminFieldClass($errors, 'contact_number')) ?>" id="contact_number" name="contact_number" type="text" maxlength="30" value="<?= e($values['contact_number']) ?>">
                    <?= adminFieldError($errors, 'contact_number') ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="address">Address (optional)</label>
                    <input class="<?= e(adminFieldClass($errors, 'address')) ?>" id="address" name="address" type="text" maxlength="255" value="<?= e($values['address']) ?>">
                    <?= adminFieldError($errors, 'address') ?>
                </div>
            </div>

            <div class="alert alert-light border mt-4 mb-3 small">
                Section is stored directly on the student profile, matching the existing schema.
                There is no separate section table in this database.
            </div>

            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Save Student' : 'Create Student' ?></button>
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('students.php')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
<?php
adminLayoutEnd();
