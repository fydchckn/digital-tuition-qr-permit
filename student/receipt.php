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
$receipts = [];

if ($profile === null) {
    $error = 'No student profile is linked to this account.';
} elseif ($paymentId <= 0) {
    // No specific receipt requested: show the student's own confirmed receipts.
    $listStmt = $pdo->prepare(
        'SELECT p.id AS payment_id, p.amount, p.currency_code, p.payment_method, p.provider_reference, p.paid_at, p.created_at,
                r.id AS receipt_id, r.receipt_number, r.issued_at,
                ep.name AS period_name, ep.school_year, ep.semester
         FROM payments p
         INNER JOIN assessments a ON a.id = p.assessment_id
         INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
         LEFT JOIN receipts r ON r.payment_id = p.id
         WHERE a.student_id = :student_id AND p.status = \'confirmed\'
         ORDER BY COALESCE(p.paid_at, p.created_at) DESC, p.id DESC'
    );
    $listStmt->execute(['student_id' => (int) $profile['id']]);
    $receipts = $listStmt->fetchAll();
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

<?php if ($receipt === null && $profile !== null && $paymentId <= 0): ?>
    <div class="card shadow-sm">
        <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h2 class="h6 mb-0">My Receipts</h2>
                <p class="small text-muted mb-0">Select a confirmed payment to view its official receipt.</p>
            </div>
            <a class="btn btn-sm btn-outline-secondary" href="<?= h(appUrl('student/payments.php')) ?>">
                <i class="bi bi-credit-card" aria-hidden="true"></i>
                Payment History
            </a>
        </div>
        <div class="card-body">
            <?php if (empty($receipts)): ?>
                <p class="text-muted mb-0">No confirmed payment receipts are available yet.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Receipt No.</th>
                                <th>Exam Period</th>
                                <th>Amount</th>
                                <th>Paid At</th>
                                <th class="text-end">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($receipts as $r): ?>
                                <tr>
                                    <td><?= h((string) ($r['receipt_number'] ?? ('Pending #' . (int) ($r['payment_id'] ?? 0)))) ?></td>
                                    <td><?= h((string) ($r['period_name'] ?? '')) ?></td>
                                    <td>PHP <?= h(studentFormatMoney((string) ($r['amount'] ?? '0'))) ?></td>
                                    <td><?= h((string) ($r['paid_at'] ?? $r['created_at'] ?? '')) ?></td>
                                    <td class="text-end">
                                        <a class="btn btn-sm btn-outline-primary" href="<?= h(appUrl('student/receipt.php?payment_id=' . urlencode((string) ($r['payment_id'] ?? 0)))) ?>">
                                            View Receipt
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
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
