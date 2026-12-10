<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('student');

require_once __DIR__ . '/includes/student_helpers.php';
require_once __DIR__ . '/../services/PaymentService.php';
require_once __DIR__ . '/../services/ReceiptService.php';
require_once __DIR__ . '/../services/PermitService.php';

$user = currentUser();
$pdo = getDatabaseConnection();
$profile = studentCurrentProfile($pdo, (int) ($user['id'] ?? 0));

$pageTitle = 'Simulated Payment Checkout';

function h(?string $value): string { return e($value); }
function pdMoney($value): string { return number_format((float) $value, 2); }

function pdNewToken(): string
{
    try { return bin2hex(random_bytes(16)); } catch (Throwable $e) { return bin2hex((string) microtime(true)) . bin2hex((string) mt_rand()); }
}
function pdEnsureToken(int $paymentId): string
{
    $key = 'pd_sim_token_' . $paymentId;
    $token = $_SESSION[$key] ?? null;
    if (!is_string($token) || $token === '') {
        $token = pdNewToken();
        $_SESSION[$key] = $token;
    }
    return $token;
}
function pdConsumeToken(int $paymentId, string $submitted): bool
{
    $key = 'pd_sim_token_' . $paymentId;
    $sessionToken = $_SESSION[$key] ?? null;
    unset($_SESSION[$key]); // single-use
    return is_string($sessionToken) && $sessionToken !== '' && $submitted !== '' && hash_equals($sessionToken, $submitted);
}
function pdRedirect(int $paymentId, array $params = []): void
{
    $params = array_merge(['payment_id' => $paymentId], $params);
    header('Location: ' . appUrl('student/payment-details.php?' . http_build_query($params)));
    exit;
}

$paymentId = (int) ($_GET['payment_id'] ?? $_POST['payment_id'] ?? 0);
$flash = $_SESSION['pd_flash_' . $paymentId] ?? null;
if (is_array($flash)) {
    unset($_SESSION['pd_flash_' . $paymentId]);
}

$error = null;
$payment = null;

$loadPayment = function () use ($pdo, $profile, $paymentId): ?array {
    if ($profile === null || $paymentId <= 0) return null;
    $stmt = $pdo->prepare(
        'SELECT p.id, p.assessment_id, p.amount, p.currency_code, p.payment_method, p.provider, p.provider_reference,
                p.status, p.payment_source, p.created_at, p.paid_at, p.remarks,
                a.amount_due, a.status AS assessment_status, a.student_id,
                ep.name AS period_name, ep.school_year, ep.semester,
                sp.student_number,
                u.full_name AS student_name
         FROM payments p
         INNER JOIN assessments a ON a.id = p.assessment_id
         INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
         INNER JOIN student_profiles sp ON sp.id = a.student_id
         INNER JOIN users u ON u.id = sp.user_id
         WHERE p.id = :payment_id AND a.student_id = :student_id
         LIMIT 1'
    );
    $stmt->execute(['payment_id' => $paymentId, 'student_id' => (int) $profile['id']]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
};

if ($profile === null) {
    $error = 'No student profile is linked to this account.';
} elseif ($paymentId <= 0) {
    $error = 'A valid payment was not specified.';
} else {
    $payment = $loadPayment();
    if ($payment === null) {
        $error = 'Payment not found or you do not have access to it.';
    } else {
        $method = strtolower(trim((string) ($payment['payment_method'] ?? '')));
        $source = strtolower(trim((string) ($payment['payment_source'] ?? '')));
        if ($source !== 'gateway' || !in_array($method, ['gcash', 'maya'], true)) {
            $error = 'This payment is not a student simulated GCash/Maya payment.';
            $payment = null;
        }
    }
}

// Handle simulation outcome (POST only, server-side, CSRF + ownership + pending checks).
if ($error === null && $payment !== null && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $postErrors = [];
    $csrf = (string) ($_POST['csrf_token'] ?? '');
    $submittedToken = (string) ($_POST['sim_token'] ?? '');
    $outcome = trim((string) ($_POST['outcome'] ?? ''));

    $tokenOk = pdConsumeToken($paymentId, $submittedToken);
    if (!verifyCsrfToken($csrf)) {
        $postErrors[] = 'Invalid session token. Please refresh and try again.';
    }
    if (!$tokenOk) {
        $postErrors[] = 'This simulation request was already submitted or has expired. Please review the current payment status.';
    }
    if (!in_array($outcome, ['success', 'failed', 'cancelled'], true)) {
        $postErrors[] = 'Invalid simulation outcome.';
    }

    // Reload + lock-relevant checks happen in service; we also do ownership/status precheck here.
    $fresh = $loadPayment();
    if ($fresh === null) {
        $postErrors[] = 'Payment not found or you do not have access to it.';
    } else {
        $payment = $fresh;
        $status = strtolower((string) $payment['status']);
        if ($status !== 'pending') {
            $postErrors[] = 'This payment is no longer pending (current status: ' . $status . '). It cannot be processed again.';
        }
    }

    if (empty($postErrors) && $payment !== null) {
        $actorId = (int) ($user['id'] ?? 0);
        $method = strtolower((string) $payment['payment_method']);
        $ref = (string) ($payment['provider_reference'] ?? '');

        if ($outcome === 'success') {
            // Server-side confirmation using stored amount (service rechecks pending/balance/ownership context via assessment lock).
            $result = PaymentService::confirmPendingPayment($pdo, $paymentId, [
                'actor_user_id' => $actorId,
                'provider' => $method,
                'provider_reference' => $ref,
                'notes' => 'Student completed local simulated ' . strtoupper($method) . ' checkout (SUCCESS). No real money collected.',
            ]);
            if (!empty($result['ok'])) {
                $receipt = ReceiptService::issueReceipt($pdo, $paymentId, $actorId);
                $receiptNo = (!empty($receipt['ok'])) ? (string) (($receipt['receipt']['receipt_number'] ?? '')) : '';
                $msg = 'Simulated ' . strtoupper($method) . ' payment confirmed automatically. Balance updated.';
                if ($receiptNo !== '') $msg .= ' Receipt ' . $receiptNo . ' issued.';
                elseif (!empty($result['already_confirmed'])) $msg = 'This payment was already confirmed.';
                else $msg .= ' Receipt could not be issued automatically: ' . (string) (($receipt['message'] ?? 'Unknown error.'));
                $_SESSION['pd_flash_' . $paymentId] = ['type' => 'success', 'message' => $msg];
                pdRedirect($paymentId);
            } else {
                $postErrors[] = (string) ($result['message'] ?? 'Unable to confirm simulated payment.');
            }
        } elseif ($outcome === 'failed') {
            $result = PaymentService::markPaymentFailed($pdo, $paymentId, [
                'actor_user_id' => $actorId,
                'notes' => 'Student completed local simulated ' . strtoupper($method) . ' checkout (FAILED). No real money collected.',
            ]);
            if (!empty($result['ok'])) {
                $_SESSION['pd_flash_' . $paymentId] = ['type' => 'warning', 'message' => 'Simulated payment failed. No balance was reduced and no receipt was issued.'];
                pdRedirect($paymentId);
            } else {
                $postErrors[] = (string) ($result['message'] ?? 'Unable to mark simulated payment as failed.');
            }
        } else { // cancelled
            $result = PaymentService::markPaymentVoided($pdo, $paymentId, [
                'actor_user_id' => $actorId,
                'notes' => 'Student cancelled local simulated ' . strtoupper($method) . ' checkout. No real money collected.',
            ]);
            if (!empty($result['ok'])) {
                $_SESSION['pd_flash_' . $paymentId] = ['type' => 'secondary', 'message' => 'Simulated payment was cancelled. No balance was reduced and no receipt was issued.'];
                pdRedirect($paymentId);
            } else {
                $postErrors[] = (string) ($result['message'] ?? 'Unable to cancel simulated payment.');
            }
        }
    }

    if (!empty($postErrors)) {
        $_SESSION['pd_flash_' . $paymentId] = ['type' => 'danger', 'message' => implode(' ', $postErrors)];
        pdRedirect($paymentId);
    }
}

// Reload after possible redirect/processing.
if ($error === null) {
    $payment = $loadPayment();
    if ($payment === null) {
        $error = 'Payment not found or you do not have access to it.';
    }
}

$method = '';
$methodLabel = '';
$status = '';
$statusLabel = '';
$statusBadge = 'text-bg-secondary';
$qrPayload = '';
$canSimulate = false;
$receipt = null;
$balanceInfo = null;
$permitEligible = false;
if (is_array($payment)) {
    $method = strtolower((string) $payment['payment_method']);
    $methodLabel = $method === 'gcash' ? 'GCash (Simulated Demo)' : 'Maya (Simulated Demo)';
    $status = strtolower((string) $payment['status']);
    $statusLabel = match ($status) {
        'pending' => 'Pending - Awaiting Simulated Checkout Result',
        'confirmed' => 'Confirmed',
        'failed' => 'Failed',
        'cancelled' => 'Cancelled',
        'voided' => 'Cancelled',
        'refunded' => 'Refunded',
        default => ucfirst($status),
    };
    $statusBadge = match ($status) {
        'pending' => 'text-bg-warning',
        'confirmed' => 'text-bg-success',
        'failed' => 'text-bg-danger',
        'cancelled', 'voided' => 'text-bg-secondary',
        'refunded' => 'text-bg-info',
        default => 'text-bg-secondary',
    };
    $canSimulate = ($status === 'pending');
    $qrPayload = 'DEMO-PAYMENT|NOT-A-REAL-GCASH-MAYA-PAYMENT|REF=' . (string) $payment['provider_reference'] . '|METHOD=' . strtoupper($method) . '|AMOUNT=' . number_format((float) $payment['amount'], 2, '.', '') . '|CURRENCY=' . (string) $payment['currency_code'];

    $receiptRes = ReceiptService::getReceiptByPaymentId($pdo, (int) $payment['id']);
    if (!empty($receiptRes['ok']) && !empty($receiptRes['receipt'])) {
        $receipt = $receiptRes['receipt'];
    }

    $balanceStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(CASE WHEN status = 'confirmed' THEN amount ELSE 0 END), 0) AS confirmed_paid
         FROM payments WHERE assessment_id = :aid"
    );
    $balanceStmt->execute(['aid' => (int) $payment['assessment_id']]);
    $confirmedPaid = (float) $balanceStmt->fetchColumn();
    $amountDue = (float) $payment['amount_due'];
    $remaining = max($amountDue - $confirmedPaid, 0.0);
    $balanceInfo = ['amount_due' => $amountDue, 'confirmed_paid' => $confirmedPaid, 'remaining' => $remaining];
    $permitEligible = ($remaining <= 0.00001) && strtolower((string) $payment['assessment_status']) !== 'cancelled';
}

$simToken = ($canSimulate && is_array($payment)) ? pdEnsureToken((int) $payment['id']) : '';

require __DIR__ . '/../includes/header.php';
?>
<div class="page-heading">
    <div>
        <h1 class="page-heading-title">Simulated <?= h($methodLabel !== '' ? $methodLabel : 'GCash/Maya') ?> Checkout</h1>
        <p class="page-heading-subtitle">Local demo checkout only. No real money is collected and no real wallet is contacted.</p>
    </div>
    <div class="d-flex gap-2">
        <a class="btn btn-outline-secondary" href="<?= h(appUrl('student/checkout.php')) ?>">
            <i class="bi bi-arrow-left" aria-hidden="true"></i>
            Back to Checkout
        </a>
        <a class="btn btn-outline-primary" href="<?= h(appUrl('student/index.php')) ?>">Dashboard</a>
    </div>
</div>

<?php if (is_array($flash) && !empty($flash['message'])): ?>
    <?php $ft = (string) ($flash['type'] ?? 'info'); ?>
    <div class="alert alert-<?= h($ft) ?> app-alert" role="alert">
        <i class="bi bi-info-circle-fill app-alert-icon" aria-hidden="true"></i>
        <span><?= h((string) $flash['message']) ?></span>
    </div>
<?php endif; ?>

<?php if ($error !== null): ?>
    <div class="alert alert-danger app-alert" role="alert">
        <i class="bi bi-exclamation-octagon-fill app-alert-icon" aria-hidden="true"></i>
        <span><?= h($error) ?></span>
    </div>
    <?php require __DIR__ . '/../includes/footer.php'; ?>
    <?php exit; ?>
<?php endif; ?>

<div class="alert alert-warning app-alert" role="alert">
    <i class="bi bi-exclamation-triangle-fill app-alert-icon" aria-hidden="true"></i>
    <span><strong>DEMO ONLY - NOT A REAL PAYMENT.</strong> This simulates a <?= h($methodLabel) ?> checkout locally for capstone demonstration. No real money is collected, no real wallet is debited, and no real credentials are requested.</span>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <div class="section-heading">
                    <div>
                        <h2>Checkout Details</h2>
                        <p class="section-sub">Review the simulated <?= h($methodLabel) ?> transaction.</p>
                    </div>
                    <span class="badge <?= h($statusBadge) ?>"><?= h($statusLabel) ?></span>
                </div>

                <div class="info-grid">
                    <div class="info-item"><span class="info-item-label">Payment Method</span><span class="info-item-value"><?= h($methodLabel) ?></span></div>
                    <div class="info-item"><span class="info-item-label">Reference Number</span><span class="info-item-value"><code><?= h((string) $payment['provider_reference']) ?></code></span></div>
                    <div class="info-item"><span class="info-item-label">Assessment / Examination Period</span><span class="info-item-value"><?= h((string) $payment['period_name']) ?> (<?= h((string) $payment['school_year']) ?> / <?= h((string) $payment['semester']) ?>)</span></div>
                    <div class="info-item"><span class="info-item-label">Student</span><span class="info-item-value"><?= h((string) $payment['student_name']) ?> (<?= h((string) $payment['student_number']) ?>)</span></div>
                    <div class="info-item"><span class="info-item-label">Amount to Pay</span><span class="info-item-value money">PHP <?= h(pdMoney($payment['amount'])) ?></span></div>
                    <div class="info-item"><span class="info-item-label">Created</span><span class="info-item-value"><?= h((string) $payment['created_at']) ?></span></div>
                    <div class="info-item"><span class="info-item-label">Current Status</span><span class="info-item-value"><span class="badge <?= h($statusBadge) ?>"><?= h($statusLabel) ?></span></div>
                    <div class="info-item"><span class="info-item-label">Validity</span><span class="info-item-value">Local demo request (no real wallet expiry)</span></div>
                </div>

                <?php if (is_array($balanceInfo)): ?>
                    <hr>
                    <div class="section-heading mb-2"><div><h3 class="h6 mb-0">Assessment Balance</h3></div></div>
                    <div class="info-grid">
                        <div class="info-item"><span class="info-item-label">Amount Due</span><span class="info-item-value money">PHP <?= h(pdMoney($balanceInfo['amount_due'])) ?></span></div>
                        <div class="info-item"><span class="info-item-label">Confirmed Paid</span><span class="info-item-value money">PHP <?= h(pdMoney($balanceInfo['confirmed_paid'])) ?></span></div>
                        <div class="info-item"><span class="info-item-label">Remaining Balance</span><span class="info-item-value money">PHP <?= h(pdMoney($balanceInfo['remaining'])) ?></span></div>
                        <div class="info-item"><span class="info-item-label">QR Permit Eligibility</span>
                            <span class="info-item-value">
                                <?php if ($permitEligible): ?>
                                    <span class="badge text-bg-success">Eligible (subject to permit rules)</span>
                                <?php else: ?>
                                    <span class="badge text-bg-secondary">Not yet eligible (full payment required)</span>
                                <?php endif; ?>
                            </span>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if (is_array($receipt)): ?>
                    <div class="alert alert-success app-alert mt-3 mb-0" role="alert">
                        <i class="bi bi-receipt app-alert-icon" aria-hidden="true"></i>
                        <span>Receipt issued: <strong><?= h((string) ($receipt['receipt_number'] ?? '')) ?></strong></span>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <div class="section-heading">
                    <div>
                        <h2>Demo QR / Reference</h2>
                        <p class="section-sub">For demonstration only.</p>
                    </div>
                </div>
                <div class="alert alert-danger app-alert" role="alert">
                    <i class="bi bi-exclamation-octagon-fill app-alert-icon" aria-hidden="true"></i>
                    <span><strong>DEMO QR - NOT A REAL PAYMENT.</strong> Scanning this in a real GCash/Maya app will not transfer money.</span>
                </div>
                <div class="d-flex justify-content-center my-3">
                    <div id="demoPaymentQr" class="p-3 bg-white border rounded" aria-label="Demo payment QR code"></div>
                </div>
                <p class="small text-muted text-break mb-0"><strong>Reference:</strong> <code><?= h((string) $payment['provider_reference']) ?></code></p>
            </div>
        </div>

        <div class="card shadow-sm">
            <div class="card-body">
                <div class="section-heading">
                    <div>
                        <h2>Complete Simulated Checkout</h2>
                        <p class="section-sub">Choose a local demo outcome. The server processes the result.</p>
                    </div>
                </div>

                <?php if ($canSimulate): ?>
                    <p class="small text-muted">This is a local simulation. No real GCash/Maya login, MPIN, OTP, or wallet credentials are needed or accepted.</p>

                    <form method="post" action="<?= h(appUrl('student/payment-details.php')) ?>" class="d-grid gap-2">
                        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                        <input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>">
                        <input type="hidden" name="sim_token" value="<?= h($simToken) ?>">
                        <input type="hidden" name="outcome" value="success">
                        <button type="submit" class="btn btn-success" data-confirm="Complete this simulated <?= h(strtoupper($method)) ?> payment as SUCCESS? The server will confirm the stored amount, update balance, and issue a receipt if applicable." data-confirm-title="Complete Demo Payment" data-confirm-ok="Confirm Success" data-confirm-variant="btn-success">
                            <i class="bi bi-check-circle" aria-hidden="true"></i> Complete Demo Payment (Success)
                        </button>
                    </form>

                    <form method="post" action="<?= h(appUrl('student/payment-details.php')) ?>" class="d-grid gap-2 mt-2">
                        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                        <input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>">
                        <input type="hidden" name="sim_token" value="<?= h($simToken) ?>">
                        <input type="hidden" name="outcome" value="failed">
                        <button type="submit" class="btn btn-outline-danger" data-confirm="Simulate this <?= h(strtoupper($method)) ?> payment as FAILED? No balance will be reduced and no receipt will be issued." data-confirm-title="Simulate Failed Payment" data-confirm-ok="Mark Failed" data-confirm-variant="btn-danger">
                            <i class="bi bi-x-circle" aria-hidden="true"></i> Simulate Failed Payment
                        </button>
                    </form>

                    <form method="post" action="<?= h(appUrl('student/payment-details.php')) ?>" class="d-grid gap-2 mt-2">
                        <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                        <input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>">
                        <input type="hidden" name="sim_token" value="<?= h($simToken) ?>">
                        <input type="hidden" name="outcome" value="cancelled">
                        <button type="submit" class="btn btn-outline-secondary" data-confirm="Cancel this simulated <?= h(strtoupper($method)) ?> payment? No balance will be reduced and no receipt will be issued." data-confirm-title="Cancel Simulated Payment" data-confirm-ok="Cancel Payment" data-confirm-variant="btn-secondary">
                            <i class="bi bi-slash-circle" aria-hidden="true"></i> Cancel Simulation
                        </button>
                    </form>
                <?php else: ?>
                    <div class="alert alert-info app-alert mb-0" role="alert">
                        <i class="bi bi-info-circle-fill app-alert-icon" aria-hidden="true"></i>
                        <span>This payment is already processed (<strong><?= h($statusLabel) ?></strong>). No further simulation action is available.</span>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
(function () {
    var el = document.getElementById('demoPaymentQr');
    if (!el) return;
    var payload = <?= json_encode($qrPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    if (!payload) return;
    if (!window.QRCode) {
        el.innerHTML = '<div class="text-danger small">QR library could not load. Use the reference number above.</div>';
        return;
    }
    new QRCode(el, { text: payload, width: 220, height: 220, correctLevel: QRCode.CorrectLevel.M });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
