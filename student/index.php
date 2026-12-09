<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('student');

require_once __DIR__ . '/includes/student_helpers.php';

$user = currentUser();
$pdo = getDatabaseConnection();
$profile = studentCurrentProfile($pdo, (int) ($user['id'] ?? 0));

$pageTitle = 'Student Dashboard';

function h(?string $value): string {
    return e($value);
}

if ($profile === null) {
    require __DIR__ . '/../includes/header.php';
    ?>
    <div class="alert alert-warning app-alert" role="alert">
        <i class="bi bi-exclamation-triangle-fill app-alert-icon" aria-hidden="true"></i>
        <span>No student profile is linked to this account yet. Please contact the administrator.</span>
    </div>
    <?php require __DIR__ . '/../includes/footer.php'; ?>
    <?php exit; ?>
<?php }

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

$totalOutstanding = 0.0;
$totalConfirmedPaid = 0.0;
$openAssessments = 0;

foreach ($assessments as $assessmentRow) {
    $due = (float) $assessmentRow['amount_due'];
    $paid = (float) $assessmentRow['confirmed_paid'];
    $balance = max($due - $paid, 0);

    if ((string) $assessmentRow['status'] !== 'cancelled') {
        $totalConfirmedPaid += $paid;
        $totalOutstanding += $balance;

        if ($balance > 0.00001) {
            $openAssessments++;
        }
    }
}

require __DIR__ . '/../includes/header.php';
?>
<section class="portal-hero mb-4">
    <span class="portal-eyebrow">
        <i class="bi bi-mortarboard-fill" aria-hidden="true"></i>
        Student Portal
    </span>
    <h1 class="h3 mb-2">Welcome back, <?= h((string) $profile['full_name']) ?></h1>
    <p class="portal-lead mb-4">
        Review your examination assessments, settle your balance, and download receipts and QR exam permits.
    </p>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-light" href="<?= h(appUrl('student/checkout.php')) ?>">
            <i class="bi bi-credit-card-2-front" aria-hidden="true"></i>
            Make Payment
        </a>
        <a class="btn btn-outline-light" href="<?= h(appUrl('student/permit.php')) ?>">
            <i class="bi bi-qr-code" aria-hidden="true"></i>
            My Permits
        </a>
    </div>
</section>

<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm stat-card">
            <span class="stat-icon is-accent" aria-hidden="true"><i class="bi bi-wallet2"></i></span>
            <div>
                <p class="stat-label">Outstanding Balance</p>
                <p class="stat-value">PHP <?= h(studentFormatMoney($totalOutstanding)) ?></p>
                <p class="stat-meta">Across non-cancelled assessments</p>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm stat-card">
            <span class="stat-icon is-primary" aria-hidden="true"><i class="bi bi-check2-circle"></i></span>
            <div>
                <p class="stat-label">Confirmed Paid</p>
                <p class="stat-value">PHP <?= h(studentFormatMoney($totalConfirmedPaid)) ?></p>
                <p class="stat-meta">Verified payments only</p>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm stat-card">
            <span class="stat-icon is-info" aria-hidden="true"><i class="bi bi-clipboard2-check"></i></span>
            <div>
                <p class="stat-label">Open Assessments</p>
                <p class="stat-value"><?= e((string) $openAssessments) ?></p>
                <p class="stat-meta">With a remaining balance</p>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card shadow-sm stat-card">
            <span class="stat-icon is-neutral" aria-hidden="true"><i class="bi bi-receipt"></i></span>
            <div>
                <p class="stat-label">Payments Recorded</p>
                <p class="stat-value"><?= e((string) count($payments)) ?></p>
                <p class="stat-meta">All payment attempts</p>
            </div>
        </div>
    </div>
</div>

<div class="card shadow-sm info-card mb-4">
    <div class="card-body">
        <div class="section-heading">
            <div>
                <h2>Student Information</h2>
                <p class="section-sub">Your registered academic details.</p>
            </div>
        </div>
        <div class="info-grid">
            <div class="info-item">
                <span class="info-item-label">Name</span>
                <span class="info-item-value"><?= h((string) $profile['full_name']) ?></span>
            </div>
            <div class="info-item">
                <span class="info-item-label">Student No.</span>
                <span class="info-item-value"><?= h((string) $profile['student_number']) ?></span>
            </div>
            <div class="info-item">
                <span class="info-item-label">Program</span>
                <span class="info-item-value"><?= h((string) ($profile['program_code'] ?? $profile['program_name'] ?? 'N/A')) ?></span>
            </div>
            <div class="info-item">
                <span class="info-item-label">Year Level</span>
                <span class="info-item-value"><?php $yl=(int)($profile['year_level'] ?? 0); $ylMap=[1=>'1st Year',2=>'2nd Year',3=>'3rd Year',4=>'4th Year']; echo h($ylMap[$yl] ?? (string)($profile['year_level'] ?? '')); ?></span>
            </div>
            <div class="info-item">
                <span class="info-item-label">Section</span>
                <span class="info-item-value"><?= h((string) ($profile['section'] ?? 'N/A')) ?></span>
            </div>
            <div class="info-item">
                <span class="info-item-label">Email</span>
                <span class="info-item-value"><?= h((string) ($profile['email'] ?? '')) ?></span>
            </div>
        </div>
    </div>
</div>

<div class="card shadow-sm table-card mb-4">
    <div class="card-header bg-white">
        <div class="section-heading mb-0">
            <div>
                <h2>My Examination Assessments</h2>
                <p class="section-sub">Fees, confirmed payments, and remaining balances.</p>
            </div>
            <span class="badge rounded-pill text-bg-light"><?= e((string) count($assessments)) ?> record(s)</span>
        </div>
    </div>
    <?php if (empty($assessments)): ?>
        <div class="card-body">
            <p class="app-empty-state mb-0">
                <i class="bi bi-inbox" aria-hidden="true"></i>
                No examination assessments found.
            </p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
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

                        $assessmentBadge = match ((string) $a['status']) {
                            'unpaid'    => 'text-bg-danger',
                            'partial'   => 'text-bg-warning',
                            'paid'      => 'text-bg-success',
                            'cancelled' => 'text-bg-secondary',
                            default     => 'text-bg-secondary',
                        };
                    ?>
                    <tr>
                        <td>
                            <span class="fw-semibold"><?= h((string) $a['period_name']) ?></span><br>
                            <small class="text-secondary"><?= h((string) $a['school_year']) ?> / <?= h((string) $a['semester']) ?></small>
                        </td>
                        <td><?= h((string) $a['exam_start_date']) ?></td>
                        <td class="text-end money">PHP <?= h(studentFormatMoney($due)) ?></td>
                        <td class="text-end money">PHP <?= h(studentFormatMoney($paid)) ?></td>
                        <td class="text-end money">PHP <?= h(studentFormatMoney((string) $balance)) ?></td>
                        <td><span class="badge <?= h($assessmentBadge) ?>"><?= h(studentAssessmentStatusLabel((string) $a['status'])) ?></span></td>
                        <td>
                            <?php if ((string) $a['status'] === 'cancelled'): ?>
                                <span class="text-secondary small">Cancelled</span>
                            <?php elseif ((float) $balance > 0.00001): ?>
                                <a class="btn btn-sm btn-outline-primary" href="<?= h(appUrl('student/checkout.php?assessment_id=' . urlencode((string) $a['id']))) ?>">Pay</a>
                            <?php else: ?>
                                <span class="text-secondary small">-</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card shadow-sm table-card">
    <div class="card-header bg-white">
        <div class="section-heading mb-0">
            <div>
                <h2>Payment History</h2>
                <p class="section-sub">Only confirmed payments reduce your outstanding balance.</p>
            </div>
        </div>
    </div>
    <?php if (empty($payments)): ?>
        <div class="card-body">
            <p class="app-empty-state mb-0">
                <i class="bi bi-inbox" aria-hidden="true"></i>
                No payment records found.
            </p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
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
                    <?php
                        $status = (string) $p['status'];
                        $badge = 'secondary';
                        if ($status === 'confirmed') $badge = 'success';
                        elseif ($status === 'pending') $badge = 'warning';
                        elseif ($status === 'failed') $badge = 'danger';
                        elseif ($status === 'voided') $badge = 'dark';
                    ?>
                    <tr>
                        <td><code><?= h((string) ($p['provider_reference'] ?? ('PAY-' . $p['id']))) ?></code></td>
                        <td class="small text-secondary"><?= h((string) ($p['paid_at'] ?? $p['created_at'])) ?></td>
                        <td><?= h((string) $p['period_name']) ?></td>
                        <td class="text-end money">PHP <?= h(studentFormatMoney((string) $p['amount'])) ?></td>
                        <td><?= h(ucfirst(str_replace('_', ' ', (string) $p['payment_method']))) ?></td>
                        <td><span class="badge text-bg-<?= h($badge) ?>"><?= h(studentPaymentStatusLabel($status)) ?></span></td>
                        <td>
                            <?php if ($status === 'confirmed'): ?>
                                <a class="btn btn-sm btn-outline-secondary" href="<?= h(appUrl('student/receipt.php?payment_id=' . urlencode((string) $p['id']))) ?>">View</a>
                            <?php else: ?>
                                <span class="text-secondary small">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer bg-white">
            <p class="small text-secondary mb-0">
                Only confirmed payments reduce the outstanding balance. Pending and failed payments are shown for tracking but are not counted as paid.
            </p>
        </div>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
