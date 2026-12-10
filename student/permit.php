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
    } elseif ($action === 'issue_and_generate_qr') {
        $selectedAssessmentId = (int) ($_POST['assessment_id'] ?? 0);
        $ownStmt = $pdo->prepare('SELECT id, student_id FROM assessments WHERE id = :id AND student_id = :student_id LIMIT 1');
        $ownStmt->execute(['id' => $selectedAssessmentId, 'student_id' => (int) $profile['id']]);
        $ownedAssessment = $ownStmt->fetch();
        if ($ownedAssessment === false) {
            $errors[] = 'Assessment not found or you do not have access to it.';
        } else {
            $issue = PermitService::issuePermit($pdo, $selectedAssessmentId, (int) ($user['id'] ?? 0), null, null);
            $permitRow = is_array($issue['permit'] ?? null) ? $issue['permit'] : null;
            $issuedPermitId = (int) ($permitRow['id'] ?? 0);
            if (empty($issue['ok']) || $issuedPermitId <= 0) {
                $reasons = is_array($issue['reasons'] ?? null) ? $issue['reasons'] : [];
                $errors[] = (string) ($issue['message'] ?? 'Unable to issue permit.');
                foreach ($reasons as $reason) {
                    $r = trim((string) $reason);
                    if ($r !== '' && $r !== (string) ($issue['message'] ?? '')) { $errors[] = $r; }
                }
            } else {
                $activeStmt = $pdo->prepare("SELECT id, expires_at FROM qr_tokens WHERE permit_id = :permit_id AND status = 'active' AND expires_at > UTC_TIMESTAMP() ORDER BY id DESC LIMIT 1");
                $activeStmt->execute(['permit_id' => $issuedPermitId]);
                $activeToken = $activeStmt->fetch();
                $regen = (string) ($_POST['regenerate'] ?? '') === '1';
                if ($activeToken !== false && !$regen) {
                    $messages[] = (string) ($issue['message'] ?? 'Permit is available.');
                    $errors[] = 'An active QR token already exists. The raw QR is shown only once when generated. If you lost it, use "Regenerate QR" (this invalidates the previous active token).';
                } else {
                    $result = QRService::generateTokenForPermit($pdo, $issuedPermitId, (int) ($user['id'] ?? 0));
                    if (!empty($result['ok']) && !empty($result['raw_token'])) {
                        $generatedToken = (string) $result['raw_token'];
                        $generatedPermit = $permitRow;
                        $messages[] = 'Permit is ready. QR token generated. This raw QR token is shown only once. Save or screenshot it now. Regenerating later will invalidate this token.';
                    } else {
                        $errors[] = (string) ($result['message'] ?? 'Permit was issued but QR token could not be generated.');
                    }
                }
            }
        }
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
                        <div id="qrcode" aria-label="Exam permit QR code"></div>
                        <div id="qrcodeError" class="alert alert-danger mt-3 mb-0 d-none" role="alert"></div>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="downloadQrBtn" disabled>
                            <i class="bi bi-download" aria-hidden="true"></i>
                            Save QR image
                        </button>
                        <span class="verify-stamp mt-2">
                            <i class="bi bi-shield-check" aria-hidden="true"></i>
                            Scan this QR at exam entry
                        </span>
                    </div>
                </div>
                <div class="col-md-7">
                    <div class="section-heading">
                        <div>
                            <h2>Your QR Code</h2>
                            <p class="section-sub">Present this code for verification.</p>
                        </div>
                    </div>
                    <div class="info-grid mb-3">
                        <div class="info-item">
                            <span class="info-item-label">Permit Number</span>
                            <span class="info-item-value"><strong><?= h((string) $generatedPermit['permit_number']) ?></strong></span>
                        </div>
                        <div class="info-item">
                            <span class="info-item-label">Permit Status</span>
                            <span class="info-item-value"><?= h(ucfirst((string) ($generatedPermit['status'] ?? 'issued'))) ?></span>
                        </div>
                    </div>
                    <p class="text-secondary">Present this QR code to the proctor on exam day. The QR contains a secure verification token (not your permit number). The token is not shown as text.</p>
                    <p class="small text-secondary mb-1">This same QR permit is verified for the selected <strong>examination period</strong>. It can be scanned successfully only <strong>once per examination period</strong>. It may be scanned again in a different examination period when you are eligible.</p>
                    <p class="small text-danger mb-0">
                        <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
                        If you regenerate the QR, the previous active QR token is invalidated.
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
                        <?php if (empty($eligibility['eligible'])): ?>Permits can be generated only when eligibility requirements are met.<?php endif; ?>
                    </span>
                </div>
                <?php if (!empty($eligibility['eligible'])): ?>
                    <form method="post" action="<?= h(appUrl('student/permit.php?assessment_id=' . urlencode((string) $selected['id']))) ?>" data-confirm="Generate your exam permit QR now? The raw QR token will be shown only once." data-confirm-title="Generate QR Permit" data-confirm-ok="Generate QR" data-confirm-variant="btn-primary">
                        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                        <input type="hidden" name="action" value="issue_and_generate_qr">
                        <input type="hidden" name="assessment_id" value="<?= h((string) $selected['id']) ?>">
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-qr-code" aria-hidden="true"></i>
                            Generate QR Permit
                        </button>
                    </form>
                <?php endif; ?>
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
                            An active QR code is already set for this permit. For security, the QR is shown only once when generated and cannot be retrieved again.
                            If you lost it, regenerate it (this invalidates the previous QR).
                        </span>
                    </div>
                    <form method="post" action="<?= h(appUrl('student/permit.php?assessment_id=' . urlencode((string) $selected['id']))) ?>" data-confirm="Regenerate QR token? This will invalidate the previous active token. Continue?" data-confirm-title="Regenerate QR Token" data-confirm-ok="Regenerate QR" data-confirm-variant="btn-warning">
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
                    <?php
                        $permitWindowStart = null;
                        $permitWindowEnd = null;
                        $permitWindowOpen = true;
                        $pw = $pdo->prepare(
                            'SELECT ep.exam_start_date, ep.exam_end_date, ep.permit_validity_start_date, ep.permit_validity_end_date,
                                    p.issued_at, p.valid_until
                             FROM assessments a
                             INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
                             LEFT JOIN permits p ON p.assessment_id = a.id AND p.id = :permit_id
                             WHERE a.id = :id LIMIT 1'
                        );
                        $pw->execute(['id' => (int) $selected['id'], 'permit_id' => (int) $selected['permit_id']]);
                        $pwRow = $pw->fetch();
                        if (is_array($pwRow)) {
                            $permitWindowStart = trim((string) ($pwRow['permit_validity_start_date'] ?? ''));
                            $permitWindowEnd = trim((string) ($pwRow['permit_validity_end_date'] ?? ''));
                            if ($permitWindowStart === '' || $permitWindowEnd === '') {
                                // No explicit QR scanning window: use the permit's own validity dates.
                                $permitWindowStart = !empty($pwRow['issued_at']) ? substr((string) $pwRow['issued_at'], 0, 10) : trim((string) ($pwRow['exam_start_date'] ?? ''));
                                $permitWindowEnd = !empty($pwRow['valid_until']) ? substr((string) $pwRow['valid_until'], 0, 10) : trim((string) ($pwRow['exam_end_date'] ?? ''));
                            }
                            $startTs = $permitWindowStart !== '' ? ($permitWindowStart . ' 00:00:00') : null;
                            $endTs = $permitWindowEnd !== '' ? ($permitWindowEnd . ' 23:59:59') : null;
                            $nowUtc = gmdate('Y-m-d H:i:s');
                            $permitWindowOpen = ($startTs === null || $nowUtc >= $startTs) && ($endTs === null || $nowUtc <= $endTs);
                        }
                    ?>
                    <div class="alert alert-secondary app-alert" role="alert">
                        <i class="bi bi-qr-code app-alert-icon" aria-hidden="true"></i>
                        <span>
                            No active QR code found for this issued permit. You can generate your QR now.
                            The QR will be shown only once (save or screenshot it). The same QR can be scanned once per examination period and is accepted from <?= h((string) ($permitWindowStart ?? '')) ?> through <?= h((string) ($permitWindowEnd ?? '')) ?>.
                        </span>
                    </div>
                    <?php if (!$permitWindowOpen && $permitWindowStart !== ''): ?>
                        <div class="alert alert-info app-alert" role="status">
                            <i class="bi bi-info-circle-fill app-alert-icon" aria-hidden="true"></i>
                            <span>
                                <strong>Early QR generation is allowed.</strong>
                                You can generate your QR now. Scanner verification accepts it from <?= h($permitWindowStart) ?> through <?= h((string) ($permitWindowEnd ?? '')) ?>.
                            </span>
                        </div>
                    <?php endif; ?>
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
<script src="<?= e(appUrl('assets/js/qrcode.min.js')) ?>"></script>
<script>
(function () {
    var el = document.getElementById('qrcode');
    var err = document.getElementById('qrcodeError');
    var downloadBtn = document.getElementById('downloadQrBtn');
    var token = <?= json_encode($generatedToken) ?>;
    function showErr(msg) {
        if (err) { err.textContent = msg; err.classList.remove('d-none'); }
        if (el) { el.innerHTML = ''; }
        if (downloadBtn) { downloadBtn.disabled = true; }
    }
    if (!el) { return; }
    if (!token) { showErr('Unable to generate QR code: missing secure token. Please go back and click “Generate QR Token” again.'); return; }
    if (!window.QRCode) { showErr('Unable to display the QR code because the QR library could not load. Please refresh the page.'); return; }
    try {
        el.innerHTML = '';
        new QRCode(el, {
            text: token,
            width: 300,
            height: 300,
            correctLevel: QRCode.CorrectLevel.H,
            colorDark: '#000000',
            colorLight: '#ffffff'
        });
        if (!el.querySelector('img') && !el.querySelector('canvas')) {
            showErr('The QR code could not be rendered. Please regenerate the QR token.');
            return;
        }
        if (downloadBtn) {
            downloadBtn.disabled = false;
            downloadBtn.addEventListener('click', function () {
                var img = el.querySelector('img');
                var canvas = el.querySelector('canvas');
                var dataUrl = img && img.src ? img.src : (canvas ? canvas.toDataURL('image/png') : '');
                if (!dataUrl) { return; }
                var link = document.createElement('a');
                link.href = dataUrl;
                link.download = 'exam-permit-qr-<?= h((string) ($generatedPermit['permit_number'] ?? 'permit')) ?>.png';
                document.body.appendChild(link);
                link.click();
                document.body.removeChild(link);
            });
        }
    } catch (e) {
        showErr('The QR code could not be rendered. Please regenerate the QR token.');
    }
})();
</script>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
