<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$pageTitle = $pageTitle ?? APP_NAME;
$currentUser = currentUser();

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> | <?= e(APP_SHORT_NAME) ?></title>

    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >
    <link rel="stylesheet" href="<?= e(appUrl('assets/css/style.css')) ?>">
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark">
        <div class="container flex-wrap gap-2">
            <a class="navbar-brand mb-0 h1" href="<?= e(appUrl('index.php')) ?>">
                <?= e(APP_SHORT_NAME) ?>
            </a>

            <div class="d-flex align-items-center gap-2 flex-wrap">
                <?php if ($currentUser !== null): ?>
                    <span class="badge text-bg-light">
                        <?= e(roleLabel($currentUser['role'])) ?>
                    </span>
                    <span class="text-white-50 small d-none d-md-inline">
                        <?= e($currentUser['full_name']) ?>
                    </span>
                    <a class="btn btn-sm btn-outline-light"
                       href="<?= e(appUrl(roleHomePath($currentUser['role']))) ?>">
                        My Page
                    </a>
                    <a class="btn btn-sm btn-warning" href="<?= e(appUrl('logout.php')) ?>">
                        Logout
                    </a>
                <?php else: ?>
                    <a class="btn btn-sm btn-light" href="<?= e(appUrl('login.php')) ?>">
                        Login
                    </a>
                <?php endif; ?>
            </div>
        </div>
    </nav>

    <main class="container py-5">
