<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

// Already logged in? Send the user to their own module.
$loggedInUser = currentUser();
if ($loggedInUser !== null) {
    redirect(roleHomePath($loggedInUser['role']));
}

$identifier   = '';
$errorMessage = '';
$infoMessage  = isset($_GET['logged_out']) ? 'You have been logged out successfully.' : '';
$configFile   = __DIR__ . '/config/database.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $identifier = trim((string) ($_POST['identifier'] ?? ''));
    $password   = (string) ($_POST['password'] ?? '');
    $csrfToken  = (string) ($_POST['csrf_token'] ?? '');

    if (!verifyCsrfToken($csrfToken)) {
        $errorMessage = 'Your session expired. Please refresh the page and try again.';
    } elseif ($identifier === '' || $password === '') {
        $errorMessage = 'Please enter your username/email and password.';
    } elseif (strlen($identifier) > 150 || strlen($password) > 255) {
        $errorMessage = 'Invalid username/email or password.';
    } elseif (!is_file($configFile)) {
        $errorMessage = 'Login is temporarily unavailable. The database configuration is missing.';
    } else {
        require_once $configFile;

        try {
            $pdo = getDatabaseConnection();

            $statement = $pdo->prepare(
                'SELECT id, full_name, username, email, password_hash, role, status
                 FROM users
                 WHERE username = :username OR email = :email
                 LIMIT 1'
            );
            $statement->execute([
                'username' => $identifier,
                'email'    => $identifier,
            ]);

            $user = $statement->fetch();

            // Use the same message for a missing account, inactive account,
            // and wrong password so account existence is not revealed.
            if (
                $user !== false
                && $user['status'] === 'active'
                && password_verify($password, (string) $user['password_hash'])
            ) {
                $updateLogin = $pdo->prepare(
                    'UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = :id'
                );
                $updateLogin->execute(['id' => $user['id']]);

                loginUser($user);
                redirect(roleHomePath($user['role']));
            }

            $errorMessage = 'Invalid username/email or password.';
        } catch (Throwable $exception) {
            // Log technical details for the developer, but show a safe message.
            error_log('Login database error: ' . $exception->getMessage());
            $errorMessage = 'Login is temporarily unavailable. Please try again later.';
        }
    }
}

if ($errorMessage === '' && !is_file($configFile)) {
    $errorMessage = 'Login is unavailable because config/database.php is missing.';
}

$pageTitle = 'Login';
$bodyClass = 'auth-page';
require __DIR__ . '/includes/header.php';
?>
<div class="auth-shell">
    <div class="row g-0 auth-row">
        <div class="col-lg-6">
            <div class="auth-brand-panel h-100">
                <a class="app-brand" href="<?= e(appUrl('index.php')) ?>">
                    <span class="app-brand-mark app-brand-mark-logo">
                        <img src="<?= e(appLogoUrl()) ?>" alt="<?= e(APP_COLLEGE_NAME) ?> logo">
                    </span>
                    <span class="app-brand-text">
                        <span class="app-brand-title"><?= e(APP_COLLEGE_SHORT) ?></span>
                        <span class="app-brand-sub"><?= e(APP_COLLEGE_CAMPUS) ?> &middot; Exam Permits</span>
                    </span>
                </a>

                <div>
                    <h2 class="auth-panel-title">
                        Your tuition records and exam permits, in one secure place.
                    </h2>
                    <p class="auth-panel-lead">
                        Log in to view assessments, settle balances, download receipts,
                        and present a verified QR exam permit.
                    </p>

                    <ul class="auth-feature-list mt-4">
                        <li>
                            <i class="bi bi-shield-check" aria-hidden="true"></i>
                            <span>Role-based access for students, teachers/proctors, and administrators.</span>
                        </li>
                        <li>
                            <i class="bi bi-receipt" aria-hidden="true"></i>
                            <span>Official digital receipts for every confirmed payment.</span>
                        </li>
                        <li>
                            <i class="bi bi-qr-code-scan" aria-hidden="true"></i>
                            <span>One-time QR tokens for fast, reliable exam entry verification.</span>
                        </li>
                    </ul>
                </div>

                <p class="auth-panel-footer mb-0">
                    <?= e(APP_COLLEGE_NAME) ?> &middot; Digital Tuition &amp; QR Exam Permit System
                    <br>
                    &copy; <span id="current-year">2026</span> BSIT Capstone Project Team.
                </p>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="auth-form-panel h-100">
                <p class="auth-form-eyebrow">Secure Access</p>
                <h1 class="auth-form-title">Login</h1>
                <p class="auth-form-subtitle">Use your registered username or email address.</p>

                <?php if ($infoMessage !== ''): ?>
                    <div class="alert alert-success d-flex align-items-start gap-2" role="status">
                        <i class="bi bi-check-circle-fill mt-1" aria-hidden="true"></i>
                        <span><?= e($infoMessage) ?></span>
                    </div>
                <?php endif; ?>

                <?php if ($errorMessage !== ''): ?>
                    <div class="alert alert-danger d-flex align-items-start gap-2" role="alert">
                        <i class="bi bi-exclamation-octagon-fill mt-1" aria-hidden="true"></i>
                        <span><?= e($errorMessage) ?></span>
                    </div>
                <?php endif; ?>

                <form method="post" action="<?= e(appUrl('login.php')) ?>" novalidate>
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e(csrfToken()) ?>"
                    >

                    <div class="mb-3">
                        <label for="identifier" class="form-label">
                            Username or email
                        </label>
                        <input
                            type="text"
                            class="form-control"
                            id="identifier"
                            name="identifier"
                            value="<?= e($identifier) ?>"
                            maxlength="150"
                            autocomplete="username"
                            placeholder="e.g. student_test or you@example.com"
                            required
                            autofocus
                        >
                    </div>

                    <div class="mb-4">
                        <label for="password" class="form-label">Password</label>
                        <input
                            type="password"
                            class="form-control"
                            id="password"
                            name="password"
                            maxlength="255"
                            autocomplete="current-password"
                            placeholder="Enter your password"
                            required
                        >
                    </div>

                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-box-arrow-in-right" aria-hidden="true"></i>
                        Login
                    </button>
                </form>

                <div class="auth-meta mt-4">
                    <a href="<?= e(appUrl('index.php')) ?>">
                        <i class="bi bi-arrow-left" aria-hidden="true"></i>
                        Back to home
                    </a>
                    <span>Need access? Contact the administrator.</span>
                </div>

                <div class="auth-demo">
                    <i class="bi bi-info-circle" aria-hidden="true"></i>
                    Local demo accounts are documented in <strong>README.md</strong>.
                    Use test accounts only during development.
                </div>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
