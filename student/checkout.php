<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('student');

require_once __DIR__ . '/includes/student_helpers.php';
require_once __DIR__ . '/../services/PaymentService.php';

$user = currentUser();
$pdo = getDatabaseConnection();
$profile = studentCurrentProfile($pdo, (int) ($user['id'] ?? 0));

$pageTitle = 'Student Checkout';
$errors = [];
$success = null;
$createdPayment = null;

function h(?string $value): string {
    return e($value);
}

$allowedMethods = [
    'gcash' => 'GCash',
    'maya' => 'Maya',
    'card' => 'Card',
    'bank_transfer' => 'Bank Transfer',
    'other' => 'Other',
];

$selectedAssessmentId = (int) ($_GET['assessment_id'] ?? $_POST['assessment_id'] ?? 0);
$amountInput = trim((string) ($_POST['amount'] ?? ''));
$selectedMethod = trim((string) ($_POST['payment_method'] ?? 'gcash'));
$remarksInput = trim((string) ($_POST['remarks'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = (string) ($_POST['csrf_token'] ?? '');
    if (!verifyCsrfToken($csrfToken)) {
        $errors[] = 'Invalid session token. Please refresh and try again.';
    }

    if ($profile === null) {
        $errors[] = 'No student profile is linked to this account.';
    }

    if ($selectedAssessmentId <= 0) {
        $errors[] = 'Please select a valid assessment.';
    }

    if ($amountInput === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $amountInput) || (float) $amountInput <= 0) {
        $errors[] = 'Enter a valid payment amount greater than 0 (up to 2 decimal places).';
    }

    if (!array_key_exists($selectedMethod, $allowedMethods)) {
        $errors[] = 'Please select a valid payment method.';
    }

    $assessment = null;
    if (empty($errors) && $profile !== null) {
        $assessment = studentOwnedAssessment($pdo, $selectedAssessmentId, (int) $profile['id']);
        if ($assessment === null) {
            $errors[] = 'Assessment not found or you do not have access to it.';
        } elseif ((string) $assessment['status'] === 'cancelled') {
            $errors[] = 'This assessment is cancelled and cannot accept payments.';
        } else {
            $due = (string) $assessment['amount_due'];
            $paid = number_format((float) $assessment['confirmed_paid'], 2, '.', '');
            $balance = number_format(max(((float) $due - (float) $paid), 0), 2, '.', '');
            if ((float) $balance <= 0) {
                $errors[] = 'This assessment has no remaining balance.';
            } elseif ((float) $amountInput - (float) $balance > 0.00001) {
                $errors[] = 'Payment amount cannot exceed the remaining balance (PHP ' . $balance . ').';
            }
        }
    }

    if (empty($errors) && $profile !== null) {
        // Generate a unique provider reference for this pending online checkout.
        $providerReference = 'STU-' . (int) $profile['id'] . '-A' . $selectedAssessmentId . '-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $result = PaymentService::createPendingGatewayPayment($pdo, [
            'assessment_id' => $selectedAssessmentId,
            'amount' => $amountInput,
            'actor_user_id' => (int) ($user['id'] ?? 0),
            'currency_code' => 'PHP',
            'payment_method' => $selectedMethod,
            'provider' => 'student_checkout',
            'provider_reference' => $providerReference,
            'remarks' => $remarksInput !== '' ? $remarksInput : 'Student online checkout (awaiting confirmation).',
        ]);

        if (!empty($result['ok'])) {
            $createdPayment = $result['payment'] ?? null;
            $success = 'Payment was submitted as PENDING. It is awaiting confirmation. A pending payment does not count as confirmed paid until it is verified and confirmed by an authorized process.';
            $amountInput = '';
            $remarksInput = '';
        } else {
            $errors[] = (string) ($result['message'] ?? 'Unable to create pending payment.');
        }
    }
}

$assessments = [];
if ($profile !== null) {
    $stmt = $pdo->prepare(
        'SELECT a.id, a.amount_due, a.status,
                ep.name AS period_name, ep.school_year, ep.semester,
                COALESCE(SUM(CASE WHEN p.status = "confirmed" THEN p.amount ELSE 0 END), 0) AS confirmed_paid
         FROM assessments a
         INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
         LEFT JOIN payments p ON p.assessment_id = a.id
         WHERE a.student_id = :student_id
         GROUP BY a.id, a.amount_due, a.status, ep.name, ep.school_year, ep.semester
         ORDER BY ep.exam_start_date DESC, a.id DESC'
    );
    $stmt->execute(['student_id' => (int) $profile['id']]);
    $assessments = $stmt->fetchAll();
}

$selectedAssessment = null;
if ($profile !== null && $selectedAssessmentId > 0) {
    $selectedAssessment = studentOwnedAssessment($pdo, $selectedAssessmentId, (int) $profile['id']);
}

require __DIR__ . '/../includes/header.php';
?>
<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1">Student Checkout</h1>
        <p class="text-secondary mb-0">Submit a payment for your own assessment. Online checkout payments remain pending until confirmed by an authorized process.</p>
    </div>
    <div>
        <a class="btn btn-outline-secondary" href="<?= h(appUrl('student/index.php')) ?>">Back to Dashboard</a>
    </div>
</div>

<?php if ($profile === null): ?>
    <div class="alert alert-warning">No student profile is linked to this account yet. Please contact the administrator.</div>
    <?php require __DIR__ . '/../includes/footer.php'; ?>
    <?php exit; ?>
<?php endif; ?>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-danger"><?= h($error) ?></div>
<?php endforeach; ?>

<?php if ($success !== null): ?>
    <div class="alert alert-success">
        <?= h($success) ?>
        <?php if (is_array($createdPayment)): ?>
            <div class="mt-2 small">
                <div><strong>Reference:</strong> <?= h((string) ($createdPayment['provider_reference'] ?? '')) ?></div>
                <div><strong>Amount:</strong> PHP <?= h(studentFormatMoney((string) ($createdPayment['amount'] ?? '0'))) ?></div>
                <div><strong>Status:</strong> <?= h(studentPaymentStatusLabel((string) ($createdPayment['status'] ?? 'pending'))) ?></div>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card shadow-sm">
            <div class="card-body">
                <h2 class="h5 mb-3">Payment Form</h2>
                <?php if (empty($assessments)): ?>
                    <p class="text-secondary mb-0">No assessments available.</p>
                <?php else: ?>
                    <form method="post" action="<?= h(appUrl('student/checkout.php')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">

                        <div class="mb-3">
                            <label for="assessment_id" class="form-label">Assessment</label>
                            <select class="form-select" id="assessment_id" name="assessment_id" required>
                                <option value="">Select assessment</option>
                                <?php foreach ($assessments as $a): ?>
                                    <?php
                                        $due = (string) $a['amount_due'];
                                        $paid = number_format((float) $a['confirmed_paid'], 2, '.', '');
                                        $balance = max(((float) $due - (float) $paid), 0);
                                        $label = $a['period_name'] . ' (' . $a['school_year'] . ' / ' . $a['semester'] . ') - Balance PHP ' . number_format($balance, 2);
                                        if ((string) $a['status'] === 'cancelled') {
                                            $label .= ' [Cancelled]';
                                        }
                                    ?>
                                    <option value="<?= h((string) $a['id']) ?>" <?= ((int) $a['id'] === $selectedAssessmentId) ? 'selected' : '' ?>>
                                        <?= h($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="payment_method" class="form-label">Payment Method</label>
                            <select class="form-select" id="payment_method" name="payment_method" required>
                                <?php foreach ($allowedMethods as $value => $label): ?>
                                    <option value="<?= h($value) ?>" <?= ($selectedMethod === $value) ? 'selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="amount" class="form-label">Amount (PHP)</label>
                            <input type="text" class="form-control" id="amount" name="amount" inputmode="decimal" placeholder="0.00" value="<?= h($amountInput) ?>" required>
                            <div class="form-text">Enter an amount up to the remaining balance. Pending payments do not count as paid.</div>
                        </div>

                        <div class="mb-3">
                            <label for="remarks" class="form-label">Remarks (optional)</label>
                            <input type="text" class="form-control" id="remarks" name="remarks" maxlength="255" value="<?= h($remarksInput) ?>">
                        </div>

                        <button type="submit" class="btn btn-primary">Submit Payment (Pending)</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card shadow-sm">
            <div class="card-body">
                <h2 class="h5 mb-3">Selected Assessment</h2>
                <?php if ($selectedAssessment === null): ?>
                    <p class="text-secondary mb-0">Select an assessment to see details.</p>
                <?php else: ?>
                    <?php
                        $due = (string) $selectedAssessment['amount_due'];
                        $paid = number_format((float) $selectedAssessment['confirmed_paid'], 2, '.', '');
                        $balance = max(((float) $due - (float) $paid), 0);
                    ?>
                    <dl class="row mb-0">
                        <dt class="col-6">Period</dt>
                        <dd class="col-6"><?= h((string) $selectedAssessment['period_name']) ?></dd>
                        <dt class="col-6">School Year / Sem</dt>
                        <dd class="col-6"><?= h((string) $selectedAssessment['school_year']) ?> / <?= h((string) $selectedAssessment['semester']) ?></dd>
                        <dt class="col-6">Fee</dt>
                        <dd class="col-6">PHP <?= h(studentFormatMoney($due)) ?></dd>
                        <dt class="col-6">Confirmed Paid</dt>
                        <dd class="col-6">PHP <?= h(studentFormatMoney($paid)) ?></dd>
                        <dt class="col-6">Remaining Balance</dt>
                        <dd class="col-6">PHP <?= h(studentFormatMoney((string) $balance)) ?></dd>
                        <dt class="col-6">Assessment Status</dt>
                        <dd class="col-6"><?= h(studentAssessmentStatusLabel((string) $selectedAssessment['status'])) ?></dd>
                    </dl>
                <?php endif; ?>
            </div>
        </div>
        <div class="alert alert-info mt-3 mb-0">
            <strong>Note:</strong> This checkout creates a <strong>pending</strong> payment record only. It is not confirmed by a browser redirect. Confirmation requires an authorized verification process.
        </div>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
