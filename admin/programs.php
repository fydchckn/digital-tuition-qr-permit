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

    if ($action === 'toggle_program') {
        requireAdminCsrf('programs.php');

        $programId = (int) ($_POST['program_id'] ?? 0);
        $newActive = adminInput($_POST, 'new_active');

        if ($programId <= 0 || !in_array($newActive, ['0', '1'], true)) {
            setAdminFlash('danger', 'Invalid program update.');
            redirectAdmin('programs.php');
        }

        $pdo->beginTransaction();

        try {
            $statement = $pdo->prepare('SELECT id, code, name, is_active FROM programs WHERE id = :id LIMIT 1 FOR UPDATE');
            $statement->execute(['id' => $programId]);
            $program = $statement->fetch();

            if ($program === false) {
                $pdo->rollBack();
                setAdminFlash('danger', 'Program not found.');
                redirectAdmin('programs.php');
            }

            if ((string) $program['is_active'] !== $newActive) {
                $update = $pdo->prepare('UPDATE programs SET is_active = :is_active WHERE id = :id');
                $update->execute([
                    'is_active' => (int) $newActive,
                    'id'        => $programId,
                ]);

                writeAuditLog(
                    $pdo,
                    $actorId,
                    'program_status_changed',
                    'program',
                    $programId,
                    ['is_active' => (int) $program['is_active']],
                    ['is_active' => (int) $newActive]
                );
            }

            $pdo->commit();
            setAdminFlash('success', 'Program status updated. Existing student records were not changed.');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('Program status update failed: ' . $exception->getMessage());
            setAdminFlash('danger', 'The program status could not be updated.');
        }

        redirectAdmin('programs.php');
    }

    setAdminFlash('danger', 'Unknown academic action.');
    redirectAdmin('programs.php');
}

$sortAllowed = [
    'code' => 'p.code',
    'name' => 'p.name',
    'status' => "CASE WHEN p.is_active = 1 THEN 1 ELSE 2 END",
    'students' => 'COUNT(sp.id)',
    'created' => 'p.created_at',
];
$sortState = adminSortState($sortAllowed, 'code', 'asc');
$sort = $sortState['sort'];
$dir = $sortState['dir'];
$orderBy = adminOrderBySql($sortAllowed, $sort, $dir, 'p.id ASC');
$programs = $pdo->query(
    'SELECT p.id, p.code, p.name, p.description, p.is_active, p.created_at,
            COUNT(sp.id) AS student_count
     FROM programs p
     LEFT JOIN student_profiles sp ON sp.program_id = p.id
     GROUP BY p.id, p.code, p.name, p.description, p.is_active, p.created_at
     ORDER BY ' . $orderBy
)->fetchAll();
$sortParams = [];

$selectedProgramId = (int) ($_GET['program_id'] ?? 0);

if ($selectedProgramId <= 0 && $programs !== []) {
    $selectedProgramId = (int) $programs[0]['id'];
}

$yearSectionRows = [];
$selectedProgram = null;

if ($selectedProgramId > 0) {
    $statement = $pdo->prepare('SELECT id, code, name, is_active FROM programs WHERE id = :id LIMIT 1');
    $statement->execute(['id' => $selectedProgramId]);
    $selectedProgram = $statement->fetch();

    if ($selectedProgram !== false) {
        $statement = $pdo->prepare(
            "SELECT year_level,
                    COALESCE(NULLIF(TRIM(section), ''), '(no section)') AS section_name,
                    COUNT(*) AS student_count
             FROM student_profiles
             WHERE program_id = :program_id
             GROUP BY year_level, section_name
             ORDER BY year_level, section_name"
        );
        $statement->execute(['program_id' => $selectedProgramId]);
        $yearSectionRows = $statement->fetchAll();
    } else {
        $selectedProgram = null;
    }
}

$sections = sectionSuggestions($pdo);
$pageTitle = 'Programs, Year Levels & Sections';
$activeAdminNav = 'programs';

adminLayoutStart($pageTitle, $activeAdminNav, 'Programs are stored in their own table. Year level and section follow the existing student profile design.');
?>
<div class="row g-3 mb-4">
    <div class="col-lg-4">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <p class="text-muted small mb-1">Sections currently in use</p>
                <div class="d-flex flex-wrap gap-1">
                    <?php if ($sections === []): ?>
                        <span class="text-muted small">No sections recorded yet.</span>
                    <?php else: ?>
                        <?php foreach ($sections as $section): ?>
                            <span class="badge text-bg-light border"><?= e($section) ?></span>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-header bg-white d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
        <div>
            <h2 class="h5 mb-0">Programs</h2>
            <p class="small text-muted mb-0">Programs with assigned students cannot be hard-deleted. Deactivate instead.</p>
        </div>
        <a class="btn btn-success btn-sm" href="<?= e(adminUrl('program-form.php')) ?>">Add Program</a>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col"><?= adminSortTh('Code', 'code', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Program', 'name', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Students', 'students', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Status', 'status', $sort, $dir, $sortParams) ?></th>
                    <th scope="col" class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($programs === []): ?>
                    <?php adminEmptyRow(5, 'No programs have been created yet.'); ?>
                <?php else: ?>
                    <?php foreach ($programs as $program): ?>
                        <?php
                        $isActive = (int) $program['is_active'] === 1;
                        $nextActive = $isActive ? '0' : '1';
                        $actionLabel = $isActive ? 'Deactivate' : 'Activate';
                        $buttonClass = $isActive ? 'btn-outline-danger' : 'btn-outline-success';
                        ?>
                        <tr>
                            <td><code><?= e((string) $program['code']) ?></code></td>
                            <td>
                                <div class="fw-semibold"><?= e((string) $program['name']) ?></div>
                                <div class="small text-muted"><?= e((string) ($program['description'] ?? '')) ?></div>
                            </td>
                            <td><?= e((string) $program['student_count']) ?></td>
                            <td>
                                <span class="badge <?= $isActive ? 'text-bg-success' : 'text-bg-secondary' ?>">
                                    <?= $isActive ? 'Active' : 'Inactive' ?>
                                </span>
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex flex-wrap gap-2 justify-content-end">
                                    <a class="btn btn-sm btn-outline-primary" href="<?= e(adminUrl('program-form.php?id=' . urlencode((string) $program['id']))) ?>">Edit</a>
                                    <a class="btn btn-sm btn-outline-secondary" href="<?= e(adminUrl('programs.php?program_id=' . urlencode((string) $program['id']) . '#program-breakdown')) ?>">Breakdown</a>
                                    <form method="post" action="<?= e(adminUrl('programs.php')) ?>" class="m-0">
                                        <?= adminCsrfField() ?>
                                        <input type="hidden" name="action" value="toggle_program">
                                        <input type="hidden" name="program_id" value="<?= e((string) $program['id']) ?>">
                                        <input type="hidden" name="new_active" value="<?= e($nextActive) ?>">
                                        <button class="btn btn-sm <?= e($buttonClass) ?>" type="submit" data-confirm="<?= e($actionLabel) ?> this program? Existing students keep their records." data-confirm-title="Confirm Program Status" data-confirm-ok="<?= e($actionLabel) ?>">
                                            <?= e($actionLabel) ?>
                                        </button>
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

<div class="card shadow-sm" id="program-breakdown">
    <div class="card-header bg-white d-flex justify-content-between align-items-center gap-2">
        <h2 class="h5 mb-0">Year Level & Section Breakdown</h2>
        <?php if ($selectedProgram !== null): ?>
            <span class="badge text-bg-light border"><?= e((string) $selectedProgram['code']) ?></span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <?php if ($programs === []): ?>
            <p class="text-muted mb-0">Add a program and student profiles to see the breakdown.</p>
        <?php else: ?>
            <form class="row g-2 align-items-end mb-3" method="get" action="<?= e(adminUrl('programs.php')) ?>">
                <div class="col-md-6">
                    <label class="form-label" for="program_id">Program</label>
                    <select class="form-select" id="program_id" name="program_id" onchange="this.form.submit()">
                        <?php foreach ($programs as $program): ?>
                            <option value="<?= e((string) $program['id']) ?>" <?= $selectedProgramId === (int) $program['id'] ? 'selected' : '' ?>>
                                <?= e((string) $program['code']) ?> - <?= e((string) $program['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <noscript><button class="btn btn-primary" type="submit">Load</button></noscript>
                    <?php if ($selectedProgram !== null): ?>
                        <span class="badge <?= (int) $selectedProgram['is_active'] === 1 ? 'text-bg-success' : 'text-bg-secondary' ?>">
                            <?= (int) $selectedProgram['is_active'] === 1 ? 'Active program' : 'Inactive program' ?>
                        </span>
                    <?php endif; ?>
                </div>
            </form>

            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Year Level</th>
                            <th scope="col">Section</th>
                            <th scope="col">Students</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($yearSectionRows === []): ?>
                            <?php adminEmptyRow(3, 'No students are assigned to this program yet.'); ?>
                        <?php else: ?>
                            <?php foreach ($yearSectionRows as $row): ?>
                                <tr>
                                    <td>Year <?= e((string) $row['year_level']) ?></td>
                                    <td><?= e((string) $row['section_name']) ?></td>
                                    <td><?= e((string) $row['student_count']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php
adminLayoutEnd();
