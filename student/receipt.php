<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('student');

require_once __DIR__ . '/includes/student_helpers.php';
require_once __DIR__ . '/../services/ReceiptService.php';

$user = currentUser();
$pdo = getDatabaseConnection();
$profile = studentCurrentProfile($pdo, (int) ($user['id'] ?? 0));

$pageTitle = 'Receipt';
$error = null;
$receipt = null;
$payment = null;

function h(?string $value): string {
    return e($value);
}

$paymentId = (int) ($_GET['payment_id'] ?? 0);

if ($profile === null) {
    $error = 'No student profile is linked to this account.';
} elseif ($paymentId <= 0) {
    $error = 'Invalid receipt request.';
} else {
    // Ownership + status check: payment must belong to logged-in student.
    $stmt = $pdo->prepare(
        'SELECT p.id, p.assessment_id, p.amount, p.currency_code, p.payment_method, p.provider_reference, p.status, p.paid_at, p.created_at,
                a.student_id,
                ep.name AS period_name, ep.school_year, ep.semester
         FROM payments p
         INNER JOIN assessments a ON a.id = p.assessment_id
         INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
         WHERE p.id = :payment_id AND a.student_id = :student_id
         LIMIT 1'
    );
    $stmt->execute([
        'payment_id' => $paymentId,
        'student_id' => (int) $profile['id'],
    ]);
    $payment = $stmt->fetch();

    if ($payment === false) {
        $error = 'Payment not found or you do not have access to it.';
        $payment = null;
    } elseif ((string) $payment['status'] !== 'confirmed') {
        $error = 'Receipts are available for confirmed payments only.';
    } else {
        $result = ReceiptService::getReceiptByPaymentId($pdo, $paymentId);
        if (!empty($result['ok']) && !empty($result['receipt'])) {
            $receipt = $result['receipt'];
        } else {
            // Confirmed payment with no receipt yet: issue using existing service.
            $issue = ReceiptService::issueReceipt($pdo, $paymentId, (int) ($user['id'] ?? 0));
            if (!empty($issue['ok']) && !empty($issue['receipt'])) {
                $receipt = $issue['receipt'];
            } else {
                $error = (string) ($issue['message'] ?? 'Receipt could not be loaded.');
            }
        }
    }
}

require __DIR__ . '/../includes/header.php';
?>
<div class="page-heading">
    <div>
        <h1 class="page-heading-title">Payment Receipt</h1>
        <p class="page-heading-subtitle">Receipt details for your confirmed payment.</p>
    </div>
    <div class="d-flex flex-wrap gap-2 no-print">
        <?php if ($receipt !== null && $payment !== null && $profile !== null): ?>
            <button type="button" class="btn btn-outline-secondary" onclick="window.print()">
                <i class="bi bi-printer" aria-hidden="true"></i>
                Print
            </button>
        <?php endif; ?>
        <a class="btn btn-outline-secondary" href="<?= h(appUrl('student/index.php')) ?>">
            <i class="bi bi-arrow-left" aria-hidden="true"></i>
            Back to Dashboard
        </a>
    </div>
</div>

<?php if ($error !== null): ?>
    <div class="alert alert-warning app-alert" role="alert">
        <i class="bi bi-exclamation-triangle-fill app-alert-icon" aria-hidden="true"></i>
        <span><?= h($error) ?></span>
    </div>
<?php endif; ?>

<?php if ($receipt !== null && $payment !== null && $profile !== null): ?>
    <div class="receipt-sheet">
        <div class="receipt-head">
            <div class="d-flex align-items-center gap-3">
                <span class="app-brand-mark app-brand-mark-logo"><img src="<?= e(appLogoUrl()) ?>" alt="<?= e(APP_COLLEGE_NAME) ?> logo"></span>
                <div>
                    <h2 class="h5 mb-0"><?= e(APP_COLLEGE_SHORT) ?></h2>
                    <p class="small mb-0"><?= e(APP_COLLEGE_CAMPUS) ?> &middot; Official Payment Receipt</p>
                </div>
            </div>
            <div class="text-md-end">
                <span class="badge rounded-pill text-bg-light">Confirmed</span>
                <p class="small mb-0 mt-2">Receipt No. <strong><?= h((string) ($receipt['receipt_number'] ?? '')) ?></strong></p>
            </div>
        </div>
        <div class="receipt-body">
            <div class="info-grid">
                <div class="info-item">
                    <span class="info-item-label">Student Name</span>
                    <span class="info-item-value"><?= h((string) ($profile['full_name'] ?? '')) ?></span>
                </div>
                <div class="info-item">
                    <span class="info-item-label">Student No.</span>
                    <span class="info-item-value"><?= h((string) ($profile['student_number'] ?? '')) ?></span>
                </div>
                <div class="info-item">
                    <span class="info-item-label">Program</span>
                    <span class="info-item-value"><?= h((string) ($profile['program_code'] ?? $profile['program_name'] ?? 'N/A')) ?></span>
                </div>
                <div class="info-item">
                    <span class="info-item-label">Exam Period</span>
                    <span class="info-item-value"><?= h((string) ($payment['period_name'] ?? '')) ?></span>
                </div>
                <div class="info-item">
                    <span class="info-item-label">School Year / Sem</span>
                    <span class="info-item-value"><?= h((string) ($payment['school_year'] ?? '')) ?> / <?= h((string) ($payment['semester'] ?? '')) ?></span>
                </div>
                <div class="info-item">
                    <span class="info-item-label">Payment Reference</span>
                    <span class="info-item-value"><code><?= h((string) ($payment['provider_reference'] ?? ('PAY-' . $payment['id']))) ?></code></span>
                </div>
                <div class="info-item">
                    <span class="info-item-label">Payment Date</span>
                    <span class="info-item-value"><?= h((string) ($payment['paid_at'] ?? $payment['created_at'] ?? '')) ?></span>
                </div>
                <div class="info-item">
                    <span class="info-item-label">Method</span>
                    <span class="info-item-value"><?= h(ucfirst(str_replace('_', ' ', (string) ($payment['payment_method'] ?? '')))) ?></span>
                </div>
            </div>

            <hr class="receipt-divider">

            <div class="receipt-total">
                <div>
                    <span class="info-item-label mb-0">Amount Paid</span>
                    <span class="small text-secondary d-block">Recorded in <?= h((string) ($payment['currency_code'] ?? 'PHP')) ?></span>
                </div>
                <span class="amount">PHP <?= h(studentFormatMoney((string) ($payment['amount'] ?? '0'))) ?></span>
            </div>

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3">
                <span class="small text-secondary">Issued at <?= h((string) ($receipt['issued_at'] ?? '')) ?> UTC</span>
                <span class="verify-stamp">
                    <i class="bi bi-shield-check" aria-hidden="true"></i>
                    Verified confirmed payment
                </span>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
