<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';

$pdo = getDatabaseConnection();
$actor = currentUser();
$actorId = (int) ($actor['id'] ?? 0);

if (isAdminPost()) {
    $action = adminInput($_POST, 'action');

    if ($action === 'toggle_fee_schedule') {
        requireAdminCsrf('fee-schedules.php');

        $feeId = (int) ($_POST['fee_schedule_id'] ?? 0);
        $newActive = adminInput($_POST, 'new_active');

        if ($feeId <= 0 || !in_array($newActive, ['0', '1'], true)) {
            setAdminFlash('danger', 'Invalid fee schedule update.');
            redirectAdmin('fee-schedules.php');
        }

        try {
            $pdo->beginTransaction();

            $statement = $pdo->prepare('SELECT * FROM fee_schedules WHERE id = :id LIMIT 1 FOR UPDATE');
            $statement->execute(['id' => $feeId]);
            $fee = $statement->fetch();

            if ($fee === false) {
                $pdo->rollBack();
                setAdminFlash('danger', 'Fee schedule not found.');
                redirectAdmin('fee-schedules.php');
            }

            if ((string) $fee['is_active'] !== $newActive) {
                $update = $pdo->prepare('UPDATE fee_schedules SET is_active = :is_active WHERE id = :id');
                $update->execute(['is_active' => (int) $newActive, 'id' => $feeId]);

                writeAuditLog(
                    $pdo,
                    $actorId,
                    'fee_schedule_status_changed',
                    'fee_schedule',
                    $feeId,
                    ['is_active' => (int) $fee['is_active']],
                    ['is_active' => (int) $newActive]
                );
            }

            $pdo->commit();
            setAdminFlash('success', 'Fee schedule status updated.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Fee schedule status update failed: ' . $exception->getMessage());
            setAdminFlash('danger', 'The fee schedule status could not be updated.');
        }

        redirectAdmin('fee-schedules.php');
    }

    setAdminFlash('danger', 'Unknown fee schedule action.');
    redirectAdmin('fee-schedules.php');
}

$search = adminInput($_GET, 'q');
$periodFilter = (int) ($_GET['period_id'] ?? 0);
$programFilter = (int) ($_GET['program_id'] ?? 0);
$activeFilter = adminInput($_GET, 'active');

$where = [];
$params = [];

if ($search !== '') {
    $where[] = '(fs.name LIKE :search OR p.code LIKE :search OR p.name LIKE :search OR ep.name LIKE :search OR fs.section LIKE :search)';
    $params['search'] = '%' . $search . '%';
}

if ($periodFilter > 0) {
    $where[] = 'fs.examination_period_id = :period_id';
    $params['period_id'] = $periodFilter;
}

if ($programFilter > 0) {
    $where[] = 'fs.program_id = :program_id';
    $params['program_id'] = $programFilter;
}

if ($activeFilter !== '' && in_array($activeFilter, ['0', '1'], true)) {
    $where[] = 'fs.is_active = :is_active';
    $params['is_active'] = (int) $activeFilter;
}

$sql = 'SELECT fs.id, fs.name, fs.amount, fs.is_active, fs.year_level, fs.section, fs.created_at,
               ep.id AS examination_period_id, ep.name AS period_name, ep.school_year, ep.semester, ep.status AS period_status,
               p.id AS program_id, p.code AS program_code, p.name AS program_name,
               COUNT(a.id) AS assessment_count
        FROM fee_schedules fs
        INNER JOIN examination_periods ep ON ep.id = fs.examination_period_id
        INNER JOIN programs p ON p.id = fs.program_id
        LEFT JOIN assessments a ON a.fee_schedule_id = fs.id';

if ($where !== []) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}

$sql .= ' GROUP BY fs.id, fs.name, fs.amount, fs.is_active, fs.year_level, fs.section, fs.created_at,
                   ep.id, ep.name, ep.school_year, ep.semester, ep.status,
                   p.id, p.code, p.name
          ORDER BY ep.exam_start_date DESC, p.code ASC, fs.year_level IS NULL DESC, fs.year_level ASC, fs.section IS NULL DESC, fs.section ASC
          LIMIT 200';

$statement = $pdo->prepare($sql);
$statement->execute($params);
$fees = $statement->fetchAll();

$periods = examinationPeriodOptions($pdo);
$programs = programOptions($pdo);

$pageTitle = 'Fee Schedules';
$activeAdminNav = 'fees';

adminLayoutStart($pageTitle, $activeAdminNav, 'Configure examination fees per program and examination period, with optional year-level/section scope.');
?>
<div class="card shadow-sm mb-4">
    <div class="card-header bg-white d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
        <div>
            <h2 class="h5 mb-0">Fee Schedules</h2>
            <p class="small text-muted mb-0">One schedule per period/program/year/section scope. Existing assessments keep their saved amount.</p>
        </div>
        <a class="btn btn-success btn-sm" href="<?= e(adminUrl('fee-schedule-form.php')) ?>">Create Fee Schedule</a>
    </div>
    <div class="card-body border-bottom">
        <form class="row g-2 align-items-end" method="get" action="<?= e(adminUrl('fee-schedules.php')) ?>">
            <div class="col-md-4">
                <label class="form-label" for="q">Search</label>
                <input class="form-control" id="q" name="q" type="search" value="<?= e($search) ?>" placeholder="Fee, program, period, section">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="period_id">Examination Period</label>
                <select class="form-select" id="period_id" name="period_id">
                    <option value="">All periods</option>
                    <?php foreach ($periods as $period): ?>
                        <option value="<?= e((string) $period['id']) ?>" <?= $periodFilter === (int) $period['id'] ? 'selected' : '' ?>><?= e(examPeriodLabel($period)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label" for="program_id">Program</label>
                <select class="form-select" id="program_id" name="program_id">
                    <option value="">All programs</option>
                    <?php foreach ($programs as $program): ?>
                        <option value="<?= e((string) $program['id']) ?>" <?= $programFilter === (int) $program['id'] ? 'selected' : '' ?>><?= e((string) $program['code']) ?> — <?= e((string) $program['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="active">Status</label>
                <select class="form-select" id="active" name="active">
                    <option value="">All</option>
                    <option value="1" <?= $activeFilter === '1' ? 'selected' : '' ?>>Active</option>
                    <option value="0" <?= $activeFilter === '0' ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>
            <div class="col-12 d-flex gap-2">
                <button class="btn btn-primary" type="submit">Filter</button>
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('fee-schedules.php')) ?>">Clear</a>
            </div>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">Examination Period</th>
                    <th scope="col">Program</th>
                    <th scope="col">Scope</th>
                    <th scope="col">Fee Name</th>
                    <th scope="col">Amount</th>
                    <th scope="col">Assessments</th>
                    <th scope="col">Status</th>
                    <th scope="col" class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($fees === []): ?>
                    <?php adminEmptyRow(8, 'No fee schedules found.'); ?>
                <?php else: ?>
                    <?php foreach ($fees as $fee): ?>
                        <?php
                        $isActive = (int) $fee['is_active'] === 1;
                        $nextActive = $isActive ? '0' : '1';
                        $actionLabel = $isActive ? 'Deactivate' : 'Activate';
                        $buttonClass = $isActive ? 'btn-outline-danger' : 'btn-outline-success';
                        $scope = ($fee['year_level'] !== null ? 'Year ' . (string) $fee['year_level'] : 'All years')
                            . ' / ' . (($fee['section'] !== null && (string) $fee['section'] !== '') ? (string) $fee['section'] : 'All sections');
                        ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= e((string) $fee['period_name']) ?></div>
                                <div class="small text-muted"><?= e((string) $fee['school_year']) ?> / <?= e(semesterLabel((string) $fee['semester'])) ?></div>
                            </td>
                            <td>
                                <div><code><?= e((string) $fee['program_code']) ?></code></div>
                                <div class="small text-muted"><?= e((string) $fee['program_name']) ?></div>
                            </td>
                            <td class="small"><?= e($scope) ?></td>
                            <td><?= e((string) $fee['name']) ?></td>
                            <td>PHP <?= e(formatMoney((string) $fee['amount'])) ?></td>
                            <td><?= e((string) $fee['assessment_count']) ?></td>
                            <td><span class="badge <?= $isActive ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $isActive ? 'Active' : 'Inactive' ?></span></td>
                            <td class="text-end">
                                <div class="d-inline-flex flex-wrap gap-2 justify-content-end">
                                    <a class="btn btn-sm btn-outline-primary" href="<?= e(adminUrl('fee-schedule-form.php?id=' . urlencode((string) $fee['id']))) ?>">Edit</a>
                                    <form method="post" action="<?= e(adminUrl('fee-schedules.php')) ?>" class="m-0">
                                        <?= adminCsrfField() ?>
                                        <input type="hidden" name="action" value="toggle_fee_schedule">
                                        <input type="hidden" name="fee_schedule_id" value="<?= e((string) $fee['id']) ?>">
                                        <input type="hidden" name="new_active" value="<?= e($nextActive) ?>">
                                        <button class="btn btn-sm <?= e($buttonClass) ?>" type="submit" data-confirm="<?= e($actionLabel) ?> this fee schedule?" data-confirm-title="Confirm Fee Schedule Status" data-confirm-ok="<?= e($actionLabel) ?>"><?= e($actionLabel) ?></button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="alert alert-light border small mb-0">
    <strong>Scope rule:</strong> Leave year level/section blank for a general program fee. A specific year/section schedule takes priority during assessment generation.
</div>
<?php
adminLayoutEnd();