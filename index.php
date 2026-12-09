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
$bodyClass = 'landing-page';
require __DIR__ . '/includes/header.php';
?>
<div class="row justify-content-center">
    <div class="col-xl-11">
        <section class="landing-hero">
            <span class="hero-eyebrow">
                <i class="bi bi-stars" aria-hidden="true"></i>
                BSIT Capstone Project
            </span>

            <h1 class="hero-title">
                A smarter way to manage tuition payments and exam permits.
            </h1>

            <p class="hero-lead">
                The Digital Tuition Payment and QR Exam Permit System brings assessments,
                payment records, official receipts, and QR-verified examination permits
                into one secure, easy-to-use platform for students, cashiers, teachers,
                and administrators.
            </p>

            <div class="hero-actions">
                <?php if ($loggedInUser !== null): ?>
                    <a class="btn btn-light" href="<?= e(appUrl(roleHomePath($loggedInUser['role']))) ?>">
                        <i class="bi bi-grid-1x2-fill" aria-hidden="true"></i>
                        Continue to <?= e(roleLabel($loggedInUser['role'])) ?> Module
                    </a>
                    <a class="btn btn-outline-light" href="<?= e(appUrl('logout.php')) ?>">
                        <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                        Logout
                    </a>
                <?php else: ?>
                    <a class="btn btn-light" href="<?= e(appUrl('login.php')) ?>">
                        <i class="bi bi-box-arrow-in-right" aria-hidden="true"></i>
                        Sign in to your account
                    </a>
                    <a class="btn btn-outline-light" href="#roles">
                        Explore the modules
                        <i class="bi bi-arrow-down-right" aria-hidden="true"></i>
                    </a>
                <?php endif; ?>
            </div>

            <div class="hero-badges">
                <span class="hero-chip"><i class="bi bi-shield-check" aria-hidden="true"></i> Role-based access</span>
                <span class="hero-chip"><i class="bi bi-receipt" aria-hidden="true"></i> Digital receipts</span>
                <span class="hero-chip"><i class="bi bi-qr-code-scan" aria-hidden="true"></i> QR-verified permits</span>
            </div>
        </section>

        <section class="landing-section" id="roles">
            <div class="d-flex flex-wrap align-items-end justify-content-between gap-2 mb-3">
                <div>
                    <p class="section-eyebrow mb-1">One system, four focused experiences</p>
                    <h2 class="h3 mb-0">Built for every role in the process</h2>
                </div>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e(appUrl('login.php')) ?>">
                    <i class="bi bi-box-arrow-in-right" aria-hidden="true"></i>
                    Go to login
                </a>
            </div>

            <div class="row g-3">
                <div class="col-sm-6 col-xl-3">
                    <article class="role-card">
                        <span class="role-card-icon stat-icon is-primary" aria-hidden="true">
                            <i class="bi bi-mortarboard-fill"></i>
                        </span>
                        <h3 class="role-card-title">Students</h3>
                        <p>View assessments, settle balances, track payments, and access QR exam permits.</p>
                    </article>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <article class="role-card">
                        <span class="role-card-icon stat-icon is-accent" aria-hidden="true">
                            <i class="bi bi-cash-stack"></i>
                        </span>
                        <h3 class="role-card-title">Cashiers</h3>
                        <p>Find students, record confirmed payments, and issue receipts in seconds.</p>
                    </article>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <article class="role-card">
                        <span class="role-card-icon stat-icon is-info" aria-hidden="true">
                            <i class="bi bi-qr-code-scan"></i>
                        </span>
                        <h3 class="role-card-title">Teachers / Proctors</h3>
                        <p>Scan and verify permit QR codes at the door with instant server-side validation.</p>
                    </article>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <article class="role-card">
                        <span class="role-card-icon stat-icon is-danger" aria-hidden="true">
                            <i class="bi bi-shield-lock-fill"></i>
                        </span>
                        <h3 class="role-card-title">Administrators</h3>
                        <p>Manage accounts, programs, exam periods, fee schedules, assessments, and audits.</p>
                    </article>
                </div>
            </div>
        </section>

        <section class="landing-section">
            <div class="row g-4">
                <div class="col-lg-7">
                    <div class="card h-100">
                        <div class="card-body p-4">
                            <p class="section-eyebrow mb-1">How it works</p>
                            <h2 class="h4 mb-3">From assessment to exam entry</h2>

                            <ol class="step-list mb-0">
                                <li>Administrators publish an examination period and its applicable fee schedules.</li>
                                <li>The system generates each student's assessment and tracks confirmed payments.</li>
                                <li>Cashiers record walk-in payments and issue official digital receipts.</li>
                                <li>Fully paid students receive a permit with a one-time QR token.</li>
                                <li>Teachers scan the QR code at the exam venue for instant verification.</li>
                            </ol>

                            <div class="alert alert-light border mt-4 mb-0 small">
                                <i class="bi bi-info-circle" aria-hidden="true"></i>
                                Pending online payments do not reduce a balance until they are confirmed by
                                an authorized process. A partial payment never issues a permit.
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-5">
                    <div class="card status-card h-100">
                        <div class="card-body p-4">
                            <p class="section-eyebrow mb-1">System health</p>
                            <h2 class="h4 mb-3">Setup status</h2>

                            <div class="status-pill mb-2">
                                <span class="status-dot status-<?= e($databaseState) ?>"></span>
                                <span><?= e($databaseTitle) ?></span>
                            </div>

                            <p class="text-secondary small mb-3">
                                <?= e($databaseDescription) ?>
                            </p>

                            <span class="badge <?= e($databaseBadgeClass) ?> mb-4">
                                <?= e(ucfirst($databaseState)) ?>
                            </span>

                            <h3 class="h6 text-uppercase text-muted mb-2">Next steps</h3>
                            <ol class="setup-list mb-0">
                                <li>Start Apache and MySQL in XAMPP.</li>
                                <li>Import the provided schema into a fresh database.</li>
                                <li>Sign in with a seeded test account.</li>
                                <li>Verify each role and confirm unauthorized pages return 403.</li>
                            </ol>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="landing-section">
            <div class="cta-band d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                <div>
                    <h2 class="h3 mb-1">Ready to explore the system?</h2>
                    <p class="mb-0">Sign in with your registered account and open your role-based workspace.</p>
                </div>
                <a class="btn btn-light" href="<?= e(appUrl('login.php')) ?>">
                    <i class="bi bi-box-arrow-in-right" aria-hidden="true"></i>
                    Continue to login
                </a>
            </div>
        </section>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
