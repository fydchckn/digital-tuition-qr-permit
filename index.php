<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

$loggedInUser = currentUser();

$databaseState       = 'missing';
$databaseBadgeClass  = 'text-bg-secondary';
$databaseTitle       = 'Configuration file not found';
$databaseDescription = 'Copy config/database.example.php to config/database.php, then enter your local MySQL details.';

$configFile = __DIR__ . '/config/database.php';

if (is_file($configFile)) {
    require_once $configFile;

    try {
        $pdo = getDatabaseConnection();
        $pdo->query('SELECT 1');

        $databaseState       = 'connected';
        $databaseBadgeClass  = 'text-bg-success';
        $databaseTitle       = 'Database connected';
        $databaseDescription = 'The PHP application can reach the MySQL database successfully.';
    } catch (Throwable $exception) {
        $databaseState       = 'error';
        $databaseBadgeClass  = 'text-bg-danger';
        $databaseTitle       = 'Database connection failed';
        $databaseDescription = 'Start MySQL in XAMPP and check the credentials in config/database.php.';
    }
}

$pageTitle = 'Home';
require __DIR__ . '/includes/header.php';
?>
<div class="row justify-content-center">
    <div class="col-lg-9">
        <section class="hero-card p-4 p-md-5 mb-4">
            <p class="text-uppercase small fw-semibold text-primary mb-2">
                Capstone Project
            </p>
            <h1 class="display-6 fw-bold mb-3">
                Digital Tuition Payment and QR Exam Permit System
            </h1>
            <p class="lead text-secondary mb-4">
                A web-based system for managing student tuition assessments,
                payment records, and QR-coded examination permits.
            </p>

            <?php if ($loggedInUser !== null): ?>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <a class="btn btn-primary"
                       href="<?= e(appUrl(roleHomePath($loggedInUser['role']))) ?>">
                        Continue to <?= e(roleLabel($loggedInUser['role'])) ?> Module
                    </a>
                    <a class="btn btn-outline-secondary" href="<?= e(appUrl('logout.php')) ?>">
                        Logout
                    </a>
                </div>
            <?php else: ?>
                <a class="btn btn-primary" href="<?= e(appUrl('login.php')) ?>">
                    Login to continue
                </a>
            <?php endif; ?>
        </section>

        <div class="row g-4">
            <div class="col-md-7">
                <section class="card h-100 shadow-sm">
                    <div class="card-body p-4">
                        <span class="badge text-bg-primary mb-2">Task 2</span>
                        <h2 class="h4 card-title">Authentication and roles are ready</h2>
                        <p class="card-text text-secondary">
                            Users can now sign in with a username or email address.
                            Passwords are checked with <code>password_verify()</code>,
                            sessions are regenerated after login, and every role page
                            validates permissions on the server.
                        </p>

                        <h3 class="h6 text-uppercase text-muted mt-4">Included in Task 2</h3>
                        <ul class="list-group list-group-flush">
                            <li class="list-group-item px-0">Secure login and logout</li>
                            <li class="list-group-item px-0">Hashed passwords using <code>password_hash()</code></li>
                            <li class="list-group-item px-0">Session ID regeneration after login</li>
                            <li class="list-group-item px-0">CSRF protection on the login form</li>
                            <li class="list-group-item px-0">Admin, Student, Teacher, and Cashier access control</li>
                        </ul>
                    </div>
                </section>
            </div>

            <div class="col-md-5">
                <section class="card h-100 shadow-sm">
                    <div class="card-body p-4">
                        <h2 class="h4 card-title">Setup status</h2>

                        <div class="d-flex align-items-center gap-2 mb-2">
                            <span class="status-dot status-<?= e($databaseState) ?>"></span>
                            <span class="badge <?= e($databaseBadgeClass) ?>">
                                <?= e($databaseTitle) ?>
                            </span>
                        </div>

                        <p class="card-text text-secondary small mb-4">
                            <?= e($databaseDescription) ?>
                        </p>

                        <h3 class="h6 text-uppercase text-muted">Next steps</h3>
                        <ol class="small text-secondary ps-3 mb-0">
                            <li class="mb-1">Start Apache and MySQL in XAMPP.</li>
                            <li class="mb-1">Create the test accounts using the provided script.</li>
                            <li class="mb-1">Open the login page.</li>
                            <li>Test each role and confirm that unauthorized pages return 403.</li>
                        </ol>
                    </div>
                </section>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
