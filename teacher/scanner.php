<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('teacher');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/QRService.php';

$user = currentUser();
$pdo = getDatabaseConnection();

$pageTitle = 'QR Scanner';
$errors = [];
$scanResult = null;
$tokenInput = '';

function h(?string $value): string {
    return e($value);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = (string) ($_POST['csrf_token'] ?? '');
    $tokenInput = trim((string) ($_POST['qr_token'] ?? ''));

    if (!verifyCsrfToken($csrfToken)) {
        $errors[] = 'Invalid session token. Please refresh and try again.';
    } elseif ($tokenInput === '') {
        $errors[] = 'Please scan or enter a QR token.';
    } else {
        $context = [
            'ip_address' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'user_agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
        ];
        $scanResult = QRService::validateAndRecordScan($pdo, $tokenInput, (int) ($user['id'] ?? 0), $context);
    }
}

$verdictMessages = [
    'VALID' => 'Valid permit. Entry allowed.',
    'ALREADY_USED' => 'This QR token was already used.',
    'EXPIRED' => 'This permit/QR token is expired.',
    'REVOKED' => 'This permit/QR token has been revoked.',
    'UNPAID' => 'No confirmed payment has been recorded.',
    'PARTIAL' => 'Payment is partial. Required payment not completed.',
    'WRONG_PERIOD' => 'This QR is not valid for the current scanning period/window.',
    'NOT_FOUND' => 'QR token not found or invalid.',
    'NOT_ENROLLED' => 'Student is not enrolled/active.',
    'CANCELLED' => 'Assessment is cancelled.',
];

require __DIR__ . '/../includes/header.php';
?>
<div class="page-heading">
    <div>
        <h1 class="page-heading-title">Teacher QR Scanner</h1>
        <p class="page-heading-subtitle">Scan a student permit QR code. Validation is performed on the server.</p>
    </div>
    <a class="btn btn-outline-secondary" href="<?= h(appUrl('teacher/index.php')) ?>">
        <i class="bi bi-arrow-left" aria-hidden="true"></i>
        Back
    </a>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger app-alert" role="alert">
        <i class="bi bi-exclamation-octagon-fill app-alert-icon" aria-hidden="true"></i>
        <span><?= h($err) ?></span>
    </div>
<?php endforeach; ?>

<?php if (is_array($scanResult)): ?>
    <?php
        $verdict = (string) ($scanResult['verdict'] ?? 'NOT_FOUND');
        $ok = ($verdict === 'VALID');
        $warning = in_array($verdict, ['ALREADY_USED', 'EXPIRED', 'REVOKED'], true);
        $verdictClass = $ok ? 'is-valid' : ($warning ? 'is-warning' : 'is-invalid');
        $verdictIcon = $ok ? 'bi-check-circle-fill' : ($warning ? 'bi-exclamation-triangle-fill' : 'bi-x-octagon-fill');
        $headline = $ok ? 'VALID — Entry Allowed' : $verdict . ' — Entry Not Allowed';
        $message = (string) ($scanResult['message'] ?? ($verdictMessages[$verdict] ?? 'Scan result unavailable.'));
    ?>
    <div class="scan-verdict <?= h($verdictClass) ?> mb-4" role="status">
        <span class="scan-verdict-icon" aria-hidden="true"><i class="bi <?= h($verdictIcon) ?>"></i></span>
        <div>
            <h2 class="h5 mb-2"><?= h($headline) ?></h2>
            <p class="mb-1"><?= h($message) ?></p>
            <p class="small mb-0">Scanned at (UTC): <?= h((string) ($scanResult['scanned_at'] ?? gmdate('Y-m-d H:i:s'))) ?></p>
            <?php if (!$ok): ?>
                <p class="small mb-0 mt-1"><strong>Result:</strong> Only a VALID scan is treated as successful entry.</p>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <div class="section-heading">
                    <div>
                        <h2>Camera Scan</h2>
                        <p class="section-sub">Point the camera at the student's permit QR code.</p>
                    </div>
                </div>
                <div class="scanner-frame">
                    <div id="qr-reader"></div>
                </div>
                <p class="small text-secondary mt-3 mb-0" id="cameraStatus">Camera scanner will load if the library is available. If not, use manual input.</p>
            </div>
        </div>
    </div>
    <div class="col-lg-6" id="manual-entry">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <div class="section-heading">
                    <div>
                        <h2>Manual Token Entry</h2>
                        <p class="section-sub">Paste or type a QR token to validate it.</p>
                    </div>
                </div>
                <form method="post" action="<?= h(appUrl('teacher/scanner.php')) ?>" id="scanForm">
                    <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                    <div class="mb-3">
                        <label for="qr_token" class="form-label">QR Token</label>
                        <input type="text" class="form-control" id="qr_token" name="qr_token" value="<?= h($tokenInput) ?>" autocomplete="off" required>
                        <div class="form-text">Camera scan fills this field automatically. You can also paste or type the token.</div>
                    </div>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-shield-check" aria-hidden="true"></i>
                        Validate QR
                    </button>
                </form>
                <hr class="my-4">
                <ul class="step-list mb-0">
                    <li>Each token can only be used once; reuse is flagged as <strong>ALREADY_USED</strong>.</li>
                    <li>Unpaid or partially paid assessments are rejected.</li>
                    <li>Every scan attempt is logged for audit purposes.</li>
                </ul>
            </div>
        </div>
    </div>
</div>

<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
(function () {
    var statusEl = document.getElementById('cameraStatus');
    var input = document.getElementById('qr_token');
    var form = document.getElementById('scanForm');
    if (!window.Html5Qrcode) {
        if (statusEl) statusEl.textContent = 'Camera scanner library unavailable. Use manual token input.';
        return;
    }
    try {
        var scanner = new Html5Qrcode('qr-reader');
        var last = '';
        Html5Qrcode.getCameras().then(function (cameras) {
            if (!cameras || cameras.length === 0) {
                if (statusEl) statusEl.textContent = 'No camera found. Use manual token input.';
                return;
            }
            var cameraId = cameras[0].id;
            if (statusEl) statusEl.textContent = 'Camera ready. Point it at a QR code.';
            scanner.start(
                cameraId,
                { fps: 10, qrbox: { width: 220, height: 220 } },
                function (decodedText) {
                    if (!decodedText || decodedText === last) return;
                    last = decodedText;
                    if (input) input.value = decodedText;
                    if (statusEl) statusEl.textContent = 'QR detected. Submitting for server validation...';
                    if (form) form.submit();
                },
                function () { /* ignore scan errors */ }
            ).catch(function () {
                if (statusEl) statusEl.textContent = 'Unable to start camera. Use manual token input.';
            });
        }).catch(function () {
            if (statusEl) statusEl.textContent = 'Camera access unavailable. Use manual token input.';
        });
    } catch (e) {
        if (statusEl) statusEl.textContent = 'Camera scanner unavailable. Use manual token input.';
    }
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
