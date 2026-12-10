<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';

$pdo = getDatabaseConnection();

$sortAllowed = [
    'created' => 'p.created_at',
    'paid_at' => 'p.paid_at',
    'amount' => 'p.amount',
    'student' => 'u.full_name',
    'status' => "CASE p.status WHEN 'pending' THEN 1 WHEN 'partial' THEN 2 WHEN 'confirmed' THEN 3 WHEN 'paid' THEN 3 WHEN 'failed' THEN 4 WHEN 'voided' THEN 5 WHEN 'cancelled' THEN 5 WHEN 'refunded' THEN 6 ELSE 99 END",
    'method' => 'p.payment_method',
    'reference' => 'p.provider_reference',
];
$sortState = adminSortState($sortAllowed, 'created', 'desc');
$sort = $sortState['sort'];
$dir = $sortState['dir'];
$orderBy = adminOrderBySql($sortAllowed, $sort, $dir, 'p.id DESC');

$stmt = $pdo->query(
    "SELECT p.id, p.assessment_id, p.amount, p.currency_code, p.payment_method, p.provider, p.provider_reference, p.status, p.payment_source, p.created_at, p.paid_at, p.remarks,
            a.amount_due, a.status AS assessment_status,
            ep.name AS period_name, ep.school_year, ep.semester,
            sp.student_number,
            u.full_name AS student_name
     FROM payments p
     INNER JOIN assessments a ON a.id = p.assessment_id
     INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
     INNER JOIN student_profiles sp ON sp.id = a.student_id
     INNER JOIN users u ON u.id = sp.user_id
     WHERE p.payment_source = 'gateway'
       AND p.payment_method IN ('gcash','maya')
     ORDER BY $orderBy
     LIMIT 200"
);
$payments = $stmt->fetchAll();

$pageTitle = 'Simulated Payment Monitoring';
$sortParams = [];
$activeAdminNav = 'payment_simulations';
adminLayoutStart($pageTitle, $activeAdminNav, 'Read-only monitoring of local simulated GCash/Maya payments. Student simulations are processed automatically; no manual approval is required.');
?>
<div class="alert alert-info app-alert" role="alert">
    <i class="bi bi-info-circle-fill app-alert-icon" aria-hidden="true"></i>
    <span><strong>Read-only monitoring.</strong> Local simulated GCash/Maya payments are completed by students in the demo checkout and confirmed automatically by the server. Admin manual approval is not required.</span>
</div>

<div class="card shadow-sm">
    <div class="card-header bg-white d-flex justify-content-between align-items-center gap-2">
        <div>
            <h2 class="h5 mb-0">Simulated GCash/Maya Transactions</h2>
            <p class="small text-muted mb-0">Recent gateway-simulated payments (demo only, no real money collected).</p>
        </div>
        <span class="badge text-bg-secondary"><?= count($payments) ?> record(s)</span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0">
            <thead>
                <tr>
                    <th><?= adminSortTh('Reference', 'reference', $sort, $dir, $sortParams) ?></th>
                    <th><?= adminSortTh('Student', 'student', $sort, $dir, $sortParams) ?></th>
                    <th>Assessment</th>
                    <th><?= adminSortTh('Method', 'method', $sort, $dir, $sortParams) ?></th>
                    <th class="text-end"><?= adminSortTh('Amount', 'amount', $sort, $dir, $sortParams) ?></th>
                    <th><?= adminSortTh('Created', 'created', $sort, $dir, $sortParams) ?></th>
                    <th><?= adminSortTh('Paid At', 'paid_at', $sort, $dir, $sortParams) ?></th>
                    <th><?= adminSortTh('Status', 'status', $sort, $dir, $sortParams) ?></th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($payments)): ?>
                <tr>
                    <td colspan="8" class="text-center text-muted py-4">No simulated GCash/Maya payments found.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($payments as $p): ?>
                    <?php
                        $method = strtolower((string) $p['payment_method']);
                        $status = strtolower((string) $p['status']);
                        $badge = match ($status) {
                            'pending' => 'text-bg-warning',
                            'confirmed' => 'text-bg-success',
                            'failed' => 'text-bg-danger',
                            'voided', 'cancelled' => 'text-bg-secondary',
                            'refunded' => 'text-bg-info',
                            default => 'text-bg-secondary',
                        };
                        $statusLabel = match ($status) {
                            'voided' => 'Cancelled',
                            default => ucfirst($status),
                        };
                    ?>
                    <tr>
                        <td><code><?= e((string) $p['provider_reference']) ?></code></td>
                        <td>
                            <div class="fw-semibold"><?= e((string) $p['student_name']) ?></div>
                            <div class="small text-muted"><?= e((string) $p['student_number']) ?></div>
                        </td>
                        <td>
                            <div><?= e((string) $p['period_name']) ?></div>
                            <div class="small text-muted"><?= e((string) $p['school_year']) ?> / <?= e((string) $p['semester']) ?></div>
                        </td>
                        <td><?= e($method === 'gcash' ? 'GCash (Simulated Demo)' : 'Maya (Simulated Demo)') ?></td>
                        <td class="text-end">PHP <?= e(number_format((float) $p['amount'], 2)) ?></td>
                        <td class="small"><?= e((string) $p['created_at']) ?></td>
                        <td class="small"><?= e((string) ($p['paid_at'] ?? '')) ?></td>
                        <td><span class="badge <?= e($badge) ?>"><?= e($statusLabel) ?></span></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php adminLayoutEnd(); ?>
