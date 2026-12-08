<?php
declare(strict_types=1);

$user = currentUser();

if ($user === null) {
    redirect('login.php');
}

$pageTitle = 'Access Denied';
require __DIR__ . '/header.php';
?>
<section class="row justify-content-center">
    <div class="col-lg-8">
        <div class="card shadow-sm border-danger-subtle">
            <div class="card-body p-4 p-md-5 text-center">
                <span class="badge text-bg-danger mb-3">HTTP 403</span>
                <h1 class="h2 mb-3">Access denied</h1>
                <p class="text-secondary mb-3">
                    You do not have permission to open this page.
                </p>
                <p class="mb-4">
                    You are signed in as
                    <strong><?= e($user['full_name']) ?></strong>
                    (<?= e(roleLabel($user['role'])) ?>).
                </p>
                <div class="d-flex justify-content-center gap-2 flex-wrap">
                    <a class="btn btn-primary"
                       href="<?= e(appUrl(roleHomePath($user['role']))) ?>">
                        Go to my page
                    </a>
                    <a class="btn btn-outline-secondary" href="<?= e(appUrl('logout.php')) ?>">
                        Logout
                    </a>
                </div>
            </div>
        </div>
    </div>
</section>
<?php require __DIR__ . '/footer.php'; ?>
