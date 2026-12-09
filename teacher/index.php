<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('teacher');

$user = currentUser();
$pageTitle = 'Teacher Home';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-heading">
    <div>
        <h1 class="page-heading-title">Teacher / Proctor Home</h1>
        <p class="page-heading-subtitle">Validate student exam permits at the door using secure QR scanning.</p>
    </div>
</div>

<section class="portal-hero mb-4">
    <span class="portal-eyebrow">
        <i class="bi bi-person-video3" aria-hidden="true"></i>
        Proctor Portal
    </span>
    <h2 class="h3 mb-2">Welcome, <?= e($user['full_name'] ?? 'Teacher') ?></h2>
    <p class="portal-lead mb-4">
        Scan a student's exam permit QR code to confirm eligibility before they enter the examination room.
    </p>
    <a class="btn btn-light" href="<?= e(appUrl('teacher/scanner.php')) ?>">
        <i class="bi bi-qr-code-scan" aria-hidden="true"></i>
        Open QR Scanner
    </a>
</section>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <div class="section-heading">
                    <div>
                        <h2>Scan and Validate Permits</h2>
                        <p class="section-sub">Camera or manual token entry, validated on the server.</p>
                    </div>
                </div>
                <p class="text-secondary">
                    The scanner checks the QR token against issued permits, payment status, examination windows, and
                    whether the token has already been used. Only a <strong>VALID</strong> result permits entry.
                </p>
                <div class="d-flex flex-wrap gap-2">
                    <a class="btn btn-primary" href="<?= e(appUrl('teacher/scanner.php')) ?>">
                        <i class="bi bi-camera-video" aria-hidden="true"></i>
                        Start Scanning
                    </a>
                    <a class="btn btn-outline-secondary" href="<?= e(appUrl('teacher/scanner.php')) ?>#manual-entry">
                        <i class="bi bi-keyboard" aria-hidden="true"></i>
                        Manual Entry
                    </a>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card shadow-sm h-100">
            <div class="card-body">
                <div class="section-heading">
                    <div>
                        <h2>How Validation Works</h2>
                        <p class="section-sub">Every scan is recorded for auditing.</p>
                    </div>
                </div>
                <ul class="step-list mb-0">
                    <li>Point the camera at the student's permit QR code, or type the token manually.</li>
                    <li>The server verifies the token, permit validity, and confirmed payment.</li>
                    <li>Review the verdict. Only <strong>VALID</strong> allows entry.</li>
                    <li>Used, expired, revoked, or unpaid permits are rejected.</li>
                </ul>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
