<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('student');

require_once __DIR__ . '/includes/student_helpers.php';
require_once __DIR__ . '/../services/PaymentService.php';
require_once __DIR__ . '/../services/ReceiptService.php';

$user = currentUser();
$pdo = getDatabaseConnection();
$profile = studentCurrentProfile($pdo, (int) ($user['id'] ?? 0));

$pageTitle = 'Student Checkout (Simulated GCash/Maya)';

function h(?string $value): string
{
    return e($value);
}

function studentCheckoutMoney($value): string
{
    return number_format((float) $value, 2, '.', '');
}

function studentCheckoutMoneyDisplay($value): string
{
    return number_format((float) $value, 2);
}

function studentCheckoutNewSubmitToken(): string
{
    try {
        return bin2hex(random_bytes(16));
    } catch (Throwable $e) {
        return bin2hex((string) microtime(true)) . bin2hex((string) mt_rand());
    }
}

function studentCheckoutEnsureSubmitToken(): string
{
    $token = $_SESSION['student_checkout_submit_token'] ?? null;
    if (!is_string($token) || $token === '') {
        $token = studentCheckoutNewSubmitToken();
        $_SESSION['student_checkout_submit_token'] = $token;
    }
    return $token;
}

function studentCheckoutRedirect(array $params = []): void
{
    $url = appUrl('student/checkout.php');
    if (!empty($params)) {
        $url .= '?' . http_build_query($params);
    }
    header('Location: ' . $url);
    exit;
}

// Local simulated demo methods only. No real gateway / no real credentials collected.
$allowedMethods = [
    'gcash' => 'GCash (Simulated Demo)',
    'maya' => 'Maya (Simulated Demo)',
];

$errors = [];
$success = null;
$createdPayment = null;
$flash = $_SESSION['student_checkout_flash'] ?? null;
unset($_SESSION['student_checkout_flash']);
if (is_array($flash)) {
    $errors = isset($flash['errors']) && is_array($flash['errors']) ? array_values(array_filter($flash['errors'], 'is_string')) : [];
    $success = isset($flash['success']) && is_string($flash['success']) ? $flash['success'] : null;
    $createdPayment = isset($flash['created_payment']) && is_array($flash['created_payment']) ? $flash['created_payment'] : null;
}

$selectedAssessmentId = (int) ($_GET['assessment_id'] ?? $_POST['assessment_id'] ?? 0);
$amountInput = trim((string) ($_POST['amount'] ?? ''));
$selectedMethod = trim((string) ($_POST['payment_method'] ?? 'gcash'));
$remarksInput = trim((string) ($_POST['remarks'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirectAssessmentId = $selectedAssessmentId > 0 ? $selectedAssessmentId : 0;
    $csrfToken = (string) ($_POST['csrf_token'] ?? '');
    $submittedToken = (string) ($_POST['submit_token'] ?? '');
    $sessionToken = $_SESSION['student_checkout_submit_token'] ?? null;
    $action = trim((string) ($_POST['action'] ?? 'create_pending'));
    $postErrors = [];
    $postSuccess = null;
    $postCreatedPayment = null;

    $hasValidSubmitToken = is_string($sessionToken) && $sessionToken !== '' && $submittedToken !== '' && hash_equals($sessionToken, $submittedToken);
    if ($hasValidSubmitToken) {
        // Consume token first so refresh/replay cannot re-submit the same POST.
        unset($_SESSION['student_checkout_submit_token']);
    }

    if (!verifyCsrfToken($csrfToken)) {
        $postErrors[] = 'Invalid session token. Please refresh and try again.';
    }
    if (!$hasValidSubmitToken) {
        $postErrors[] = 'This payment form was already submitted or has expired. Please review the result before trying again.';
    }
    if ($profile === null) {
        $postErrors[] = 'No student profile is linked to this account.';
    }

    if (empty($postErrors) && $profile !== null) {
        if ($action === 'create_pending') {
            if ($selectedAssessmentId <= 0) {
                $postErrors[] = 'Please select a valid assessment.';
            }
            if ($amountInput === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $amountInput) || (float) $amountInput <= 0) {
                $postErrors[] = 'Enter a valid payment amount greater than 0 (up to 2 decimal places).';
            }
            if (!array_key_exists($selectedMethod, $allowedMethods)) {
                $postErrors[] = 'Please select a valid simulated payment method (GCash or Maya).';
            }

            $assessment = null;
            if (empty($postErrors)) {
                $assessment = studentOwnedAssessment($pdo, $selectedAssessmentId, (int) $profile['id']);
                if ($assessment === null) {
                    $postErrors[] = 'Assessment not found or you do not have access to it.';
                } elseif ((string) $assessment['status'] === 'cancelled') {
                    $postErrors[] = 'This assessment is cancelled and cannot accept payments.';
                } else {
                    $due = studentCheckoutMoney((string) $assessment['amount_due']);
                    $paid = studentCheckoutMoney((string) $assessment['confirmed_paid']);
                    $balance = (float) $due - (float) $paid;
                    if ($balance < 0) {
                        $balance = 0.0;
                    }
                    $balanceStr = studentCheckoutMoney((string) $balance);
                    if ((float) $balanceStr <= 0) {
                        $postErrors[] = 'This assessment has no remaining balance.';
                    } elseif ((float) $amountInput - (float) $balanceStr > 0.00001) {
                        $postErrors[] = 'Payment amount cannot exceed the remaining balance (PHP ' . $balanceStr . ').';
                    }
                }
            }

            if (empty($postErrors)) {
                $providerReference = 'SIM-' . strtoupper($selectedMethod) . '-STU' . (int) $profile['id'] . '-A' . $selectedAssessmentId . '-' . gmdate('YmdHis') . '-' . strtoupper(bin2hex(random_bytes(3)));
                $result = PaymentService::createPendingGatewayPayment($pdo, [
                    'assessment_id' => $selectedAssessmentId,
                    'amount' => $amountInput,
                    'actor_user_id' => (int) ($user['id'] ?? 0),
                    'currency_code' => 'PHP',
                    'payment_method' => $selectedMethod,
                    'provider' => $selectedMethod,
                    'provider_reference' => $providerReference,
                    'remarks' => $remarksInput !== '' ? $remarksInput : 'Student simulated ' . strtoupper($selectedMethod) . ' checkout (pending simulation).',
                ]);

                if (!empty($result['ok'])) {
                    $postCreatedPayment = $result['payment'] ?? null;
                    $postSuccess = 'Simulated payment was created as PENDING. No real money was collected. Choose "Simulate Successful Payment" or "Simulate Failed Payment" below to complete the demo outcome.';
                } else {
                    $postErrors[] = (string) ($result['message'] ?? 'Unable to create pending simulated payment.');
                }
            }
        } elseif ($action === 'simulate_success' || $action === 'simulate_failed') {
            $paymentId = (int) ($_POST['payment_id'] ?? 0);
            if ($paymentId <= 0) {
                $postErrors[] = 'A valid pending payment is required.';
            } else {
                $stmt = $pdo->prepare(
                    'SELECT p.id, p.assessment_id, p.amount, p.currency_code, p.payment_method, p.provider, p.provider_reference, p.status, p.payment_source, p.paid_at
                     FROM payments p
                     INNER JOIN assessments a ON a.id = p.assessment_id
                     WHERE p.id = :payment_id AND a.student_id = :student_id
                     LIMIT 1'
                );
                $stmt->execute([
                    'payment_id' => $paymentId,
                    'student_id' => (int) $profile['id'],
                ]);
                $ownedPayment = $stmt->fetch();

                if ($ownedPayment === false) {
                    $postErrors[] = 'Payment not found or you do not have access to it.';
                } else {
                    $redirectAssessmentId = (int) $ownedPayment['assessment_id'];
                    $method = strtolower(trim((string) ($ownedPayment['payment_method'] ?? '')));
                    $provider = strtolower(trim((string) ($ownedPayment['provider'] ?? '')));
                    $source = strtolower(trim((string) ($ownedPayment['payment_source'] ?? '')));
                    $status = strtolower(trim((string) ($ownedPayment['status'] ?? '')));
                    $isSimMethod = in_array($method, ['gcash', 'maya'], true);

                    if ($source !== 'gateway') {
                        $postErrors[] = 'Only gateway demo payments can be simulated here.';
                    } elseif (!$isSimMethod || ($provider !== '' && $provider !== $method)) {
                        $postErrors[] = 'Only GCash or Maya simulated payments can be processed here.';
                    } elseif ($status !== 'pending') {
                        $postErrors[] = 'Only pending payments can be simulated. This payment is already ' . $status . '.';
                    } else {
                        if ($action === 'simulate_success') {
                            $result = PaymentService::confirmPendingPayment($pdo, $paymentId, [
                                'actor_user_id' => (int) ($user['id'] ?? 0),
                                'provider' => $method,
                                'provider_reference' => (string) ($ownedPayment['provider_reference'] ?? ''),
                                'notes' => 'Student simulated successful ' . strtoupper($method) . ' payment (demo only; no real money collected).',
                            ]);
                            if (!empty($result['ok'])) {
                                $receiptResult = ReceiptService::issueReceipt($pdo, $paymentId, (int) ($user['id'] ?? 0));
                                $receiptMsg = '';
                                if (!empty($receiptResult['ok'])) {
                                    $receiptNo = (string) (($receiptResult['receipt']['receipt_number'] ?? ''));
                                    $receiptMsg = $receiptNo !== '' ? ' Receipt ' . $receiptNo . ' is available.' : ' Receipt is available.';
                                } else {
                                    $receiptMsg = ' Receipt could not be issued automatically; you can open the receipt page after confirmation.';
                                }
                                $postSuccess = 'Simulated payment confirmed successfully (demo only). The balance was recalculated using existing payment rules.' . $receiptMsg;
                            } else {
                                $postErrors[] = (string) ($result['message'] ?? 'Unable to confirm simulated payment.');
                            }
                        } else {
                            $result = PaymentService::markPaymentFailed($pdo, $paymentId, [
                                'actor_user_id' => (int) ($user['id'] ?? 0),
                                'notes' => 'Student simulated failed ' . strtoupper($method) . ' payment (demo only; no real money collected).',
                            ]);
                            if (!empty($result['ok'])) {
                                $postSuccess = 'Simulated payment was marked as FAILED (demo only). No balance was reduced and no receipt/permit was issued.';
                            } else {
                                $postErrors[] = (string) ($result['message'] ?? 'Unable to mark simulated payment as failed.');
                            }
                        }
                    }
                }
            }
        } else {
            $postErrors[] = 'Invalid payment action.';
        }
    }

    $_SESSION['student_checkout_flash'] = [
        'errors' => $postErrors,
        'success' => $postSuccess,
        'created_payment' => $postCreatedPayment,
    ];
    $params = [];
    if ($redirectAssessmentId > 0) {
        $params['assessment_id'] = $redirectAssessmentId;
    }
    studentCheckoutRedirect($params);
}

$submitToken = studentCheckoutEnsureSubmitToken();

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

$pendingDemoPayments = [];
if ($profile !== null) {
    $pendingStmt = $pdo->prepare(
        "SELECT p.id, p.assessment_id, p.amount, p.currency_code, p.payment_method, p.provider, p.provider_reference, p.status, p.payment_source, p.created_at,
                a.amount_due,
                ep.name AS period_name, ep.school_year, ep.semester,
                COALESCE(SUM(CASE WHEN p2.status = 'confirmed' THEN p2.amount ELSE 0 END), 0) AS confirmed_paid
         FROM payments p
         INNER JOIN assessments a ON a.id = p.assessment_id
         INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
         LEFT JOIN payments p2 ON p2.assessment_id = a.id
         WHERE a.student_id = :student_id
           AND p.status = 'pending'
           AND p.payment_source = 'gateway'
           AND p.payment_method IN ('gcash','maya')
         GROUP BY p.id, p.assessment_id, p.amount, p.currency_code, p.payment_method, p.provider, p.provider_reference, p.status, p.payment_source, p.created_at, a.amount_due, ep.name, ep.school_year, ep.semester
         ORDER BY p.created_at DESC, p.id DESC"
    );
    $pendingStmt->execute(['student_id' => (int) $profile['id']]);
    $pendingDemoPayments = $pendingStmt->fetchAll();
}

require __DIR__ . '/../includes/header.php';
?>
<div class="page-heading">
    <div>
        <h1 class="page-heading-title">Student Checkout</h1>
        <p class="page-heading-subtitle">Simulated GCash/Maya demo payments for your own assessment. No real money is collected.</p>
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

<div class="alert alert-warning app-alert" role="alert">
    <i class="bi bi-exclamation-triangle-fill app-alert-icon" aria-hidden="true"></i>
    <span><strong>Demo simulation only.</strong> No real money is collected. Do not enter real payment credentials (no real GCash/Maya number, MPIN, OTP, card number, or banking password).</span>
</div>

<?php foreach ($errors as $error): ?>
    <div class="alert alert-danger app-alert" role="alert">
        <i class="bi bi-exclamation-octagon-fill app-alert-icon" aria-hidden="true"></i>
        <span><?= h((string) $error) ?></span>
    </div>
<?php endforeach; ?>

<?php if ($success !== null): ?>
    <div class="alert alert-success app-alert" role="alert">
        <i class="bi bi-check-circle-fill app-alert-icon" aria-hidden="true"></i>
        <span><?= h($success) ?></span>
    </div>
    <?php if (is_array($createdPayment)): ?>
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <div class="info-grid">
                    <div class="info-item">
                        <span class="info-item-label">Reference</span>
                        <span class="info-item-value"><code><?= h((string) ($createdPayment['provider_reference'] ?? '')) ?></code></span>
                    </div>
                    <div class="info-item">
                        <span class="info-item-label">Amount</span>
                        <span class="info-item-value money">PHP <?= h(studentFormatMoney((string) ($createdPayment['amount'] ?? '0'))) ?></span>
                    </div>
                    <div class="info-item">
                        <span class="info-item-label">Status</span>
                        <span class="info-item-value">
                            <span class="badge text-bg-warning">Pending - Simulation Not Completed</span>
                        </span>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <div class="section-heading">
                    <div>
                        <h2>Simulated Payment Form</h2>
                        <p class="section-sub">Create a pending GCash/Maya demo payment for your assessment.</p>
                    </div>
                </div>
                <?php if (empty($assessments)): ?>
                    <p class="app-empty-state mb-0">
                        <i class="bi bi-inbox" aria-hidden="true"></i>
                        No assessments available.
                    </p>
                <?php else: ?>
                    <form method="post" action="<?= h(appUrl('student/checkout.php')) ?>">
                        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                        <input type="hidden" name="submit_token" value="<?= h($submitToken) ?>">
                        <input type="hidden" name="action" value="create_pending">

                        <div class="mb-3">
                            <label for="assessment_id" class="form-label">Assessment</label>
                            <select class="form-select" id="assessment_id" name="assessment_id" required>
                                <option value="">Select assessment</option>
                                <?php foreach ($assessments as $a): ?>
                                    <?php
                                        $due = studentCheckoutMoney((string) $a['amount_due']);
                                        $paid = studentCheckoutMoney((string) $a['confirmed_paid']);
                                        $balance = max(((float) $due - (float) $paid), 0);
                                        $isCancelled = ((string) $a['status'] === 'cancelled');
                                        $isFullyPaid = (!$isCancelled && $balance <= 0.00001);
                                        $label = $a['period_name'] . ' (' . $a['school_year'] . ' / ' . $a['semester'] . ') - Balance PHP ' . number_format($balance, 2);
                                        if ($isCancelled) {
                                            $label .= ' [Cancelled]';
                                        } elseif ($isFullyPaid) {
                                            $label .= ' [Paid / No Balance]';
                                        }
                                        $isDisabled = $isCancelled || $isFullyPaid;
                                    ?>
                                    <option value="<?= h((string) $a['id']) ?>" <?= ((int) $a['id'] === $selectedAssessmentId) ? 'selected' : '' ?><?= $isDisabled ? ' disabled' : '' ?>>
                                        <?= h($label) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="mb-3">
                            <label for="payment_method" class="form-label">Payment Method (Simulated)</label>
                            <select class="form-select" id="payment_method" name="payment_method" required>
                                <?php foreach ($allowedMethods as $value => $label): ?>
                                    <option value="<?= h($value) ?>" <?= ($selectedMethod === $value) ? 'selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">GCash and Maya are local demo simulations only.</div>
                        </div>

                        <div class="mb-3">
                            <label for="amount" class="form-label">Amount (PHP)</label>
                            <input type="text" class="form-control" id="amount" name="amount" inputmode="decimal" placeholder="0.00" value="<?= h($amountInput) ?>" required>
                            <div class="form-text">Enter an amount greater than 0 and not more than the remaining balance. Pending simulation does not reduce your balance.</div>
                        </div>

                        <div class="mb-3">
                            <label for="remarks" class="form-label">Remarks (optional)</label>
                            <input type="text" class="form-control" id="remarks" name="remarks" maxlength="255" value="<?= h($remarksInput) ?>" placeholder="Optional note for this simulated payment">
                        </div>

                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-send" aria-hidden="true"></i>
                            Create Pending Simulated Payment
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card shadow-sm">
            <div class="card-body">
                <div class="section-heading">
                    <div>
                        <h2>Selected Assessment</h2>
                        <p class="section-sub">Details of the assessment being paid.</p>
                    </div>
                </div>
                <?php if ($selectedAssessment === null): ?>
                    <p class="app-empty-state mb-0">
                        <i class="bi bi-info-circle" aria-hidden="true"></i>
                        Select an assessment to see details.
                    </p>
                <?php else: ?>
                    <?php
                        $due = studentCheckoutMoney((string) $selectedAssessment['amount_due']);
                        $paid = studentCheckoutMoney((string) $selectedAssessment['confirmed_paid']);
                        $balance = max(((float) $due - (float) $paid), 0);
                    ?>
                    <div class="info-grid">
                        <div class="info-item">
                            <span class="info-item-label">Period</span>
                            <span class="info-item-value"><?= h((string) $selectedAssessment['period_name']) ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-item-label">School Year / Sem</span>
                            <span class="info-item-value"><?= h((string) $selectedAssessment['school_year']) ?> / <?= h((string) $selectedAssessment['semester']) ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-item-label">Amount Due</span>
                            <span class="info-item-value money">PHP <?= h(studentCheckoutMoneyDisplay($due)) ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-item-label">Amount Already Paid (Confirmed)</span>
                            <span class="info-item-value money">PHP <?= h(studentCheckoutMoneyDisplay($paid)) ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-item-label">Remaining Balance</span>
                            <span class="info-item-value money">PHP <?= h(studentCheckoutMoneyDisplay((string) $balance)) ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-item-label">Assessment Status</span>
                            <span class="info-item-value"><?= h(studentAssessmentStatusLabel((string) $selectedAssessment['status'])) ?></span>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="alert alert-info app-alert mt-3 mb-0" role="alert">
            <i class="bi bi-info-circle-fill app-alert-icon" aria-hidden="true"></i>
            <span><strong>How this demo works:</strong> Creating a payment records it as <strong>Pending - Simulation Not Completed</strong>. It does <strong>not</strong> reduce your balance and does <strong>not</strong> issue a receipt or permit. Use the simulation buttons below to mark the pending demo payment as <strong>Confirmed</strong> or <strong>Failed</strong>. No real GCash/Maya payment is sent.</span>
        </div>
    </div>
</div>

<div class="card shadow-sm mt-4">
    <div class="card-body">
        <div class="section-heading">
            <div>
                <h2>Pending Simulated Payments</h2>
                <p class="section-sub">Only your own pending GCash/Maya demo payments can be simulated here.</p>
            </div>
        </div>
        <?php if (empty($pendingDemoPayments)): ?>
            <p class="app-empty-state mb-0">
                <i class="bi bi-inbox" aria-hidden="true"></i>
                No pending simulated GCash/Maya payments.
            </p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Assessment</th>
                            <th>Method</th>
                            <th class="text-end">Amount</th>
                            <th>Status</th>
                            <th style="min-width: 260px;">Simulation Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($pendingDemoPayments as $p): ?>
                        <?php
                            $due = studentCheckoutMoney((string) ($p['amount_due'] ?? '0'));
                            $paid = studentCheckoutMoney((string) ($p['confirmed_paid'] ?? '0'));
                            $balance = max(((float) $due - (float) $paid), 0);
                            $method = strtolower((string) ($p['payment_method'] ?? ''));
                            $methodLabel = $method === 'gcash' ? 'GCash (Simulated Demo)' : ($method === 'maya' ? 'Maya (Simulated Demo)' : strtoupper($method));
                        ?>
                        <tr>
                            <td>
                                <code><?= h((string) ($p['provider_reference'] ?? '')) ?></code>
                                <div class="small text-secondary"><?= h((string) ($p['created_at'] ?? '')) ?> UTC</div>
                            </td>
                            <td>
                                <div class="fw-semibold"><?= h((string) ($p['period_name'] ?? 'Assessment')) ?></div>
                                <div class="small text-secondary"><?= h((string) ($p['school_year'] ?? '')) ?> / <?= h((string) ($p['semester'] ?? '')) ?></div>
                                <div class="small text-secondary">Remaining balance: PHP <?= h(studentCheckoutMoneyDisplay((string) $balance)) ?></div>
                            </td>
                            <td><?= h($methodLabel) ?></td>
                            <td class="text-end money">PHP <?= h(studentCheckoutMoneyDisplay((string) ($p['amount'] ?? '0'))) ?></td>
                            <td><span class="badge text-bg-warning">Pending - Simulation Not Completed</span></td>
                            <td>
                                <div class="d-flex flex-wrap gap-2">
                                    <form method="post" action="<?= h(appUrl('student/checkout.php')) ?>" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                                        <input type="hidden" name="submit_token" value="<?= h($submitToken) ?>">
                                        <input type="hidden" name="action" value="simulate_success">
                                        <input type="hidden" name="assessment_id" value="<?= h((string) ($p['assessment_id'] ?? '')) ?>">
                                        <input type="hidden" name="payment_id" value="<?= h((string) ($p['id'] ?? '')) ?>">
                                        <button type="submit" class="btn btn-sm btn-success" onclick="return confirm('Simulate SUCCESS for this pending demo payment? This will confirm the payment using existing server-side rules. No real money is collected.');">
                                            Simulate Successful Payment
                                        </button>
                                    </form>
                                    <form method="post" action="<?= h(appUrl('student/checkout.php')) ?>" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                                        <input type="hidden" name="submit_token" value="<?= h($submitToken) ?>">
                                        <input type="hidden" name="action" value="simulate_failed">
                                        <input type="hidden" name="assessment_id" value="<?= h((string) ($p['assessment_id'] ?? '')) ?>">
                                        <input type="hidden" name="payment_id" value="<?= h((string) ($p['id'] ?? '')) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Simulate FAILURE for this pending demo payment? It will be marked Failed and will not reduce the balance.');">
                                            Simulate Failed Payment
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
