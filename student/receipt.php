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
<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1">Payment Receipt</h1>
        <p class="text-secondary mb-0">Receipt details for your confirmed payment.</p>
    </div>
    <div>
        <a class="btn btn-outline-secondary" href="<?= h(appUrl('student/index.php')) ?>">Back to Dashboard</a>
    </div>
</div>

<?php if ($error !== null): ?>
    <div class="alert alert-warning"><?= h($error) ?></div>
<?php endif; ?>

<?php if ($receipt !== null && $payment !== null && $profile !== null): ?>
    <div class="card shadow-sm">
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-6">
                    <h2 class="h6 text-secondary">Receipt Information</h2>
                    <dl class="row mb-0">
                        <dt class="col-5">Receipt No.</dt>
                        <dd class="col-7"><?= h((string) ($receipt['receipt_number'] ?? '')) ?></dd>
                        <dt class="col-5">Issued At</dt>
                        <dd class="col-7"><?= h((string) ($receipt['issued_at'] ?? '')) ?></dd>
                        <dt class="col-5">Payment Reference</dt>
                        <dd class="col-7"><?= h((string) ($payment['provider_reference'] ?? ('PAY-' . $payment['id']))) ?></dd>
                        <dt class="col-5">Amount</dt>
                        <dd class="col-7">PHP <?= h(studentFormatMoney((string) ($payment['amount'] ?? '0'))) ?></dd>
                        <dt class="col-5">Payment Date</dt>
                        <dd class="col-7"><?= h((string) ($payment['paid_at'] ?? $payment['created_at'] ?? '')) ?></dd>
                        <dt class="col-5">Method</dt>
                        <dd class="col-7"><?= h(ucfirst(str_replace('_', ' ', (string) ($payment['payment_method'] ?? '')))) ?></dd>
                    </dl>
                </div>
                <div class="col-md-6">
                    <h2 class="h6 text-secondary">Student / Assessment</h2>
                    <dl class="row mb-0">
                        <dt class="col-5">Student Name</dt>
                        <dd class="col-7"><?= h((string) ($profile['full_name'] ?? '')) ?></dd>
                        <dt class="col-5">Student No.</dt>
                        <dd class="col-7"><?= h((string) ($profile['student_number'] ?? '')) ?></dd>
                        <dt class="col-5">Program</dt>
                        <dd class="col-7"><?= h((string) ($profile['program_code'] ?? $profile['program_name'] ?? 'N/A')) ?></dd>
                        <dt class="col-5">Exam Period</dt>
                        <dd class="col-7"><?= h((string) ($payment['period_name'] ?? '')) ?> (<?= h((string) ($payment['school_year'] ?? '')) ?> / <?= h((string) ($payment['semester'] ?? '')) ?>)</dd>
                    </dl>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
