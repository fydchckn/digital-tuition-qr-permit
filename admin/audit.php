<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';

$pdo = getDatabaseConnection();

$search = adminInput($_GET, 'q');
$actionFilter = adminInput($_GET, 'action');
$entityFilter = adminInput($_GET, 'entity_type');

$where = [];
$params = [];

if ($search !== '') {
    $where[] = '(al.action LIKE :search OR u.full_name LIKE :search OR u.username LIKE :search OR al.entity_type LIKE :search)';
    $params['search'] = '%' . $search . '%';
}

if ($actionFilter !== '') {
    $where[] = 'al.action = :action';
    $params['action'] = $actionFilter;
}

if ($entityFilter !== '') {
    $where[] = 'al.entity_type = :entity_type';
    $params['entity_type'] = $entityFilter;
}

$sql = 'SELECT al.id, al.action, al.entity_type, al.entity_id, al.old_values, al.new_values,
               al.ip_address, al.created_at, u.full_name AS actor_name, u.username AS actor_username
        FROM audit_logs al
        LEFT JOIN users u ON u.id = al.user_id';

if ($where !== []) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}

$sortAllowed = [
    'created' => 'al.created_at',
    'action' => 'al.action',
    'entity' => 'al.entity_type',
    'actor' => 'u.full_name',
];
$sortState = adminSortState($sortAllowed, 'created', 'desc');
$sort = $sortState['sort'];
$dir = $sortState['dir'];
$sql .= ' ORDER BY ' . adminOrderBySql($sortAllowed, $sort, $dir, 'al.id DESC') . ' LIMIT 200';

$statement = $pdo->prepare($sql);
$statement->execute($params);
$logs = $statement->fetchAll();
$sortParams = ['q' => $search, 'action' => $actionFilter, 'entity_type' => $entityFilter];

$actions = $pdo->query('SELECT DISTINCT action FROM audit_logs ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
$entities = $pdo->query('SELECT DISTINCT entity_type FROM audit_logs WHERE entity_type IS NOT NULL ORDER BY entity_type')->fetchAll(PDO::FETCH_COLUMN);

$pageTitle = 'Audit Log';
$activeAdminNav = 'audit';

adminLayoutStart($pageTitle, $activeAdminNav, 'Read-only administrator activity. Audit rows cannot be edited or deleted from this interface.');
?>
<div class="alert alert-info small">
    Audit records are append-only. The database also blocks updates and deletes on the audit log table.
</div>

<div class="card shadow-sm mb-4">
    <div class="card-body">
        <form class="row g-3 align-items-end" method="get" action="<?= e(adminUrl('audit.php')) ?>">
            <div class="col-md-5">
                <label class="form-label" for="q">Search</label>
                <input class="form-control" id="q" name="q" type="search" value="<?= e($search) ?>" placeholder="Action, actor, or entity">
            </div>
            <div class="col-md-3">
                <label class="form-label" for="action">Action</label>
                <select class="form-select" id="action" name="action">
                    <option value="">All actions</option>
                    <?php foreach ($actions as $action): ?>
                        <option value="<?= e((string) $action) ?>" <?= $actionFilter === (string) $action ? 'selected' : '' ?>><?= e((string) $action) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label" for="entity_type">Entity</label>
                <select class="form-select" id="entity_type" name="entity_type">
                    <option value="">All entities</option>
                    <?php foreach ($entities as $entity): ?>
                        <option value="<?= e((string) $entity) ?>" <?= $entityFilter === (string) $entity ? 'selected' : '' ?>><?= e((string) $entity) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2 d-grid gap-2">
                <button class="btn btn-primary" type="submit">Filter</button>
                <a class="btn btn-outline-secondary" href="<?= e(adminUrl('audit.php')) ?>">Clear</a>
            </div>
        </form>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-white">
        <h2 class="h5 mb-0">Most Recent 200 Audit Records</h2>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">#</th>
                    <th scope="col"><?= adminSortTh('Time (UTC)', 'created', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Actor', 'actor', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Action', 'action', $sort, $dir, $sortParams) ?></th>
                    <th scope="col"><?= adminSortTh('Entity', 'entity', $sort, $dir, $sortParams) ?></th>
                    <th scope="col">Old Values</th>
                    <th scope="col">New Values</th>
                    <th scope="col">IP</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($logs === []): ?>
                    <?php adminEmptyRow(8, 'No audit records matched your filters.'); ?>
                <?php else: ?>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td><?= e((string) $log['id']) ?></td>
                            <td class="small"><?= e(adminDateTime((string) $log['created_at'])) ?></td>
                            <td class="small">
                                <?= e((string) ($log['actor_name'] ?? 'System/Unknown')) ?>
                                <?php if ($log['actor_username'] !== null): ?>
                                    <div class="text-muted"><code><?= e((string) $log['actor_username']) ?></code></div>
                                <?php endif; ?>
                            </td>
                            <td><code><?= e((string) $log['action']) ?></code></td>
                            <td class="small">
                                <?= e((string) ($log['entity_type'] ?? '—')) ?>
                                <?php if ($log['entity_id'] !== null): ?>
                                    #<?= e((string) $log['entity_id']) ?>
                                <?php endif; ?>
                            </td>
                            <td class="small text-muted" title="<?= e((string) ($log['old_values'] ?? '')) ?>"><?= e(auditSummary($log['old_values'] !== null ? (string) $log['old_values'] : null)) ?></td>
                            <td class="small text-muted" title="<?= e((string) ($log['new_values'] ?? '')) ?>"><?= e(auditSummary($log['new_values'] !== null ? (string) $log['new_values'] : null)) ?></td>
                            <td class="small text-muted"><?= e((string) ($log['ip_address'] ?? '—')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php
adminLayoutEnd();
