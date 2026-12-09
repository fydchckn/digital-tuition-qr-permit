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
        <div class="card shadow-sm stat-card">
            <span class="stat-icon is-primary" aria-hidden="true"><i class="bi bi-person-check-fill"></i></span>
            <div>
                <p class="stat-label">Active Users</p>
                <p class="stat-value"><?= e((string) $counts['active_users']) ?></p>
                <p class="stat-meta">All roles, active status only</p>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm stat-card">
            <span class="stat-icon is-info" aria-hidden="true"><i class="bi bi-mortarboard-fill"></i></span>
            <div>
                <p class="stat-label">Student Accounts (All Statuses)</p>
                <p class="stat-value"><?= e((string) $counts['students']) ?></p>
                <p class="stat-meta">Includes active and inactive student accounts</p>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm stat-card">
            <span class="stat-icon is-accent" aria-hidden="true"><i class="bi bi-person-badge-fill"></i></span>
            <div>
                <p class="stat-label">Staff Accounts (All Statuses)</p>
                <p class="stat-value"><?= e((string) $counts['staff']) ?></p>
                <p class="stat-meta">Admin, teacher, and cashier accounts</p>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm stat-card">
            <span class="stat-icon is-neutral" aria-hidden="true"><i class="bi bi-diagram-3-fill"></i></span>
            <div>
                <p class="stat-label">Active Programs</p>
                <p class="stat-value"><?= e((string) $counts['active_programs']) ?></p>
                <p class="stat-meta">Available academic programs</p>
            </div>
        </div>
    </div>
</div>

<div class="section-heading">
    <div>
        <h2>Quick Actions</h2>
        <p class="section-sub">Jump straight into the tasks you use most.</p>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-6 col-xl-4">
        <a class="quick-tile" href="<?= e(adminUrl('users.php')) ?>">
            <span class="quick-tile-icon" aria-hidden="true"><i class="bi bi-people-fill"></i></span>
            <span>
                <span class="quick-tile-title">User Accounts</span>
                <span class="quick-tile-sub d-block">Create accounts and assign roles</span>
            </span>
        </a>
    </div>
    <div class="col-md-6 col-xl-4">
        <a class="quick-tile" href="<?= e(adminUrl('students.php')) ?>">
            <span class="quick-tile-icon" aria-hidden="true"><i class="bi bi-mortarboard-fill"></i></span>
            <span>
                <span class="quick-tile-title">Student Records</span>
                <span class="quick-tile-sub d-block">Profiles, programs, sections</span>
            </span>
        </a>
    </div>
    <div class="col-md-6 col-xl-4">
        <a class="quick-tile" href="<?= e(adminUrl('staff.php')) ?>">
            <span class="quick-tile-icon" aria-hidden="true"><i class="bi bi-person-badge-fill"></i></span>
            <span>
                <span class="quick-tile-title">Staff Records</span>
                <span class="quick-tile-sub d-block">Teacher, cashier, admin profiles</span>
            </span>
        </a>
    </div>
    <div class="col-md-6 col-xl-4">
        <a class="quick-tile" href="<?= e(adminUrl('programs.php')) ?>">
            <span class="quick-tile-icon" aria-hidden="true"><i class="bi bi-diagram-3-fill"></i></span>
            <span>
                <span class="quick-tile-title">Programs &amp; Sections</span>
                <span class="quick-tile-sub d-block">Academic programs and year levels</span>
            </span>
        </a>
    </div>
    <div class="col-md-6 col-xl-4">
        <a class="quick-tile" href="<?= e(adminUrl('assessments.php')) ?>">
            <span class="quick-tile-icon" aria-hidden="true"><i class="bi bi-clipboard2-check-fill"></i></span>
            <span>
                <span class="quick-tile-title">Generate Assessments</span>
                <span class="quick-tile-sub d-block">Preview and create exam fees</span>
            </span>
        </a>
    </div>

</div>

<div class="card shadow-sm mb-4">
    <div class="card-header bg-white">
        <h2 class="h5 mb-0">System notes</h2>
    </div>
    <div class="card-body">
        <ul class="list-unstyled mb-0">
            <li class="mb-2"><span class="badge text-bg-primary me-2">Note</span>Database connection is available for this page load (<?= e((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) ?>).</li>
            <li class="mb-2"><span class="badge text-bg-primary me-2">Note</span>Role-based access control is enforced by the application.</li>
            <li class="mb-2"><span class="badge text-bg-primary me-2">Note</span>Password hashing is active (password hashes are never shown).</li>
            <li class="mb-0"><span class="badge text-bg-primary me-2">Info</span>Admin can manage users, students, staff, programs, and review audit logs.</li>
        </ul>
        <p class="small text-muted mt-3 mb-0">These are static informational notes, not live system health checks.</p>
    </div>
</div>

<div class="card shadow-sm table-card">
    <div class="card-header bg-white">
        <div class="section-heading mb-0">
            <div>
                <h2>Recent Admin Activity</h2>
                <p class="section-sub">The latest actions recorded in the audit log.</p>
            </div>
            <a class="btn btn-sm btn-outline-secondary" href="<?= e(adminUrl('audit.php')) ?>">
                <i class="bi bi-shield-check" aria-hidden="true"></i>
                <span class="d-none d-sm-inline">View audit log</span>
            </a>
        </div>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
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
                            <td class="small text-muted"><?= e(adminDateTime((string) $row['created_at'])) ?></td>
                            <td class="fw-semibold"><?= e((string) ($row['actor_name'] ?? 'System/Unknown')) ?></td>
                            <td><code><?= e((string) $row['action']) ?></code></td>
                            <td class="small text-muted">
                                <?= e((string) ($row['entity_type'] ?? '-')) ?>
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

