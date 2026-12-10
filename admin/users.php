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
    $redirectTo = adminInput($_POST, 'redirect_to') ?: 'users.php';

    if (!str_starts_with($redirectTo, 'users.php')) {
        $redirectTo = 'users.php';
    }

    if ($action === 'toggle_status') {
        requireAdminCsrf($redirectTo);

        $targetId = (int) ($_POST['user_id'] ?? 0);
        $newStatus = adminInput($_POST, 'new_status');

        $result = changeAccountStatus($pdo, $actorId, $targetId, $newStatus);
        setAdminFlash($result['ok'] ? 'success' : 'danger', $result['message']);
        redirectAdmin($redirectTo);
    }

    setAdminFlash('danger', 'Unknown user action.');
    redirectAdmin('users.php');
}

$search = adminInput($_GET, 'q');
$roleFilter = adminInput($_GET, 'role');
$statusFilter = adminInput($_GET, 'status');

$where = [];
$params = [];

if ($search !== '') {
    $where[] = '(u.full_name LIKE :search OR u.username LIKE :search OR u.email LIKE :search)';
    $params['search'] = '%' . $search . '%';
}

if ($roleFilter !== '' && in_array($roleFilter, roleValues(), true)) {
    $where[] = 'u.role = :role';
    $params['role'] = $roleFilter;
}

if ($statusFilter !== '' && in_array($statusFilter, statusValues(), true)) {
    $where[] = 'u.status = :status';
    $params['status'] = $statusFilter;
}

$sortAllowed = [
    'name' => 'u.full_name',
    'username' => 'u.username',
    'email' => 'u.email',
    'role' => 'u.role',
    'status' => "CASE u.status WHEN 'active' THEN 1 WHEN 'inactive' THEN 2 WHEN 'suspended' THEN 3 ELSE 99 END",
    'last_login' => 'u.last_login_at',
    'created' => 'u.created_at',
];
$sortState = adminSortState($sortAllowed, 'created', 'desc');
$sort = $sortState['sort'];
$dir = $sortState['dir'];

$sql = 'SELECT u.id, u.full_name, u.username, u.email, u.role, u.status, u.last_login_at, u.created_at
        FROM users u';

if ($where !== []) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}

$sql .= ' ORDER BY ' . adminOrderBySql($sortAllowed, $sort, $dir, 'u.id DESC') . ' LIMIT 200';

$statement = $pdo->prepare($sql);
$statement->execute($params);
$users = $statement->fetchAll();

$pageTitle = 'User Accounts';
$activeAdminNav = 'users';
$queryString = http_build_query([
    'q'      => $search,
    'role'   => $roleFilter,
    'status' => $statusFilter,
    'sort'   => $sort,
    'dir'    => $dir,
]);
$listUrl = 'users.php' . ($queryString !== '' ? '?' . $queryString : '');
$sortParams = ['q' => $search, 'role' => $roleFilter, 'status' => $statusFilter];

adminLayoutStart($pageTitle, $activeAdminNav, 'View, search, create, edit, and activate or deactivate user accounts.');
?>
<div class="card shadow-sm mb-4">
    <div class="card-body">
        <form class="row g-3 align-items-end" method="get" action="<?= e(adminUrl('users.php')) ?>">
            <div class="col-md-5">
                <label class="form-label" for="q">Search</label>
                <input class="form-control" id="q" name="q" type="search" value="<?= e($search) ?>" placeholder="Name, username, or email">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="role">Role</label>
                <select class="form-select" id="role" name="role">
                    <option value="">All roles</option>
                    <?php foreach (roleValues() as $role): ?>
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
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('users.php')) ?>">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-white d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
        <div>
            <h2 class="h5 mb-0">Accounts</h2>
            <p class="small text-muted mb-0">Showing up to 200 matching accounts. Password hashes are never displayed.</p>
        </div>
        <a class="btn btn-success btn-sm" href="<?= e(adminUrl('user-form.php')) ?>">Create User</a>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col"><?= adminSortTh('Name', 'name', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Username', 'username', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Email', 'email', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Role', 'role', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Status', 'status', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Last Login', 'last_login', $sort, $dir, $sortParams) ?></th>
                    <th scope="col" class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($users === []): ?>
                    <?php adminEmptyRow(7, 'No user accounts matched your filters.'); ?>
                <?php else: ?>
                    <?php foreach ($users as $user): ?>
                        <?php
                        $isSelf = (int) $user['id'] === $actorId;
                        $isActive = (string) $user['status'] === 'active';
                        $nextStatus = $isActive ? 'inactive' : 'active';
                        $actionLabel = $isActive ? 'Deactivate' : 'Activate';
                        $buttonClass = $isActive ? 'btn-outline-danger' : 'btn-outline-success';
                        ?>
                        <tr>
                            <td>
                                <div class="fw-semibold"><?= e((string) $user['full_name']) ?></div>
                                <?php if ($isSelf): ?>
                                    <span class="badge text-bg-secondary">Your account</span>
                                <?php endif; ?>
                            </td>
                            <td><code><?= e((string) $user['username']) ?></code></td>
                            <td><?= e((string) $user['email']) ?></td>
                            <td><span class="badge <?= e(roleBadgeClass((string) $user['role'])) ?>"><?= e(roleLabel((string) $user['role'])) ?></span></td>
                            <td><span class="badge <?= e(statusBadgeClass((string) $user['status'])) ?>"><?= e(ucfirst((string) $user['status'])) ?></span></td>
                            <td class="small text-muted"><?= e(adminDateTime($user['last_login_at'] !== null ? (string) $user['last_login_at'] : null)) ?></td>
                            <td class="text-end">
                                <div class="d-inline-flex flex-wrap gap-2 justify-content-end">
                                    <a class="btn btn-sm btn-outline-primary" href="<?= e(adminUrl('user-form.php?id=' . urlencode((string) $user['id']))) ?>">Edit</a>
                                    <form method="post" action="<?= e(adminUrl('users.php')) ?>" class="m-0">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="user_id" value="<?= e((string) $user['id']) ?>">
                                        <input type="hidden" name="new_status" value="<?= e($nextStatus) ?>">
                                        <input type="hidden" name="redirect_to" value="<?= e($listUrl) ?>">
                                        <button
                                            class="btn btn-sm <?= e($buttonClass) ?>"
                                            type="submit"
                                            data-confirm="<?= e($actionLabel) ?> this account?" data-confirm-title="Confirm Account Status" data-confirm-ok="<?= e($actionLabel) ?>"
                                        ><?= e($actionLabel) ?></button>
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
