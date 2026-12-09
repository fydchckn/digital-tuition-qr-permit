<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('student');

require_once __DIR__ . '/includes/student_helpers.php';
require_once __DIR__ . '/../services/PermitService.php';
require_once __DIR__ . '/../services/QRService.php';

$user = currentUser();
$pdo = getDatabaseConnection();
$profile = studentCurrentProfile($pdo, (int) ($user['id'] ?? 0));

$pageTitle = 'My Exam Permit';
$errors = [];
$messages = [];
$generatedToken = null;
$generatedPermit = null;

function h(?string $value): string {
    return e($value);
}

$selectedAssessmentId = (int) ($_GET['assessment_id'] ?? $_POST['assessment_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = (string) ($_POST['csrf_token'] ?? '');
    $action = trim((string) ($_POST['action'] ?? ''));
    $permitId = (int) ($_POST['permit_id'] ?? 0);

    if (!verifyCsrfToken($csrfToken)) {
        $errors[] = 'Invalid session token. Please refresh and try again.';
    } elseif ($profile === null) {
        $errors[] = 'No student profile is linked to this account.';
    } elseif ($action !== 'generate_qr') {
        $errors[] = 'Invalid action.';
    } elseif ($permitId <= 0) {
        $errors[] = 'Invalid permit.';
    } else {
        // Ownership check: permit must belong to logged-in student.
        $stmt = $pdo->prepare(
            'SELECT p.id, p.assessment_id, p.permit_number, p.status, p.valid_until, a.student_id
             FROM permits p
             INNER JOIN assessments a ON a.id = p.assessment_id
             WHERE p.id = :permit_id AND a.student_id = :student_id
             LIMIT 1'
        );
        $stmt->execute([
            'permit_id' => $permitId,
            'student_id' => (int) $profile['id'],
        ]);
        $ownedPermit = $stmt->fetch();

        if ($ownedPermit === false) {
            $errors[] = 'Permit not found or you do not have access to it.';
        } else {
            $selectedAssessmentId = (int) $ownedPermit['assessment_id'];

            // Check for existing active token to avoid unnecessary regeneration.
            $activeStmt = $pdo->prepare(
                "SELECT id, expires_at FROM qr_tokens WHERE permit_id = :permit_id AND status = 'active' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1"
            );
            $activeStmt->execute(['permit_id' => $permitId]);
            $activeToken = $activeStmt->fetch();

            $regen = (string) ($_POST['regenerate'] ?? '') === '1';
            if ($activeToken !== false && !$regen) {
                $errors[] = 'An active QR token already exists. The raw QR is shown only once when generated. If you lost it, use "Regenerate QR" (this invalidates the previous active token).';
            } else {
                // Safe generation: QRService generates hash-only token and revokes previous active tokens.
                $result = QRService::generateTokenForPermit($pdo, $permitId, (int) ($user['id'] ?? 0));
                if (!empty($result['ok']) && !empty($result['raw_token'])) {
                    $generatedToken = (string) $result['raw_token'];
                    $generatedPermit = $ownedPermit;
                    $messages[] = 'QR token generated. This raw QR token is shown only once. Save or screenshot it now. Regenerating later will invalidate this token.';
                } else {
                    $errors[] = (string) ($result['message'] ?? 'Unable to generate QR token.');
                }
            }
        }
    }
}

$assessments = [];
if ($profile !== null) {
    $stmt = $pdo->prepare(
        'SELECT a.id, a.amount_due, a.status AS assessment_status,
                ep.name AS period_name, ep.school_year, ep.semester, ep.exam_start_date, ep.exam_end_date,
                p.id AS permit_id, p.permit_number, p.status AS permit_status, p.valid_until
         FROM assessments a
         INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
         LEFT JOIN permits p ON p.assessment_id = a.id
         WHERE a.student_id = :student_id
         ORDER BY ep.exam_start_date DESC, a.id DESC'
    );
    $stmt->execute(['student_id' => (int) $profile['id']]);
    $assessments = $stmt->fetchAll();
}

$selected = null;
$eligibility = null;
$activeTokenRow = null;
if ($profile !== null && $selectedAssessmentId > 0) {
    $stmt = $pdo->prepare(
        'SELECT a.id, a.student_id, a.amount_due, a.status AS assessment_status,
                ep.name AS period_name, ep.school_year, ep.semester, ep.exam_start_date, ep.exam_end_date,
                p.id AS permit_id, p.permit_number, p.status AS permit_status, p.valid_until, p.issued_at
         FROM assessments a
         INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
         LEFT JOIN permits p ON p.assessment_id = a.id
         WHERE a.id = :assessment_id AND a.student_id = :student_id
         LIMIT 1'
    );
    $stmt->execute([
        'assessment_id' => $selectedAssessmentId,
        'student_id' => (int) $profile['id'],
    ]);
    $selected = $stmt->fetch();
    if ($selected === false) {
        $selected = null;
        $errors[] = 'Assessment not found or you do not have access to it.';
    } else {
        $eligibility = PermitService::evaluateEligibility($pdo, (int) $selected['id']);
        if (!empty($selected['permit_id'])) {
            $tokStmt = $pdo->prepare(
                "SELECT id, status, expires_at, used_at, created_at
                 FROM qr_tokens
                 WHERE permit_id = :permit_id
                 ORDER BY id DESC LIMIT 1"
            );
            $tokStmt->execute(['permit_id' => (int) $selected['permit_id']]);
            $activeTokenRow = $tokStmt->fetch();
            if ($activeTokenRow === false) {
                $activeTokenRow = null;
            }
        }
    }
}

require __DIR__ . '/../includes/header.php';
?>
<div class="page-heading">
    <div>
        <h1 class="page-heading-title">My Exam Permit</h1>
        <p class="page-heading-subtitle">View your permit status and QR code for issued permits.</p>
    </div>
    <a class="btn btn-outline-secondary" href="<?= h(appUrl('student/index.php')) ?>">
        <i class="bi bi-arrow-left" aria-hidden="true"></i>
        Back to Dashboard
    </a>
</div>

<?php if ($profile === null): ?>
    <div class="alert alert-warning app-alert" role="alert">
        <i class="bi bi-exclamation-triangle-fill app-alert-icon" aria-hidden="true"></i>
        <span>No student profile is linked to this account yet. Please contact the administrator.</span>
    </div>
    <?php require __DIR__ . '/../includes/footer.php'; ?>
    <?php exit; ?>
<?php endif; ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger app-alert" role="alert">
        <i class="bi bi-exclamation-octagon-fill app-alert-icon" aria-hidden="true"></i>
        <span><?= h($err) ?></span>
    </div>
<?php endforeach; ?>
<?php foreach ($messages as $msg): ?>
    <div class="alert alert-success app-alert" role="alert">
        <i class="bi bi-check-circle-fill app-alert-icon" aria-hidden="true"></i>
        <span><?= h($msg) ?></span>
    </div>
<?php endforeach; ?>

<?php if ($generatedToken !== null && $generatedPermit !== null): ?>
    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <div class="row g-4 align-items-center">
                <div class="col-md-5">
                    <div class="qr-panel">
                        <div id="qrcode"></div>
                        <span class="verify-stamp">
                            <i class="bi bi-shield-check" aria-hidden="true"></i>
                            Shown once — save now
                        </span>
                    </div>
                </div>
                <div class="col-md-7">
                    <div class="section-heading">
                        <div>
                            <h2>Your QR Code</h2>
                            <p class="section-sub">Permit #<?= h((string) $generatedPermit['permit_number']) ?></p>
                        </div>
                    </div>
                    <p class="text-secondary">Present this QR code to the proctor on exam day. Do not share this token. It will not be shown again after you leave this page.</p>
                    <div class="mb-3">
                        <span class="info-item-label">Raw token (save now)</span>
                        <code id="rawTokenText" class="d-block text-break"><?= h($generatedToken) ?></code>
                    </div>
                    <p class="small text-danger mb-0">
                        <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
                        Warning: regenerating a QR token invalidates the previous active token.
                    </p>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="card shadow-sm table-card mb-4">
    <div class="card-header bg-white">
        <div class="section-heading mb-0">
            <div>
                <h2>Assessments / Permit Status</h2>
                <p class="section-sub">An overview of permits tied to each assessment.</p>
            </div>
            <span class="badge rounded-pill text-bg-light"><?= e((string) count($assessments)) ?> record(s)</span>
        </div>
    </div>
    <?php if (empty($assessments)): ?>
        <div class="card-body">
            <p class="app-empty-state mb-0">
                <i class="bi bi-inbox" aria-hidden="true"></i>
                No assessments found.
            </p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Period</th>
                        <th>Exam Date</th>
                        <th>Assessment</th>
                        <th>Permit</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($assessments as $a): ?>
                    <tr>
                        <td>
                            <span class="fw-semibold"><?= h((string) $a['period_name']) ?></span><br>
                            <small class="text-secondary"><?= h((string) $a['school_year']) ?> / <?= h((string) $a['semester']) ?></small>
                        </td>
                        <td><?= h((string) $a['exam_start_date']) ?></td>
                        <td><?= h(studentAssessmentStatusLabel((string) $a['assessment_status'])) ?></td>
                        <td>
                            <?php if (!empty($a['permit_id'])): ?>
                                <span class="badge text-bg-success"><?= h(ucfirst((string) $a['permit_status'])) ?></span>
                                <br><small class="text-secondary"><?= h((string) $a['permit_number']) ?></small>
                            <?php else: ?>
                                <span class="text-secondary">No permit issued</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <a class="btn btn-sm btn-outline-primary" href="<?= h(appUrl('student/permit.php?assessment_id=' . urlencode((string) $a['id']))) ?>">View</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($selected !== null): ?>
    <div class="card shadow-sm permit-card">
        <div class="card-body">
            <div class="section-heading">
                <div>
                    <h2>Permit Details</h2>
                    <p class="section-sub">Validity, eligibility, and QR generation for this assessment.</p>
                </div>
                <?php if (!empty($selected['permit_id'])): ?>
                    <span class="badge rounded-pill text-bg-success"><?= h((string) $selected['permit_number']) ?></span>
                <?php endif; ?>
            </div>

            <div class="info-grid mb-3">
                <div class="info-item">
                    <span class="info-item-label">Examination Period</span>
                    <span class="info-item-value"><?= h((string) $selected['period_name']) ?></span>
                </div>
                <div class="info-item">
                    <span class="info-item-label">School Year / Sem</span>
                    <span class="info-item-value"><?= h((string) $selected['school_year']) ?> / <?= h((string) $selected['semester']) ?></span>
                </div>
                <div class="info-item">
                    <span class="info-item-label">Exam Date</span>
                    <span class="info-item-value"><?= h((string) $selected['exam_start_date']) ?> to <?= h((string) $selected['exam_end_date']) ?></span>
                </div>
                <div class="info-item">
                    <span class="info-item-label">Assessment Status</span>
                    <span class="info-item-value"><?= h(studentAssessmentStatusLabel((string) $selected['assessment_status'])) ?></span>
                </div>
                <div class="info-item">
                    <span class="info-item-label">Permit Status</span>
                    <span class="info-item-value">
                        <?php if (!empty($selected['permit_id'])): ?>
                            <?= h(ucfirst((string) $selected['permit_status'])) ?>
                        <?php else: ?>
                            No permit issued
                        <?php endif; ?>
                    </span>
                </div>
            </div>

            <?php if (is_array($eligibility)): ?>
                <?php if (!empty($eligibility['eligible'])): ?>
                    <div class="scan-verdict is-valid mb-3" role="status">
                        <span class="scan-verdict-icon" aria-hidden="true"><i class="bi bi-check-circle-fill"></i></span>
                        <div>
                            <strong>Eligible for permit issuance.</strong>
                        </div>
                    </div>
                <?php else: ?>
                    <div class="scan-verdict is-warning mb-3" role="status">
                        <span class="scan-verdict-icon" aria-hidden="true"><i class="bi bi-exclamation-triangle-fill"></i></span>
                        <div>
                            <strong>Not eligible for permit issuance.</strong>
                            <?php if (!empty($eligibility['reasons'])): ?>
                                <ul class="mb-0 mt-2">
                                    <?php foreach (($eligibility['reasons'] ?? []) as $reason): ?>
                                        <li><?= h((string) $reason) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>

            <?php if (empty($selected['permit_id'])): ?>
                <div class="alert alert-info app-alert mb-0" role="alert">
                    <i class="bi bi-info-circle-fill app-alert-icon" aria-hidden="true"></i>
                    <span>
                        No permit has been issued for this assessment yet.
                        <?php if (($selected['assessment_status'] ?? '') === 'unpaid'): ?>
                            You are currently unpaid.
                        <?php elseif (($selected['assessment_status'] ?? '') === 'partial'): ?>
                            You are partially paid.
                        <?php endif; ?>
                        Permits are issued by authorized staff only.
                    </span>
                </div>
            <?php elseif ((string) $selected['permit_status'] !== 'issued'): ?>
                <div class="alert alert-warning app-alert mb-0" role="alert">
                    <i class="bi bi-exclamation-triangle-fill app-alert-icon" aria-hidden="true"></i>
                    <span>This permit is not active (status: <?= h((string) $selected['permit_status']) ?>). Please contact authorized staff.</span>
                </div>
            <?php else: ?>
                <?php
                    $hasActiveToken = is_array($activeTokenRow)
                        && (string) ($activeTokenRow['status'] ?? '') === 'active'
                        && !empty($activeTokenRow['expires_at'])
                        && (string) $activeTokenRow['expires_at'] > gmdate('Y-m-d H:i:s');
                ?>
                <?php if ($hasActiveToken): ?>
                    <div class="alert alert-info app-alert" role="alert">
                        <i class="bi bi-info-circle-fill app-alert-icon" aria-hidden="true"></i>
                        <span>
                            An active QR token exists for this permit (expires: <?= h((string) $activeTokenRow['expires_at']) ?> UTC).
                            The raw QR token is shown only once at generation and cannot be retrieved again.
                        </span>
                    </div>
                    <form method="post" action="<?= h(appUrl('student/permit.php?assessment_id=' . urlencode((string) $selected['id']))) ?>" onsubmit="return confirm('Regenerate QR token? This will invalidate the previous active token. Continue?');">
                        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                        <input type="hidden" name="action" value="generate_qr">
                        <input type="hidden" name="permit_id" value="<?= h((string) $selected['permit_id']) ?>">
                        <input type="hidden" name="assessment_id" value="<?= h((string) $selected['id']) ?>">
                        <input type="hidden" name="regenerate" value="1">
                        <button type="submit" class="btn btn-warning">
                            <i class="bi bi-arrow-repeat" aria-hidden="true"></i>
                            Regenerate QR (Invalidates Previous)
                        </button>
                    </form>
                <?php else: ?>
                    <div class="alert alert-secondary app-alert" role="alert">
                        <i class="bi bi-qr-code app-alert-icon" aria-hidden="true"></i>
                        <span>
                            No active QR token found for this issued permit. You can generate one now.
                            The raw QR token will be shown only once.
                        </span>
                    </div>
                    <form method="post" action="<?= h(appUrl('student/permit.php?assessment_id=' . urlencode((string) $selected['id']))) ?>">
                        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                        <input type="hidden" name="action" value="generate_qr">
                        <input type="hidden" name="permit_id" value="<?= h((string) $selected['permit_id']) ?>">
                        <input type="hidden" name="assessment_id" value="<?= h((string) $selected['id']) ?>">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-qr-code" aria-hidden="true"></i>
                            Generate QR Code
                        </button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($generatedToken !== null): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
(function () {
    var el = document.getElementById('qrcode');
    var token = <?= json_encode($generatedToken) ?>;
    if (el && token && window.QRCode) {
        new QRCode(el, { text: token, width: 220, height: 220 });
    }
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
