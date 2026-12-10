<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';

$pdo = getDatabaseConnection();
$actor = currentUser();
$actorId = (int) ($actor['id'] ?? 0);

$periods = examinationPeriodOptions($pdo);
$programs = programOptions($pdo);

$selectedPeriodId = (int) ($_GET['period_id'] ?? $_POST['period_id'] ?? 0);
$programFilter = (int) ($_GET['program_id'] ?? $_POST['program_id'] ?? 0);
$yearFilter = (int) ($_GET['year_level'] ?? $_POST['year_level'] ?? 0);
$sectionFilter = adminInput($_GET !== [] ? $_GET : $_POST, 'section');
$statusFilter = adminInput($_GET !== [] ? $_GET : $_POST, 'status');
$search = adminInput($_GET !== [] ? $_GET : $_POST, 'q');

$previewRows = [];
$previewSummary = null;
$generationResult = null;
$selectedPeriod = null;

function loadSelectedPeriod(PDO $pdo, int $periodId): ?array
{
    if ($periodId <= 0) {
        return null;
    }

    $statement = $pdo->prepare('SELECT * FROM examination_periods WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $periodId]);
    $period = $statement->fetch();

    return $period === false ? null : $period;
}

function buildAssessmentPreview(PDO $pdo, int $periodId, int $programId, int $yearLevel, string $section): array
{
    $period = loadSelectedPeriod($pdo, $periodId);
    if ($period === null) {
        return ['error' => 'Select a valid examination period.', 'rows' => [], 'summary' => null, 'period' => null];
    }

    $feeRows = $pdo->prepare(
        'SELECT fs.id, fs.program_id, fs.year_level, fs.section, fs.amount, fs.is_active, fs.name,
                p.code AS program_code, p.name AS program_name
         FROM fee_schedules fs
         INNER JOIN programs p ON p.id = fs.program_id
         WHERE fs.examination_period_id = :period_id'
    );
    $feeRows->execute(['period_id' => $periodId]);
    $feeList = $feeRows->fetchAll();

    $where = ["u.role = 'student'"];
    $params = ['period_id' => $periodId];

    if ($programId > 0) {
        $where[] = 'sp.program_id = :program_id';
        $params['program_id'] = $programId;
    }

    if (in_array($yearLevel, yearLevelOptions(), true)) {
        $where[] = 'sp.year_level = :year_level';
        $params['year_level'] = $yearLevel;
    }

    if ($section !== '') {
        $where[] = 'sp.section = :section';
        $params['section'] = $section;
    }

    $sql = 'SELECT u.id AS user_id, u.full_name, u.username, u.status AS user_status,
                   sp.id AS student_profile_id, sp.student_number, sp.program_id, sp.year_level, sp.section,
                   p.code AS program_code, p.name AS program_name, p.is_active AS program_is_active,
                   a.id AS assessment_id, a.status AS assessment_status
            FROM users u
            INNER JOIN student_profiles sp ON sp.user_id = u.id
            INNER JOIN programs p ON p.id = sp.program_id
            LEFT JOIN assessments a
                ON a.student_id = sp.id AND a.examination_period_id = :period_id
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY p.code, sp.year_level, sp.section, u.full_name
            LIMIT 500';

    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    $students = $statement->fetchAll();

    $rows = [];
    $summary = [
        'total' => 0,
        'ready' => 0,
        'already_assessed' => 0,
        'no_fee_schedule' => 0,
        'inactive_student' => 0,
        'inactive_fee' => 0,
        'period_not_open' => 0,
        'invalid' => 0,
    ];

    foreach ($students as $student) {
        $summary['total']++;
        $fee = selectMatchingFeeSchedule($feeList, (int) $student['program_id'], (int) $student['year_level'], (string) ($student['section'] ?? ''));
        $feeScope = $fee !== null ? feeScheduleScopeLabel($fee) : null;
        $status = 'ready';
        $reason = 'Ready to generate when the selected examination period is open.';

        if ((string) $student['user_status'] !== 'active') {
            $status = 'inactive_student';
            $reason = 'Student account is not active.';
        } elseif ($student['assessment_id'] !== null) {
            $status = 'already_assessed';
            $reason = 'Assessment already exists for this examination period (' . (string) $student['assessment_status'] . ').';
        } elseif ($fee === null) {
            $status = 'no_fee_schedule';
            $reason = 'No applicable active fee schedule matches this student\'s program/year/section for the selected period.';
        } elseif ((int) $fee['is_active'] !== 1) {
            $status = 'inactive_fee';
            $reason = 'The most specific matching fee schedule is inactive (' . $feeScope . '). No less-specific schedule will be substituted.';
        } elseif ((string) ($period['status'] ?? '') !== 'open') {
            $status = 'period_not_open';
            $reason = 'Generation unavailable because the selected examination period is not open.';
        }

        if (isset($summary[$status])) {
            $summary[$status]++;
        } else {
            $summary['invalid']++;
        }

        $rows[] = [
            'student_profile_id' => (int) $student['student_profile_id'],
            'full_name' => (string) $student['full_name'],
            'username' => (string) $student['username'],
            'student_number' => (string) $student['student_number'],
            'program_code' => (string) $student['program_code'],
            'program_name' => (string) $student['program_name'],
            'year_level' => (int) $student['year_level'],
            'section' => (string) ($student['section'] ?? ''),
            'fee_schedule_id' => $fee !== null ? (int) $fee['id'] : null,
            'fee_name' => $fee !== null ? (string) $fee['name'] : null,
            'fee_scope' => $feeScope,
            'amount' => $fee !== null ? (string) $fee['amount'] : null,
            'status' => $status,
            'reason' => $reason,
        ];
    }

    return ['error' => null, 'rows' => $rows, 'summary' => $summary, 'period' => $period, 'fee_list' => $feeList];
}

if (isAdminPost()) {
    $action = adminInput($_POST, 'action');

    if ($action === 'preview') {
        requireAdminCsrf('assessments.php');
        $selectedPeriodId = (int) ($_POST['period_id'] ?? 0);
        $programFilter = (int) ($_POST['program_id'] ?? 0);
        $yearFilter = (int) ($_POST['year_level'] ?? 0);
        $sectionFilter = adminInput($_POST, 'section');

        $preview = buildAssessmentPreview($pdo, $selectedPeriodId, $programFilter, $yearFilter, $sectionFilter);
        if ($preview['error'] !== null) {
            setAdminFlash('danger', (string) $preview['error']);
        } else {
            $previewRows = $preview['rows'];
            $previewSummary = $preview['summary'];
            $selectedPeriod = $preview['period'] ?? null;
        }
    }

    if ($action === 'generate') {
        requireAdminCsrf('assessments.php');
        $selectedPeriodId = (int) ($_POST['period_id'] ?? 0);
        $programFilter = (int) ($_POST['program_id'] ?? 0);
        $yearFilter = (int) ($_POST['year_level'] ?? 0);
        $sectionFilter = adminInput($_POST, 'section');

        $preview = buildAssessmentPreview($pdo, $selectedPeriodId, $programFilter, $yearFilter, $sectionFilter);
        if ($preview['error'] !== null) {
            setAdminFlash('danger', (string) $preview['error']);
            redirectAdmin('assessments.php?period_id=' . $selectedPeriodId);
        }

        $period = $preview['period'];
        $selectedPeriod = $preview['period'] ?? null;
        if (!is_array($period) || (string) $period['status'] !== 'open') {
            setAdminFlash('danger', 'Assessments can only be generated for an OPEN examination period.');
            redirectAdmin('assessments.php?period_id=' . $selectedPeriodId);
        }

        $generated = 0;
        $skipped = 0;
        $rejected = [];
        $generatedRows = [];

        try {
            $pdo->beginTransaction();

            $lockedPeriodStmt = $pdo->prepare('SELECT * FROM examination_periods WHERE id = :id LIMIT 1 FOR UPDATE');
            $lockedPeriodStmt->execute(['id' => $selectedPeriodId]);
            $lockedPeriod = $lockedPeriodStmt->fetch();
            if ($lockedPeriod === false || (string) $lockedPeriod['status'] !== 'open') {
                $pdo->rollBack();
                setAdminFlash('danger', 'The selected examination period is not available for assessment generation.');
                redirectAdmin('assessments.php?period_id=' . $selectedPeriodId);
            }

            foreach ($preview['rows'] as $row) {
                if ($row['status'] !== 'ready') {
                    $skipped++;
                    if (in_array($row['status'], ['no_fee_schedule', 'inactive_fee', 'invalid'], true)) {
                        $rejected[] = $row;
                    }
                    continue;
                }

                $check = $pdo->prepare('SELECT id FROM assessments WHERE student_id = :student_id AND examination_period_id = :period_id LIMIT 1');
                $check->execute([
                    'student_id' => $row['student_profile_id'],
                    'period_id'  => $selectedPeriodId,
                ]);

                if ($check->fetchColumn() !== false) {
                    $skipped++;
                    continue;
                }

                $feeStmt = $pdo->prepare('SELECT id, amount, is_active FROM fee_schedules WHERE id = :id AND examination_period_id = :period_id LIMIT 1 FOR UPDATE');
                $feeStmt->execute([
                    'id' => (int) $row['fee_schedule_id'],
                    'period_id' => $selectedPeriodId,
                ]);
                $fee = $feeStmt->fetch();

                if ($fee === false || (int) $fee['is_active'] !== 1) {
                    $skipped++;
                    $row['reason'] = 'The matching fee schedule is missing or inactive.';
                    $rejected[] = $row;
                    continue;
                }

                try {
                    $insert = $pdo->prepare(
                        'INSERT INTO assessments (student_id, examination_period_id, fee_schedule_id, amount_due, status, remarks)
                         VALUES (:student_id, :examination_period_id, :fee_schedule_id, :amount_due, :status, :remarks)'
                    );
                    $insert->execute([
                        'student_id' => $row['student_profile_id'],
                        'examination_period_id' => $selectedPeriodId,
                        'fee_schedule_id' => (int) $fee['id'],
                        'amount_due' => number_format((float) $fee['amount'], 2, '.', ''),
                        'status' => 'unpaid',
                        'remarks' => 'Generated from fee schedule by admin.',
                    ]);

                    $assessmentId = (int) $pdo->lastInsertId();
                    $generated++;
                    $generatedRows[] = $row['student_number'] . ' (' . $row['full_name'] . ')';

                    writeAuditLog(
                        $pdo,
                        $actorId,
                        'assessment_generated',
                        'assessment',
                        $assessmentId,
                        null,
                        [
                            'student_id' => $row['student_profile_id'],
                            'student_number' => $row['student_number'],
                            'examination_period_id' => $selectedPeriodId,
                            'fee_schedule_id' => (int) $fee['id'],
                            'amount_due' => number_format((float) $fee['amount'], 2, '.', ''),
                            'status' => 'unpaid',
                        ]
                    );
                } catch (PDOException $e) {
                    // Expected only for a concurrent duplicate (same student+period). Keep batch moving.
                    $sqlState = (string) $e->getCode();
                    $driverCode = (int) ($e->errorInfo[1] ?? 0);
                    $msg = strtolower((string) $e->getMessage());
                    $isDuplicateAssessment = ($sqlState === '23000' && $driverCode === 1062 && (strpos($msg, 'uq_assessments_student_period') !== false || strpos($msg, 'duplicate') !== false));
                    if ($isDuplicateAssessment) {
                        $skipped++;
                        continue;
                    }
                    throw $e; // Unrelated DB error: preserve existing rollback/failure behavior.
                }
            }

            $summary = [
                'period' => examPeriodLabel($lockedPeriod),
                'generated' => $generated,
                'skipped' => $skipped,
                'rejected' => count($rejected),
                'total' => count($preview['rows']),
            ];

            writeAuditLog(
                $pdo,
                $actorId,
                'assessments_generation_run',
                'examination_period',
                $selectedPeriodId,
                null,
                $summary
            );

            $pdo->commit();

            $generationResult = [
                'summary' => $summary,
                'rejected' => $rejected,
                'generated_rows' => $generatedRows,
            ];
            $previewRows = $preview['rows'];
            $previewSummary = $preview['summary'];
            $selectedPeriod = $preview['period'] ?? $selectedPeriod;
            setAdminFlash('success', 'Assessment generation completed. Generated: ' . $generated . ', Skipped: ' . $skipped . '.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Assessment generation failed: ' . $exception->getMessage());
            setAdminFlash('danger', 'Assessment generation failed. No partial batch was committed.');
            redirectAdmin('assessments.php?period_id=' . $selectedPeriodId);
        }
    }
}

if ($previewRows === [] && $selectedPeriodId > 0 && adminInput($_GET, 'preview') === '1') {
    $preview = buildAssessmentPreview($pdo, $selectedPeriodId, $programFilter, $yearFilter, $sectionFilter);
    if ($preview['error'] === null) {
        $previewRows = $preview['rows'];
        $previewSummary = $preview['summary'];
        $selectedPeriod = $preview['period'] ?? null;
    }
}

if ($selectedPeriod === null && $selectedPeriodId > 0) {
    $selectedPeriod = loadSelectedPeriod($pdo, $selectedPeriodId);
}

$assessmentWhere = [];
$assessmentParams = [];
if ($selectedPeriodId > 0) {
    $assessmentWhere[] = 'a.examination_period_id = :period_id';
    $assessmentParams['period_id'] = $selectedPeriodId;
}
if ($programFilter > 0) {
    $assessmentWhere[] = 'sp.program_id = :program_id';
    $assessmentParams['program_id'] = $programFilter;
}
if (in_array($yearFilter, yearLevelOptions(), true)) {
    $assessmentWhere[] = 'sp.year_level = :year_level';
    $assessmentParams['year_level'] = $yearFilter;
}
if ($sectionFilter !== '') {
    $assessmentWhere[] = 'sp.section = :section';
    $assessmentParams['section'] = $sectionFilter;
}
if ($statusFilter !== '' && in_array($statusFilter, ['unpaid', 'partial', 'paid', 'cancelled'], true)) {
    $assessmentWhere[] = 'a.status = :status';
    $assessmentParams['status'] = $statusFilter;
}
if ($search !== '') {
    $assessmentWhere[] = '(u.full_name LIKE :search OR u.username LIKE :search OR sp.student_number LIKE :search)';
    $assessmentParams['search'] = '%' . $search . '%';
}

$assessmentSql = 'SELECT a.id, a.amount_due, a.status, a.created_at,
                         u.full_name, u.username, sp.student_number, sp.year_level, sp.section,
                         p.code AS program_code, p.name AS program_name,
                         ep.name AS period_name, ep.school_year, ep.semester,
                         fs.name AS fee_name, fs.year_level AS fee_year_level, fs.section AS fee_section
                  FROM assessments a
                  INNER JOIN student_profiles sp ON sp.id = a.student_id
                  INNER JOIN users u ON u.id = sp.user_id
                  INNER JOIN programs p ON p.id = sp.program_id
                  INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
                  INNER JOIN fee_schedules fs ON fs.id = a.fee_schedule_id';
if ($assessmentWhere !== []) {
    $assessmentSql .= ' WHERE ' . implode(' AND ', $assessmentWhere);
}
$assessmentSql .= ' ORDER BY a.id DESC LIMIT 200';

$assessmentStmt = $pdo->prepare($assessmentSql);
$assessmentStmt->execute($assessmentParams);
$assessments = $assessmentStmt->fetchAll();

$sections = sectionSuggestions($pdo);

$pageTitle = 'Assessment Management';
$activeAdminNav = 'assessments';

adminLayoutStart($pageTitle, $activeAdminNav, 'Preview and generate student examination assessments using the matching fee schedule.');
?>
<div class="card shadow-sm mb-4">
    <div class="card-header bg-white">
        <h2 class="h5 mb-0">Preview / Generate Assessments</h2>
    </div>
    <div class="card-body">
        <form method="post" action="<?= e(adminUrl('assessments.php')) ?>" class="row g-3 align-items-end">
            <?= adminCsrfField() ?>
            <div class="col-md-4">
                <label class="form-label" for="period_id">Examination Period</label>
                <select class="form-select" id="period_id" name="period_id" required>
                    <option value="">Select an examination period</option>
                    <?php foreach ($periods as $period): ?>
                        <option value="<?= e((string) $period['id']) ?>" <?= $selectedPeriodId === (int) $period['id'] ? 'selected' : '' ?>>
                            <?= e(examPeriodLabel($period)) ?> [<?= e(examPeriodStatusLabel((string) $period['status'])) ?>]
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="program_id">Program (optional)</label>
                <select class="form-select" id="program_id" name="program_id">
                    <option value="">All programs</option>
                    <?php foreach ($programs as $program): ?>
                        <option value="<?= e((string) $program['id']) ?>" <?= $programFilter === (int) $program['id'] ? 'selected' : '' ?>><?= e((string) $program['code']) ?> - <?= e((string) $program['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="year_level">Year Level</label>
                <select class="form-select" id="year_level" name="year_level">
                    <option value="">All</option>
                    <?php foreach (yearLevelOptions() as $year): ?>
                        <option value="<?= e((string) $year) ?>" <?= $yearFilter === $year ? 'selected' : '' ?>>Year <?= e((string) $year) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="section">Section</label>
                <input class="form-control" id="section" name="section" list="section-options" value="<?= e($sectionFilter) ?>" placeholder="Optional">
                <datalist id="section-options">
                    <?php foreach ($sections as $section): ?>
                        <option value="<?= e($section) ?>"></option>
                    <?php endforeach; ?>
                </datalist>
            </div>
            <div class="col-12 d-flex flex-wrap gap-2">
                <button class="btn btn-outline-primary" type="submit" name="action" value="preview">Preview Eligible Students</button>
                <button class="btn btn-success" type="submit" name="action" value="generate" data-confirm="Generate assessments for ready students in the selected period? Existing assessments will be skipped." data-confirm-title="Generate Assessments" data-confirm-ok="Generate" data-confirm-variant="btn-success">Generate Assessments</button>
            </div>
        </form>
        <p class="small text-muted mt-3 mb-0">
            Generation only creates assessments for active students with a matching active fee schedule and no existing assessment for the selected period.
            Fee schedule matching uses program + year level + section (most specific active match wins). Duplicate generation is prevented by checks and the database unique constraint.
        </p>
    </div>
</div>

<?php if (is_array($generationResult)): ?>
    <div class="card shadow-sm mb-4 border-success">
        <div class="card-header bg-white">
            <h2 class="h5 mb-0">Generation Result</h2>
        </div>
        <div class="card-body">
            <p class="mb-2"><strong>Period:</strong> <?= e((string) ($generationResult['summary']['period'] ?? '')) ?></p>
            <div class="row g-2 mb-3">
                <div class="col-sm-3"><div class="border rounded p-2 text-center"><div class="small text-muted">Total checked</div><div class="fs-5 fw-semibold"><?= e((string) $generationResult['summary']['total']) ?></div></div></div>
                <div class="col-sm-3"><div class="border rounded p-2 text-center"><div class="small text-muted">Generated</div><div class="fs-5 fw-semibold text-success"><?= e((string) $generationResult['summary']['generated']) ?></div></div></div>
                <div class="col-sm-3"><div class="border rounded p-2 text-center"><div class="small text-muted">Skipped</div><div class="fs-5 fw-semibold"><?= e((string) $generationResult['summary']['skipped']) ?></div></div></div>
                <div class="col-sm-3"><div class="border rounded p-2 text-center"><div class="small text-muted">Rejected</div><div class="fs-5 fw-semibold text-danger"><?= e((string) $generationResult['summary']['rejected']) ?></div></div></div>
                                <td><?= e((string) $row['student_number']) ?> - <?= e((string) $row['full_name']) ?></td>
            <?php if (($generationResult['rejected'] ?? []) !== []): ?>
                <h3 class="h6">Rejected / Not Generated</h3>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Student</th><th>Program</th><th>Year/Section</th><th>Fee Scope</th><th>Reason</th></tr></thead>
                        <tbody>
                        <?php foreach ($generationResult['rejected'] as $row): ?>
                            <tr>
                                <td><?= e((string) $row['student_number']) ?> - <?= e((string) $row['full_name']) ?></td>
                                <td><?= e((string) $row['program_code']) ?></td>
                                <td>Y<?= e((string) $row['year_level']) ?><?= $row['section'] !== '' ? ' / ' . e((string) $row['section']) : '' ?></td>
                                <td class="small"><?= e((string) ($row['fee_scope'] ?? 'No matching schedule')) ?></td>
                                <td class="small text-danger"><?= e((string) $row['reason']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($previewSummary !== null): ?>
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white">
            <h2 class="h5 mb-0">Preview Result</h2>
        </div>
        <div class="card-body">
            <?php if (is_array($selectedPeriod) && (string)($selectedPeriod['status'] ?? '') !== 'open'): ?>
                <div class="alert alert-warning mb-3">This examination period is <strong><?= e(examPeriodStatusLabel((string)($selectedPeriod['status'] ?? ''))) ?></strong>. Assessment generation is unavailable until the period is open. Rows that would otherwise be ready are marked as &quot;Period Not Open&quot;.</div>
            <?php endif; ?>
            <div class="row g-2 mb-3">
                <div class="col-6 col-md-2"><div class="border rounded p-2 text-center"><div class="small text-muted">Total</div><div class="fw-semibold"><?= e((string) ($previewSummary['total'] ?? 0)) ?></div></div></div>
                <div class="col-6 col-md-2"><div class="border rounded p-2 text-center"><div class="small text-muted">Ready (Period Open)</div><div class="fw-semibold text-success"><?= e((string) ($previewSummary['ready'] ?? 0)) ?></div></div></div>
                <div class="col-6 col-md-2"><div class="border rounded p-2 text-center"><div class="small text-muted">Period not open</div><div class="fw-semibold text-warning"><?= e((string) ($previewSummary['period_not_open'] ?? 0)) ?></div></div></div>
                <div class="col-6 col-md-2"><div class="border rounded p-2 text-center"><div class="small text-muted">Already assessed</div><div class="fw-semibold"><?= e((string) ($previewSummary['already_assessed'] ?? 0)) ?></div></div></div>
                <div class="col-6 col-md-2"><div class="border rounded p-2 text-center"><div class="small text-muted">No fee / inactive fee</div><div class="fw-semibold text-danger"><?= e((string) ((int)($previewSummary['no_fee_schedule'] ?? 0) + (int)($previewSummary['inactive_fee'] ?? 0))) ?></div></div></div>
                <div class="col-6 col-md-2"><div class="border rounded p-2 text-center"><div class="small text-muted">Inactive / invalid</div><div class="fw-semibold"><?= e((string) ((int)($previewSummary['inactive_student'] ?? 0) + (int)($previewSummary['invalid'] ?? 0))) ?></div></div></div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead><tr><th>Student</th><th>Program</th><th>Year/Section</th><th>Fee Schedule</th><th>Scope</th><th>Amount</th><th>Result</th></tr></thead>
                    <tbody>
                    <?php if ($previewRows === []): ?>
                        <?php adminEmptyRow(7, 'No students matched the selected filters.'); ?>
                    <?php else: ?>
                        <?php foreach ($previewRows as $row): ?>
                            <tr>
                                <td>
                                    <div class="fw-semibold"><?= e($row['full_name']) ?></div>
                                    <div class="small text-muted"><?= e($row['student_number']) ?> / <?= e($row['username']) ?></div>
                                </td>
                                <td><?= e($row['program_code']) ?></td>
                                <td>Y<?= e((string) $row['year_level']) ?><?= $row['section'] !== '' ? ' / ' . e($row['section']) : '' ?></td>
                                <td class="small"><?= e((string) ($row['fee_name'] ?? '-')) ?></td>
                                <td class="small"><?= e((string) ($row['fee_scope'] ?? 'No matching schedule')) ?></td>
                                <td><?= $row['amount'] !== null ? 'PHP ' . e(formatMoney((string) $row['amount'])) : '-' ?></td>
                                <td>
                                    <?php if ($row['status'] === 'ready'): ?>
                                        <span class="badge text-bg-success">Ready</span>
                                    <?php elseif ($row['status'] === 'already_assessed'): ?>
                                        <span class="badge text-bg-secondary">Already assessed</span>
                                    <?php else: ?>
                                        <span class="badge text-bg-danger">Skipped</span>
                                    <?php endif; ?>
                                    <div class="small text-muted"><?= e($row['reason']) ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="card shadow-sm">
    <div class="card-header bg-white d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
        <div>
            <h2 class="h5 mb-0">Generated Assessments</h2>
            <p class="small text-muted mb-0">Showing up to 200 matching records.</p>
        </div>
    </div>
    <div class="card-body border-bottom">
        <form class="row g-2 align-items-end" method="get" action="<?= e(adminUrl('assessments.php')) ?>">
            <input type="hidden" name="preview" value="1">
            <div class="col-md-3">
                <label class="form-label" for="filter_period">Examination Period</label>
                <select class="form-select" id="filter_period" name="period_id">
                    <option value="">All periods</option>
                    <?php foreach ($periods as $period): ?>
                        <option value="<?= e((string) $period['id']) ?>" <?= $selectedPeriodId === (int) $period['id'] ? 'selected' : '' ?>><?= e(examPeriodLabel($period)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="filter_program">Program</label>
                <select class="form-select" id="filter_program" name="program_id">
                    <option value="">All</option>
                    <?php foreach ($programs as $program): ?>
                        <option value="<?= e((string) $program['id']) ?>" <?= $programFilter === (int) $program['id'] ? 'selected' : '' ?>><?= e((string) $program['code']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-1">
                <label class="form-label" for="filter_year">Year</label>
                <select class="form-select" id="filter_year" name="year_level">
                    <option value="">All</option>
                    <?php foreach (yearLevelOptions() as $year): ?>
                        <option value="<?= e((string) $year) ?>" <?= $yearFilter === $year ? 'selected' : '' ?>><?= e((string) $year) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="filter_section">Section</label>
                <input class="form-control" id="filter_section" name="section" value="<?= e($sectionFilter) ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="filter_status">Status</label>
                <select class="form-select" id="filter_status" name="status">
                    <option value="">All</option>
                    <?php foreach (['unpaid', 'partial', 'paid', 'cancelled'] as $status): ?>
                        <option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="q">Search</label>
                <input class="form-control" id="q" name="q" type="search" value="<?= e($search) ?>" placeholder="Name or student no.">
            </div>
            <div class="col-12 d-flex gap-2">
                <button class="btn btn-primary" type="submit">Apply Filters</button>
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('assessments.php')) ?>">Clear</a>
            </div>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Student</th>
                    <th>Program</th>
                    <th>Year/Section</th>
                    <th>Period</th>
                    <th>Fee / Scope</th>
                    <th>Amount Due</th>
                    <th>Status</th>
                    <th>Created</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($assessments === []): ?>
                    <?php adminEmptyRow(9, 'No assessments found for the selected filters.'); ?>
                <?php else: ?>
                    <?php foreach ($assessments as $assessment): ?>
                        <tr>
                            <td><?= e((string) $assessment['id']) ?></td>
                            <td>
                                <div class="fw-semibold"><?= e((string) $assessment['full_name']) ?></div>
                                <div class="small text-muted"><?= e((string) $assessment['student_number']) ?></div>
                            </td>
                            <td><?= e((string) $assessment['program_code']) ?></td>
                            <td>Y<?= e((string) $assessment['year_level']) ?><?= $assessment['section'] ? ' / ' . e((string) $assessment['section']) : '' ?></td>
                            <td class="small"><?= e((string) $assessment['period_name']) ?><div class="text-muted"><?= e((string) $assessment['school_year']) ?> / <?= e(semesterLabel((string) $assessment['semester'])) ?></div></td>
                            <td class="small">
                                <div><?= e((string) $assessment['fee_name']) ?></div>
                                <div class="text-muted"><?= e(feeScheduleScopeLabel(['year_level' => $assessment['fee_year_level'], 'section' => $assessment['fee_section']])) ?></div>
                            </td>
                            <td>PHP <?= e(formatMoney((string) $assessment['amount_due'])) ?></td>
                            <td><span class="badge <?= e(assessmentStatusBadgeClass((string) $assessment['status'])) ?>"><?= e(ucfirst((string) $assessment['status'])) ?></span></td>
                            <td class="small text-muted"><?= e(adminDateTime((string) $assessment['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php
adminLayoutEnd();
