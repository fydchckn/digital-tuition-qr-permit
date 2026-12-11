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
$scanDetails = null;
$scanMode = trim((string) ($_POST['scan_mode'] ?? $_GET['mode'] ?? 'camera'));
if (!in_array($scanMode, ['camera', 'manual'], true)) {
    $scanMode = 'camera';
}

$selectedPeriodId = (int) ($_POST['examination_period_id'] ?? $_GET['period_id'] ?? 0);

function h(?string $value): string {
    return e($value);
}

function scanDetailStatusLabel(string $value): string {
    return match ($value) {
        'paid' => 'Fully Paid',
        'partial' => 'Partially Paid',
        'unpaid' => 'Unpaid',
        'issued' => 'Issued',
        'revoked' => 'Revoked',
        'expired' => 'Expired',
        'active' => 'Active',
        default => $value !== '' ? ucfirst(str_replace('_', ' ', $value)) : 'N/A',
    };
}

/**
 * Load the permit details shown after a successful/failed validation.
 *
 * @return array<string,mixed>|null
 */
function fetchScanDetails(PDO $pdo, int $permitId): ?array {
    if ($permitId <= 0) {
        return null;
    }
    $detailStmt = $pdo->prepare(
        'SELECT p.id AS permit_id, p.permit_number, p.status AS permit_status, p.issued_at, p.valid_until,
                a.id AS assessment_id, a.status AS assessment_status, a.amount_due,
                sp.student_number, sp.year_level, sp.section,
                u.full_name AS student_name,
                prog.code AS program_code, prog.name AS program_name,
                ep.name AS period_name, ep.school_year, ep.semester, ep.exam_start_date, ep.exam_end_date,
                COALESCE(SUM(CASE WHEN pay.status = "confirmed" THEN pay.amount ELSE 0 END), 0) AS confirmed_paid
         FROM permits p
         INNER JOIN assessments a ON a.id = p.assessment_id
         INNER JOIN student_profiles sp ON sp.id = a.student_id
         INNER JOIN users u ON u.id = sp.user_id
         LEFT JOIN programs prog ON prog.id = sp.program_id
         INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
         LEFT JOIN payments pay ON pay.assessment_id = a.id
         WHERE p.id = :permit_id
         GROUP BY p.id, p.permit_number, p.status, p.issued_at, p.valid_until,
                  a.id, a.status, a.amount_due,
                  sp.student_number, sp.year_level, sp.section,
                  u.full_name, prog.code, prog.name,
                  ep.name, ep.school_year, ep.semester, ep.exam_start_date, ep.exam_end_date
         LIMIT 1'
    );
    $detailStmt->execute(['permit_id' => $permitId]);
    $row = $detailStmt->fetch();
    return $row === false ? null : $row;
}

$periodsStmt = $pdo->query(
    "SELECT id, name, school_year, semester, status
     FROM examination_periods
     WHERE status IN ('open','closed','draft','completed')
     ORDER BY exam_start_date DESC, id DESC"
);
$periods = $periodsStmt->fetchAll();

$selectedPeriodName = null;
foreach ($periods as $p) {
    if ((int) $p['id'] === $selectedPeriodId) {
        $selectedPeriodName = (string) $p['name'];
        break;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = (string) ($_POST['csrf_token'] ?? '');
    $tokenInput = trim((string) ($_POST['qr_token'] ?? ''));
    $permitNumberInput = trim((string) ($_POST['permit_number'] ?? ''));

    if (!verifyCsrfToken($csrfToken)) {
        $errors[] = 'Invalid session token. Please refresh and try again.';
    } elseif ($selectedPeriodId <= 0) {
        $errors[] = 'Please select an examination period before scanning.';
    } elseif ($scanMode === 'manual') {
        if ($permitNumberInput === '') {
            $errors[] = 'Please enter a permit number.';
        } else {
            $context = [
                'ip_address' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                'user_agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
                'examination_period_id' => $selectedPeriodId,
            ];
            $scanResult = QRService::validateAndRecordPermitNumberScan($pdo, $permitNumberInput, (int) ($user['id'] ?? 0), $context);
            if (is_array($scanResult) && !empty($scanResult['examination_period_name'])) {
                $selectedPeriodName = (string) $scanResult['examination_period_name'];
            }
            if (is_array($scanResult)) {
                $scanDetails = fetchScanDetails($pdo, (int) ($scanResult['permit_id'] ?? 0));
            }
        }
    } elseif ($tokenInput === '') {
        $errors[] = 'Please scan a QR code or use Manual Entry.';
    } else {
        $context = [
            'ip_address' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'user_agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            'examination_period_id' => $selectedPeriodId,
        ];
        $scanResult = QRService::validateAndRecordScan($pdo, $tokenInput, (int) ($user['id'] ?? 0), $context);
        if (is_array($scanResult) && !empty($scanResult['examination_period_name'])) {
            $selectedPeriodName = (string) $scanResult['examination_period_name'];
        }
        if (is_array($scanResult)) {
            $scanDetails = fetchScanDetails($pdo, (int) ($scanResult['permit_id'] ?? 0));
        }
    }
}

$verdictMessages = [
    'VALID' => 'Valid permit for this examination period. Entry allowed.',
    'ALREADY_SCANNED' => 'This permit was already scanned for this examination period.',
    'ALREADY_USED' => 'This QR token was already used (legacy one-time rule).',
    'EXPIRED' => 'This permit/QR token is expired.',
    'REVOKED' => 'This permit/QR token has been revoked.',
    'UNPAID' => 'No confirmed payment has been recorded.',
    'PARTIAL' => 'Payment is partial. Required payment not completed.',
    'WRONG_PERIOD' => 'This QR permit is not valid for the selected examination period/window.',
    'NOT_FOUND' => 'QR token not found or invalid.',
    'NOT_ENROLLED' => 'Student is not enrolled/active.',
    'CANCELLED' => 'Assessment is cancelled.',
];

require __DIR__ . '/../includes/header.php';
?>
<div class="page-heading">
    <div>
        <h1 class="page-heading-title">Teacher QR Scanner</h1>
        <p class="page-heading-subtitle">Select the examination period, then scan a student permit QR. The same permit can be scanned multiple times within its assigned examination period.</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a class="btn <?= $scanMode === 'camera' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= h(appUrl('teacher/scanner.php?mode=camera&period_id=' . $selectedPeriodId)) ?>">
            <i class="bi bi-camera-video" aria-hidden="true"></i> Open Scanner
        </a>
        <a class="btn <?= $scanMode === 'manual' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= h(appUrl('teacher/scanner.php?mode=manual&period_id=' . $selectedPeriodId)) ?>">
            <i class="bi bi-keyboard" aria-hidden="true"></i> Manual Entry
        </a>
        <a class="btn btn-outline-secondary" href="<?= h(appUrl('teacher/index.php')) ?>">
            <i class="bi bi-arrow-left" aria-hidden="true"></i> Back
        </a>
    </div>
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
        $warning = in_array($verdict, ['ALREADY_SCANNED', 'ALREADY_USED', 'EXPIRED', 'REVOKED'], true);
        $verdictClass = $ok ? 'is-valid' : ($warning ? 'is-warning' : 'is-invalid');
        $verdictIcon = $ok ? 'bi-check-circle-fill' : ($warning ? 'bi-exclamation-triangle-fill' : 'bi-x-octagon-fill');
        $headline = $ok ? 'VALID â€” Entry Allowed' : $verdict . ' â€” Entry Not Allowed';
        $message = (string) ($scanResult['message'] ?? ($verdictMessages[$verdict] ?? 'Scan result unavailable.'));
    ?>
    <div class="scan-verdict <?= h($verdictClass) ?> mb-4" role="status">
        <span class="scan-verdict-icon" aria-hidden="true"><i class="bi <?= h($verdictIcon) ?>"></i></span>
        <div>
            <h2 class="h5 mb-2"><?= h($headline) ?></h2>
            <p class="mb-1"><?= h($message) ?></p>
            <p class="small mb-0">Examination period: <strong><?= h($selectedPeriodName ?? 'N/A') ?></strong></p>
            <p class="small mb-0">Scanned at (UTC): <?= h((string) ($scanResult['scanned_at'] ?? gmdate('Y-m-d H:i:s'))) ?></p>
            <?php if (!$ok): ?>
                <p class="small mb-0 mt-1"><strong>Result:</strong> Only a VALID scan for the selected examination period is treated as successful entry.</p>
            <?php endif; ?>
        </div>
    </div>

    <?php if (is_array($scanDetails)): ?>
        <?php
            $due = number_format((float) ($scanDetails['amount_due'] ?? 0), 2, '.', '');
            $paid = number_format((float) ($scanDetails['confirmed_paid'] ?? 0), 2, '.', '');
            $balance = number_format(max(((float)$due - (float)$paid), 0), 2, '.', '');
            $payStatus = ((float)$balance <= 0.00001) ? 'paid' : (((float)$paid > 0) ? 'partial' : 'unpaid');
            $yl = (int) ($scanDetails['year_level'] ?? 0);
            $ylMap = [1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year'];
        ?>
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <div class="section-heading">
                    <div>
                        <h2>Verified Permit Details</h2>
                        <p class="section-sub">Details shown after server-side QR validation (no raw QR token displayed).</p>
                    </div>
                </div>
                <div class="info-grid">
                    <div class="info-item"><span class="info-item-label">Student Name</span><span class="info-item-value"><?= h((string) ($scanDetails['student_name'] ?? '')) ?></span></div>
                    <div class="info-item"><span class="info-item-label">Student Number</span><span class="info-item-value"><?= h((string) ($scanDetails['student_number'] ?? '')) ?></span></div>
                    <div class="info-item"><span class="info-item-label">Program / Year / Section</span><span class="info-item-value"><?= h((string) ($scanDetails['program_code'] ?? $scanDetails['program_name'] ?? 'N/A')) ?> / <?= h($ylMap[$yl] ?? 'N/A') ?> / <?= h((string) (($scanDetails['section'] ?? '') !== '' ? $scanDetails['section'] : 'N/A')) ?></span></div>
                    <div class="info-item"><span class="info-item-label">Examination Period</span><span class="info-item-value"><?= h((string) ($scanDetails['period_name'] ?? '')) ?> (<?= h((string) ($scanDetails['school_year'] ?? '')) ?> / <?= h((string) ($scanDetails['semester'] ?? '')) ?>)</span></div>
                    <div class="info-item"><span class="info-item-label">Selected Examination Period</span><span class="info-item-value"><strong><?= h($selectedPeriodName ?? 'N/A') ?></strong></span></div>
                    <div class="info-item"><span class="info-item-label">Permit Number</span><span class="info-item-value"><strong><?= h((string) ($scanDetails['permit_number'] ?? '')) ?></strong></span></div>
                    <div class="info-item"><span class="info-item-label">Payment / Eligibility Status</span><span class="info-item-value"><?= h(scanDetailStatusLabel($payStatus)) ?> (Paid: PHP <?= h($paid) ?> / Balance: PHP <?= h($balance) ?>)</span></div>
                    <div class="info-item"><span class="info-item-label">Scan Result</span><span class="info-item-value"><?= h($verdict) ?></span></div>
                </div>
            </div>
        </div>
    <?php endif; ?>
<?php endif; ?>

<div class="card shadow-sm mb-4">
    <div class="card-body">
        <div class="section-heading">
            <div>
                <h2>Scan Context (Required)</h2>
                <p class="section-sub">Select the examination period before scanning. Server-side validation enforces the selected examination period.</p>
            </div>
        </div>
        <form method="get" action="<?= h(appUrl('teacher/scanner.php')) ?>" class="row g-3 align-items-end">
            <input type="hidden" name="mode" value="<?= h($scanMode) ?>">
            <div class="col-md-8">
                <label class="form-label" for="examination_period_id">Examination Period</label>
                <select class="form-select" id="examination_period_id" name="period_id" onchange="this.form.submit()">
                    <option value="0">Select examination period</option>
                    <?php foreach ($periods as $p): ?>
                        <option value="<?= (int) $p['id'] ?>" <?= $selectedPeriodId === (int) $p['id'] ? 'selected' : '' ?>>
                            <?= h((string) $p['name'] . ' â€” ' . (string) $p['school_year'] . ' / ' . (string) $p['semester'] . ' [' . strtoupper((string) $p['status']) . ']') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4">
                <button type="submit" class="btn btn-outline-primary w-100">Set Period</button>
            </div>
        </form>
    </div>
</div>

<div class="row g-4">
    <?php if ($scanMode === 'camera'): ?>
    <div class="col-lg-8 mx-auto">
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
                <p class="small text-secondary mt-3 mb-0" id="cameraStatus">Initializing camera scanner... If it does not load, use Manual Entry.</p>
                <form method="post" action="<?= h(appUrl('teacher/scanner.php?mode=camera')) ?>" id="scanForm" class="mt-3">
                    <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                    <input type="hidden" name="scan_mode" value="camera">
                    <input type="hidden" name="examination_period_id" value="<?= (int) $selectedPeriodId ?>">
                    <input type="hidden" id="qr_token" name="qr_token" value="">
                </form>
                <div class="mt-3">
                    <a class="btn btn-outline-secondary btn-sm" href="<?= h(appUrl('teacher/scanner.php?mode=manual&period_id=' . $selectedPeriodId)) ?>">Switch to Manual Entry</a>
                </div>
            </div>
        </div>
    </div>
    <?php else: ?>
    <div class="col-lg-8 mx-auto" id="manual-entry">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <div class="section-heading">
                    <div>
                        <h2>Manual Permit Entry</h2>
                        <p class="section-sub">Enter the student's permit number to validate it for the selected examination period.</p>
                    </div>
                </div>
                <form method="post" action="<?= h(appUrl('teacher/scanner.php?mode=manual')) ?>" id="scanForm">
                    <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                    <input type="hidden" name="scan_mode" value="manual">
                    <input type="hidden" name="examination_period_id" value="<?= (int) $selectedPeriodId ?>">
                    <div class="mb-3">
                        <label for="permit_number" class="form-label">Permit Number</label>
                        <input type="text" class="form-control" id="permit_number" name="permit_number" value="<?= h($permitNumberInput ?? '') ?>" autocomplete="off" placeholder="Enter student permit number" required>
                        <div class="form-text">Enter the permit number shown on the student's permit. Raw QR tokens are not required for manual entry.</div>
                    </div>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-shield-check" aria-hidden="true"></i>
                        Validate Permit
                    </button>
                    <a class="btn btn-outline-secondary ms-2" href="<?= h(appUrl('teacher/scanner.php?mode=camera&period_id=' . $selectedPeriodId)) ?>">Switch to Camera Scan</a>
                </form>
                <hr class="my-4">
                <ul class="step-list mb-0">
                    <li>Select the correct examination period before scanning. The server validates the selected period.</li>
                    <li>The same QR permit can be scanned again for a different examination period, but not in a different examination period.</li>
                    <li>Repeated scans in the same valid period are allowed and logged separately.</li>
                    <li>Unpaid or partially paid assessments are rejected.</li>
                    <li>Invalid, expired, revoked, wrong-period, or not-enrolled scans are rejected.</li>
                    <li>Every scan attempt is logged for audit purposes.</li>
                </ul>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if ($scanMode === 'camera'): ?>
<script src="<?= h(appUrl('assets/vendor/html5-qrcode/html5-qrcode.min.js')) ?>"></script>
<script>
(function () {
    var statusEl = document.getElementById('cameraStatus');
    var input = document.getElementById('qr_token');
    var form = document.getElementById('scanForm');
    var periodSel = document.querySelector('input[name="examination_period_id"]');
    if (!window.Html5Qrcode) {
        if (statusEl) statusEl.textContent = 'Camera scanner library could not be loaded. Check your connection or use Manual Entry.';
        return;
    }
    var periodId = periodSel ? parseInt(periodSel.value || '0', 10) : 0;
    if (!periodId) {
        if (statusEl) statusEl.textContent = 'Select an examination period first, then the camera scanner will start.';
        return;
    }
    try {
        var scanner = new Html5Qrcode('qr-reader');
        var last = '';
        if (statusEl) statusEl.textContent = 'Requesting camera access...';
        Html5Qrcode.getCameras().then(function (cameras) {
            if (!cameras || cameras.length === 0) {
                if (statusEl) statusEl.textContent = 'No camera was found on this device. Use Manual Entry below/linked page.';
                return;
            }
            var cameraId = cameras[cameras.length - 1].id; // prefer back/environment camera when available
            if (statusEl) statusEl.textContent = 'Camera ready. Point it at a QR code.';
            scanner.start(
                cameraId,
                {
                    fps: 10,
                    qrbox: { width: 260, height: 260 },
                    aspectRatio: 1.0,
                    experimentalFeatures: { useBarCodeDetectorIfSupported: true }
                },
                function (decodedText) {
                    if (!decodedText || decodedText === last) return;
                    last = decodedText;
                    if (input) input.value = decodedText;
                    if (statusEl) statusEl.textContent = 'QR detected. Submitting for server validation...';
                    scanner.stop().catch(function(){});
                    if (form) form.submit();
                },
                function () { /* ignore scan errors */ }
            ).catch(function (err) {
                var msg = (err && err.name === 'NotAllowedError') ? 'Camera permission was denied. Allow camera access and reload, or use Manual Entry.' : 'Unable to start camera. Use Manual Entry.';
                if (statusEl) statusEl.textContent = msg;
            });
        }).catch(function (err) {
            var msg = (err && err.name === 'NotAllowedError') ? 'Camera permission was denied. Allow camera access and reload, or use Manual Entry.' : 'Camera access unavailable. Use Manual Entry.';
            if (statusEl) statusEl.textContent = msg;
        });
    } catch (e) {
        if (statusEl) statusEl.textContent = 'Camera scanner unavailable. Use Manual Entry.';
    }
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>