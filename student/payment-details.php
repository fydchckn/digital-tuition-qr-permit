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

$pageTitle = 'Payment Checkout';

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
        if ($source !== 'gateway' || !in_array($method, ['gcash', 'maya', 'card'], true)) {
            $error = 'This payment is not a supported simulated student payment (GCash/Maya/Card).';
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
                $msg = strtoupper($method) . ' payment confirmed. Balance updated.';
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
                $_SESSION['pd_flash_' . $paymentId] = ['type' => 'warning', 'message' => 'Payment failed. No balance was reduced and no receipt was issued.'];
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
                $_SESSION['pd_flash_' . $paymentId] = ['type' => 'secondary', 'message' => 'Payment was cancelled. No balance was reduced and no receipt was issued.'];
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
    $methodLabel = match ($method) {
        'gcash' => 'GCash',
        'maya' => 'Maya',
        'card' => 'Credit/Debit Card',
        default => strtoupper($method),
    };
    $status = strtolower((string) $payment['status']);
    $statusLabel = match ($status) {
        'pending' => 'Pending - Awaiting Payment Result',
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
    $qrPayload = 'DEMO-PAYMENT|NOT-A-REAL-PAYMENT|REF=' . (string) $payment['provider_reference'] . '|METHOD=' . strtoupper($method) . '|AMOUNT=' . number_format((float) $payment['amount'], 2, '.', '') . '|CURRENCY=' . (string) $payment['currency_code'];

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

$hideGlobalNav = true;
$hideFooter = true;
$bodyClass = trim(($bodyClass ?? '') . ' payment-hosted-page');
require __DIR__ . '/../includes/header.php';
?>
<?php /* view fragment */ ?>
<style>
  .payment-hosted-page{background:#eef3f8;}
  .payment-hosted-page .app-main{max-width:980px;padding-top:10px;}
  .hosted-topbar{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:10px 0 18px;flex-wrap:wrap;}
  .hosted-brand{display:flex;align-items:center;gap:12px;text-decoration:none;color:inherit;}
  .hosted-brand img{width:42px;height:42px;object-fit:contain;border-radius:10px;background:#fff;border:1px solid #e5e7eb;}
  .hosted-brand .t1{font-weight:800;line-height:1.1;font-size:1rem;}
  .hosted-brand .t2{font-size:.78rem;color:#64748b;}
  .hosted-shell{max-width:920px;margin:0 auto;}
  .hosted-card{border:0;border-radius:20px;box-shadow:0 10px 30px rgba(15,23,42,.07);background:#fff;}
  .hosted-hero{border-radius:20px;padding:28px 28px 22px;color:#fff;margin-bottom:18px;}
  .hosted-hero .kicker{font-size:.76rem;text-transform:uppercase;letter-spacing:.08em;opacity:.88;font-weight:700;}
  .hosted-hero .amount{font-size:2.2rem;font-weight:800;line-height:1.1;margin:8px 0 6px;}
  .hosted-hero .ref{font-size:.9rem;opacity:.92;}
  .hosted-pill{display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border-radius:999px;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.22);font-size:.75rem;font-weight:700;}
  .hosted-summary{padding:0;margin:0;}
  .hosted-summary .rowitem{display:flex;justify-content:space-between;gap:16px;padding:10px 0;border-bottom:1px solid #eef2f6;}
  .hosted-summary .rowitem:last-child{border-bottom:0;}
  .hosted-summary .lbl{color:#64748b;font-size:.84rem;}
  .hosted-summary .val{font-weight:600;text-align:right;word-break:break-word;}
  .qr-wrap{background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:18px;display:inline-block;}
  .result-icon{width:72px;height:72px;border-radius:999px;display:flex;align-items:center;justify-content:center;font-size:2rem;margin:0 auto 14px;}
  @media (max-width: 767px){ .hosted-hero{padding:22px;} .hosted-hero .amount{font-size:1.9rem;} .hosted-summary .rowitem{flex-direction:column;align-items:flex-start;} .hosted-summary .val{text-align:left;} }
</style>

<div class="hosted-shell">
  <div class="hosted-topbar">
    <a class="hosted-brand" href="<?= h(appUrl('student/index.php')) ?>">
      <img src="<?= h(appLogoUrl()) ?>" alt="Logo">
      <span><div class="t1"><?= h(APP_COLLEGE_SHORT) ?> Secure Checkout</div><div class="t2">Hosted payment page</div></span>
    </a>
    <div class="d-flex gap-2 flex-wrap align-items-center">
      <span class="badge text-bg-warning">Simulation only — no actual payment will be processed.</span>
      <a class="btn btn-outline-secondary btn-sm" href="<?= h(appUrl('student/checkout.php' . (is_array($payment) ? '?assessment_id=' . urlencode((string)$payment['assessment_id']) : ''))) ?>"><i class="bi bi-arrow-left"></i> Back to Checkout</a>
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
    <div class="card hosted-card"><div class="card-body p-4 p-md-5 text-center">
      <div class="result-icon bg-danger-subtle text-danger"><i class="bi bi-x-octagon-fill"></i></div>
      <h1 class="h4">Payment Page Unavailable</h1>
      <p class="text-muted mb-4"><?= h($error) ?></p>
      <a class="btn btn-primary" href="<?= h(appUrl('student/checkout.php')) ?>">Return to Checkout</a>
    </div></div>
  <?php else: ?>
    <?php
      $theme = match ($method) {
        'gcash' => ['bg' => 'linear-gradient(135deg,#0057d8,#2f8df8)', 'name' => 'GCash', 'note' => 'Scan the QR or use the reference below to continue.'],
        'maya'  => ['bg' => 'linear-gradient(135deg,#00a651,#17c7a0)', 'name' => 'Maya', 'note' => 'Use the QR or reference below to continue.'],
        'card'  => ['bg' => 'linear-gradient(135deg,#1f2937,#4b5563)', 'name' => 'Card', 'note' => 'Enter test card details below to continue.'],
        default => ['bg' => 'linear-gradient(135deg,#334155,#64748b)', 'name' => 'Payment', 'note' => 'Local simulation only.'],
      };
      $isPending = $canSimulate;
      $isSuccess = ($status === 'confirmed');
      $isFailed = ($status === 'failed');
      $isCancelled = in_array($status, ['cancelled','voided'], true);
    ?>

    <?php if (!$isPending): ?>
      <div class="card hosted-card">
        <div class="card-body p-4 p-md-5">
          <div class="text-center mb-4">
            <?php if ($isSuccess): ?>
              <div class="result-icon bg-success-subtle text-success"><i class="bi bi-check-circle-fill"></i></div>
              <h1 class="h3 mb-2">Payment Successful</h1>
              <p class="text-muted mb-0">Your payment was confirmed by the server.</p>
            <?php elseif ($isFailed): ?>
              <div class="result-icon bg-danger-subtle text-danger"><i class="bi bi-x-circle-fill"></i></div>
              <h1 class="h3 mb-2">Payment Failed</h1>
              <p class="text-muted mb-0">The payment failed. No balance was reduced and no receipt was issued.</p>
            <?php elseif ($isCancelled): ?>
              <div class="result-icon bg-secondary-subtle text-secondary"><i class="bi bi-slash-circle-fill"></i></div>
              <h1 class="h3 mb-2">Payment Cancelled</h1>
              <p class="text-muted mb-0">The payment was cancelled. No balance was reduced and no receipt was issued.</p>
            <?php else: ?>
              <div class="result-icon bg-info-subtle text-info"><i class="bi bi-info-circle-fill"></i></div>
              <h1 class="h3 mb-2">Payment Status</h1>
              <p class="text-muted mb-0">Current status: <?= h($statusLabel) ?></p>
            <?php endif; ?>
          </div>

          <div class="hosted-hero mb-4" style="background:<?= h($theme['bg']) ?>;">
            <div class="d-flex justify-content-between gap-3 flex-wrap align-items-start">
              <div>
                <div class="kicker"><?= h($methodLabel) ?></div>
                <div class="amount">PHP <?= h(pdMoney($payment['amount'])) ?></div>
                <div class="ref">Reference: <strong><?= h((string)$payment['provider_reference']) ?></strong></div>
              </div>
              <div class="text-md-end">
                <span class="hosted-pill"><i class="bi bi-shield-check"></i> Server-confirmed status</span>
                <div class="mt-2"><span class="badge <?= h($statusBadge) ?>"><?= h($statusLabel) ?></span></div>
              </div>
            </div>
          </div>

          <div class="hosted-summary mb-4">
            <div class="rowitem"><span class="lbl">Student</span><span class="val"><?= h((string)$payment['student_name']) ?> (<?= h((string)$payment['student_number']) ?>)</span></div>
            <div class="rowitem"><span class="lbl">Assessment / Exam Period</span><span class="val"><?= h((string)$payment['period_name']) ?> (<?= h((string)$payment['school_year']) ?> / <?= h((string)$payment['semester']) ?>)</span></div>
            <div class="rowitem"><span class="lbl">Payment method</span><span class="val"><?= h($methodLabel) ?></span></div>
            <div class="rowitem"><span class="lbl">Transaction reference</span><span class="val"><code><?= h((string)$payment['provider_reference']) ?></code></span></div>
            <div class="rowitem"><span class="lbl">Amount</span><span class="val">PHP <?= h(pdMoney($payment['amount'])) ?></span></div>
            <div class="rowitem"><span class="lbl">Transaction date</span><span class="val"><?= h((string)($payment['paid_at'] ?? $payment['created_at'] ?? '')) ?></span></div>
          </div>

          <div class="d-flex gap-2 justify-content-center flex-wrap">
            <?php if ($isSuccess && is_array($receipt)): ?>
              <a class="btn btn-success" href="<?= h(appUrl('student/receipt.php?payment_id=' . urlencode((string)$payment['id']))) ?>"><i class="bi bi-receipt"></i> View Receipt</a>
            <?php endif; ?>
            <a class="btn btn-primary" href="<?= h(appUrl('student/index.php')) ?>"><i class="bi bi-house"></i> Return to Dashboard</a>
            <a class="btn btn-outline-secondary" href="<?= h(appUrl('student/checkout.php')) ?>">New Checkout</a>
          </div>
        </div>
      </div>

    <?php else: ?>
      <div class="hosted-hero" style="background:<?= h($theme['bg']) ?>;">
        <div class="d-flex justify-content-between gap-3 flex-wrap align-items-start">
          <div>
            <div class="kicker"><?= h($theme['name']) ?> Checkout</div>
            <div class="amount">PHP <?= h(pdMoney($payment['amount'])) ?></div>
            <div class="ref">Ref: <strong><?= h((string)$payment['provider_reference']) ?></strong></div>
          </div>
          <div class="text-md-end">
            <span class="hosted-pill"><i class="bi bi-lock-fill"></i> Secure checkout</span>
            <div class="mt-2"><span class="badge <?= h($statusBadge) ?>"><?= h($statusLabel) ?></span></div>
          </div>
        </div>
      </div>

      <div class="row g-4">
        <div class="col-lg-7">
          <div class="card hosted-card h-100">
            <div class="card-body p-4">
              <?php if ($method === 'gcash'): ?>
                <div class="d-flex justify-content-between align-items-center gap-2 mb-3 flex-wrap">
                  <div>
                    <h2 class="h5 mb-1">GCash Payment</h2>
                    <p class="text-muted small mb-0">Scan the QR or use the reference below to continue.</p>
                  </div>
                  <span class="badge rounded-pill text-bg-primary">Awaiting confirmation</span>
                </div>
                <div class="row g-3 align-items-center my-2">
                  <div class="col-md-5 text-center">
                    <div class="qr-wrap mx-auto">
                      <div id="demoPaymentQr" aria-label="GCash QR code"></div>
                    </div>
                  </div>
                  <div class="col-md-7">
                    <div class="p-3 rounded-4" style="background:#f0f6ff;">
                      <div class="fw-semibold mb-2" style="color:#0a58ca;">Payment instructions</div>
                      <ol class="small text-muted mb-2 ps-3">
                        <li>Review the amount and reference.</li>
                        <li>Use the QR/reference shown for this checkout.</li>
                        <li>Select an outcome below. The server confirms the result.</li>
                      </ol>
                      <div class="small"><span class="text-muted">Reference:</span> <code><?= h((string)$payment['provider_reference']) ?></code></div>
                    </div>
                  </div>
                </div>
              <?php elseif ($method === 'maya'): ?>
                <div class="d-flex justify-content-between align-items-center gap-2 mb-3 flex-wrap">
                  <div>
                    <h2 class="h5 mb-1">Maya Checkout</h2>
                    <p class="text-muted small mb-0">Use the QR or reference below to continue.</p>
                  </div>
                  <span class="badge rounded-pill" style="background:#dff7ef;color:#0a7a58;">Pending payment</span>
                </div>
                <div class="p-3 rounded-4 mb-3" style="background:#ecfbf6;border:1px solid #cfeee3;">
                  <div class="d-flex justify-content-between gap-2 flex-wrap">
                    <div>
                      <div class="small text-muted">Amount due</div>
                      <div class="fw-bold fs-4" style="color:#008f5b;">PHP <?= h(pdMoney($payment['amount'])) ?></div>
                    </div>
                    <div class="text-md-end">
                      <div class="small text-muted">Reference</div>
                      <div><code><?= h((string)$payment['provider_reference']) ?></code></div>
                    </div>
                  </div>
                </div>
                <div class="text-center mb-2">
                  <div class="small fw-semibold mb-2" style="color:#008f5b;">QR / Reference</div>
                  <div class="qr-wrap mx-auto" style="border-color:#cfeee3;">
                    <div id="demoPaymentQr" aria-label="Maya QR code"></div>
                  </div>
                  <p class="small text-muted mt-3 mb-0">Use the reference above if the QR is not needed.</p>
                </div>
              <?php else: ?>
                <div class="d-flex justify-content-between align-items-center gap-2 mb-3 flex-wrap">
                  <div>
                    <h2 class="h5 mb-1">Card Checkout</h2>
                    <p class="text-muted small mb-0"><?= h($theme['note']) ?></p>
                  </div>
                  <span class="badge text-bg-light border">Pending</span>
                </div>
                <div class="border rounded-4 p-3 p-md-4 bg-light mb-3">
                  <div class="small fw-semibold mb-2">Test card details</div>
                  <div class="row g-3">
                    <div class="col-12">
                      <label class="form-label small mb-1" for="demo_card_name">Cardholder Name</label>
                      <input class="form-control" id="demo_card_name" type="text" autocomplete="off" placeholder="JUAN DELA CRUZ" data-demo-card>
                    </div>
                    <div class="col-12">
                      <label class="form-label small mb-1" for="demo_card_number">Card Number</label>
                      <input class="form-control" id="demo_card_number" type="text" inputmode="numeric" autocomplete="off" placeholder="4111 1111 1111 1111" maxlength="19" data-demo-card>
                      <div class="form-text">Example: <code>4111 1111 1111 1111</code></div>
                    </div>
                    <div class="col-6">
                      <label class="form-label small mb-1" for="demo_card_exp">Expiry (MM/YY)</label>
                      <input class="form-control" id="demo_card_exp" type="text" inputmode="numeric" autocomplete="off" placeholder="12/30" maxlength="5" data-demo-card>
                    </div>
                    <div class="col-6">
                      <label class="form-label small mb-1" for="demo_card_cvv">CVV</label>
                      <input class="form-control" id="demo_card_cvv" type="password" inputmode="numeric" autocomplete="off" placeholder="123" maxlength="4" data-demo-card>
                    </div>
                  </div>
                  <div id="demoCardError" class="text-danger small mt-2 d-none"></div>
                </div>
                <p class="small text-muted mb-0">Card details are used only for form validation and are not sent to the server or stored.</p>
              <?php endif; ?>

              <hr class="my-4">
              <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-3">
                <div>
                  <div class="fw-semibold">Complete Payment</div>
                  <div class="small text-muted">Select an outcome to complete this payment.</div>
                </div>
              </div>

              <form method="post" action="<?= h(appUrl('student/payment-details.php')) ?>" class="d-grid gap-2" id="simSuccessForm">
                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                <input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>">
                <input type="hidden" name="sim_token" value="<?= h($simToken) ?>">
                <input type="hidden" name="outcome" value="success">
                <button type="submit" class="btn btn-success" data-confirm="Confirm this <?= h(strtoupper($method)) ?> payment as successful? The server will confirm the stored amount and issue a receipt if applicable." data-confirm-title="Confirm Payment" data-confirm-ok="Confirm Payment" data-confirm-variant="btn-success">
                  <i class="bi bi-check-circle" aria-hidden="true"></i> Confirm Payment
                </button>
              </form>
              <form method="post" action="<?= h(appUrl('student/payment-details.php')) ?>" class="d-grid gap-2 mt-2">
                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                <input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>">
                <input type="hidden" name="sim_token" value="<?= h($simToken) ?>">
                <input type="hidden" name="outcome" value="failed">
                <button type="submit" class="btn btn-outline-danger" data-confirm="Mark this payment as failed? No balance will be reduced and no receipt will be issued." data-confirm-title="Test Failed Payment" data-confirm-ok="Test Failed Payment" data-confirm-variant="btn-danger">
                  <i class="bi bi-x-circle" aria-hidden="true"></i> Test Failed Payment
                </button>
              </form>
              <form method="post" action="<?= h(appUrl('student/payment-details.php')) ?>" class="d-grid gap-2 mt-2">
                <input type="hidden" name="csrf_token" value="<?= h(csrfToken()) ?>">
                <input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>">
                <input type="hidden" name="sim_token" value="<?= h($simToken) ?>">
                <input type="hidden" name="outcome" value="cancelled">
                <button type="submit" class="btn btn-outline-secondary" data-confirm="Cancel this payment? No balance will be reduced and no receipt will be issued." data-confirm-title="Cancel Payment" data-confirm-ok="Cancel Payment" data-confirm-variant="btn-secondary">
                  <i class="bi bi-slash-circle" aria-hidden="true"></i> Cancel Payment
                </button>
              </form>
            </div>
          </div>
        </div>

        <div class="col-lg-5">
          <div class="card hosted-card">
            <div class="card-body p-4">
              <h2 class="h6 fw-bold mb-3">Transaction Summary</h2>
              <div class="hosted-summary">
                <div class="rowitem"><span class="lbl">Student</span><span class="val"><?= h((string)$payment['student_name']) ?><br><small class="text-muted"><?= h((string)$payment['student_number']) ?></small></span></div>
                <div class="rowitem"><span class="lbl">Reference</span><span class="val"><code><?= h((string)$payment['provider_reference']) ?></code></span></div>
                <div class="rowitem"><span class="lbl">Assessment / Period</span><span class="val"><?= h((string)$payment['period_name']) ?><br><small class="text-muted"><?= h((string)$payment['school_year']) ?> / <?= h((string)$payment['semester']) ?></small></span></div>
                <div class="rowitem"><span class="lbl">Amount</span><span class="val fs-5">PHP <?= h(pdMoney($payment['amount'])) ?></span></div>
              </div>
              <div class="mt-3 small text-muted"><i class="bi bi-info-circle"></i> You cannot change payment method after creation. Cancel and start a new checkout to choose another method.</div>
            </div>
          </div>
        </div>
      </div>
    <?php endif; ?>
  <?php endif; ?>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<div id="payProcessingOverlay" style="display:none;position:fixed;inset:0;background:rgba(255,255,255,.82);backdrop-filter:blur(2px);z-index:2000;align-items:center;justify-content:center;">
  <div class="text-center p-4">
    <div class="spinner-border text-primary mb-3" role="status" style="width:2.5rem;height:2.5rem;"><span class="visually-hidden">Processing...</span></div>
    <div class="fw-semibold">Processing payment...</div>
    <div class="small text-muted">Please wait for the server response.</div>
  </div>
</div>
<script>
(function () {
  var overlay = document.getElementById('payProcessingOverlay');
  document.querySelectorAll('form').forEach(function(form){
    form.addEventListener('submit', function(e){
      if (e.defaultPrevented) return;
      setTimeout(function(){
        if (e.defaultPrevented) return;
        form.dataset.submitting = '1';
        if (overlay) overlay.style.display = 'flex';
        form.querySelectorAll('button[type="submit"]').forEach(function(btn){
          btn.disabled = true;
          btn.dataset.originalText = btn.innerHTML;
          btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Processing...';
        });
      }, 0);
    });
  });
})();
</script>
<script>
(function () {
  var successForm = document.getElementById('simSuccessForm');
  var method = <?= json_encode($method ?? '', JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  if (successForm && method === 'card') {
    successForm.addEventListener('submit', function (e) {
      if (e.defaultPrevented) return;
      var name = document.getElementById('demo_card_name');
      var num = document.getElementById('demo_card_number');
      var exp = document.getElementById('demo_card_exp');
      var cvv = document.getElementById('demo_card_cvv');
      var err = document.getElementById('demoCardError');
      function show(msg){ if(err){ err.textContent = msg; err.classList.remove('d-none'); } }
      function clearErr(){ if(err){ err.textContent=''; err.classList.add('d-none'); } }
      clearErr();
      var n = (name ? name.value : '').trim();
      var c = (num ? num.value : '').replace(/\s+/g,'').trim();
      var x = (exp ? exp.value : '').trim();
      var v = (cvv ? cvv.value : '').trim();
      if (!n) { e.preventDefault(); show('Cardholder name is required.'); return; }
      if (!/^\d{13,19}$/.test(c)) { e.preventDefault(); show('Enter a fictional demo card number (13-19 digits).'); return; }
      if (!/^(0[1-9]|1[0-2])\/\d{2}$/.test(x)) { e.preventDefault(); show('Expiry must be in MM/YY format (demo).'); return; }
      if (!/^\d{3,4}$/.test(v)) { e.preventDefault(); show('CVV must be 3-4 digits (demo).'); return; }
      [name,num,exp,cvv].forEach(function(el){ if(el) el.value=''; });
    });
    window.addEventListener('pagehide', function(){ document.querySelectorAll('[data-demo-card]').forEach(function(el){ el.value=''; }); });
  }
})();
</script>
<script>
(function () {
  var el = document.getElementById('demoPaymentQr');
  if (!el) return;
  var payload = <?= json_encode($qrPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  if (!payload) return;
  if (!window.QRCode) { el.innerHTML = '<div class="text-danger small">QR library could not load. Use the reference number above.</div>'; return; }
  new QRCode(el, { text: payload, width: 220, height: 220, correctLevel: QRCode.CorrectLevel.M });
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
