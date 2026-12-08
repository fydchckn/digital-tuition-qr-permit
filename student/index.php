<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('student');

$user = currentUser();
$pageTitle = 'Student Home';
require __DIR__ . '/../includes/header.php';
?>
<section class="row justify-content-center">
    <div class="col-lg-9">
        <div class="hero-card p-4 p-md-5">
            <span class="badge text-bg-success mb-3">Student</span>
            <h1 class="display-6 fw-bold mb-3">Student Module</h1>
            <p class="lead text-secondary">
                Welcome, <?= e($user['full_name'] ?? 'Student') ?>.
            </p>
            <p class="text-secondary mb-4">
                This is a placeholder page for the Student role. Assessments,
                payments, and exam permits will be added in later tasks.
            </p>
            <div class="alert alert-info mb-0">
                RBAC check passed. Only accounts with the <strong>student</strong>
                role can open this page.
            </div>
        </div>
    </div>
</section>
<?php require __DIR__ . '/../includes/footer.php'; ?>
