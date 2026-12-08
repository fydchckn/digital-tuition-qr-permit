<?php
declare(strict_types=1);

/**
 * AUTHENTICATION AND SESSION HELPERS
 * ------------------------------------------------------------------
 * Include this file at the top of every page that uses sessions,
 * login checks, roles, or CSRF protection.
 * ------------------------------------------------------------------
 */

require_once dirname(__DIR__) . '/config/app.php';

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');

    // Safer session defaults. These must be set before session_start().
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');

    session_name('DIGITAL_TUITION_SESSION');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        // Local XAMPP usually uses HTTP, so "secure" stays false.
        // It becomes true automatically when the site uses HTTPS.
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

/**
 * Return the friendly label for a role value stored in the database.
 */
function roleLabel(string $role): string
{
    $labels = [
        'admin'   => 'Admin',
        'student' => 'Student',
        'teacher' => 'Teacher / Proctor',
        'cashier' => 'Cashier',
    ];

    return $labels[$role] ?? 'Unknown Role';
}

/**
 * Return the home page for a role.
 */
function roleHomePath(string $role): string
{
    $paths = [
        'admin'   => 'admin/index.php',
        'student' => 'student/index.php',
        'teacher' => 'teacher/index.php',
        'cashier' => 'cashier/index.php',
    ];

    return $paths[$role] ?? 'login.php';
}

/**
 * Is somebody currently logged in?
 */
function isLoggedIn(): bool
{
    if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
        return false;
    }

    return (int) $_SESSION['user_id'] > 0
        && in_array((string) $_SESSION['role'], ['admin', 'student', 'teacher', 'cashier'], true);
}

/**
 * Return the logged-in user's basic session data.
 */
function currentUser(): ?array
{
    if (!isLoggedIn()) {
        return null;
    }

    return [
        'id'        => (int) $_SESSION['user_id'],
        'role'      => (string) $_SESSION['role'],
        'full_name' => (string) ($_SESSION['full_name'] ?? ''),
        'username'  => (string) ($_SESSION['username'] ?? ''),
        'email'     => (string) ($_SESSION['email'] ?? ''),
    ];
}

/**
 * Create the logged-in session after a successful password check.
 *
 * session_regenerate_id(true) prevents session fixation attacks.
 */
function loginUser(array $user): void
{
    session_regenerate_id(true);

    $_SESSION['user_id']         = (int) $user['id'];
    $_SESSION['role']            = (string) $user['role'];
    $_SESSION['full_name']       = (string) $user['full_name'];
    $_SESSION['username']        = (string) $user['username'];
    $_SESSION['email']           = (string) ($user['email'] ?? '');
    $_SESSION['authenticated_at'] = time();

    // Issue a fresh CSRF token after login.
    regenerateCsrfToken();
}

/**
 * Destroy the session and its cookie.
 */
function logoutUser(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'] ?? '/',
            'domain'   => $params['domain'] ?? '',
            'secure'   => (bool) ($params['secure'] ?? false),
            'httponly' => (bool) ($params['httponly'] ?? true),
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * Require a logged-in user. Otherwise redirect to the login page.
 */
function requireLogin(): void
{
    if (!isLoggedIn()) {
        redirect('login.php');
    }

    // Prevent the browser from showing a cached protected page after logout.
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
}

/**
 * Require one or more roles.
 *
 * Example:
 *   requireRole('admin');
 *   requireRole(['teacher', 'admin']);
 */
function requireRole(string|array $roles): void
{
    requireLogin();

    $user = currentUser();
    $allowedRoles = is_array($roles) ? $roles : [$roles];

    if ($user === null || !in_array($user['role'], $allowedRoles, true)) {
        renderAccessDenied();
    }
}

/**
 * Send a safe HTTP 403 page with a link back to the user's own module.
 */
function renderAccessDenied(): never
{
    http_response_code(403);
    require __DIR__ . '/access-denied.php';
    exit;
}

/**
 * Get (or create) the CSRF token for this session.
 */
function csrfToken(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        regenerateCsrfToken();
    }

    return $_SESSION['csrf_token'];
}

/**
 * Replace the CSRF token with a new random value.
 */
function regenerateCsrfToken(): void
{
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/**
 * Check a submitted CSRF token safely.
 */
function verifyCsrfToken(?string $token): bool
{
    return isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && is_string($token)
        && hash_equals($_SESSION['csrf_token'], $token);
}
