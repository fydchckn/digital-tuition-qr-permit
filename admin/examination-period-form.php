<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';

$pdo = getDatabaseConnection();
$actor = currentUser();
$actorId = (int) ($actor['id'] ?? 0);

$periodId = (int) ($_POST['period_id'] ?? $_GET['id'] ?? 0);
$isEdit = $periodId > 0;
$period = null;
$errors = [];
$values = [
    'name'                       => '',
    'school_year'                => '',
    'semester'                   => 'first',
    'assessment_due_date'        => '',
    'payment_cutoff_date'        => '',
    'exam_start_date'            => '',
    'exam_end_date'              => '',
    'permit_validity_start_date' => '',
    'permit_validity_end_date'   => '',
    'status'                     => 'draft',
];

if ($isEdit) {
    $statement = $pdo->prepare('SELECT * FROM examination_periods WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $periodId]);
    $period = $statement->fetch();

    if ($period === false) {
        setAdminFlash('danger', 'Examination period not found.');
        redirectAdmin('examination-periods.php');
    }

    $values = [
        'name'                       => (string) $period['name'],
        'school_year'                => (string) $period['school_year'],
        'semester'                   => (string) $period['semester'],
        'assessment_due_date'        => (string) ($period['assessment_due_date'] ?? ''),
        'payment_cutoff_date'        => (string) ($period['payment_cutoff_date'] ?? ''),
        'exam_start_date'            => (string) $period['exam_start_date'],
        'exam_end_date'              => (string) $period['exam_end_date'],
        'permit_validity_start_date' => (string) ($period['permit_validity_start_date'] ?? ''),
        'permit_validity_end_date'   => (string) ($period['permit_validity_end_date'] ?? ''),
        'status'                     => (string) $period['status'],
    ];
}

if (isAdminPost()) {
    requireAdminCsrf($isEdit ? 'examination-period-form.php?id=' . $periodId : 'examination-period-form.php');

    $validation = validateExamPeriodData($_POST, $pdo, $isEdit ? $periodId : null);
    $values = $validation['values'];
    $errors = $validation['errors'];

    if ($errors === []) {
        try {
            $pdo->beginTransaction();

            if ($isEdit) {
                $statement = $pdo->prepare('SELECT * FROM examination_periods WHERE id = :id LIMIT 1 FOR UPDATE');
                $statement->execute(['id' => $periodId]);
                $locked = $statement->fetch();

                if ($locked === false) {
                    $pdo->rollBack();
                    setAdminFlash('danger', 'Examination period not found.');
                    redirectAdmin('examination-periods.php');
                }

                $oldValues = examPeriodAuditValues($locked);
                $newValues = examPeriodAuditValues($values);

                $update = $pdo->prepare(
                    'UPDATE examination_periods
                     SET name = :name,
                         school_year = :school_year,
                         semester = :semester,
                         assessment_due_date = :assessment_due_date,
                         payment_cutoff_date = :payment_cutoff_date,
                         exam_start_date = :exam_start_date,
                         exam_end_date = :exam_end_date,
                         permit_validity_start_date = :permit_validity_start_date,
                         permit_validity_end_date = :permit_validity_end_date,
                         status = :status
                     WHERE id = :id'
                );
                $update->execute([
                    'name'                       => $values['name'],
                    'school_year'                => $values['school_year'],
                    'semester'                   => $values['semester'],
                    'assessment_due_date'        => $values['assessment_due_date'] === '' ? null : $values['assessment_due_date'],
                    'payment_cutoff_date'        => $values['payment_cutoff_date'] === '' ? null : $values['payment_cutoff_date'],
                    'exam_start_date'            => $values['exam_start_date'],
                    'exam_end_date'              => $values['exam_end_date'],
                    'permit_validity_start_date' => $values['permit_validity_start_date'] === '' ? null : $values['permit_validity_start_date'],
                    'permit_validity_end_date'   => $values['permit_validity_end_date'] === '' ? null : $values['permit_validity_end_date'],
                    'status'                     => $values['status'],
                    'id'                         => $periodId,
                ]);

                writeAuditLog($pdo, $actorId, 'exam_period_updated', 'examination_period', $periodId, $oldValues, $newValues);

                if (($oldValues['status'] ?? '') !== $values['status']) {
                    writeAuditLog(
                        $pdo,
                        $actorId,
                        'exam_period_status_changed',
                        'examination_period',
                        $periodId,
                        ['status' => $oldValues['status'] ?? ''],
                        ['status' => $values['status']]
                    );
                }

                $pdo->commit();
                setAdminFlash('success', 'Examination period updated.');
                redirectAdmin('examination-periods.php');
            }

            $insert = $pdo->prepare(
                'INSERT INTO examination_periods
                    (name, school_year, semester, assessment_due_date, payment_cutoff_date, exam_start_date, exam_end_date, permit_validity_start_date, permit_validity_end_date, status)
                 VALUES
                    (:name, :school_year, :semester, :assessment_due_date, :payment_cutoff_date, :exam_start_date, :exam_end_date, :permit_validity_start_date, :permit_validity_end_date, :status)'
            );
            $insert->execute([
                'name'                       => $values['name'],
                'school_year'                => $values['school_year'],
                'semester'                   => $values['semester'],
                'assessment_due_date'        => $values['assessment_due_date'] === '' ? null : $values['assessment_due_date'],
                'payment_cutoff_date'        => $values['payment_cutoff_date'] === '' ? null : $values['payment_cutoff_date'],
                'exam_start_date'            => $values['exam_start_date'],
                'exam_end_date'              => $values['exam_end_date'],
                'permit_validity_start_date' => $values['permit_validity_start_date'] === '' ? null : $values['permit_validity_start_date'],
                'permit_validity_end_date'   => $values['permit_validity_end_date'] === '' ? null : $values['permit_validity_end_date'],
                'status'                     => $values['status'],
            ]);

            $newId = (int) $pdo->lastInsertId();
            writeAuditLog($pdo, $actorId, 'exam_period_created', 'examination_period', $newId, null, examPeriodAuditValues($values));

            $pdo->commit();
            setAdminFlash('success', 'Examination period created.');
            redirectAdmin('examination-periods.php');
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Examination period save failed: ' . $exception->getMessage());

            if ($exception->getCode() === '23000') {
                $errors['name'] = 'An examination period with the same name, school year, and term already exists.';
            } else {
                $errors['general'] = 'The examination period could not be saved.';
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Examination period save failed: ' . $exception->getMessage());
            $errors['general'] = 'The examination period could not be saved.';
        }
    }
}

$assessmentCount = 0;
if ($isEdit) {
    $statement = $pdo->prepare('SELECT COUNT(*) FROM assessments WHERE examination_period_id = :id');
    $statement->execute(['id' => $periodId]);
    $assessmentCount = (int) $statement->fetchColumn();
}

$pageTitle = $isEdit ? 'Edit Examination Period' : 'Create Examination Period';
$activeAdminNav = 'periods';

adminLayoutStart($pageTitle, $activeAdminNav, 'Examination periods are never hard-deleted. Use status changes to control availability.');
?>
<?php if (isset($errors['general'])): ?>
    <div class="alert alert-danger"><?= e((string) $errors['general']) ?></div>
<?php endif; ?>

<?php if ($isEdit && $assessmentCount > 0): ?>
    <div class="alert alert-info">
        This examination period has <strong><?= e((string) $assessmentCount) ?></strong> assessment record(s).
        Existing financial records are preserved; this period cannot be deleted.
    </div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-body">
        <form method="post" action="<?= e(adminUrl('examination-period-form.php' . ($isEdit ? '?id=' . $periodId : ''))) ?>" novalidate>
            <?= adminCsrfField() ?>
            <?php if ($isEdit): ?>
                <input type="hidden" name="period_id" value="<?= e((string) $periodId) ?>">
            <?php endif; ?>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="name">Examination Period</label>
                    <?php $nameOptions = examPeriodNameOptions(); $currentName = (string) $values['name']; if ($currentName !== '' && !in_array($currentName, $nameOptions, true)) { array_unshift($nameOptions, $currentName); } ?>
                    <select class="<?= e(adminFieldClass($errors, 'name', 'form-select')) ?>" id="name" name="name" required>
                        <option value="">Select examination period</option>
                        <?php foreach ($nameOptions as $nameOpt): ?>
                            <option value="<?= e($nameOpt) ?>" <?= $currentName === $nameOpt ? 'selected' : '' ?>><?= e($nameOpt) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= adminFieldError($errors, 'name') ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="school_year">School Year</label>
                    <?php $syOptions = schoolYearOptions($pdo); $currentSy = (string) $values['school_year']; if ($currentSy !== '' && !in_array($currentSy, $syOptions, true)) { array_unshift($syOptions, $currentSy); } ?>
                    <select class="<?= e(adminFieldClass($errors, 'school_year', 'form-select')) ?>" id="school_year" name="school_year" required>
                        <option value="">Select school year</option>
                        <?php foreach ($syOptions as $sy): ?>
                            <option value="<?= e($sy) ?>" <?= $currentSy === $sy ? 'selected' : '' ?>><?= e($sy) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= adminFieldError($errors, 'school_year') ?>
                    <div class="form-text">Controlled format: YYYY-YYYY.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="semester">Term / Semester</label>
                    <select class="form-select<?= isset($errors['semester']) ? ' is-invalid' : '' ?>" id="semester" name="semester">
                        <?php foreach (semesterValues() as $semester): ?>
                            <option value="<?= e($semester) ?>" <?= $values['semester'] === $semester ? 'selected' : '' ?>><?= e(semesterLabel($semester)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= adminFieldError($errors, 'semester') ?>
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="exam_start_date">Exam Start Date</label>
                    <input class="<?= e(adminFieldClass($errors, 'exam_start_date')) ?>" id="exam_start_date" name="exam_start_date" type="date" required value="<?= e($values['exam_start_date']) ?>">
                    <?= adminFieldError($errors, 'exam_start_date') ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="exam_end_date">Exam End Date</label>
                    <input class="<?= e(adminFieldClass($errors, 'exam_end_date')) ?>" id="exam_end_date" name="exam_end_date" type="date" required value="<?= e($values['exam_end_date']) ?>">
                    <?= adminFieldError($errors, 'exam_end_date') ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="assessment_due_date">Payment Due Date (optional)</label>
                    <input class="<?= e(adminFieldClass($errors, 'assessment_due_date')) ?>" id="assessment_due_date" name="assessment_due_date" type="date" value="<?= e($values['assessment_due_date']) ?>">
                    <?= adminFieldError($errors, 'assessment_due_date') ?>
                    <div class="form-text">Informational only (does not block payment).</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="payment_cutoff_date">Payment Cutoff Date (optional, not enforced)</label>
                    <input class="<?= e(adminFieldClass($errors, 'payment_cutoff_date')) ?>" id="payment_cutoff_date" name="payment_cutoff_date" type="date" value="<?= e($values['payment_cutoff_date']) ?>">
                    <?= adminFieldError($errors, 'payment_cutoff_date') ?>
                    <div class="form-text">Reference only. The system does not block payments based on this date.</div>
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="permit_validity_start_date">QR Scanning Starts (optional)</label>
                    <input class="<?= e(adminFieldClass($errors, 'permit_validity_start_date')) ?>" id="permit_validity_start_date" name="permit_validity_start_date" type="date" value="<?= e($values['permit_validity_start_date']) ?>">
                    <?= adminFieldError($errors, 'permit_validity_start_date') ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="permit_validity_end_date">QR Scanning Ends (optional)</label>
                    <input class="<?= e(adminFieldClass($errors, 'permit_validity_end_date')) ?>" id="permit_validity_end_date" name="permit_validity_end_date" type="date" value="<?= e($values['permit_validity_end_date']) ?>">
                    <?= adminFieldError($errors, 'permit_validity_end_date') ?>
                    <div class="form-text">Optional security setting (controls when QR scanning is accepted). Leave blank to use exam dates. Does not block early QR generation.</div>
                </div>

                <div class="col-md-3">
                    <label class="form-label" for="status">Status</label>
                    <select class="form-select<?= isset($errors['status']) ? ' is-invalid' : '' ?>" id="status" name="status">
                        <?php $statusOptions = ['open', 'closed', 'completed']; if ((string)$values['status'] === 'draft') { $statusOptions = array_merge(['draft'], $statusOptions); } ?>
                        <?php foreach ($statusOptions as $status): ?>
                            <option value="<?= e($status) ?>" <?= $values['status'] === $status ? 'selected' : '' ?>><?= e(examPeriodStatusLabel($status)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= adminFieldError($errors, 'status') ?>
                    <div class="form-text">Open periods can be used for assessment generation.</div>
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2 mt-4">
                <button class="btn btn-primary" type="submit"><?= $isEdit ? 'Save Examination Period' : 'Create Examination Period' ?></button>
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('examination-periods.php')) ?>">Cancel</a>
            </div>
        </form>
    </div>
</div>
<?php
adminLayoutEnd();