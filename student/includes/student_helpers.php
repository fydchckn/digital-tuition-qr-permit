<?php
declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';

/**
 * Get the logged-in student's profile row.
 */
function studentCurrentProfile(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT sp.id, sp.user_id, sp.student_number, sp.program_id, sp.year_level, sp.section,
                p.code AS program_code, p.name AS program_name,
                u.full_name, u.email
         FROM student_profiles sp
         INNER JOIN users u ON u.id = sp.user_id
         LEFT JOIN programs p ON p.id = sp.program_id
         WHERE sp.user_id = :user_id
         LIMIT 1'
    );
    $stmt->execute(['user_id' => $userId]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

/**
 * Fetch one assessment owned by the student (or null).
 */
function studentOwnedAssessment(PDO $pdo, int $assessmentId, int $studentProfileId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT a.id, a.student_id, a.examination_period_id, a.amount_due, a.status, a.remarks,
                ep.name AS period_name, ep.school_year, ep.semester, ep.exam_start_date, ep.exam_end_date,
                COALESCE(SUM(CASE WHEN pay.status = "confirmed" THEN pay.amount ELSE 0 END), 0) AS confirmed_paid
         FROM assessments a
         INNER JOIN examination_periods ep ON ep.id = a.examination_period_id
         LEFT JOIN payments pay ON pay.assessment_id = a.id
         WHERE a.id = :assessment_id AND a.student_id = :student_id
         GROUP BY a.id, a.student_id, a.examination_period_id, a.amount_due, a.status, a.remarks,
                  ep.name, ep.school_year, ep.semester, ep.exam_start_date, ep.exam_end_date
         LIMIT 1'
    );
    $stmt->execute([
        'assessment_id' => $assessmentId,
        'student_id' => $studentProfileId,
    ]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

/**
 * Format a decimal money string for display.
 */
function studentFormatMoney(mixed $amount): string
{
    return number_format((float) $amount, 2);
}

/**
 * Safe status label.
 */
function studentPaymentStatusLabel(string $status): string
{
    return match ($status) {
        'pending' => 'Pending',
        'confirmed' => 'Confirmed',
        'failed' => 'Failed',
        'voided' => 'Voided',
        default => ucfirst($status),
    };
}

function studentAssessmentStatusLabel(string $status): string
{
    return match ($status) {
        'unpaid' => 'Unpaid',
        'partial' => 'Partially Paid',
        'paid' => 'Paid',
        'cancelled' => 'Cancelled',
        default => ucfirst($status),
    };
}
