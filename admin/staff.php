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
    $redirectTo = adminInput($_POST, 'redirect_to') ?: 'staff.php';

    if (!str_starts_with($redirectTo, 'staff.php')) {
        $redirectTo = 'staff.php';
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
            staffRoleValues(),
            'staff_status_changed'
        );

        setAdminFlash($result['ok'] ? 'success' : 'danger', $result['message']);
        redirectAdmin($redirectTo);
    }

    setAdminFlash('danger', 'Unknown staff action.');
    redirectAdmin('staff.php');
}

$search = adminInput($_GET, 'q');
$roleFilter = adminInput($_GET, 'role');
$statusFilter = adminInput($_GET, 'status');

$where = ["u.role IN ('admin', 'teacher')"];
$params = [];

if ($search !== '') {
    $where[] = '(u.full_name LIKE :search OR u.username LIKE :search OR u.email LIKE :search OR sf.employee_number LIKE :search)';
    $params['search'] = '%' . $search . '%';
}

if ($roleFilter !== '' && in_array($roleFilter, staffRoleValues(), true)) {
    $where[] = 'u.role = :role';
    $params['role'] = $roleFilter;
}

if ($statusFilter !== '' && in_array($statusFilter, statusValues(), true)) {
    $where[] = 'u.status = :status';
    $params['status'] = $statusFilter;
}

$sortAllowed = [
    'name' => 'u.full_name',
    'employee_number' => 'sf.employee_number',
    'role' => 'u.role',
    'status' => "CASE u.status WHEN 'active' THEN 1 WHEN 'inactive' THEN 2 WHEN 'suspended' THEN 3 ELSE 99 END",
    'last_login' => 'u.last_login_at',
];
$sortState = adminSortState($sortAllowed, 'name', 'asc');
$sort = $sortState['sort'];
$dir = $sortState['dir'];

$sql = 'SELECT u.id, u.full_name, u.username, u.email, u.role, u.status, u.last_login_at,
               sf.id AS profile_id, sf.employee_number, sf.position, sf.department
        FROM users u
        LEFT JOIN staff_profiles sf ON sf.user_id = u.id
        WHERE ' . implode(' AND ', $where) . '
        ORDER BY ' . adminOrderBySql($sortAllowed, $sort, $dir, 'u.id ASC') . '
        LIMIT 200';

$statement = $pdo->prepare($sql);
$statement->execute($params);
$staff = $statement->fetchAll();

$pageTitle = 'Staff Records';
$activeAdminNav = 'staff';
$queryString = http_build_query([
    'q'      => $search,
    'role'   => $roleFilter,
    'status' => $statusFilter,
    'sort'   => $sort,
    'dir'    => $dir,
]);
$listUrl = 'staff.php' . ($queryString !== '' ? '?' . $queryString : '');
$sortParams = ['q' => $search, 'role' => $roleFilter, 'status' => $statusFilter];

adminLayoutStart($pageTitle, $activeAdminNav, 'Maintain teacher and administrator accounts and profiles.');
?>
<div class="card shadow-sm mb-4">
    <div class="card-body">
        <form class="row g-3 align-items-end" method="get" action="<?= e(adminUrl('staff.php')) ?>">
            <div class="col-md-5">
                <label class="form-label" for="q">Search</label>
                <input class="form-control" id="q" name="q" type="search" value="<?= e($search) ?>" placeholder="Employee number, name, username, or email">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="role">Role</label>
                <select class="form-select" id="role" name="role">
                    <option value="">All staff roles</option>
                    <?php foreach (staffRoleValues() as $role): ?>
                        <option value="<?= e($role) ?>" <?= $roleFilter === $role ? 'selected' : '' ?>><?= e(roleLabel($role)) ?></option>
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
            <div class="col-md-2 d-grid gap-2">
                <button class="btn btn-primary" type="submit">Filter</button>
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('staff.php')) ?>">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-white d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
        <div>
            <h2 class="h5 mb-0">Staff</h2>
            <p class="small text-muted mb-0">Staff profiles are linked one-to-one with user accounts. No separate login system.</p>
        </div>
        <a class="btn btn-success btn-sm" href="<?= e(adminUrl('staff-form.php')) ?>">Create Staff</a>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col"><?= adminSortTh('Name', 'name', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Employee No.', 'employee_number', $sort, $dir, $sortParams) ?></th>
                    <th scope="col">Position / Department</th>
                    <th scope="col"><?= adminSortTh('Role', 'role', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Status', 'status', $sort, $dir, $sortParams) ?></th>
                    <th scope="col" class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($staff === []): ?>
                    <?php adminEmptyRow(6, 'No staff accounts matched your filters.'); ?>
                <?php else: ?>
                    <?php foreach ($staff as $person): ?>
                        <?php
                        $isSelf = (int) $person['id'] === $actorId;
                        $isActive = (string) $person['status'] === 'active';
                        $nextStatus = $isActive ? 'inactive' : 'active';
                        $actionLabel = $isActive ? 'Deactivate' : 'Activate';
                        $buttonClass = $isActive ? 'btn-outline-danger' : 'btn-outline-success';
                        ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= e((string) $person['full_name']) ?></div>
                                <div class="small text-muted"><?= e((string) $person['email']) ?></div>
                                <?php if ($isSelf): ?>
                                    <span class="badge text-bg-secondary">Your account</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($person['employee_number'] !== null): ?>
                                    <code><?= e((string) $person['employee_number']) ?></code>
                                <?php else: ?>
                                    <span class="badge text-bg-warning">No profile</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?= e((string) ($person['position'] ?? '-')) ?>
                                <div class="small text-muted"><?= e((string) ($person['department'] ?? '-')) ?></div>
                            </td>
                            <td><span class="badge <?= e(roleBadgeClass((string) $person['role'])) ?>"><?= e(roleLabel((string) $person['role'])) ?></span></td>
                            <td><span class="badge <?= e(statusBadgeClass((string) $person['status'])) ?>"><?= e(ucfirst((string) $person['status'])) ?></span></td>
                            <td class="text-end">
                                <div class="d-inline-flex flex-wrap gap-2 justify-content-end">
                                    <a class="btn btn-sm btn-outline-primary" href="<?= e(adminUrl('staff-form.php?id=' . urlencode((string) $person['id']))) ?>">
                                        <?= $person['profile_id'] === null ? 'Add Profile' : 'Edit' ?>
                                    </a>
                                    <form method="post" action="<?= e(adminUrl('staff.php')) ?>" class="m-0">
                                        <?= adminCsrfField() ?>
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="user_id" value="<?= e((string) $person['id']) ?>">
                                        <input type="hidden" name="new_status" value="<?= e($nextStatus) ?>">
                                        <input type="hidden" name="redirect_to" value="<?= e($listUrl) ?>">
                                        <button class="btn btn-sm <?= e($buttonClass) ?>" type="submit" data-confirm="<?= e($actionLabel) ?> this staff account?" data-confirm-title="Confirm Staff Status" data-confirm-ok="<?= e($actionLabel) ?>">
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
