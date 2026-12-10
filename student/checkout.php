<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('student');

require_once __DIR__ . '/includes/student_helpers.php';
require_once __DIR__ . '/../services/PaymentService.php';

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
$flash = $_SESSION['student_checkout_flash'] ?? null;
unset($_SESSION['student_checkout_flash']);
if (is_array($flash)) {
    $errors = isset($flash['errors']) && is_array($flash['errors']) ? array_values(array_filter($flash['errors'], 'is_string')) : [];
    $success = isset($flash['success']) && is_string($flash['success']) ? $flash['success'] : null;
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
    $postErrors = [];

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
                    $postErrors[] = 'This assessment is fully paid and cannot accept another payment.';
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
                $payment = $result['payment'] ?? null;
                $paymentId = (int) (($payment['id'] ?? 0));
                if ($paymentId > 0) {
                    header('Location: ' . appUrl('student/payment-details.php?payment_id=' . urlencode((string) $paymentId) . '&created=1'));
                    exit;
                }
                $postErrors[] = 'Pending payment was created but the payment details page could not be opened. Please check your payment history.';
            } else {
                $postErrors[] = (string) ($result['message'] ?? 'Unable to create pending simulated payment.');
            }
        }
    }

    $_SESSION['student_checkout_flash'] = [
        'errors' => $postErrors,
        'success' => null,
    ];
    studentCheckoutRedirect($redirectAssessmentId > 0 ? ['assessment_id' => $redirectAssessmentId] : []);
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

$payableAssessments = [];
foreach ($assessments as $a) {
    $due = (float) studentCheckoutMoney((string) $a['amount_due']);
    $paid = (float) studentCheckoutMoney((string) $a['confirmed_paid']);
    $balance = max($due - $paid, 0.0);
    $isCancelled = ((string) $a['status'] === 'cancelled');
    $isFullyPaid = $balance <= 0.00001;
    if ($isCancelled || $isFullyPaid) {
        continue;
    }
    $a['balance_due_value'] = studentCheckoutMoney((string) $balance);
    $payableAssessments[] = $a;
}

if ($selectedAssessmentId <= 0 && !empty($payableAssessments)) {
    $selectedAssessmentId = (int) $payableAssessments[0]['id'];
}

$selectedAssessment = null;
if ($profile !== null && $selectedAssessmentId > 0) {
    $selectedAssessment = studentOwnedAssessment($pdo, $selectedAssessmentId, (int) $profile['id']);
}
$selectedIsPayable = false;
$selectedBalance = '0.00';
if (is_array($selectedAssessment)) {
    $due = (float) studentCheckoutMoney((string) $selectedAssessment['amount_due']);
    $paid = (float) studentCheckoutMoney((string) $selectedAssessment['confirmed_paid']);
    $selectedBalance = studentCheckoutMoney((string) max($due - $paid, 0.0));
    $selectedIsPayable = ((string) $selectedAssessment['status'] !== 'cancelled') && ((float) $selectedBalance > 0.00001);
}
if ($amountInput === '' && $selectedIsPayable) {
    $amountInput = $selectedBalance;
}

require __DIR__ . '/../includes/header.php';
?>
<div class="page-heading">
    <div>
        <h1 class="page-heading-title">Student Checkout</h1>
        <p class="page-heading-subtitle">Create a local simulated GCash/Maya payment for your own assessment. No real money is collected.</p>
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
    <span><strong>Demo simulation only.</strong> This is a local demonstration system. No real money is collected. Do not enter real GCash numbers, MPINs, OTPs, card numbers, Maya credentials, or banking passwords.</span>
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
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <div class="section-heading">
                    <div>
                        <h2>Simulated Payment Form</h2>
                        <p class="section-sub">Select a payable assessment, choose GCash/Maya (demo), then continue to the simulated checkout.</p>
                    </div>
                </div>
                <?php if (empty($payableAssessments)): ?>
                    <div class="alert alert-info app-alert mb-0" role="alert">
                        <i class="bi bi-info-circle-fill app-alert-icon" aria-hidden="true"></i>
                        <span>No payable assessments right now. Fully paid and cancelled assessments are not available for payment.</span>
                    </div>
                <?php else: ?>
                    <form method="post" action="<?= h(appUrl('student/checkout.php')) ?>" id="studentCheckoutForm">
                        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                        <input type="hidden" name="submit_token" value="<?= h($submitToken) ?>">

                        <div class="mb-3">
                            <label for="assessment_id" class="form-label">Assessment</label>
                            <select class="form-select" id="assessment_id" name="assessment_id" required>
                                <option value="">Select assessment</option>
                                <?php foreach ($payableAssessments as $a): ?>
                                    <?php
                                        $balance = (string) $a['balance_due_value'];
                                        $label = $a['period_name'] . ' (' . $a['school_year'] . ' / ' . $a['semester'] . ') - Balance PHP ' . number_format((float) $balance, 2);
                                    ?>
                                    <option
                                        value="<?= h((string) $a['id']) ?>"
                                        data-balance="<?= h($balance) ?>"
                                        data-due="<?= h(studentCheckoutMoney((string) $a['amount_due'])) ?>"
                                        data-paid="<?= h(studentCheckoutMoney((string) $a['confirmed_paid'])) ?>"
                                        data-status="<?= h((string) $a['status']) ?>"
                                        <?= ((int) $a['id'] === $selectedAssessmentId) ? 'selected' : '' ?>
                                    ><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">Only assessments with an outstanding balance are listed.</div>
                        </div>

                        <div class="mb-3">
                            <label for="payment_method" class="form-label">Payment Method (Simulated)</label>
                            <select class="form-select" id="payment_method" name="payment_method" required>
                                <?php foreach ($allowedMethods as $value => $label): ?>
                                    <option value="<?= h($value) ?>" <?= ($selectedMethod === $value) ? 'selected' : '' ?>><?= h($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text">GCash and Maya are local demo simulations only. No real wallet transaction is sent.</div>
                        </div>

                        <div class="mb-3">
                            <label for="amount" class="form-label">Amount (PHP)</label>
                            <input type="number" class="form-control" id="amount" name="amount" min="0.01" step="0.01" max="<?= h($selectedIsPayable ? $selectedBalance : '0.00') ?>" inputmode="decimal" placeholder="0.00" value="<?= h($amountInput) ?>" required>
                            <div class="form-text">Enter an amount greater than 0 and not more than the remaining balance. Pending simulation does not reduce your balance.</div>
                        </div>

                        <div class="mb-3">
                            <label for="remarks" class="form-label">Remarks (optional)</label>
                            <input type="text" class="form-control" id="remarks" name="remarks" maxlength="255" value="<?= h($remarksInput) ?>" placeholder="Optional note for this simulated payment">
                        </div>

                        <button type="submit" class="btn btn-primary" <?= !$selectedIsPayable ? 'disabled' : '' ?>>
                            <i class="bi bi-arrow-right-circle" aria-hidden="true"></i>
                            Continue to Simulated Checkout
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
                <?php if (!is_array($selectedAssessment) || !$selectedIsPayable): ?>
                    <p class="app-empty-state mb-0">
                        <i class="bi bi-info-circle" aria-hidden="true"></i>
                        Select a payable assessment to see details.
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
                            <span class="info-item-value" id="summaryPeriod"><?= h((string) $selectedAssessment['period_name']) ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-item-label">School Year / Sem</span>
                            <span class="info-item-value"><?= h((string) $selectedAssessment['school_year']) ?> / <?= h((string) $selectedAssessment['semester']) ?></span>
                        </div>
                        <div class="info-item">
                            <span class="info-item-label">Amount Due</span>
                            <span class="info-item-value money">PHP <span id="summaryDue"><?= h(studentCheckoutMoneyDisplay($due)) ?></span></span>
                        </div>
                        <div class="info-item">
                            <span class="info-item-label">Amount Already Paid (Confirmed)</span>
                            <span class="info-item-value money">PHP <span id="summaryPaid"><?= h(studentCheckoutMoneyDisplay($paid)) ?></span></span>
                        </div>
                        <div class="info-item">
                            <span class="info-item-label">Remaining Balance</span>
                            <span class="info-item-value money">PHP <span id="summaryBalance"><?= h(studentCheckoutMoneyDisplay((string) $balance)) ?></span></span>
                        </div>
                        <div class="info-item">
                            <span class="info-item-label">Assessment Status</span>
                            <span class="info-item-value"><span id="summaryStatus"><?= h(studentAssessmentStatusLabel((string) $selectedAssessment['status'])) ?></span></span>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="alert alert-info app-alert mt-3 mb-0" role="alert">
            <i class="bi bi-info-circle-fill app-alert-icon" aria-hidden="true"></i>
            <span><strong>How this works:</strong> Submit this form to create a pending simulated payment, then complete the demo GCash/Maya checkout on the next page. No real money is collected. Your balance changes only after the simulated payment is confirmed by the server.</span>
        </div>
    </div>
</div>

<script>
(function () {
    var select = document.getElementById('assessment_id');
    var amount = document.getElementById('amount');
    if (!select || !amount) return;

    function syncAmount() {
        var opt = select.options[select.selectedIndex];
        if (!opt) return;
        var balance = opt.getAttribute('data-balance');
        if (!balance) return;
        amount.max = balance;
        if (!amount.value || Number(amount.value) > Number(balance)) {
            amount.value = balance;
        }
        if (Number(balance) <= 0) {
            amount.value = '';
        }
    }

    select.addEventListener('change', function () {
        // Navigate to refresh server-rendered summary safely.
        var id = select.value;
        var url = new URL(window.location.href);
        if (id) { url.searchParams.set('assessment_id', id); } else { url.searchParams.delete('assessment_id'); }
        window.location.href = url.toString();
    });

    amount.addEventListener('input', function () {
        var max = parseFloat(amount.max || '0');
        var val = parseFloat(amount.value || '0');
        if (max > 0 && val > max) {
            amount.value = amount.max;
        }
    });

    syncAmount();
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
