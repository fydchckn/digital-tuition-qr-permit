<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';

$pdo = getDatabaseConnection();
$actor = currentUser();
$actorId = (int) ($actor['id'] ?? 0);

$feeId = (int) ($_POST['fee_schedule_id'] ?? $_GET['id'] ?? 0);
$isEdit = $feeId > 0;
$fee = null;
$errors = [];
$values = [
    'examination_period_id' => 0,
    'program_id'            => 0,
    'year_level'            => null,
    'section'               => '',
    'name'                  => 'Examination Fee',
    'amount'                => '',
    'is_active'             => '1',
];

if ($isEdit) {
    $statement = $pdo->prepare('SELECT * FROM fee_schedules WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $feeId]);
    $fee = $statement->fetch();

    if ($fee === false) {
        setAdminFlash('danger', 'Fee schedule not found.');
        redirectAdmin('fee-schedules.php');
    }

    $values = [
        'examination_period_id' => (int) $fee['examination_period_id'],
        'program_id'            => (int) $fee['program_id'],
        'year_level'            => $fee['year_level'] !== null ? (int) $fee['year_level'] : null,
        'section'               => (string) ($fee['section'] ?? ''),
        'name'                  => (string) $fee['name'],
        'amount'                => number_format((float) $fee['amount'], 2, '.', ''),
        'is_active'             => (string) $fee['is_active'],
    ];
}

if (isAdminPost()) {
    requireAdminCsrf($isEdit ? 'fee-schedule-form.php?id=' . $feeId : 'fee-schedule-form.php');

    $currentPeriodId = $isEdit && $fee !== false ? (int) $fee['examination_period_id'] : null;
    $currentProgramId = $isEdit && $fee !== false ? (int) $fee['program_id'] : null;
    $validation = validateFeeScheduleData($_POST, $pdo, $isEdit ? $feeId : null, $currentPeriodId, $currentProgramId);
    $values = $validation['values'];
    $errors = $validation['errors'];

    if ($errors === []) {
        try {
            $pdo->beginTransaction();

            if ($isEdit) {
                $statement = $pdo->prepare('SELECT * FROM fee_schedules WHERE id = :id LIMIT 1 FOR UPDATE');
                $statement->execute(['id' => $feeId]);
                $locked = $statement->fetch();

                if ($locked === false) {
                    $pdo->rollBack();
                    setAdminFlash('danger', 'Fee schedule not found.');
                    redirectAdmin('fee-schedules.php');
                }

                $assessmentCheck = $pdo->prepare('SELECT COUNT(*) FROM assessments WHERE fee_schedule_id = :id');
                $assessmentCheck->execute(['id' => $feeId]);
                $assessmentCount = (int) $assessmentCheck->fetchColumn();

                $oldAmount = number_format((float) $locked['amount'], 2, '.', '');
                $newAmount = number_format((float) $values['amount'], 2, '.', '');
                $oldYear = $locked['year_level'] !== null ? (int) $locked['year_level'] : null;
                $newYear = $values['year_level'] !== null ? (int) $values['year_level'] : null;
                $oldSection = $locked['section'] !== null ? (string) $locked['section'] : null;
                $newSection = $values['section'] !== null ? (string) $values['section'] : null;

                if ($assessmentCount > 0 && $oldAmount !== $newAmount) {
                    $pdo->rollBack();
                    $errors['amount'] = 'This fee schedule already has assessments. The amount cannot be changed because it would affect existing records.';
                } elseif ($assessmentCount > 0 && (int) $locked['examination_period_id'] !== (int) $values['examination_period_id']) {
                    $pdo->rollBack();
                    $errors['examination_period_id'] = 'This fee schedule already has assessments. The examination period cannot be changed.';
                } elseif ($assessmentCount > 0 && (int) $locked['program_id'] !== (int) $values['program_id']) {
                    $pdo->rollBack();
                    $errors['program_id'] = 'This fee schedule already has assessments. The program cannot be changed.';
                } elseif ($assessmentCount > 0 && ($oldYear !== $newYear || $oldSection !== $newSection)) {
                    $pdo->rollBack();
                    $errors['year_level'] = 'This fee schedule already has assessments. Year level/section scope cannot be changed.';
                } else {
                    $oldValues = feeScheduleAuditValues($locked);
                    $newValues = feeScheduleAuditValues($values + ['amount' => $newAmount]);

                    $update = $pdo->prepare(
                        'UPDATE fee_schedules
                         SET examination_period_id = :examination_period_id,
                             program_id = :program_id,
                             year_level = :year_level,
                             section = :section,
                             name = :name,
                             amount = :amount,
                             is_active = :is_active
                         WHERE id = :id'
                    );
                    $update->execute([
                        'examination_period_id' => $values['examination_period_id'],
                        'program_id'            => $values['program_id'],
                        'year_level'            => $values['year_level'],
                        'section'               => $values['section'],
                        'name'                  => $values['name'],
                        'amount'                => $newAmount,
                        'is_active'             => (int) $values['is_active'],
                        'id'                    => $feeId,
                    ]);

                    writeAuditLog($pdo, $actorId, 'fee_schedule_updated', 'fee_schedule', $feeId, $oldValues, $newValues);

                    if ((int) ($oldValues['is_active'] ?? 0) !== (int) $values['is_active']) {
                        writeAuditLog(
                            $pdo,
                            $actorId,
                            'fee_schedule_status_changed',
                            'fee_schedule',
                            $feeId,
                            ['is_active' => (int) ($oldValues['is_active'] ?? 0)],
                            ['is_active' => (int) $values['is_active']]
                        );
                    }

                    $pdo->commit();
                    setAdminFlash('success', 'Fee schedule updated.');
                    redirectAdmin('fee-schedules.php');
                }
            } else {
                $insert = $pdo->prepare(
                    'INSERT INTO fee_schedules (examination_period_id, program_id, year_level, section, name, amount, is_active)
                     VALUES (:examination_period_id, :program_id, :year_level, :section, :name, :amount, :is_active)'
                );
                $insert->execute([
                    'examination_period_id' => $values['examination_period_id'],
                    'program_id'            => $values['program_id'],
                    'year_level'            => $values['year_level'],
                    'section'               => $values['section'],
                    'name'                  => $values['name'],
                    'amount'                => number_format((float) $values['amount'], 2, '.', ''),
                    'is_active'             => (int) $values['is_active'],
                ]);

                $newId = (int) $pdo->lastInsertId();
                writeAuditLog($pdo, $actorId, 'fee_schedule_created', 'fee_schedule', $newId, null, feeScheduleAuditValues($values + ['amount' => number_format((float) $values['amount'], 2, '.', '')]));

                $pdo->commit();
                setAdminFlash('success', 'Fee schedule created.');
                redirectAdmin('fee-schedules.php');
            }
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Fee schedule save failed: ' . $exception->getMessage());

            if ($exception->getCode() === '23000') {
                $errors['program_id'] = 'A fee schedule for this period/program/year/section scope already exists.';
            } else {
                $errors['general'] = 'The fee schedule could not be saved.';
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Fee schedule save failed: ' . $exception->getMessage());
            $errors['general'] = 'The fee schedule could not be saved.';
        }
    }
}

$periods = examinationPeriodOptions($pdo);
$programs = programOptions($pdo);
$assessmentCount = 0;

if ($isEdit) {
    $statement = $pdo->prepare('SELECT COUNT(*) FROM assessments WHERE fee_schedule_id = :id');
    $statement->execute(['id' => $feeId]);
    $assessmentCount = (int) $statement->fetchColumn();
}

$pageTitle = $isEdit ? 'Edit Fee Schedule' : 'Create Fee Schedule';
$activeAdminNav = 'fees';

adminLayoutStart($pageTitle, $activeAdminNav, 'Configure exam fees per program and examination period. Existing generated assessments are not changed automatically.');
?>
<?php if (isset($errors['general'])): ?>
    <div class="alert alert-danger"><?= e((string) $errors['general']) ?></div>
<?php endif; ?>

<?php if ($isEdit && $assessmentCount > 0): ?>
    <div class="alert alert-info">
        This fee schedule already has <strong><?= e((string) $assessmentCount) ?></strong> assessment record(s).
        Amount, period, program, year level, and section are locked to preserve existing financial records.
    </div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-body">
        <form method="post" action="<?= e(adminUrl('fee-schedule-form.php' . ($isEdit ? '?id=' . $feeId : ''))) ?>" novalidate>
            <?= adminCsrfField() ?>
            <?php if ($isEdit): ?>
                <input type="hidden" name="fee_schedule_id" value="<?= e((string) $feeId) ?>">
            <?php endif; ?>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="examination_period_id">Examination Period</label>
                    <select class="<?= e(adminFieldClass($errors, 'examination_period_id', 'form-select')) ?>" id="examination_period_id" name="examination_period_id" required <?= ($isEdit && $assessmentCount > 0) ? 'disabled' : '' ?>>
                        <option value="">Select an examination period</option>
                        <?php foreach ($periods as $period): ?>
                            <?php $pid = (int) $period['id']; $label = examPeriodLabel($period) . ' [' . examPeriodStatusLabel((string) $period['status']) . ']'; ?>
                            <option value="<?= e((string) $pid) ?>" <?= (int) $values['examination_period_id'] === $pid ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($isEdit && $assessmentCount > 0): ?><input type="hidden" name="examination_period_id" value="<?= e((string) $values['examination_period_id']) ?>"><?php endif; ?>
                    <?= adminFieldError($errors, 'examination_period_id') ?>
                </div>

                <div class="col-md-6">
                    <label class="form-label" for="program_id">Program</label>
                    <select class="<?= e(adminFieldClass($errors, 'program_id', 'form-select')) ?>" id="program_id" name="program_id" required <?= ($isEdit && $assessmentCount > 0) ? 'disabled' : '' ?>>
                        <option value="">Select a program</option>
                        <?php foreach ($programs as $program): ?>
                            <option value="<?= e((string) $program['id']) ?>" <?= (int) $values['program_id'] === (int) $program['id'] ? 'selected' : '' ?>>
                                <?= e((string) $program['code']) ?> — <?= e((string) $program['name']) ?><?= (int) $program['is_active'] === 0 ? ' (inactive)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($isEdit && $assessmentCount > 0): ?><input type="hidden" name="program_id" value="<?= e((string) $values['program_id']) ?>"><?php endif; ?>
                    <?= adminFieldError($errors, 'program_id') ?>
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="year_level">Year Level (optional)</label>
                    <select class="<?= e(adminFieldClass($errors, 'year_level', 'form-select')) ?>" id="year_level" name="year_level" <?= ($isEdit && $assessmentCount > 0) ? 'disabled' : '' ?>>
                        <option value="">All year levels</option>
                        <?php foreach (yearLevelOptions() as $year): ?>
                            <option value="<?= e((string) $year) ?>" <?= (int) ($values['year_level'] ?? 0) === $year ? 'selected' : '' ?>>Year <?= e((string) $year) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if ($isEdit && $assessmentCount > 0): ?><input type="hidden" name="year_level" value="<?= e((string) ($values['year_level'] ?? '')) ?>"><?php endif; ?>
                    <?= adminFieldError($errors, 'year_level') ?>
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="section">Section (optional)</label>
                    <input class="<?= e(adminFieldClass($errors, 'section')) ?>" id="section" name="section" type="text" maxlength="50" value="<?= e((string) ($values['section'] ?? '')) ?>" placeholder="All sections" <?= ($isEdit && $assessmentCount > 0) ? 'readonly' : '' ?>>
                    <?= adminFieldError($errors, 'section') ?>
                    <div class="form-text">Leave blank to apply to all sections.</div>
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="name">Fee Name</label>
                    <input class="<?= e(adminFieldClass($errors, 'name')) ?>" id="name" name="name" type="text" maxlength="100" required value="<?= e((string) $values['name']) ?>">
                    <?= adminFieldError($errors, 'name') ?>
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="amount">Amount (PHP)</label>
                    <input class="<?= e(adminFieldClass($errors, 'amount')) ?>" id="amount" name="amount" type="number" min="0" step="0.01" required value="<?= e((string) $values['amount']) ?>" <?= ($isEdit && $assessmentCount > 0) ? 'readonly' : '' ?>>
                    <?= adminFieldError($errors, 'amount') ?>
                    <div class="form-text">DECIMAL(12,2). Negative values are not allowed.</div>
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="is_active">Status</label>
                    <select class="form-select<?= isset($errors['is_active']) ? ' is-invalid' : '' ?>" id="is_active" name="is_active">
                        <option value="1" <?= (string) $values['is_active'] === '1' ? 'selected' : '' ?>>Active</option>
                        <option value="0" <?= (string) $values['is_active'] === '0' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                    <?= adminFieldError($errors, 'is_active') ?>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2 mt-4">
                <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Save Fee Schedule' : 'Create Fee Schedule' ?></button>
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('fee-schedules.php')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
<?php
adminLayoutEnd();