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

$pageTitle = 'Cashier - Record Payment';
$errors = [];
$flash = $_SESSION['cashier_flash'] ?? null;
unset($_SESSION['cashier_flash']);

function h(?string $value): string {
    return e($value);
}

$allowedMethods = [
    'cash' => 'Cash',
    'gcash' => 'GCash',
    'maya' => 'Maya',
    'card' => 'Card',
    'bank_transfer' => 'Bank Transfer',
    'other' => 'Other',
];

$studentNumber = trim((string) ($_GET['student_number'] ?? $_POST['student_number'] ?? ''));
$selectedAssessmentId = (int) ($_POST['assessment_id'] ?? 0);
$amountInput = trim((string) ($_POST['amount'] ?? ''));
$paymentMethod = trim((string) ($_POST['payment_method'] ?? 'cash'));
$remarksInput = trim((string) ($_POST['remarks'] ?? ''));

$student = null;
$assessments = [];

if ($studentNumber !== '') {
    $stmt = $pdo->prepare(
        'SELECT sp.id, sp.user_id, sp.student_number, sp.year_level, sp.section,
                u.full_name, u.email, u.status AS user_status,
                p.code AS program_code, p.name AS program_name
         FROM student_profiles sp
         INNER JOIN users u ON u.id = sp.user_id
         LEFT JOIN programs p ON p.id = sp.program_id
         WHERE sp.student_number = :student_number
         LIMIT 1'
    );
    $stmt->execute(['student_number' => $studentNumber]);
    $student = $stmt->fetch();
    if ($student === false) {
        $student = null;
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
    if (!verifyCsrfToken($csrfToken)) {
        $errors[] = 'Invalid session token. Please refresh and try again.';
    }
    if ($student === null) {
        $errors[] = 'Student not found. Search by student number first.';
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
        // Validate assessment belongs to found student.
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
                $errors[] = 'Payment amount cannot exceed remaining balance (PHP ' . $balance . ').';
            }
        }
    }

    if (empty($errors) && $student !== null && $selectedAssessment !== null) {
        $result = PaymentService::recordCashierPayment($pdo, [
            'assessment_id' => $selectedAssessmentId,
            'actor_user_id' => (int) ($user['id'] ?? 0),
            'received_by_user_id' => (int) ($user['id'] ?? 0),
            'amount' => $amountInput,
            'currency_code' => 'PHP',
            'payment_method' => $paymentMethod,
            'remarks' => $remarksInput !== '' ? $remarksInput : 'Cashier walk-in payment.',
        ]);

        if (empty($result['ok']) || empty($result['payment']['id'])) {
            $errors[] = (string) ($result['message'] ?? 'Unable to record payment.');
        } else {
            $paymentId = (int) $result['payment']['id'];
            $receiptResult = ReceiptService::issueReceipt($pdo, $paymentId, (int) ($user['id'] ?? 0));

            // Check eligibility and issue permit only if eligible (staff action).
            $eligibility = PermitService::evaluateEligibility($pdo, $selectedAssessmentId);
            $permitResult = null;
            if (!empty($eligibility['ok']) && !empty($eligibility['eligible'])) {
                $permitResult = PermitService::issuePermit($pdo, $selectedAssessmentId, (int) ($user['id'] ?? 0), 'Issued after cashier payment.');
            }

            $_SESSION['cashier_flash'] = [
                'ok' => true,
                'message' => 'Payment recorded successfully.',
                'student_number' => (string) $student['student_number'],
                'student_name' => (string) $student['full_name'],
                'payment' => $result['payment'],
                'assessment' => $result['assessment'] ?? null,
                'receipt' => $receiptResult['receipt'] ?? null,
                'receipt_message' => $receiptResult['message'] ?? null,
                'eligibility' => $eligibility,
                'permit' => $permitResult['permit'] ?? null,
                'permit_message' => $permitResult['message'] ?? ($eligibility['message'] ?? null),
            ];
            regenerateCsrfToken();
            redirect('cashier/index.php?student_number=' . urlencode((string) $student['student_number']));
        }
    }
}

require __DIR__ . '/../includes/header.php';
?>
<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1">Cashier Payment</h1>
        <p class="text-secondary mb-0">Record walk-in student payments using existing backend services.</p>
    </div>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger"><?= h($err) ?></div>
<?php endforeach; ?>

<?php if (is_array($flash) && !empty($flash['ok'])): ?>
    <div class="alert alert-success">
        <strong><?= h((string) ($flash['message'] ?? 'Payment recorded.')) ?></strong>
    </div>
    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <h2 class="h5 mb-3">Receipt / Payment Result</h2>
            <dl class="row mb-0">
                <dt class="col-sm-4">Student</dt>
                <dd class="col-sm-8"><?= h((string) ($flash['student_name'] ?? '')) ?> (<?= h((string) ($flash['student_number'] ?? '')) ?>)</dd>
                <dt class="col-sm-4">Receipt No.</dt>
                <dd class="col-sm-8"><?= h((string) ($flash['receipt']['receipt_number'] ?? 'N/A')) ?></dd>
                <dt class="col-sm-4">Payment Reference</dt>
                <dd class="col-sm-8"><?= h((string) ($flash['payment']['provider_reference'] ?? ('PAY-' . ($flash['payment']['id'] ?? '')))) ?></dd>
                <dt class="col-sm-4">Amount</dt>
                <dd class="col-sm-8">PHP <?= h(number_format((float) ($flash['payment']['amount'] ?? 0), 2)) ?></dd>
                <dt class="col-sm-4">Date</dt>
                <dd class="col-sm-8"><?= h((string) ($flash['payment']['paid_at'] ?? $flash['payment']['created_at'] ?? '')) ?></dd>
                <dt class="col-sm-4">Permit Status</dt>
                <dd class="col-sm-8">
                    <?php if (!empty($flash['permit']['permit_number'])): ?>
                        <?= h((string) ($flash['permit_message'] ?? 'Permit issued.')) ?> (<?= h((string) $flash['permit']['permit_number']) ?>)
                    <?php else: ?>
                        <?= h((string) ($flash['permit_message'] ?? $flash['eligibility']['message'] ?? 'Not eligible yet.')) ?>
                    <?php endif; ?>
                </dd>
            </dl>
        </div>
    </div>
<?php endif; ?>

<div class="card shadow-sm mb-4">
    <div class="card-body">
        <h2 class="h5 mb-3">Find Student</h2>
        <form method="get" action="<?= h(appUrl('cashier/index.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-8">
                <label for="student_number" class="form-label">Student Number</label>
                <input type="text" class="form-control" id="student_number" name="student_number" value="<?= h($studentNumber) ?>" required>
            </div>
            <div class="col-md-4">
                <button type="submit" class="btn btn-outline-primary w-100">Search</button>
            </div>
        </form>
    </div>
</div>

<?php if ($studentNumber !== '' && $student === null): ?>
    <div class="alert alert-warning">No student found for that student number.</div>
<?php endif; ?>

<?php if ($student !== null): ?>
    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <h2 class="h5 mb-3">Student</h2>
            <p class="mb-1"><strong>Name:</strong> <?= h((string) $student['full_name']) ?></p>
            <p class="mb-1"><strong>Student No.:</strong> <?= h((string) $student['student_number']) ?></p>
            <p class="mb-0"><strong>Program:</strong> <?= h((string) ($student['program_code'] ?? $student['program_name'] ?? 'N/A')) ?></p>
        </div>
    </div>

    <div class="card shadow-sm">
        <div class="card-body">
            <h2 class="h5 mb-3">Record Payment</h2>
            <?php if (empty($assessments)): ?>
                <p class="text-secondary mb-0">No assessments found for this student.</p>
            <?php else: ?>
                <form method="post" action="<?= h(appUrl('cashier/index.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                    <input type="hidden" name="student_number" value="<?= h((string) $student['student_number']) ?>">

                    <div class="mb-3">
                        <label for="assessment_id" class="form-label">Assessment</label>
                        <select class="form-select" id="assessment_id" name="assessment_id" required>
                            <option value="">Select assessment</option>
                            <?php foreach ($assessments as $a): ?>
                                <?php
                                    $due = (string) $a['amount_due'];
                                    $paid = number_format((float) $a['confirmed_paid'], 2, '.', '');
                                    $balance = max(((float) $due - (float) $paid), 0);
                                    $label = $a['period_name'] . ' (' . $a['school_year'] . '/' . $a['semester'] . ') - Balance PHP ' . number_format($balance, 2);
                                ?>
                                <option value="<?= h((string) $a['id']) ?>" <?= ((int) $a['id'] === $selectedAssessmentId) ? 'selected' : '' ?>>
                                    <?= h($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="payment_method" class="form-label">Payment Method</label>
                        <select class="form-select" id="payment_method" name="payment_method">
                            <?php foreach ($allowedMethods as $value => $label): ?>
                                <option value="<?= h($value) ?>" <?= ($paymentMethod === $value) ? 'selected' : '' ?>><?= h($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="amount" class="form-label">Amount (PHP)</label>
                        <input type="text" class="form-control" id="amount" name="amount" value="<?= h($amountInput) ?>" inputmode="decimal" required>
                    </div>

                    <div class="mb-3">
                        <label for="remarks" class="form-label">Remarks (optional)</label>
                        <input type="text" class="form-control" id="remarks" name="remarks" value="<?= h($remarksInput) ?>" maxlength="255">
                    </div>

                    <button type="submit" class="btn btn-primary">Record Confirmed Payment</button>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
