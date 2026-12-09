<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/helpers.php';

/**
 * Navigation items for the admin module.
 *
 * @return array<int, array{key: string, label: string, path: string, description: string, icon: string, group: string}>
 */
function adminNavItems(): array
{
    return [
        [
            'key'         => 'dashboard',
            'label'       => 'Dashboard',
            'path'        => 'index.php',
            'description' => 'Overview and quick links',
            'icon'        => 'bi-grid-1x2',
            'group'       => 'Overview',
        ],
        [
            'key'         => 'users',
            'label'       => 'User Accounts',
            'path'        => 'users.php',
            'description' => 'Create and manage accounts',
            'icon'        => 'bi-people',
            'group'       => 'Records',
        ],
        [
            'key'         => 'students',
            'label'       => 'Student Records',
            'path'        => 'students.php',
            'description' => 'Student profiles and programs',
            'icon'        => 'bi-mortarboard',
            'group'       => 'Records',
        ],
        [
            'key'         => 'staff',
            'label'       => 'Staff Records',
            'path'        => 'staff.php',
            'description' => 'Teacher, cashier, admin profiles',
            'icon'        => 'bi-person-badge',
            'group'       => 'Records',
        ],
        [
            'key'         => 'programs',
            'label'       => 'Programs & Sections',
            'path'        => 'programs.php',
            'description' => 'Programs, year levels, sections',
            'icon'        => 'bi-diagram-3',
            'group'       => 'Records',
        ],
        [
            'key'         => 'setup',
            'label'       => 'Exam Period Setup',
            'path'        => 'examination-period-setup.php',
            'description' => 'Create period + fee schedules together',
            'icon'        => 'bi-magic',
            'group'       => 'Examinations',
        ],
        [
            'key'         => 'periods',
            'label'       => 'Examination Periods',
            'path'        => 'examination-periods.php',
            'description' => 'Manage examination schedules',
            'icon'        => 'bi-calendar3',
            'group'       => 'Examinations',
        ],
        [
            'key'         => 'exam_sessions',
            'label'       => 'Exam Sessions',
            'path'        => 'exam-sessions.php',
            'description' => 'Manage per-period subject/session scan slots',
            'icon'        => 'bi-journal-check',
            'group'       => 'Examinations',
        ],
        [
            'key'         => 'fees',
            'label'       => 'Fee Schedules',
            'path'        => 'fee-schedules.php',
            'description' => 'Configure examination fees',
            'icon'        => 'bi-cash-coin',
            'group'       => 'Examinations',
        ],
        [
            'key'         => 'assessments',
            'label'       => 'Assessments',
            'path'        => 'assessments.php',
            'description' => 'Preview and generate assessments',
            'icon'        => 'bi-clipboard2-check',
            'group'       => 'Examinations',
        ],

        [
            'key'         => 'audit',
            'label'       => 'Audit Log',
            'path'        => 'audit.php',
            'description' => 'Read-only record of admin actions',
            'icon'        => 'bi-shield-check',
            'group'       => 'System',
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
    $hideGlobalNav = true;
    $hideFooter = true;
    $bodyClass = 'app-admin-body';
    $mainClass = 'app-shell-main';

    require __DIR__ . '/../../includes/header.php';

    $items = adminNavItems();
    $groups = [];

    foreach ($items as $item) {
        $groups[$item['group']][] = $item;
    }

    $userInitials = trim((string) ($userInitials ?? ''));
    if ($userInitials === '') {
        $nameForInitials = trim((string) ($currentUser['full_name'] ?? 'Admin'));
        $parts = array_values(array_filter(preg_split('/\s+/', $nameForInitials) ?: []));
        foreach (array_slice($parts, 0, 2) as $part) {
            $userInitials .= function_exists('mb_substr')
                ? mb_substr($part, 0, 1, 'UTF-8')
                : substr($part, 0, 1);
        }
        $userInitials = strtoupper($userInitials !== '' ? $userInitials : 'A');
    }
    ?>
    <div class="admin-shell">
        <aside class="admin-sidebar" id="adminSidebar" aria-label="Admin navigation">
            <div class="admin-sidebar-head">
                <a class="app-brand" href="<?= e(adminUrl('index.php')) ?>">
                    <span class="app-brand-mark" aria-hidden="true">
                        <i class="bi bi-mortarboard-fill"></i>
                    </span>
                    <span class="app-brand-text">
                        <span class="app-brand-title">Digital Tuition</span>
                        <span class="app-brand-sub">Admin Console</span>
                    </span>
                </a>
                <button type="button" class="admin-sidebar-close d-lg-none" data-sidebar-close aria-label="Close navigation">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>

            <div class="admin-sidebar-body">
                <nav class="admin-nav">
                    <?php foreach ($groups as $groupName => $groupItems): ?>
                        <div class="admin-nav-group">
                            <p class="admin-nav-label"><?= e($groupName) ?></p>
                            <?php foreach ($groupItems as $item): ?>
                                <a
                                    class="admin-nav-link<?= $activeAdminNav === $item['key'] ? ' active' : '' ?>"
                                    href="<?= e(adminUrl($item['path'])) ?>"
                                    <?= $activeAdminNav === $item['key'] ? 'aria-current="page"' : '' ?>
                                    title="<?= e($item['description']) ?>"
                                >
                                    <i class="bi <?= e($item['icon']) ?>" aria-hidden="true"></i>
                                    <span><?= e($item['label']) ?></span>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </nav>
            </div>

            <div class="admin-sidebar-foot">
                <div class="admin-user-card">
                    <span class="app-avatar" aria-hidden="true"><?= e($userInitials) ?></span>
                    <div class="admin-user-meta">
                        <strong><?= e((string) ($currentUser['full_name'] ?? 'Administrator')) ?></strong>
                        <span><?= e(roleLabel((string) ($currentUser['role'] ?? 'admin'))) ?></span>
                    </div>
                    <a class="admin-user-logout" href="<?= e(appUrl('logout.php')) ?>" title="Logout" aria-label="Logout">
                        <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                    </a>
                </div>
            </div>
        </aside>

        <div class="admin-scrim" data-sidebar-close aria-hidden="true"></div>

        <div class="admin-main">
            <header class="admin-topbar">
                <button type="button" class="admin-menu-btn" data-sidebar-toggle aria-controls="adminSidebar" aria-expanded="false" aria-label="Open navigation">
                    <i class="bi bi-list" aria-hidden="true"></i>
                </button>

                <div class="admin-topbar-title">
                    <span class="admin-topbar-kicker">Admin Console</span>
                    <strong><?= e($pageTitle) ?></strong>
                </div>

                <div class="admin-topbar-actions">
                    <span class="badge rounded-pill role-pill role-pill-admin">
                        <i class="bi bi-shield-lock-fill" aria-hidden="true"></i>
                        <?= e(roleLabel((string) ($currentUser['role'] ?? 'admin'))) ?>
                    </span>
                    <a class="btn btn-sm btn-outline-secondary" href="<?= e(appUrl('logout.php')) ?>">
                        <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                        <span class="d-none d-sm-inline">Logout</span>
                    </a>
                </div>
            </header>

            <div class="admin-content">
                <div class="page-heading">
                    <div>
                        <h1 class="page-heading-title"><?= e($pageTitle) ?></h1>
                        <?php if ($pageSubtitle !== ''): ?>
                            <p class="page-heading-subtitle"><?= e($pageSubtitle) ?></p>
                        <?php endif; ?>
                    </div>
                </div>

                <?php foreach (takeAdminFlashes() as $flash): ?>
                    <?php
                    $flashType = (string) $flash['type'];
                    $flashIcon = match ($flashType) {
                        'success' => 'bi-check-circle-fill',
                        'danger'  => 'bi-exclamation-octagon-fill',
                        'warning' => 'bi-exclamation-triangle-fill',
                        default   => 'bi-info-circle-fill',
                    };
                    ?>
                    <div class="alert alert-<?= e($flashType) ?> alert-dismissible fade show app-alert" role="alert">
                        <i class="bi <?= e($flashIcon) ?> app-alert-icon" aria-hidden="true"></i>
                        <span><?= e((string) $flash['message']) ?></span>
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
    </div>
    <?php

    $hideFooter = true;
    require __DIR__ . '/../../includes/footer.php';
}

/**
 * Render a simple empty-state message inside a table row.
 */
function adminEmptyRow(int $colspan, string $message): void
{
    ?>
    <tr>
        <td colspan="<?= $colspan ?>" class="text-center text-muted py-4">
            <span class="admin-empty-state">
                <i class="bi bi-inbox" aria-hidden="true"></i>
                <?= e($message) ?>
            </span>
        </td>
    </tr>
    <?php
}
