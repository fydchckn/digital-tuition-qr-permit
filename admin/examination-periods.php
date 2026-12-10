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

    if ($action === 'set_status') {
        requireAdminCsrf('examination-periods.php');

        $periodId = (int) ($_POST['period_id'] ?? 0);
        $newStatus = adminInput($_POST, 'new_status');

        if ($periodId <= 0 || !in_array($newStatus, examPeriodStatusValues(), true)) {
            setAdminFlash('danger', 'Invalid examination period status update.');
            redirectAdmin('examination-periods.php');
        }

        try {
            $pdo->beginTransaction();

            $statement = $pdo->prepare('SELECT * FROM examination_periods WHERE id = :id LIMIT 1 FOR UPDATE');
            $statement->execute(['id' => $periodId]);
            $period = $statement->fetch();

            if ($period === false) {
                $pdo->rollBack();
                setAdminFlash('danger', 'Examination period not found.');
                redirectAdmin('examination-periods.php');
            }

            if ((string) $period['status'] !== $newStatus) {
                $update = $pdo->prepare('UPDATE examination_periods SET status = :status WHERE id = :id');
                $update->execute(['status' => $newStatus, 'id' => $periodId]);

                writeAuditLog(
                    $pdo,
                    $actorId,
                    'exam_period_status_changed',
                    'examination_period',
                    $periodId,
                    ['status' => (string) $period['status']],
                    ['status' => $newStatus]
                );
            }

            $pdo->commit();
            setAdminFlash('success', 'Examination period status updated.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Examination period status update failed: ' . $exception->getMessage());
            setAdminFlash('danger', 'The examination period status could not be updated.');
        }

        redirectAdmin('examination-periods.php');
    }

    setAdminFlash('danger', 'Unknown examination period action.');
    redirectAdmin('examination-periods.php');
}

$search = adminInput($_GET, 'q');
$statusFilter = adminInput($_GET, 'status');
$termFilter = adminInput($_GET, 'semester');

$where = [];
$params = [];

if ($search !== '') {
    $where[] = '(ep.name LIKE :search OR ep.school_year LIKE :search)';
    $params['search'] = '%' . $search . '%';
}

if ($statusFilter !== '' && in_array($statusFilter, examPeriodStatusValues(), true)) {
    $where[] = 'ep.status = :status';
    $params['status'] = $statusFilter;
}

if ($termFilter !== '' && in_array($termFilter, semesterValues(), true)) {
    $where[] = 'ep.semester = :semester';
    $params['semester'] = $termFilter;
}

$sortAllowed = [
    'name' => 'ep.name',
    'school_year' => 'ep.school_year',
    'exam_start' => 'ep.exam_start_date',
    'exam_end' => 'ep.exam_end_date',
    'status' => "CASE ep.status WHEN 'draft' THEN 1 WHEN 'open' THEN 2 WHEN 'closed' THEN 3 WHEN 'completed' THEN 4 ELSE 99 END",
    'assessments' => 'COUNT(a.id)',
];
$sortState = adminSortState($sortAllowed, 'exam_start', 'desc');
$sort = $sortState['sort'];
$dir = $sortState['dir'];

$sql = 'SELECT ep.id, ep.name, ep.school_year, ep.semester, ep.assessment_due_date, ep.payment_cutoff_date,
               ep.exam_start_date, ep.exam_end_date, ep.permit_validity_start_date, ep.permit_validity_end_date, ep.status,
               COUNT(a.id) AS assessment_count
        FROM examination_periods ep
        LEFT JOIN assessments a ON a.examination_period_id = ep.id';

if ($where !== []) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}

$sql .= ' GROUP BY ep.id, ep.name, ep.school_year, ep.semester, ep.assessment_due_date, ep.payment_cutoff_date,
                 ep.exam_start_date, ep.exam_end_date, ep.permit_validity_start_date, ep.permit_validity_end_date, ep.status
          ORDER BY ' . adminOrderBySql($sortAllowed, $sort, $dir, 'ep.id DESC') . '
          LIMIT 200';

$statement = $pdo->prepare($sql);
$statement->execute($params);
$periods = $statement->fetchAll();

$pageTitle = 'Examination Periods';
$activeAdminNav = 'periods';
$sortParams = ['q' => $search, 'semester' => $termFilter, 'status' => $statusFilter];

adminLayoutStart($pageTitle, $activeAdminNav, 'Manage examination periods. Periods with assessments or financial records are never deleted.');
?>
<div class="card shadow-sm mb-4">
    <div class="card-header bg-white d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
        <div>
            <h2 class="h5 mb-0">Examination Periods</h2>
            <p class="small text-muted mb-0">Create periods, control status, and review exam/payment/permit dates.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-success btn-sm" href="<?= e(adminUrl('examination-period-setup.php')) ?>">Semester / Exam Setup</a>
            <a class="btn btn-outline-primary btn-sm" href="<?= e(adminUrl('exam-sessions.php')) ?>">Exam Sessions</a>
            <a class="btn btn-outline-secondary btn-sm" href="<?= e(adminUrl('fee-schedules.php')) ?>">Fee Schedules</a>
            <a class="btn btn-outline-dark btn-sm" href="<?= e(adminUrl('examination-period-form.php')) ?>">Create Period Only</a>
        </div>
    </div>
    <div class="card-body border-bottom">
        <form class="row g-2 align-items-end" method="get" action="<?= e(adminUrl('examination-periods.php')) ?>">
            <div class="col-md-5">
                <label class="form-label" for="q">Search</label>
                <input class="form-control" id="q" name="q" type="search" value="<?= e($search) ?>" placeholder="Name or school year">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="semester">Term / Semester</label>
                <select class="form-select" id="semester" name="semester">
                    <option value="">All terms</option>
                    <?php foreach (semesterValues() as $semester): ?>
                        <option value="<?= e($semester) ?>" <?= $termFilter === $semester ? 'selected' : '' ?>><?= e(semesterLabel($semester)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="status">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All statuses</option>
                    <?php foreach (examPeriodStatusValues() as $status): ?>
                        <option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(examPeriodStatusLabel($status)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-grid gap-2">
                <button class="btn btn-primary" type="submit">Filter</button>
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('examination-periods.php')) ?>">Clear</a>
            </div>
        </form>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col"><?= adminSortTh('Period', 'name', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('School Year / Term', 'school_year', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Exam Dates', 'exam_start', $sort, $dir, $sortParams) ?></th>
                    <th scope="col">QR Scan Window</th>
                    <th scope="col"><?= adminSortTh('Assessments', 'assessments', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Status', 'status', $sort, $dir, $sortParams) ?></th>
                    <th scope="col" class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($periods === []): ?>
                    <?php adminEmptyRow(7, 'No examination periods found.'); ?>
                <?php else: ?>
                    <?php foreach ($periods as $period): ?>
                        <?php
                        $status = (string) $period['status'];
                        $nextStatus = $status === 'open' ? 'closed' : 'open';
                        $actionLabel = $status === 'open' ? 'Close' : 'Open';
                        $buttonClass = $status === 'open' ? 'btn-outline-warning' : 'btn-outline-success';
                        ?>
                        <tr>
                            <td><div class="fw-semibold"><?= e((string) $period['name']) ?></div></td>
                            <td>
                                <div><?= e((string) $period['school_year']) ?></div>
                                <div class="small text-muted"><?= e(semesterLabel((string) $period['semester'])) ?></div>
                            </td>
                            <td class="small"><?= e(adminDate((string) $period['exam_start_date'])) ?> to <?= e(adminDate((string) $period['exam_end_date'])) ?></td>
                            <td class="small">
                                <?php if ($period['permit_validity_start_date'] !== null && $period['permit_validity_end_date'] !== null): ?>
                                    <?= e(adminDate((string) $period['permit_validity_start_date'])) ?> to <?= e(adminDate((string) $period['permit_validity_end_date'])) ?>
                                <?php else: ?>
                                    <span class="text-muted">Uses permit issue / expiry dates</span>
                                <?php endif; ?>
                            </td>
                            <td><?= e((string) $period['assessment_count']) ?></td>
                            <td><span class="badge <?= e(examPeriodStatusBadgeClass($status)) ?>"><?= e(examPeriodStatusLabel($status)) ?></span></td>
                            <td class="text-end">
                                <div class="d-inline-flex flex-wrap gap-2 justify-content-end">
                                    <a class="btn btn-sm btn-outline-primary" href="<?= e(adminUrl('examination-period-form.php?id=' . urlencode((string) $period['id']))) ?>">Edit</a>
                                    <a class="btn btn-sm btn-outline-dark" href="<?= e(adminUrl('exam-sessions.php?period_id=' . urlencode((string) $period['id']))) ?>">Sessions</a>
                                    <form method="post" action="<?= e(adminUrl('examination-periods.php')) ?>" class="m-0">
                                        <?= adminCsrfField() ?>
                                        <input type="hidden" name="action" value="set_status">
                                        <input type="hidden" name="period_id" value="<?= e((string) $period['id']) ?>">
                                        <input type="hidden" name="new_status" value="<?= e($nextStatus) ?>">
                                        <button class="btn btn-sm <?= e($buttonClass) ?>" type="submit" data-confirm="<?= e($actionLabel) ?> this examination period?" data-confirm-title="Confirm Period Status" data-confirm-ok="<?= e($actionLabel) ?>"><?= e($actionLabel) ?></button>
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
<?php
adminLayoutEnd();