<?php
declare(strict_types=1);

/**
 * Basic project welcome page.
 * This is intentionally NOT a login page or dashboard yet.
 */

$databaseState        = 'missing';
$databaseBadgeClass   = 'text-bg-secondary';
$databaseTitle        = 'Configuration file not found';
$databaseDescription  = 'Copy config/database.example.php to config/database.php, then enter your local MySQL details.';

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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Digital Tuition Payment and QR Exam Permit System</title>

    <!-- Bootstrap 5 -->
    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark">
        <div class="container">
            <span class="navbar-brand mb-0 h1">
                Digital Tuition &amp; QR Exam Permit
            </span>
            <span class="badge text-bg-light">Task 1: Project Foundation</span>
        </div>
    </nav>

    <main class="container py-5">
        <div class="row justify-content-center">
            <div class="col-lg-9">
                <section class="hero-card p-4 p-md-5 mb-4">
                    <p class="text-uppercase small fw-semibold text-primary mb-2">
                        Capstone Project
                    </p>
                    <h1 class="display-6 fw-bold mb-3">
                        Digital Tuition Payment and QR Exam Permit System
                    </h1>
                    <p class="lead text-secondary mb-0">
                        A web-based system for managing student tuition assessments,
                        payment records, and QR-coded examination permits.
                    </p>
                </section>

                <div class="row g-4">
                    <div class="col-md-7">
                        <section class="card h-100 shadow-sm">
                            <div class="card-body p-4">
                                <h2 class="h4 card-title">Project foundation is ready</h2>
                                <p class="card-text text-secondary">
                                    This first task sets up the folder structure, MySQL schema,
                                    PDO connection, and a basic welcome page. Login, dashboards,
                                    payments, and QR scanning will be added in later tasks.
                                </p>

                                <h3 class="h6 text-uppercase text-muted mt-4">Included in Task 1</h3>
                                <ul class="list-group list-group-flush">
                                    <li class="list-group-item px-0">Organized PHP project folders</li>
                                    <li class="list-group-item px-0">MySQL schema with 16 core tables</li>
                                    <li class="list-group-item px-0">Secure reusable PDO connection</li>
                                    <li class="list-group-item px-0">UTC timestamps and protected financial records</li>
                                    <li class="list-group-item px-0">Setup instructions in README.md</li>
                                </ul>
                            </div>
                        </section>
                    </div>

                    <div class="col-md-5">
                        <section class="card h-100 shadow-sm">
                            <div class="card-body p-4">
                                <h2 class="h4 card-title">Setup status</h2>

                                <div class="d-flex align-items-center gap-2 mb-2">
                                    <span class="status-dot status-<?= htmlspecialchars($databaseState, ENT_QUOTES, 'UTF-8') ?>"></span>
                                    <span class="badge <?= htmlspecialchars($databaseBadgeClass, ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($databaseTitle, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </div>

                                <p class="card-text text-secondary small mb-4">
                                    <?= htmlspecialchars($databaseDescription, ENT_QUOTES, 'UTF-8') ?>
                                </p>

                                <h3 class="h6 text-uppercase text-muted">Quick checklist</h3>
                                <ol class="small text-secondary ps-3 mb-0">
                                    <li class="mb-1">Start Apache and MySQL in XAMPP.</li>
                                    <li class="mb-1">Import <code>database/schema.sql</code> in phpMyAdmin.</li>
                                    <li class="mb-1">Copy the example database configuration.</li>
                                    <li>Refresh this page to verify the connection.</li>
                                </ol>
                            </div>
                        </section>
                    </div>
                </div>

                <p class="text-center text-muted small mt-4 mb-0">
                    &copy; <span id="current-year">2026</span> Capstone Project Team.
                    Built with PHP, MySQL, and Bootstrap.
                </p>
            </div>
        </div>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/main.js"></script>
</body>
</html>
