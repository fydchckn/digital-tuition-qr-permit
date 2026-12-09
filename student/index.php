<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('student');

require_once __DIR__ . '/includes/student_helpers.php';

$user = currentUser();
$pdo = getDatabaseConnection();
$profile = studentCurrentProfile($pdo, (int) ($user['id'] ?? 0));

$pageTitle = 'Student Dashboard';
require __DIR__ . '/../includes/header.php';

function h(?string $value): string {
    return e($value);
}
?>
<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1">Student Dashboard</h1>
        <p class="text-secondary mb-0">View your examination assessments, payments, and receipts.</p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a class="btn btn-primary" href="<?= h(appUrl('student/checkout.php')) ?>">Make Payment</a>
        <a class="btn btn-outline-secondary" href="<?= h(appUrl('student/permit.php')) ?>">My Permits</a>
    </div>
</div>

<?php if ($profile === null): ?>
    <div class="alert alert-warning">
        No student profile is linked to this account yet. Please contact the administrator.
    </div>
    <?php require __DIR__ . '/../includes/footer.php'; ?>
    <?php exit; ?>
<?php endif; ?>

<div class="card shadow-sm mb-4">
    <div class="card-body">
        <h2 class="h5 mb-3">Student Information</h2>
        <div class="row g-2">
            <div class="col-md-4"><strong>Name:</strong> <?= h((string) $profile['full_name']) ?></div>
            <div class="col-md-4"><strong>Student No.:</strong> <?= h((string) $profile['student_number']) ?></div>
            <div class="col-md-4"><strong>Program:</strong> <?= h((string) ($profile['program_code'] ?? $profile['program_name'] ?? 'N/A')) ?></div>
            <div class="col-md-4"><strong>Year Level:</strong> <?= h((string) ($profile['year_level'] ?? '')) ?></div>
            <div class="col-md-4"><strong>Section:</strong> <?= h((string) ($profile['section'] ?? 'N/A')) ?></div>
            <div class="col-md-4"><strong>Email:</strong> <?= h((string) ($profile['email'] ?? '')) ?></div>
        </div>
    </div>
</div>

<?php
$assessmentsStmt = $pdo->prepare(
    'SELECT a.id, a.amount_due, a.status,
            ep.name AS period_name, ep.school_year, ep.semester, ep.exam_start_date,
            COALESCE(SUM(CASE WHEN p.status = "confirmed" THEN p.amount ELSE 0 END), 0) AS confirmed_paid
     FROM assessments a
     INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
     LEFT JOIN payments p ON p.assessment_id = a.id
     WHERE a.student_id = :student_id
     GROUP BY a.id, a.amount_due, a.status, ep.name, ep.school_year, ep.semester, ep.exam_start_date
     ORDER BY ep.exam_start_date DESC, a.id DESC'
);
$assessmentsStmt->execute(['student_id' => (int) $profile['id']]);
$assessments = $assessmentsStmt->fetchAll();

$paymentsStmt = $pdo->prepare(
    'SELECT p.id, p.assessment_id, p.amount, p.payment_method, p.provider_reference, p.status, p.paid_at, p.created_at,
            ep.name AS period_name, ep.school_year, ep.semester,
            r.id AS receipt_id, r.receipt_number
     FROM payments p
     INNER JOIN assessments a ON a.id = p.assessment_id
     INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
     LEFT JOIN receipts r ON r.payment_id = p.id
     WHERE a.student_id = :student_id
     ORDER BY p.created_at DESC, p.id DESC'
);
$paymentsStmt->execute(['student_id' => (int) $profile['id']]);
$payments = $paymentsStmt->fetchAll();
?>

<div class="card shadow-sm mb-4">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
            <h2 class="h5 mb-0">My Examination Assessments</h2>
        </div>
        <?php if (empty($assessments)): ?>
            <p class="text-secondary mb-0">No examination assessments found.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <thead>
                        <tr>
                            <th>Period</th>
                            <th>Exam Date</th>
                            <th class="text-end">Fee</th>
                            <th class="text-end">Confirmed Paid</th>
                            <th class="text-end">Balance</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($assessments as $a): ?>
                        <?php
                            $due = (string) $a['amount_due'];
                            $paid = number_format((float) $a['confirmed_paid'], 2, '.', '');
                            $balance = (float) $due - (float) $paid;
                            if ($balance < 0) { $balance = 0; }
                        ?>
                        <tr>
                            <td>
                                <?= h((string) $a['period_name']) ?><br>
                                <small class="text-secondary"><?= h((string) $a['school_year']) ?> / <?= h((string) $a['semester']) ?></small>
                            </td>
                            <td><?= h((string) $a['exam_start_date']) ?></td>
                            <td class="text-end">PHP <?= h(studentFormatMoney($due)) ?></td>
                            <td class="text-end">PHP <?= h(studentFormatMoney($paid)) ?></td>
                            <td class="text-end">PHP <?= h(studentFormatMoney((string) $balance)) ?></td>
                            <td><?= h(studentAssessmentStatusLabel((string) $a['status'])) ?></td>
                            <td>
                                <?php if ((string) $a['status'] !== 'cancelled'): ?>
                                    <a class="btn btn-sm btn-outline-primary" href="<?= h(appUrl('student/checkout.php?assessment_id=' . urlencode((string) $a['id']))) ?>">Pay</a>
                                <?php else: ?>
                                    <span class="text-secondary small">Cancelled</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="card shadow-sm">
    <div class="card-body">
        <h2 class="h5 mb-3">Payment History</h2>
        <?php if (empty($payments)): ?>
            <p class="text-secondary mb-0">No payment records found.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Date</th>
                            <th>Period</th>
                            <th class="text-end">Amount</th>
                            <th>Method</th>
                            <th>Status</th>
                            <th>Receipt</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($payments as $p): ?>
                        <tr>
                            <td><?= h((string) ($p['provider_reference'] ?? ('PAY-' . $p['id']))) ?></td>
                            <td><?= h((string) ($p['paid_at'] ?? $p['created_at'])) ?></td>
                            <td><?= h((string) $p['period_name']) ?></td>
                            <td class="text-end">PHP <?= h(studentFormatMoney((string) $p['amount'])) ?></td>
                            <td><?= h(ucfirst(str_replace('_', ' ', (string) $p['payment_method']))) ?></td>
                            <td>
                                <?php
                                    $status = (string) $p['status'];
                                    $badge = 'secondary';
                                    if ($status === 'confirmed') $badge = 'success';
                                    elseif ($status === 'pending') $badge = 'warning';
                                    elseif ($status === 'failed') $badge = 'danger';
                                    elseif ($status === 'voided') $badge = 'dark';
                                ?>
                                <span class="badge text-bg-<?= h($badge) ?>"><?= h(studentPaymentStatusLabel($status)) ?></span>
                            </td>
                            <td>
                                <?php if ($status === 'confirmed' && !empty($p['receipt_id'])): ?>
                                    <a class="btn btn-sm btn-outline-secondary" href="<?= h(appUrl('student/receipt.php?payment_id=' . urlencode((string) $p['id']))) ?>">View</a>
                                <?php elseif ($status === 'confirmed'): ?>
                                    <a class="btn btn-sm btn-outline-secondary" href="<?= h(appUrl('student/receipt.php?payment_id=' . urlencode((string) $p['id']))) ?>">View</a>
                                <?php else: ?>
                                    <span class="text-secondary small">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="small text-secondary mb-0">Only confirmed payments reduce the outstanding balance. Pending and failed payments are shown for tracking but are not counted as paid.</p>
        <?php endif; ?>
    </div>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
