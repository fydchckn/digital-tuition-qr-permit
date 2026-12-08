<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';

$pdo = getDatabaseConnection();
$actor = currentUser();
$actorId = (int) ($actor['id'] ?? 0);

$programId = (int) ($_POST['program_id'] ?? $_GET['id'] ?? 0);
$isEdit = $programId > 0;
$program = null;
$errors = [];
$values = [
    'code'        => '',
    'name'        => '',
    'description' => '',
    'is_active'   => '1',
];

if ($isEdit) {
    $statement = $pdo->prepare('SELECT * FROM programs WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $programId]);
    $program = $statement->fetch();

    if ($program === false) {
        setAdminFlash('danger', 'Program not found.');
        redirectAdmin('programs.php');
    }

    $values = [
        'code'        => (string) $program['code'],
        'name'        => (string) $program['name'],
        'description' => (string) ($program['description'] ?? ''),
        'is_active'   => (string) $program['is_active'],
    ];
}

if (isAdminPost()) {
    requireAdminCsrf($isEdit ? 'program-form.php?id=' . $programId : 'program-form.php');

    $validation = validateProgramData($_POST, $pdo, $isEdit ? $programId : null);
    $values = $validation['values'];
    $errors = $validation['errors'];

    if ($errors === []) {
        try {
            $pdo->beginTransaction();

            if ($isEdit) {
                $statement = $pdo->prepare('SELECT * FROM programs WHERE id = :id LIMIT 1 FOR UPDATE');
                $statement->execute(['id' => $programId]);
                $lockedProgram = $statement->fetch();

                if ($lockedProgram === false) {
                    $pdo->rollBack();
                    setAdminFlash('danger', 'Program not found.');
                    redirectAdmin('programs.php');
                }

                $oldValues = [
                    'code'        => (string) $lockedProgram['code'],
                    'name'        => (string) $lockedProgram['name'],
                    'description' => (string) ($lockedProgram['description'] ?? ''),
                    'is_active'   => (int) $lockedProgram['is_active'],
                ];
                $newValues = [
                    'code'        => $values['code'],
                    'name'        => $values['name'],
                    'description' => $values['description'],
                    'is_active'   => (int) $values['is_active'],
                ];

                $update = $pdo->prepare(
                    'UPDATE programs
                     SET code = :code, name = :name, description = :description, is_active = :is_active
                     WHERE id = :id'
                );
                $update->execute([
                    'code'        => $values['code'],
                    'name'        => $values['name'],
                    'description' => $values['description'] === '' ? null : $values['description'],
                    'is_active'   => (int) $values['is_active'],
                    'id'          => $programId,
                ]);

                writeAuditLog($pdo, $actorId, 'program_updated', 'program', $programId, $oldValues, $newValues);

                if ($oldValues['is_active'] !== $newValues['is_active']) {
                    writeAuditLog(
                        $pdo,
                        $actorId,
                        'program_status_changed',
                        'program',
                        $programId,
                        ['is_active' => $oldValues['is_active']],
                        ['is_active' => $newValues['is_active']]
                    );
                }

                $pdo->commit();
                setAdminFlash('success', 'Program updated.');
                redirectAdmin('programs.php');
            }

            $insert = $pdo->prepare(
                'INSERT INTO programs (code, name, description, is_active)
                 VALUES (:code, :name, :description, :is_active)'
            );
            $insert->execute([
                'code'        => $values['code'],
                'name'        => $values['name'],
                'description' => $values['description'] === '' ? null : $values['description'],
                'is_active'   => (int) $values['is_active'],
            ]);

            $newProgramId = (int) $pdo->lastInsertId();

            writeAuditLog(
                $pdo,
                $actorId,
                'program_created',
                'program',
                $newProgramId,
                null,
                [
                    'code'        => $values['code'],
                    'name'        => $values['name'],
                    'description' => $values['description'],
                    'is_active'   => (int) $values['is_active'],
                ]
            );

            $pdo->commit();
            setAdminFlash('success', 'Program created.');
            redirectAdmin('programs.php');
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Program save failed: ' . $exception->getMessage());

            if ($exception->getCode() === '23000') {
                $errors['code'] = 'That program code is already in use.';
            } else {
                $errors['general'] = 'The program could not be saved.';
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Program save failed: ' . $exception->getMessage());
            $errors['general'] = 'The program could not be saved.';
        }
    }
}

$studentCount = 0;

if ($isEdit) {
    $statement = $pdo->prepare('SELECT COUNT(*) FROM student_profiles WHERE program_id = :id');
    $statement->execute(['id' => $programId]);
    $studentCount = (int) $statement->fetchColumn();
}

$pageTitle = $isEdit ? 'Edit Program' : 'Add Program';
$activeAdminNav = 'programs';

adminLayoutStart($pageTitle, $activeAdminNav, 'Programs are never hard-deleted. Deactivate a program to stop new student assignments.');
?>
<?php if (isset($errors['general'])): ?>
    <div class="alert alert-danger"><?= e((string) $errors['general']) ?></div>
<?php endif; ?>

<?php if ($isEdit && $studentCount > 0): ?>
    <div class="alert alert-info">
        This program is assigned to <strong><?= e((string) $studentCount) ?></strong> student profile(s).
        Their records and history stay intact if you deactivate the program.
    </div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-body">
        <form method="post" action="<?= e(adminUrl('program-form.php' . ($isEdit ? '?id=' . $programId : ''))) ?>" novalidate>
            <?= adminCsrfField() ?>
            <?php if ($isEdit): ?>
                <input type="hidden" name="program_id" value="<?= e((string) $programId) ?>">
            <?php endif; ?>

            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label" for="code">Program Code</label>
                    <input class="<?= e(adminFieldClass($errors, 'code')) ?>" id="code" name="code" type="text" maxlength="20" required value="<?= e($values['code']) ?>" placeholder="e.g. BSIT">
                    <?= adminFieldError($errors, 'code') ?>
                </div>
                <div class="col-md-8">
                    <label class="form-label" for="name">Program Name</label>
                    <input class="<?= e(adminFieldClass($errors, 'name')) ?>" id="name" name="name" type="text" maxlength="150" required value="<?= e($values['name']) ?>" placeholder="e.g. Bachelor of Science in Information Technology">
                    <?= adminFieldError($errors, 'name') ?>
                </div>
                <div class="col-12">
                    <label class="form-label" for="description">Description (optional)</label>
                    <textarea class="<?= e(adminFieldClass($errors, 'description')) ?>" id="description" name="description" rows="3" maxlength="2000"><?= e($values['description']) ?></textarea>
                    <?= adminFieldError($errors, 'description') ?>
                </div>
                <div class="col-md-4">
                    <label class="form-label" for="is_active">Status</label>
                    <select class="form-select<?= isset($errors['is_active']) ? ' is-invalid' : '' ?>" id="is_active" name="is_active">
                        <option value="1" <?= $values['is_active'] === '1' ? 'selected' : '' ?>>Active</option>
                        <option value="0" <?= $values['is_active'] === '0' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                    <?= adminFieldError($errors, 'is_active') ?>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2 mt-4">
                <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Save Program' : 'Create Program' ?></button>
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('programs.php')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
<?php
adminLayoutEnd();
