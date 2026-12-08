<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';

$pdo = getDatabaseConnection();

// Real counts from the database. The schema already creates these tables.
$counts = [
    'active_users'    => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE status = 'active'")->fetchColumn(),
    'students'        => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'student'")->fetchColumn(),
    'staff'           => (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role IN ('teacher', 'cashier', 'admin')")->fetchColumn(),
    'active_programs' => (int) $pdo->query('SELECT COUNT(*) FROM programs WHERE is_active = 1')->fetchColumn(),
];

$recentAudit = $pdo->query(
    'SELECT al.created_at, al.action, al.entity_type, al.entity_id, u.full_name AS actor_name
     FROM audit_logs al
     LEFT JOIN users u ON u.id = al.user_id
     ORDER BY al.id DESC
     LIMIT 8'
)->fetchAll();

$pageTitle = 'Admin Dashboard';
$activeAdminNav = 'dashboard';
adminLayoutStart($pageTitle, $activeAdminNav, 'Manage user accounts, academic records, and audit activity.');
?>
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm h-100 summary-card">
            <div class="card-body">
                <p class="text-muted small mb-1">Active Users</p>
                <p class="display-6 fw-semibold mb-0"><?= e((string) $counts['active_users']) ?></p>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm h-100 summary-card">
            <div class="card-body">
                <p class="text-muted small mb-1">Student Accounts</p>
                <p class="display-6 fw-semibold mb-0"><?= e((string) $counts['students']) ?></p>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm h-100 summary-card">
            <div class="card-body">
                <p class="text-muted small mb-1">Staff Accounts</p>
                <p class="display-6 fw-semibold mb-0"><?= e((string) $counts['staff']) ?></p>
                <p class="small text-muted mb-0">Admin, teacher, cashier</p>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm h-100 summary-card">
            <div class="card-body">
                <p class="text-muted small mb-1">Active Programs</p>
                <p class="display-6 fw-semibold mb-0"><?= e((string) $counts['active_programs']) ?></p>
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-6 col-xl-4">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <h2 class="h5">User Accounts</h2>
                <p class="text-muted small">Create accounts, assign roles, and activate or deactivate access.</p>
                <a class="btn btn-primary btn-sm" href="<?= e(adminUrl('users.php')) ?>">Manage Users</a>
            </div>
        </div>
    </div>
    <div class="col-md-6 col-xl-4">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <h2 class="h5">Student Records</h2>
                <p class="text-muted small">Maintain student profiles, program assignments, year levels, and sections.</p>
                <a class="btn btn-primary btn-sm" href="<?= e(adminUrl('students.php')) ?>">Manage Students</a>
            </div>
        </div>
    </div>
    <div class="col-md-6 col-xl-4">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <h2 class="h5">Staff Records</h2>
                <p class="text-muted small">Maintain teacher, cashier, and administrator staff profiles.</p>
                <a class="btn btn-primary btn-sm" href="<?= e(adminUrl('staff.php')) ?>">Manage Staff</a>
            </div>
        </div>
    </div>
    <div class="col-md-6 col-xl-4">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <h2 class="h5">Programs & Sections</h2>
                <p class="text-muted small">Manage academic programs and review year-level/section usage.</p>
                <a class="btn btn-primary btn-sm" href="<?= e(adminUrl('programs.php')) ?>">Manage Academic Records</a>
            </div>
        </div>
    </div>
    <div class="col-md-6 col-xl-4">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <h2 class="h5">CSV Student Import</h2>
                <p class="text-muted small">Upload a sample CSV, preview validation results, then import valid rows.</p>
                <a class="btn btn-outline-primary btn-sm" href="<?= e(adminUrl('student-import.php')) ?>">Open Import Tool</a>
            </div>
        </div>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-white">
        <h2 class="h5 mb-0">Recent Admin Activity</h2>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col">Time (UTC)</th>
                    <th scope="col">Actor</th>
                    <th scope="col">Action</th>
                    <th scope="col">Record</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($recentAudit === []): ?>
                    <?php adminEmptyRow(4, 'No audit records yet. Actions you take in this module will appear here.'); ?>
                <?php else: ?>
                    <?php foreach ($recentAudit as $row): ?>
                        <tr>
                            <td class="small"><?= e(adminDateTime((string) $row['created_at'])) ?></td>
                            <td><?= e((string) ($row['actor_name'] ?? 'System/Unknown')) ?></td>
                            <td><code><?= e((string) $row['action']) ?></code></td>
                            <td class="small text-muted">
                                <?= e((string) ($row['entity_type'] ?? '—')) ?>
                                <?php if ($row['entity_id'] !== null): ?>
                                    #<?= e((string) $row['entity_id']) ?>
                                <?php endif; ?>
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
