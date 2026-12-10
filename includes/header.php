<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$pageTitle = $pageTitle ?? APP_NAME;
$currentUser = currentUser();

$bodyClass = $bodyClass ?? '';
$mainClass = $mainClass ?? 'container app-main';
$hideGlobalNav = $hideGlobalNav ?? false;

if (!headers_sent()) {
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
}

$userInitials = '';

if ($currentUser !== null) {
    $nameParts = preg_split('/\s+/', trim((string) ($currentUser['full_name'] ?? ''))) ?: [];
    $nameParts = array_values(array_filter($nameParts, static fn ($part) => $part !== ''));

    foreach (array_slice($nameParts, 0, 2) as $part) {
        $userInitials .= function_exists('mb_substr')
            ? mb_substr($part, 0, 1, 'UTF-8')
            : substr($part, 0, 1);
    }

    $userInitials = $userInitials !== '' ? strtoupper($userInitials) : 'U';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <meta name="theme-color" content="#0b1769">
    <title><?= e($pageTitle) ?> | <?= e(APP_SHORT_NAME) ?></title>
    <link rel="icon" type="image/jpeg" href="<?= e(appLogoUrl()) ?>">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link
        href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >
    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >
    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css"
        rel="stylesheet"
    >
    <link rel="stylesheet" href="<?= e(appUrl('assets/css/style.css')) ?>?v=2026aclc2">
</head>
<body class="<?= e($bodyClass) ?>">
<?php if (!$hideGlobalNav): ?>
    <nav class="app-navbar" aria-label="Primary navigation">
        <div class="container app-navbar-inner">
            <a class="app-brand" href="<?= e(appUrl('index.php')) ?>">
                <span class="app-brand-mark app-brand-mark-logo">
                    <img src="<?= e(appLogoUrl()) ?>" alt="<?= e(APP_COLLEGE_NAME) ?> logo">
                </span>
                <span class="app-brand-text">
                    <span class="app-brand-title"><?= e(APP_COLLEGE_SHORT) ?></span>
                    <span class="app-brand-sub"><?= e(APP_COLLEGE_CAMPUS) ?> &middot; Exam Permits</span>
                </span>
            </a>

            <div class="app-nav-actions">
                <?php if ($currentUser !== null): ?>
                    <a class="app-nav-link d-none d-md-inline-flex"
                       href="<?= e(appUrl(roleHomePath($currentUser['role']))) ?>">
                        <i class="bi bi-grid-1x2-fill" aria-hidden="true"></i>
                        My Page
                    </a>

                    <div class="app-user">
                        <span class="app-avatar" aria-hidden="true"><?= e($userInitials) ?></span>
                        <span class="app-user-meta d-none d-lg-flex">
                            <span class="app-user-name"><?= e($currentUser['full_name']) ?></span>
                            <span class="app-user-role"><?= e(roleLabel($currentUser['role'])) ?></span>
                        </span>
                    </div>

                    <a class="btn btn-sm btn-outline-secondary app-logout" href="<?= e(appUrl('logout.php')) ?>">
                        <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                        <span class="d-none d-sm-inline">Logout</span>
                    </a>
                <?php else: ?>
                    <a class="app-nav-link d-none d-sm-inline-flex" href="<?= e(appUrl('index.php')) ?>">
                        <i class="bi bi-house-door" aria-hidden="true"></i>
                        Home
                    </a>
                    <a class="btn btn-sm btn-primary" href="<?= e(appUrl('login.php')) ?>">
                        <i class="bi bi-box-arrow-in-right" aria-hidden="true"></i>
                        Login
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </nav>
<?php endif; ?>

    <main class="<?= e($mainClass) ?>">
