<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('cashier');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/PaymentService.php';
require_once __DIR__ . '/../services/ReceiptService.php';
require_once __DIR__ . '/../services/PermitService.php';

$user = currentUser();
$pdo = getDatabaseConnection();

$pageTitle = 'Cashier - Payments';
$errors = [];
$flash = $_SESSION['cashier_flash'] ?? null;
unset($_SESSION['cashier_flash']);

function h(?string $value): string {
    return e($value);
}
function money_fmt($n): string { return number_format((float)$n, 2); }
function pay_status_badge(string $status): string {
    return match($status) {
        'confirmed' => 'success',
        'pending' => 'warning',
        'failed' => 'danger',
        'refunded' => 'secondary',
        'voided' => 'dark',
        default => 'secondary',
    };
}
function pay_status_label(string $status): string {
    return match($status) {
        'confirmed' => 'Confirmed (Paid)',
        'pending' => 'Pending (Awaiting Confirmation)',
        'failed' => 'Failed (Not Paid)',
        'refunded' => 'Refunded',
        'voided' => 'Voided',
        default => ucfirst($status),
    };
}

$allowedMethods = [
    'cash' => 'Cash',
    'gcash' => 'GCash',
    'maya' => 'Maya',
    'card' => 'Card',
    'bank_transfer' => 'Bank Transfer',
    'other' => 'Other',
];

$studentQuery = trim((string) ($_GET['q'] ?? $_POST['q'] ?? $_GET['student_number'] ?? $_POST['student_number'] ?? ''));
$selectedAssessmentId = (int) ($_POST['assessment_id'] ?? 0);
$amountInput = trim((string) ($_POST['amount'] ?? ''));
$paymentMethod = trim((string) ($_POST['payment_method'] ?? 'cash'));
$remarksInput = trim((string) ($_POST['remarks'] ?? ''));

// Payment search/audit filters (read-only)
$paySearch = trim((string) ($_GET['pay_q'] ?? ''));
$payStatus = trim((string) ($_GET['pay_status'] ?? ''));
$payMethod = trim((string) ($_GET['pay_method'] ?? ''));
$payDate = trim((string) ($_GET['pay_date'] ?? ''));

$student = null;
$studentMatches = [];
$assessments = [];

// Single-use form submission token for cashier payment POST (separate from CSRF).
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['cashier_submit_token'] = bin2hex(random_bytes(32));
}
$cashierSubmitToken = (string) ($_SESSION['cashier_submit_token'] ?? '');
if ($cashierSubmitToken === '') {
    $_SESSION['cashier_submit_token'] = bin2hex(random_bytes(32));
    $cashierSubmitToken = (string) $_SESSION['cashier_submit_token'];
}

if ($studentQuery !== '') {
    $stmt = $pdo->prepare(
        'SELECT sp.id, sp.user_id, sp.student_number, sp.year_level, sp.section,
                u.full_name, u.email, u.status AS user_status,
                p.code AS program_code, p.name AS program_name
         FROM student_profiles sp
         INNER JOIN users u ON u.id = sp.user_id
         LEFT JOIN programs p ON p.id = sp.program_id
         WHERE sp.student_number = :exact
            OR u.full_name LIKE :like
            OR sp.section LIKE :like
            OR sp.student_number LIKE :like
         ORDER BY (sp.student_number = :exact2) DESC, u.full_name ASC
         LIMIT 15'
    );
    $like = '%' . $studentQuery . '%';
    $stmt->execute(['exact' => $studentQuery, 'exact2' => $studentQuery, 'like' => $like]);
    $studentMatches = $stmt->fetchAll();
    if (count($studentMatches) === 1) {
        $student = $studentMatches[0];
    } else {
        // exact student number match preferred
        foreach ($studentMatches as $m) {
            if (strcasecmp((string)$m['student_number'], $studentQuery) === 0) { $student = $m; break; }
        }
    }
}

if ($student !== null) {
    $stmt = $pdo->prepare(
        'SELECT a.id, a.amount_due, a.status,
                ep.name AS period_name, ep.school_year, ep.semester, ep.exam_start_date,
                COALESCE(SUM(CASE WHEN pay.status = "confirmed" THEN pay.amount ELSE 0 END), 0) AS confirmed_paid
         FROM assessments a
         INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
         LEFT JOIN payments pay ON pay.assessment_id = a.id
         WHERE a.student_id = :student_id
         GROUP BY a.id, a.amount_due, a.status, ep.name, ep.school_year, ep.semester, ep.exam_start_date
         ORDER BY ep.exam_start_date DESC, a.id DESC'
    );
    $stmt->execute(['student_id' => (int) $student['id']]);
    $assessments = $stmt->fetchAll();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = (string) ($_POST['csrf_token'] ?? '');
    $submitToken = (string) ($_POST['cashier_submit_token'] ?? '');
    $sessionSubmitToken = (string) ($_SESSION['cashier_submit_token'] ?? '');
    $hasValidSubmitToken = ($submitToken !== '' && $sessionSubmitToken !== '' && hash_equals($sessionSubmitToken, $submitToken));
    if (!verifyCsrfToken($csrfToken)) {
        $errors[] = 'Invalid session token. Please refresh and try again.';
    }
    if (!$hasValidSubmitToken) {
        $errors[] = 'This payment form was already submitted or has expired. Please review the student balance before trying again.';
    }
    // Consume single-use submission token only when CSRF + submit token are both valid.
    // This prevents replay of a legitimate form submission; invalid tokens are simply rejected.
    if (empty($errors) && $hasValidSubmitToken) {
        unset($_SESSION['cashier_submit_token']);
    }
    if ($student === null) {
        $errors[] = 'Student not found. Search by student number, full name, or section first, then select the correct student.';
    }
    if ($selectedAssessmentId <= 0) {
        $errors[] = 'Please select an assessment.';
    }
    if ($amountInput === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $amountInput) || (float) $amountInput <= 0) {
        $errors[] = 'Enter a valid payment amount greater than 0 (up to 2 decimal places).';
    }
    if (!array_key_exists($paymentMethod, $allowedMethods)) {
        $errors[] = 'Invalid payment method.';
    }

    $selectedAssessment = null;
    if (empty($errors) && $student !== null) {
        $stmt = $pdo->prepare(
            'SELECT a.id, a.student_id, a.amount_due, a.status,
                    ep.name AS period_name, ep.school_year, ep.semester,
                    COALESCE(SUM(CASE WHEN pay.status = "confirmed" THEN pay.amount ELSE 0 END), 0) AS confirmed_paid
             FROM assessments a
             INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
             LEFT JOIN payments pay ON pay.assessment_id = a.id
             WHERE a.id = :assessment_id AND a.student_id = :student_id
             GROUP BY a.id, a.student_id, a.amount_due, a.status, ep.name, ep.school_year, ep.semester
             LIMIT 1'
        );
        $stmt->execute([
            'assessment_id' => $selectedAssessmentId,
            'student_id' => (int) $student['id'],
        ]);
        $selectedAssessment = $stmt->fetch();
        if ($selectedAssessment === false) {
            $errors[] = 'Assessment not found for this student.';
            $selectedAssessment = null;
        } elseif ((string) $selectedAssessment['status'] === 'cancelled') {
            $errors[] = 'Cannot record payment for a cancelled assessment.';
        } else {
            $due = (string) $selectedAssessment['amount_due'];
            $paid = number_format((float) $selectedAssessment['confirmed_paid'], 2, '.', '');
            $balance = number_format(max(((float) $due - (float) $paid), 0), 2, '.', '');
            if ((float) $balance <= 0) {
                $errors[] = 'This assessment has no remaining balance.';
            } elseif ((float) $amountInput - (float) $balance > 0.00001) {
                $errors[] = 'Payment amount cannot exceed remaining balance (PHP ' . $balance . '). Partial payments are allowed, but overpayment is not recorded here.';
            }
        }
    }

    if (empty($errors) && $student !== null && $selectedAssessment !== null) {
        $cashierReference = 'CSH-' . $selectedAssessmentId . '-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $result = PaymentService::recordCashierPayment($pdo, [
            'assessment_id' => $selectedAssessmentId,
            'actor_user_id' => (int) ($user['id'] ?? 0),
            'received_by_user_id' => (int) ($user['id'] ?? 0),
            'amount' => $amountInput,
            'currency_code' => 'PHP',
            'payment_method' => $paymentMethod,
            'provider_reference' => $cashierReference,
            'remarks' => $remarksInput !== '' ? $remarksInput : 'Cashier walk-in payment.',
        ]);

        if (empty($result['ok']) || empty($result['payment']['id'])) {
            $errors[] = (string) ($result['message'] ?? 'Unable to record payment.');
        } else {
            $paymentId = (int) $result['payment']['id'];
            $receiptResult = ReceiptService::issueReceipt($pdo, $paymentId, (int) ($user['id'] ?? 0));
            $receiptOk = !empty($receiptResult['ok']) && !empty($receiptResult['receipt']);
            $eligibility = PermitService::evaluateEligibility($pdo, $selectedAssessmentId);
            $permitResult = null;
            $permitAttempted = !empty($eligibility['ok']) && !empty($eligibility['eligible']);
            if ($permitAttempted) {
                $permitResult = PermitService::issuePermit($pdo, $selectedAssessmentId, (int) ($user['id'] ?? 0), 'Issued after cashier payment.');
            }
            $permitOk = is_array($permitResult) ? !empty($permitResult['ok']) : false;

            $flashMessage = 'Payment recorded successfully (confirmed).';
            $flashWarnings = [];
            if (!$receiptOk) {
                $flashWarnings[] = 'Receipt issuance needs attention: ' . (string) ($receiptResult['message'] ?? 'Unable to issue receipt.') . ' The payment is already confirmed.';
            }
            if ($permitAttempted && !$permitOk) {
                $flashWarnings[] = 'Permit issuance needs attention: ' . (string) ($permitResult['message'] ?? 'Unable to issue permit.') . ' The payment is already confirmed.';
            }

            $_SESSION['cashier_flash'] = [
                'ok' => true,
                'message' => $flashMessage,
                'warnings' => $flashWarnings,
                'student_number' => (string) $student['student_number'],
                'student_name' => (string) $student['full_name'],
                'payment' => $result['payment'],
                'assessment' => $result['assessment'] ?? null,
                'receipt' => $receiptOk ? $receiptResult['receipt'] : null,
                'receipt_ok' => $receiptOk,
                'receipt_message' => $receiptResult['message'] ?? null,
                'eligibility' => $eligibility,
                'permit' => ($permitOk && is_array($permitResult)) ? ($permitResult['permit'] ?? null) : null,
                'permit_ok' => $permitOk,
                'permit_attempted' => $permitAttempted,
                'permit_message' => is_array($permitResult) ? ($permitResult['message'] ?? null) : ($eligibility['message'] ?? null),
            ];
            regenerateCsrfToken();
            unset($_SESSION['cashier_submit_token']);
            redirect('cashier/index.php?q=' . urlencode((string) $student['student_number']));
        }
    }

    // Failed POST (no redirect): issue a fresh single-use token for the re-rendered form.
    // The previous token (if any) was already consumed on valid submission to prevent replay.
    $_SESSION['cashier_submit_token'] = bin2hex(random_bytes(32));
    $cashierSubmitToken = (string) $_SESSION['cashier_submit_token'];
}

// Dashboard summaries (real DB values)
$dash = [
    'confirmed_count' => 0, 'confirmed_total' => 0.0,
    'pending_count' => 0, 'pending_total' => 0.0,
    'failed_count' => 0,
    'partial_assessments' => 0, 'outstanding_balance' => 0.0,
];
$row = $pdo->query("SELECT COUNT(*) c, COALESCE(SUM(amount),0) t FROM payments WHERE status='confirmed'")->fetch();
$dash['confirmed_count'] = (int)($row['c'] ?? 0); $dash['confirmed_total'] = (float)($row['t'] ?? 0);
$row = $pdo->query("SELECT COUNT(*) c, COALESCE(SUM(amount),0) t FROM payments WHERE status='pending'")->fetch();
$dash['pending_count'] = (int)($row['c'] ?? 0); $dash['pending_total'] = (float)($row['t'] ?? 0);
$row = $pdo->query("SELECT COUNT(*) c FROM payments WHERE status='failed'")->fetch();
$dash['failed_count'] = (int)($row['c'] ?? 0);
$row = $pdo->query("SELECT COUNT(*) c, COALESCE(SUM(GREATEST(a.amount_due - COALESCE(p.paid,0),0)),0) bal
    FROM assessments a
    LEFT JOIN (SELECT assessment_id, SUM(amount) paid FROM payments WHERE status='confirmed' GROUP BY assessment_id) p ON p.assessment_id=a.id
    WHERE a.status IN ('unpaid','partial')")->fetch();
$dash['partial_assessments'] = (int)($row['c'] ?? 0); $dash['outstanding_balance'] = (float)($row['bal'] ?? 0);

// Payment search/audit list (read-only)
$payWhere = [];
$payParams = [];
if ($paySearch !== '') {
    $payWhere[] = '(pay.provider_reference LIKE :q OR sp.student_number LIKE :q OR u.full_name LIKE :q)';
    $payParams['q'] = '%' . $paySearch . '%';
}
if (in_array($payStatus, ['pending','confirmed','failed','voided'], true)) {
    $payWhere[] = 'pay.status = :status';
    $payParams['status'] = $payStatus;
}
if ($payMethod !== '' && in_array($payMethod, array_keys($allowedMethods), true)) {
    $payWhere[] = 'pay.payment_method = :method';
    $payParams['method'] = $payMethod;
}
if ($payDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $payDate)) {
    $payWhere[] = 'DATE(COALESCE(pay.paid_at, pay.created_at)) = :pdate';
    $payParams['pdate'] = $payDate;
}
$paySql = 'SELECT pay.id, pay.assessment_id, pay.amount, pay.payment_method, pay.provider, pay.provider_reference, pay.status, pay.payment_source, pay.paid_at, pay.created_at, pay.remarks,
                  sp.student_number, u.full_name AS student_name,
                  ep.name AS period_name, ep.school_year, ep.semester
           FROM payments pay
           INNER JOIN assessments a ON a.id = pay.assessment_id
           INNER JOIN student_profiles sp ON sp.id = a.student_id
           INNER JOIN users u ON u.id = sp.user_id
           INNER JOIN examination_periods ep ON ep.id = a.examination_period_id';
if ($payWhere) { $paySql .= ' WHERE ' . implode(' AND ', $payWhere); }
$paySql .= " ORDER BY (pay.status='pending') DESC, COALESCE(pay.paid_at, pay.created_at) DESC, pay.id DESC LIMIT 50";
$payStmt = $pdo->prepare($paySql);
$payStmt->execute($payParams);
$paymentRows = $payStmt->fetchAll();

$pendingRows = array_values(array_filter($paymentRows, fn($r) => ($r['status'] ?? '') === 'pending'));
$recentConfirmed = array_values(array_filter($paymentRows, fn($r) => ($r['status'] ?? '') === 'confirmed'));

require __DIR__ . '/../includes/header.php';
?>
<div class="page-heading">
    <div>
        <h1 class="page-heading-title">Cashier Payments</h1>
        <p class="page-heading-subtitle">Record walk-in payments, review payment records, and monitor pending online transactions (read-only).</p>
    </div>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger app-alert" role="alert">
        <i class="bi bi-exclamation-octagon-fill app-alert-icon" aria-hidden="true"></i>
        <span><?= h($err) ?></span>
    </div>
<?php endforeach; ?>

<?php if (is_array($flash) && !empty($flash['ok'])): ?>
    <div class="alert alert-success app-alert" role="alert">
        <i class="bi bi-check-circle-fill app-alert-icon" aria-hidden="true"></i>
        <span><strong><?= h((string) ($flash['message'] ?? 'Payment recorded.')) ?></strong> The confirmed payment is saved. Review receipt/permit details below.</span>
    </div>
    <?php foreach ((array) ($flash['warnings'] ?? []) as $warn): ?>
        <div class="alert alert-warning app-alert" role="alert">
            <i class="bi bi-exclamation-triangle-fill app-alert-icon" aria-hidden="true"></i>
            <span><?= h((string) $warn) ?></span>
        </div>
    <?php endforeach; ?>
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white"><strong>Receipt / Payment Result</strong></div>
        <div class="card-body">
            <div class="info-grid">
                <div class="info-item"><span class="info-item-label">Student</span><span class="info-item-value"><?= h((string) ($flash['student_name'] ?? '')) ?> (<?= h((string) ($flash['student_number'] ?? '')) ?>)</span></div>
                <div class="info-item"><span class="info-item-label">Receipt No.</span><span class="info-item-value"><?php if (!empty($flash['receipt_ok']) && !empty($flash['receipt']['receipt_number'])): ?><?= h((string) $flash['receipt']['receipt_number']) ?><?php else: ?><span class="text-danger">Not issued</span><?php endif; ?></span></div>
                <div class="info-item"><span class="info-item-label">Receipt Status</span><span class="info-item-value"><?= h((string) ($flash['receipt_message'] ?? ($flash['receipt_ok'] ? 'Receipt issued.' : 'Receipt issuance needs attention.'))) ?></span></div>
                <div class="info-item"><span class="info-item-label">Payment Reference</span><span class="info-item-value"><code><?= h((string) ($flash['payment']['provider_reference'] ?? ('PAY-' . ($flash['payment']['id'] ?? '')))) ?></code></span></div>
                <div class="info-item"><span class="info-item-label">Method</span><span class="info-item-value"><?= h(ucfirst(str_replace('_', ' ', (string) ($flash['payment']['payment_method'] ?? 'N/A')))) ?></span></div>
                <div class="info-item"><span class="info-item-label">Amount</span><span class="info-item-value money">PHP <?= h(number_format((float) ($flash['payment']['amount'] ?? 0), 2)) ?></span></div>
                <div class="info-item"><span class="info-item-label">Payment Status</span><span class="info-item-value"><span class="badge text-bg-success">Confirmed</span></span></div>
                <div class="info-item"><span class="info-item-label">Assessment Balance</span><span class="info-item-value">PHP <?= h((string) (($flash['assessment']['balance_due'] ?? null) !== null ? money_fmt($flash['assessment']['balance_due']) : 'N/A')) ?></span></div>
                <div class="info-item"><span class="info-item-label">Permit</span><span class="info-item-value"><?= h((string) ($flash['permit_message'] ?? $flash['eligibility']['message'] ?? 'Not eligible yet.')) ?><?php if (!empty($flash['permit']['permit_number'])): ?> (<?= h((string)$flash['permit']['permit_number']) ?>)<?php endif; ?></span></div>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="row g-3 mb-4">
    <div class="col-md-3"><div class="card shadow-sm h-100"><div class="card-body"><div class="text-muted small">Confirmed Payments (System-wide)</div><div class="h4 mb-0"><?= h((string)$dash['confirmed_count']) ?></div><div class="small text-success">Total PHP <?= h(money_fmt($dash['confirmed_total'])) ?></div></div></div></div>
    <div class="col-md-3"><div class="card shadow-sm h-100"><div class="card-body"><div class="text-muted small">Pending Online Payments (System-wide)</div><div class="h4 mb-0"><?= h((string)$dash['pending_count']) ?></div><div class="small text-warning">Total PHP <?= h(money_fmt($dash['pending_total'])) ?> (not confirmed)</div></div></div></div>
    <div class="col-md-3"><div class="card shadow-sm h-100"><div class="card-body"><div class="text-muted small">Partial / Unpaid Assessments (System-wide)</div><div class="h4 mb-0"><?= h((string)$dash['partial_assessments']) ?></div><div class="small text-danger">Outstanding PHP <?= h(money_fmt($dash['outstanding_balance'])) ?></div></div></div></div>
    <div class="col-md-3"><div class="card shadow-sm h-100"><div class="card-body"><div class="text-muted small">Failed Payments (System-wide)</div><div class="h4 mb-0"><?= h((string)$dash['failed_count']) ?></div><div class="small text-muted">Failed transactions do not count as paid</div></div></div></div>
</div>

<div class="card shadow-sm mb-4">
    <div class="card-body">
        <div class="section-heading"><div><h2>Find Student</h2><p class="section-sub">Search by student number, full name, or section.</p></div></div>
        <form method="get" action="<?= h(appUrl('cashier/index.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-9">
                <label for="q" class="form-label">Student number, name, or section</label>
                <input type="text" class="form-control" id="q" name="q" value="<?= h($studentQuery) ?>" autocomplete="off" placeholder="e.g. STU-2026-..., Juan Dela Cruz, or BSIT-1A" required>
            </div>
            <div class="col-md-3">
                <button type="submit" class="btn btn-primary w-100"><i class="bi bi-search" aria-hidden="true"></i> Search</button>
            </div>
        </form>
    </div>
</div>

<?php if ($studentQuery !== '' && $student === null): ?>
    <div class="alert alert-warning app-alert" role="alert">
        <i class="bi bi-exclamation-triangle-fill app-alert-icon" aria-hidden="true"></i>
        <span>No matching student found. Try student number, full name, or section.</span>
    </div>
<?php endif; ?>

<?php if (count($studentMatches) > 1): ?>
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white"><strong>Matching Students</strong> <span class="text-muted small">(select one)</span></div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Student No.</th><th>Name</th><th>Program</th><th>Year/Section</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($studentMatches as $m): $yl=(int)($m['year_level']??0); $ylMap=[1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year']; ?>
                    <tr>
                        <td><code><?= h((string)$m['student_number']) ?></code></td>
                        <td><?= h((string)$m['full_name']) ?></td>
                        <td><?= h((string)($m['program_code'] ?? $m['program_name'] ?? 'N/A')) ?></td>
                        <td><?= h($ylMap[$yl] ?? (string)$yl) ?> / <?= h((string)(($m['section'] ?? '') !== '' ? $m['section'] : 'N/A')) ?></td>
                        <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= h(appUrl('cashier/index.php?q=' . urlencode((string)$m['student_number']))) ?>">Select</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php if ($student !== null): ?>
    <div class="card shadow-sm info-card mb-4">
        <div class="card-body">
            <div class="section-heading"><div><h2>Selected Student</h2><p class="section-sub">Verify details before recording a payment.</p></div></div>
            <div class="info-grid">
                <div class="info-item"><span class="info-item-label">Name</span><span class="info-item-value"><?= h((string) $student['full_name']) ?></span></div>
                <div class="info-item"><span class="info-item-label">Student No.</span><span class="info-item-value"><?= h((string) $student['student_number']) ?></span></div>
                <div class="info-item"><span class="info-item-label">Program</span><span class="info-item-value"><?= h((string) ($student['program_code'] ?? $student['program_name'] ?? 'N/A')) ?></span></div>
                <div class="info-item"><span class="info-item-label">Year / Section</span><span class="info-item-value"><?php $yl=(int)($student['year_level'] ?? 0); $ylMap=[1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year']; echo h($ylMap[$yl] ?? (string)($student['year_level'] ?? 'N/A')); ?> / <?= h((string) (($student['section'] ?? '') !== '' ? $student['section'] : 'N/A')) ?></span></div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <div class="section-heading"><div><h2>Record Payment</h2><p class="section-sub">Cashier payments are recorded as Confirmed. Partial payments are allowed (remaining balance stays due). Pending/failed online gateway transactions are not counted as paid.</p></div></div>
            <?php if (empty($assessments)): ?>
                <p class="app-empty-state mb-0"><i class="bi bi-inbox" aria-hidden="true"></i> No assessments found for this student.</p>
            <?php else: ?>
                <form method="post" action="<?= h(appUrl('cashier/index.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                    <input type="hidden" name="cashier_submit_token" value="<?= h($cashierSubmitToken) ?>">
                    <input type="hidden" name="q" value="<?= h((string) $student['student_number']) ?>">
                    <input type="hidden" name="student_number" value="<?= h((string) $student['student_number']) ?>">
                    <div class="row g-3">
                        <div class="col-12">
                            <label for="assessment_id" class="form-label">Assessment</label>
                            <select class="form-select" id="assessment_id" name="assessment_id" required>
                                <option value="">Select assessment</option>
                                <?php foreach ($assessments as $a): ?>
                                    <?php
                                        $due = (string) $a['amount_due'];
                                        $paid = number_format((float) $a['confirmed_paid'], 2, '.', '');
                                        $balance = max(((float) $due - (float) $paid), 0);
                                        $isCancelled = ((string) $a['status'] === 'cancelled');
                                        $isFullyPaid = (!$isCancelled && $balance <= 0.00001);
                                        $label = $a['period_name'] . ' (' . $a['school_year'] . '/' . $a['semester'] . ') - Paid PHP ' . $paid . ' / Balance PHP ' . number_format($balance, 2) . ' [' . strtoupper((string)$a['status']) . ']';
                                        if ($isCancelled) {
                                            $label .= ' [Cancelled]';
                                        } elseif ($isFullyPaid) {
                                            $label .= ' [Paid / No Balance]';
                                        }
                                        $isDisabled = $isCancelled || $isFullyPaid;
                                    ?>
                                    <option value="<?= h((string) $a['id']) ?>" <?= ((int) $a['id'] === $selectedAssessmentId) ? 'selected' : '' ?><?= $isDisabled ? ' disabled' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="payment_method" class="form-label">Payment Method <span class="text-danger">*</span></label>
                            <select class="form-select" id="payment_method" name="payment_method" required>
                                <?php foreach ($allowedMethods as $value => $label): ?>
                                    <option value="<?= h($value) ?>" <?= ($paymentMethod === $value) ? 'selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label for="amount" class="form-label">Amount (PHP) <span class="text-muted small">(partial payment allowed)</span></label>
                            <input type="text" class="form-control" id="amount" name="amount" value="<?= h($amountInput) ?>" inputmode="decimal" placeholder="0.00" required>
                        </div>
                        <div class="col-12">
                            <label for="remarks" class="form-label">Remarks (optional)</label>
                            <input type="text" class="form-control" id="remarks" name="remarks" value="<?= h($remarksInput) ?>" maxlength="255" placeholder="e.g. Walk-in partial payment">
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle" aria-hidden="true"></i> Record Confirmed Payment</button>
                        </div>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<div class="card shadow-sm mb-4">
    <div class="card-header bg-white"><strong>Payment Search / Audit (Read-only)</strong></div>
    <div class="card-body border-bottom">
        <form method="get" action="<?= h(appUrl('cashier/index.php')) ?>" class="row g-2 align-items-end">
            <input type="hidden" name="q" value="<?= h($studentQuery) ?>">
            <div class="col-md-4"><label class="form-label">Search</label><input class="form-control" name="pay_q" value="<?= h($paySearch) ?>" placeholder="Reference, student no., or name"></div>
            <div class="col-md-2"><label class="form-label">Status</label><select class="form-select" name="pay_status"><option value="">All</option><?php foreach(['pending','confirmed','failed','voided'] as $s): ?><option value="<?=h($s)?>" <?=$payStatus===$s?'selected':''?>><?=h(pay_status_label($s))?></option><?php endforeach; ?></select></div>
            <div class="col-md-2"><label class="form-label">Method</label><select class="form-select" name="pay_method"><option value="">All</option><?php foreach($allowedMethods as $v=>$l): ?><option value="<?=h($v)?>" <?=$payMethod===$v?'selected':''?>><?=h($l)?></option><?php endforeach; ?></select></div>
            <div class="col-md-2"><label class="form-label">Date</label><input class="form-control" type="date" name="pay_date" value="<?= h($payDate) ?>"></div>
            <div class="col-md-2 d-grid"><button class="btn btn-outline-primary" type="submit">Filter</button></div>
        </form>
        <p class="small text-muted mt-2 mb-0">Online/gateway transactions are shown with their actual status. Pending means awaiting authorized confirmation; it does <strong>not</strong> count as paid and cannot be manually confirmed here.</p>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead><tr><th>Date</th><th>Reference</th><th>Student</th><th>Period</th><th>Method</th><th>Source</th><th>Amount</th><th>Status</th></tr></thead>
            <tbody>
            <?php if (empty($paymentRows)): ?>
                <tr><td colspan="8" class="text-center text-muted py-3">No payment records found.</td></tr>
            <?php else: foreach ($paymentRows as $p): ?>
                <tr>
                    <td class="small"><?= h((string)($p['paid_at'] ?: $p['created_at'])) ?></td>
                    <td><code><?= h((string)($p['provider_reference'] ?: ('PAY-'.$p['id']))) ?></code></td>
                    <td><?= h((string)$p['student_name']) ?><div class="small text-muted"><?= h((string)$p['student_number']) ?></div></td>
                    <td class="small"><?= h((string)$p['period_name']) ?> (<?= h((string)$p['school_year']) ?>)</td>
                    <td><?= h(ucfirst(str_replace('_',' ',(string)$p['payment_method']))) ?></td>
                    <td><?= h(ucfirst((string)$p['payment_source'])) ?></td>
                    <td>PHP <?= h(money_fmt($p['amount'])) ?></td>
                    <td><span class="badge text-bg-<?= h(pay_status_badge((string)$p['status'])) ?>"><?= h(pay_status_label((string)$p['status'])) ?></span></td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>