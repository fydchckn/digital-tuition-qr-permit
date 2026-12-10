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
    $redirectTo = adminInput($_POST, 'redirect_to') ?: 'students.php';

    if (!str_starts_with($redirectTo, 'students.php')) {
        $redirectTo = 'students.php';
    }

    if ($action === 'toggle_status') {
        requireAdminCsrf($redirectTo);

        $targetId = (int) ($_POST['user_id'] ?? 0);
        $newStatus = adminInput($_POST, 'new_status');

        $result = changeAccountStatus(
            $pdo,
            $actorId,
            $targetId,
            $newStatus,
            ['student'],
            'student_status_changed'
        );

        setAdminFlash($result['ok'] ? 'success' : 'danger', $result['message']);
        redirectAdmin($redirectTo);
    }

    setAdminFlash('danger', 'Unknown student action.');
    redirectAdmin('students.php');
}

$search = adminInput($_GET, 'q');
$programFilter = (int) ($_GET['program_id'] ?? 0);
$statusFilter = adminInput($_GET, 'status');

$where = ["u.role = 'student'"];
$params = [];

if ($search !== '') {
    $where[] = '(u.full_name LIKE :search OR u.username LIKE :search OR u.email LIKE :search OR sp.student_number LIKE :search)';
    $params['search'] = '%' . $search . '%';
}

if ($programFilter > 0) {
    $where[] = 'sp.program_id = :program_id';
    $params['program_id'] = $programFilter;
}

if ($statusFilter !== '' && in_array($statusFilter, statusValues(), true)) {
    $where[] = 'u.status = :status';
    $params['status'] = $statusFilter;
}

$sortAllowed = [
    'name' => 'u.full_name',
    'student_number' => 'sp.student_number',
    'program' => 'p.code',
    'year_level' => 'sp.year_level',
    'section' => 'sp.section',
    'status' => "CASE u.status WHEN 'active' THEN 1 WHEN 'inactive' THEN 2 WHEN 'suspended' THEN 3 ELSE 99 END",
    'created' => 'u.created_at',
];
$sortState = adminSortState($sortAllowed, 'name', 'asc');
$sort = $sortState['sort'];
$dir = $sortState['dir'];

$sql = 'SELECT u.id, u.full_name, u.username, u.email, u.status,
               sp.id AS profile_id, sp.student_number, sp.year_level, sp.section,
               p.code AS program_code, p.name AS program_name
        FROM users u
        LEFT JOIN student_profiles sp ON sp.user_id = u.id
        LEFT JOIN programs p ON p.id = sp.program_id
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY ' . adminOrderBySql($sortAllowed, $sort, $dir, 'u.id ASC') . '
        LIMIT 200';

$statement = $pdo->prepare($sql);
$statement->execute($params);
$students = $statement->fetchAll();

$programs = programOptions($pdo);
$pageTitle = 'Student Records';
$activeAdminNav = 'students';
$queryString = http_build_query([
    'q'          => $search,
    'program_id' => $programFilter > 0 ? $programFilter : '',
    'status'     => $statusFilter,
    'sort'       => $sort,
    'dir'        => $dir,
]);
$listUrl = 'students.php' . ($queryString !== '' ? '?' . $queryString : '');
$sortParams = ['q' => $search, 'program_id' => $programFilter > 0 ? $programFilter : '', 'status' => $statusFilter];

adminLayoutStart($pageTitle, $activeAdminNav, 'Search student accounts and maintain their academic profile details.');
?>
<div class="card shadow-sm mb-4">
    <div class="card-body">
        <form class="row g-3 align-items-end" method="get" action="<?= e(adminUrl('students.php')) ?>">
            <div class="col-md-4">
                <label class="form-label" for="q">Search</label>
                <input class="form-control" id="q" name="q" type="search" value="<?= e($search) ?>" placeholder="Student number, name, username, or email">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="program_id">Program</label>
                <select class="form-select" id="program_id" name="program_id">
                    <option value="">All programs</option>
                    <?php foreach ($programs as $program): ?>
                        <option value="<?= e((string) $program['id']) ?>" <?= $programFilter === (int) $program['id'] ? 'selected' : '' ?>>
                            <?= e((string) $program['code']) ?> — <?= e((string) $program['name']) ?><?= (int) $program['is_active'] === 0 ? ' (inactive)' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="status">Status</label>
                <select class="form-select" id="status" name="status">
                    <option value="">All statuses</option>
                    <?php foreach (statusValues() as $status): ?>
                        <option value="<?= e($status) ?>" <?= $statusFilter === $status ? 'selected' : '' ?>><?= e(ucfirst($status)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2">
                <button class="btn btn-primary flex-fill" type="submit">Filter</button>
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('students.php')) ?>">Clear</a>

            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-white d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
        <div>
            <h2 class="h5 mb-0">Students</h2>
            <p class="small text-muted mb-0">Showing up to 200 matching student accounts. Profiles are never hard-deleted.</p>
        </div>
        <a class="btn btn-success btn-sm" href="<?= e(adminUrl('student-form.php')) ?>">Add Student</a>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col"><?= adminSortTh('Student', 'name', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Student No.', 'student_number', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Program', 'program', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Year / Section', 'year_level', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Account', 'status', $sort, $dir, $sortParams) ?></th>
                    <th scope="col" class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($students === []): ?>
                    <?php adminEmptyRow(6, 'No student accounts matched your filters.'); ?>
                <?php else: ?>
                    <?php foreach ($students as $student): ?>
                        <?php
                        $isActive = (string) $student['status'] === 'active';
                        $nextStatus = $isActive ? 'inactive' : 'active';
                        $actionLabel = $isActive ? 'Deactivate' : 'Activate';
                        $buttonClass = $isActive ? 'btn-outline-danger' : 'btn-outline-success';
                        ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= e((string) $student['full_name']) ?></div>
                                <div class="small text-muted"><?= e((string) $student['email']) ?></div>
                            </td>
                            <td>
                                <?php if ($student['student_number'] !== null): ?>
                                    <code><?= e((string) $student['student_number']) ?></code>
                                <?php else: ?>
                                    <span class="badge text-bg-warning">No profile</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($student['program_code'] !== null): ?>
                                    <?= e((string) $student['program_code']) ?>
                                    <div class="small text-muted"><?= e((string) $student['program_name']) ?></div>
                                <?php else: ?>
                                    <span class="text-muted">Not assigned</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= $student['year_level'] !== null ? 'Year ' . e((string) $student['year_level']) : '—' ?>
                                <div class="small text-muted"><?= e((string) ($student['section'] ?? '—')) ?></div>
                            </td>
                            <td>
                                <span class="badge <?= e(statusBadgeClass((string) $student['status'])) ?>"><?= e(ucfirst((string) $student['status'])) ?></span>
                                <div class="small text-muted"><code><?= e((string) $student['username']) ?></code></div>
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex flex-wrap gap-2 justify-content-end">
                                    <a class="btn btn-sm btn-outline-primary" href="<?= e(adminUrl('student-form.php?id=' . urlencode((string) $student['id']))) ?>">
                                        <?= $student['profile_id'] === null ? 'Add Profile' : 'Edit' ?>
                                    </a>
                                    <form method="post" action="<?= e(adminUrl('students.php')) ?>" class="m-0">
                                        <?= adminCsrfField() ?>
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="user_id" value="<?= e((string) $student['id']) ?>">
                                        <input type="hidden" name="new_status" value="<?= e($nextStatus) ?>">
                                        <input type="hidden" name="redirect_to" value="<?= e($listUrl) ?>">
                                        <button class="btn btn-sm <?= e($buttonClass) ?>" type="submit" data-confirm="<?= e($actionLabel) ?> this student account?" data-confirm-title="Confirm Student Status" data-confirm-ok="<?= e($actionLabel) ?>">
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
<?php
adminLayoutEnd();
