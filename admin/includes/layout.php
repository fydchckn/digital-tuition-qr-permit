<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/helpers.php';

/**
 * Navigation items for the admin module.
 *
 * @return array<int, array{key: string, label: string, path: string, description: string}>
 */
function adminNavItems(): array
{
    return [
        [
            'key'         => 'dashboard',
            'label'       => 'Dashboard',
            'path'        => 'index.php',
            'description' => 'Overview and quick links',
        ],
        [
            'key'         => 'users',
            'label'       => 'User Accounts',
            'path'        => 'users.php',
            'description' => 'Create and manage accounts',
        ],
        [
            'key'         => 'students',
            'label'       => 'Student Records',
            'path'        => 'students.php',
            'description' => 'Student profiles and programs',
        ],
        [
            'key'         => 'staff',
            'label'       => 'Staff Records',
            'path'        => 'staff.php',
            'description' => 'Teacher, cashier, admin profiles',
        ],
        [
            'key'         => 'programs',
            'label'       => 'Programs & Sections',
            'path'        => 'programs.php',
            'description' => 'Programs, year levels, sections',
        ],
        [
            'key'         => 'periods',
            'label'       => 'Examination Periods',
            'path'        => 'examination-periods.php',
            'description' => 'Manage examination schedules',
        ],
        [
            'key'         => 'fees',
            'label'       => 'Fee Schedules',
            'path'        => 'fee-schedules.php',
            'description' => 'Configure examination fees',
        ],
        [
            'key'         => 'assessments',
            'label'       => 'Assessments',
            'path'        => 'assessments.php',
            'description' => 'Preview and generate assessments',
        ],
        [
            'key'         => 'import',
            'label'       => 'Student CSV Import',
            'path'        => 'student-import.php',
            'description' => 'Bulk import sample student records',
        ],
        [
            'key'         => 'audit',
            'label'       => 'Audit Log',
            'path'        => 'audit.php',
            'description' => 'Read-only record of admin actions',
        ],
    ];
}

/**
 * Start the admin page layout.
 *
 * Call this after setting $pageTitle and $activeAdminNav, and before
 * printing the page content.
 */
function adminLayoutStart(string $pageTitle, string $activeAdminNav, string $pageSubtitle = ''): void
{
    require __DIR__ . '/../../includes/header.php';

    $items = adminNavItems();
    ?>
    <div class="row g-4">
        <aside class="col-lg-3">
            <div class="card admin-sidebar-card shadow-sm">
                <div class="card-body">
                    <p class="text-uppercase text-muted small fw-semibold mb-2">Admin Module</p>
                    <h2 class="h5 mb-3">Management</h2>
                    <nav class="nav nav-pills flex-column gap-1" aria-label="Admin navigation">
                        <?php foreach ($items as $item): ?>
                            <a
                                class="nav-link<?= $activeAdminNav === $item['key'] ? ' active' : '' ?>"
                                href="<?= e(adminUrl($item['path'])) ?>"
                                <?= $activeAdminNav === $item['key'] ? 'aria-current="page"' : '' ?>
                            >
                                <?= e($item['label']) ?>
                            </a>
                        <?php endforeach; ?>
                    </nav>
                    <hr>
                    <p class="small text-muted mb-0">
                        Signed in as <strong><?= e((string) ($currentUser['full_name'] ?? 'Admin')) ?></strong>.
                    </p>
                </div>
            </div>
        </aside>
        <div class="col-lg-9">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-start gap-2 mb-3">
                <div>
                    <h1 class="h3 mb-1"><?= e($pageTitle) ?></h1>
                    <?php if ($pageSubtitle !== ''): ?>
                        <p class="text-muted mb-0"><?= e($pageSubtitle) ?></p>
                    <?php endif; ?>
                </div>
                <a class="btn btn-outline-secondary btn-sm" href="<?= e(appUrl('logout.php')) ?>">Logout</a>
            </div>

            <?php foreach (takeAdminFlashes() as $flash): ?>
                <div class="alert alert-<?= e((string) $flash['type']) ?> alert-dismissible fade show" role="alert">
                    <?= e((string) $flash['message']) ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endforeach; ?>
    <?php
}

/**
 * End the admin page layout.
 */
function adminLayoutEnd(): void
{
    ?>
        </div>
    </div>
    <?php

    require __DIR__ . '/../../includes/footer.php';
}

/**
 * Render a simple empty-state message inside a table row.
 */
function adminEmptyRow(int $colspan, string $message): void
{
    ?>
    <tr>
        <td colspan="<?= $colspan ?>" class="text-center text-muted py-4"><?= e($message) ?></td>
    </tr>
    <?php
}
