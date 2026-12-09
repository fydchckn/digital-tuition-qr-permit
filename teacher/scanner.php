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
$selectedSessionId = (int) ($_POST['exam_session_id'] ?? $_GET['session_id'] ?? 0);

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

$periodsStmt = $pdo->query(
    "SELECT id, name, school_year, semester, status
     FROM examination_periods
     WHERE status IN ('open','closed','draft','completed')
     ORDER BY exam_start_date DESC, id DESC"
);
$periods = $periodsStmt->fetchAll();

$sessions = [];
if ($selectedPeriodId > 0) {
    $sessStmt = $pdo->prepare(
        'SELECT id, session_name, exam_date, start_time, end_time, is_active
         FROM exam_sessions
         WHERE examination_period_id = :pid
         ORDER BY is_active DESC, exam_date ASC, start_time ASC, session_name ASC, id ASC'
    );
    $sessStmt->execute(['pid' => $selectedPeriodId]);
    $sessions = $sessStmt->fetchAll();
}

$selectedSessionName = null;
foreach ($sessions as $sess) {
    if ((int) $sess['id'] === $selectedSessionId) {
        $selectedSessionName = (string) $sess['session_name'];
        break;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = (string) ($_POST['csrf_token'] ?? '');
    $tokenInput = trim((string) ($_POST['qr_token'] ?? ''));

    if (!verifyCsrfToken($csrfToken)) {
        $errors[] = 'Invalid session token. Please refresh and try again.';
    } elseif ($selectedPeriodId <= 0) {
        $errors[] = 'Please select an examination period.';
    } elseif ($selectedSessionId <= 0) {
        $errors[] = 'Please select the exam session (subject) before scanning.';
    } elseif ($tokenInput === '') {
        $errors[] = 'Please scan or enter a QR token.';
    } else {
        $context = [
            'ip_address' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'user_agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            'examination_period_id' => $selectedPeriodId,
            'exam_session_id' => $selectedSessionId,
        ];
        $scanResult = QRService::validateAndRecordScan($pdo, $tokenInput, (int) ($user['id'] ?? 0), $context);
        if (is_array($scanResult) && !empty($scanResult['exam_session_name'])) {
            $selectedSessionName = (string) $scanResult['exam_session_name'];
        }

        $permitId = (int) ($scanResult['permit_id'] ?? 0);
        if ($permitId > 0) {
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
            $scanDetails = $detailStmt->fetch();
            if ($scanDetails === false) {
                $scanDetails = null;
            }
        }
    }
}

$verdictMessages = [
    'VALID' => 'Valid permit for this exam session. Entry allowed.',
    'ALREADY_SCANNED' => 'This permit was already scanned for this exam session.',
    'ALREADY_USED' => 'This QR token was already used (legacy one-time rule).',
    'EXPIRED' => 'This permit/QR token is expired.',
    'REVOKED' => 'This permit/QR token has been revoked.',
    'UNPAID' => 'No confirmed payment has been recorded.',
    'PARTIAL' => 'Payment is partial. Required payment not completed.',
    'WRONG_PERIOD' => 'This QR/session is not valid for the selected period/session/window.',
    'NOT_FOUND' => 'QR token not found or invalid.',
    'NOT_ENROLLED' => 'Student is not enrolled/active.',
    'CANCELLED' => 'Assessment is cancelled.',
];

require __DIR__ . '/../includes/header.php';
?>
<div class="page-heading">
    <div>
        <h1 class="page-heading-title">Teacher QR Scanner</h1>
        <p class="page-heading-subtitle">Select the exam session, then scan a student permit QR. The same permit can be valid for different sessions but only once per session.</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a class="btn <?= $scanMode === 'camera' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= h(appUrl('teacher/scanner.php?mode=camera&period_id=' . $selectedPeriodId . '&session_id=' . $selectedSessionId)) ?>">
            <i class="bi bi-camera-video" aria-hidden="true"></i> Open Scanner
        </a>
        <a class="btn <?= $scanMode === 'manual' ? 'btn-primary' : 'btn-outline-primary' ?>" href="<?= h(appUrl('teacher/scanner.php?mode=manual&period_id=' . $selectedPeriodId . '&session_id=' . $selectedSessionId)) ?>">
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
        $headline = $ok ? 'VALID — Entry Allowed' : $verdict . ' — Entry Not Allowed';
        $message = (string) ($scanResult['message'] ?? ($verdictMessages[$verdict] ?? 'Scan result unavailable.'));
    ?>
    <div class="scan-verdict <?= h($verdictClass) ?> mb-4" role="status">
        <span class="scan-verdict-icon" aria-hidden="true"><i class="bi <?= h($verdictIcon) ?>"></i></span>
        <div>
            <h2 class="h5 mb-2"><?= h($headline) ?></h2>
            <p class="mb-1"><?= h($message) ?></p>
            <p class="small mb-0">Exam session: <strong><?= h($selectedSessionName ?? 'N/A') ?></strong></p>
            <p class="small mb-0">Scanned at (UTC): <?= h((string) ($scanResult['scanned_at'] ?? gmdate('Y-m-d H:i:s'))) ?></p>
            <?php if (!$ok): ?>
                <p class="small mb-0 mt-1"><strong>Result:</strong> Only a VALID scan for the selected exam session is treated as successful entry.</p>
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
                    <div class="info-item"><span class="info-item-label">Selected Exam Session</span><span class="info-item-value"><strong><?= h($selectedSessionName ?? 'N/A') ?></strong></span></div>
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
                <p class="section-sub">Select the examination period and the specific exam session before scanning. Server validation enforces the selected session.</p>
            </div>
        </div>
        <form method="get" action="<?= h(appUrl('teacher/scanner.php')) ?>" class="row g-3 align-items-end">
            <input type="hidden" name="mode" value="<?= h($scanMode) ?>">
            <div class="col-md-5">
                <label class="form-label" for="examination_period_id">Examination Period</label>
                <select class="form-select" id="examination_period_id" name="period_id" onchange="this.form.submit()">
                    <option value="0">Select examination period</option>
                    <?php foreach ($periods as $p): ?>
                        <option value="<?= (int) $p['id'] ?>" <?= $selectedPeriodId === (int) $p['id'] ? 'selected' : '' ?>>
                            <?= h((string) $p['name'] . ' — ' . (string) $p['school_year'] . ' / ' . (string) $p['semester'] . ' [' . strtoupper((string) $p['status']) . ']') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-5">
                <label class="form-label" for="exam_session_id">Exam Session (Subject)</label>
                <select class="form-select" id="exam_session_id" name="session_id" <?= $selectedPeriodId <= 0 ? 'disabled' : '' ?>>
                    <option value="0"><?= $selectedPeriodId > 0 ? 'Select exam session' : 'Select a period first' ?></option>
                    <?php foreach ($sessions as $sess): ?>
                        <?php
                            $label = (string) $sess['session_name'];
                            if (!empty($sess['exam_date'])) { $label .= ' (' . (string) $sess['exam_date'] . ')'; }
                            if ((int) $sess['is_active'] !== 1) { $label .= ' [INACTIVE]'; }
                        ?>
                        <option value="<?= (int) $sess['id'] ?>" <?= $selectedSessionId === (int) $sess['id'] ? 'selected' : '' ?>><?= h($label) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($selectedPeriodId > 0 && empty($sessions)): ?>
                    <div class="form-text text-danger">No exam sessions configured for this period. Ask admin to add sessions.</div>
                <?php endif; ?>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-outline-primary w-100">Set Session</button>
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
                <p class="small text-secondary mt-3 mb-0" id="cameraStatus">Camera scanner will load if the library is available. If not, use Manual Entry.</p>
                <form method="post" action="<?= h(appUrl('teacher/scanner.php?mode=camera')) ?>" id="scanForm" class="mt-3">
                    <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                    <input type="hidden" name="scan_mode" value="camera">
                    <input type="hidden" name="examination_period_id" value="<?= (int) $selectedPeriodId ?>">
                    <input type="hidden" name="exam_session_id" value="<?= (int) $selectedSessionId ?>">
                    <input type="hidden" id="qr_token" name="qr_token" value="">
                </form>
                <div class="mt-3">
                    <a class="btn btn-outline-secondary btn-sm" href="<?= h(appUrl('teacher/scanner.php?mode=manual&period_id=' . $selectedPeriodId . '&session_id=' . $selectedSessionId)) ?>">Switch to Manual Entry</a>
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
                        <h2>Manual Token Entry</h2>
                        <p class="section-sub">Paste or type a QR token to validate it for the selected exam session.</p>
                    </div>
                </div>
                <form method="post" action="<?= h(appUrl('teacher/scanner.php?mode=manual')) ?>" id="scanForm">
                    <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                    <input type="hidden" name="scan_mode" value="manual">
                    <input type="hidden" name="examination_period_id" value="<?= (int) $selectedPeriodId ?>">
                    <input type="hidden" name="exam_session_id" value="<?= (int) $selectedSessionId ?>">
                    <div class="mb-3">
                        <label for="qr_token" class="form-label">QR Token</label>
                        <input type="text" class="form-control" id="qr_token" name="qr_token" value="" autocomplete="off" required>
                        <div class="form-text">Enter the scanned QR token value. The raw token is not displayed after validation.</div>
                    </div>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-shield-check" aria-hidden="true"></i>
                        Validate QR
                    </button>
                    <a class="btn btn-outline-secondary ms-2" href="<?= h(appUrl('teacher/scanner.php?mode=camera&period_id=' . $selectedPeriodId . '&session_id=' . $selectedSessionId)) ?>">Switch to Camera Scan</a>
                </form>
                <hr class="my-4">
                <ul class="step-list mb-0">
                    <li>Select the correct exam session before scanning. The server validates the selected session.</li>
                    <li>The same QR permit can be valid for different exam sessions, but only once per session.</li>
                    <li>Duplicate scan for the same session is flagged as <strong>ALREADY_SCANNED</strong>.</li>
                    <li>Unpaid or partially paid assessments are rejected.</li>
                    <li>Invalid, expired, revoked, wrong-period/session, or not-enrolled scans are rejected.</li>
                    <li>Every scan attempt is logged for audit purposes.</li>
                </ul>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if ($scanMode === 'camera'): ?>
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
(function () {
    var statusEl = document.getElementById('cameraStatus');
    var input = document.getElementById('qr_token');
    var form = document.getElementById('scanForm');
    var periodSel = document.querySelector('input[name="examination_period_id"]');
    var sessionSel = document.querySelector('input[name="exam_session_id"]');
    if (!window.Html5Qrcode) {
        if (statusEl) statusEl.textContent = 'Camera scanner library unavailable. Use Manual Entry.';
        return;
    }
    var periodId = periodSel ? parseInt(periodSel.value || '0', 10) : 0;
    var sessionId = sessionSel ? parseInt(sessionSel.value || '0', 10) : 0;
    if (!periodId || !sessionId) {
        if (statusEl) statusEl.textContent = 'Select examination period and exam session first, then scan.';
        return;
    }
    try {
        var scanner = new Html5Qrcode('qr-reader');
        var last = '';
        Html5Qrcode.getCameras().then(function (cameras) {
            if (!cameras || cameras.length === 0) {
                if (statusEl) statusEl.textContent = 'No camera found. Use Manual Entry.';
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
                if (statusEl) statusEl.textContent = 'Unable to start camera. Use Manual Entry.';
            });
        }).catch(function () {
            if (statusEl) statusEl.textContent = 'Camera access unavailable. Use Manual Entry.';
        });
    } catch (e) {
        if (statusEl) statusEl.textContent = 'Camera scanner unavailable. Use Manual Entry.';
    }
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>