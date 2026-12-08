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
require __DIR__ . '/includes/header.php';
?>
<div class="row justify-content-center">
    <div class="col-md-8 col-lg-5">
        <div class="auth-card shadow-sm">
            <div class="auth-card-header">
                <p class="text-uppercase small fw-semibold mb-2">Secure Access</p>
                <h1 class="h3 mb-2">Sign in</h1>
                <p class="text-secondary mb-0">
                    Use your registered username or email address.
                </p>
            </div>

            <div class="auth-card-body">
                <?php if ($infoMessage !== ''): ?>
                    <div class="alert alert-success" role="status">
                        <?= e($infoMessage) ?>
                    </div>
                <?php endif; ?>

                <?php if ($errorMessage !== ''): ?>
                    <div class="alert alert-danger" role="alert">
                        <?= e($errorMessage) ?>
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
                            required
                        >
                    </div>

                    <button type="submit" class="btn btn-primary w-100">
                        Login
                    </button>
                </form>

                <p class="text-center text-muted small mt-4 mb-0">
                    <a href="<?= e(appUrl('index.php')) ?>">Back to home</a>
                </p>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
