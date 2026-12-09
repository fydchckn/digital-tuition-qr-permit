<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/PermitService.php';

class QRService
{
    /**
     * Generate a QR token for an issued permit. Raw token is returned ONCE.
     *
     * @return array<string,mixed>
     */
    public static function generateTokenForPermit(PDO $pdo, int $permitId, ?int $actorUserId = null): array
    {
        if ($permitId <= 0) {
            return self::fail('A valid permit is required.');
        }

        try {
            $pdo->beginTransaction();
            self::ensureBcmath();

            $permit = self::lockPermitById($pdo, $permitId);
            if ($permit === null) {
                $pdo->rollBack();
                return self::fail('Permit not found.');
            }
            if ((string) $permit['status'] !== 'issued') {
                $pdo->rollBack();
                return self::fail('QR token can only be generated for an issued permit.');
            }

            $nowUtc = gmdate('Y-m-d H:i:s');
            $validUntil = $permit['valid_until'] !== null ? (string) $permit['valid_until'] : null;
            $window = self::permitWindow($pdo, (int) $permit['assessment_id']);
            if (!$window['ok']) {
                $pdo->rollBack();
                return self::fail((string) $window['message']);
            }
            // Allow early QR generation before the validity window starts so students can prepare.
            // Scanning remains blocked until the validity window opens (see validateAndRecordScan()).
            if ($validUntil === null || $validUntil < $nowUtc) {
                $pdo->rollBack();
                return self::fail('Permit is expired or has no valid_until.');
            }
            if ($window['end'] !== null && $nowUtc > $window['end']) {
                $pdo->rollBack();
                return self::fail('Permit validity window has ended.');
            }

            // Prevent multiple simultaneously active tokens for same permit.
            $revoke = $pdo->prepare("UPDATE qr_tokens SET status = 'revoked' WHERE permit_id = :permit_id AND status = 'active'");
            $revoke->execute(['permit_id' => $permitId]);
            $revokedCount = $revoke->rowCount();

            $rawToken = bin2hex(random_bytes(16)); // 128-bit, 32 lowercase hex chars
            $tokenHash = hash('sha256', $rawToken);

            $stmt = $pdo->prepare(
                "INSERT INTO qr_tokens (permit_id, token_hash, status, expires_at)
                 VALUES (:permit_id, :token_hash, 'active', :expires_at)"
            );
            $stmt->execute([
                'permit_id' => $permitId,
                'token_hash' => $tokenHash,
                'expires_at' => $validUntil,
            ]);
            $tokenId = (int) $pdo->lastInsertId();

            writeAuditLog($pdo, $actorUserId, 'qr_token_generated', 'qr_token', $tokenId, null, [
                'permit_id' => $permitId,
                'expires_at' => $validUntil,
                'revoked_active_tokens' => $revokedCount,
            ]);

            $pdo->commit();
            return [
                'ok' => true,
                'message' => 'QR token generated successfully.',
                'token_id' => $tokenId,
                'permit_id' => $permitId,
                'raw_token' => $rawToken,
                'expires_at' => $validUntil,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('QRService error: token generation failed.');
            return self::fail('Unable to generate QR token.');
        }
    }

    /**
     * Validate a scanned QR token and record the scan attempt.
     * Phase 2: requires exam_session_id; enforces one successful scan per permit+session.
     *
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    public static function validateAndRecordScan(PDO $pdo, string $rawToken, ?int $scannerUserId = null, array $context = []): array
    {
        $rawToken = trim($rawToken);
        $ip = isset($context['ip_address']) ? self::nullableString($context['ip_address']) : null;
        $ua = isset($context['user_agent']) ? self::nullableString($context['user_agent']) : null;
        $contextPeriodId = isset($context['examination_period_id']) ? (int) $context['examination_period_id'] : null;
        $examSessionId = isset($context['exam_session_id']) ? (int) $context['exam_session_id'] : 0;
        $scannedAt = gmdate('Y-m-d H:i:s');

        if ($rawToken === '' || strlen($rawToken) > 256) {
            return self::scanResult(false, 'NOT_FOUND', 'QR token is invalid.', null, null, null, null, $scannedAt, null);
        }
        $attemptHash = hash('sha256', $rawToken);
        if (!preg_match('/^[a-f0-9]{32}$/', $rawToken)) {
            try {
                $pdo->beginTransaction();
                $r = self::insertScanLog($pdo, null, null, $attemptHash, $scannerUserId, 'invalid', 'verdict=NOT_FOUND; Malformed token.', $ip, $ua, $scannedAt);
                if (!$r['ok']) {
                    $pdo->rollBack();
                    return self::fail('Unable to record scan.');
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('QRService error: scan logging failed.');
            }
            return self::scanResult(false, 'NOT_FOUND', 'QR token is invalid.', null, null, null, null, $scannedAt, null);
        }

        if ($examSessionId <= 0) {
            return self::scanResult(false, 'WRONG_PERIOD', 'Please select the exam session before scanning.', null, null, null, null, $scannedAt, null);
        }

        try {
            $pdo->beginTransaction();
            self::ensureBcmath();

            $token = self::lockTokenByHash($pdo, $attemptHash);
            if ($token === null) {
                $r = self::insertScanLog($pdo, null, $examSessionId, $attemptHash, $scannerUserId, 'invalid', 'verdict=NOT_FOUND; Token not found.', $ip, $ua, $scannedAt);
                if (!$r['ok']) {
                    $pdo->rollBack();
                    return self::fail('Unable to record scan.');
                }
                $pdo->commit();
                return self::scanResult(false, 'NOT_FOUND', 'QR token was not found.', null, null, null, null, $scannedAt, null);
            }

            $permit = self::lockPermitById($pdo, (int) $token['permit_id']);
            if ($permit === null) {
                $r = self::insertScanLog($pdo, (int) $token['id'], $examSessionId, $attemptHash, $scannerUserId, 'invalid', 'verdict=NOT_FOUND; Permit not found.', $ip, $ua, $scannedAt);
                if (!$r['ok']) {
                    $pdo->rollBack();
                    return self::fail('Unable to record scan.');
                }
                $pdo->commit();
                return self::scanResult(false, 'NOT_FOUND', 'Permit record was not found.', (int) $token['id'], null, null, null, $scannedAt, null);
            }

            $assessment = self::lockAssessment($pdo, (int) $permit['assessment_id']);
            if ($assessment === null) {
                $r = self::insertScanLog($pdo, (int) $token['id'], $examSessionId, $attemptHash, $scannerUserId, 'invalid', 'verdict=NOT_FOUND; Assessment not found.', $ip, $ua, $scannedAt);
                if (!$r['ok']) {
                    $pdo->rollBack();
                    return self::fail('Unable to record scan.');
                }
                $pdo->commit();
                return self::scanResult(false, 'NOT_FOUND', 'Assessment record was not found.', (int) $token['id'], (int) $permit['id'], null, null, $scannedAt, null);
            }

            $student = self::getStudent($pdo, (int) $assessment['student_id']);
            $period = self::getPeriod($pdo, (int) $assessment['examination_period_id']);

            $tokenId = (int) $token['id'];
            $permitId = (int) $permit['id'];
            $assessmentId = (int) $assessment['id'];
            $studentId = (int) $assessment['student_id'];

            $session = self::getExamSession($pdo, $examSessionId);
            $sessionName = $session !== null ? (string) ($session['session_name'] ?? '') : null;

            $verdict = null;
            $message = '';

            if ((string) $token['status'] === 'revoked' || (string) $permit['status'] === 'revoked') {
                $verdict = 'REVOKED';
                $message = 'This permit QR token has been revoked.';
            } elseif ((string) $token['status'] === 'expired' || (string) $token['expires_at'] <= $scannedAt || (string) $permit['status'] === 'expired' || ($permit['valid_until'] !== null && (string) $permit['valid_until'] < $scannedAt)) {
                $verdict = 'EXPIRED';
                $message = 'This permit QR token has expired.';
            } elseif ((string) $token['status'] === 'used') {
                // Legacy pre-Phase-2 token already consumed globally. Do NOT reset/change it.
                $verdict = 'ALREADY_USED';
                $message = 'This QR token was already used under the previous one-time scan rule. Generate a new QR token for this permit (existing records are preserved).';
            } elseif ($student === null || (string) ($student['user_status'] ?? '') !== 'active') {
                $verdict = 'NOT_ENROLLED';
                $message = 'Student enrollment/account is not active.';
            } elseif ((string) $assessment['status'] === 'cancelled') {
                $verdict = 'CANCELLED';
                $message = 'Assessment is cancelled.';
            } elseif ($period === null) {
                $verdict = 'NOT_FOUND';
                $message = 'Examination period was not found.';
            } elseif ($session === null) {
                $verdict = 'WRONG_PERIOD';
                $message = 'Selected exam session was not found.';
            } elseif ((int) ($session['is_active'] ?? 0) !== 1) {
                $verdict = 'WRONG_PERIOD';
                $message = 'The selected exam session is not active.';
            } else {
                $window = self::resolvePeriodWindow($period);
                if (!$window['ok']) {
                    $verdict = 'WRONG_PERIOD';
                    $message = 'Examination period validity window is invalid.';
                } else {
                    $periodId = (int) $period['id'];
                    $sessionPeriodId = (int) ($session['examination_period_id'] ?? 0);
                    $startTs = $window['start_date'] . ' 00:00:00';
                    $endTs = $window['end_date'] . ' 23:59:59';
                    $periodStatus = (string) ($period['status'] ?? '');

                    if ($sessionPeriodId !== $periodId) {
                        $verdict = 'WRONG_PERIOD';
                        $message = 'Selected exam session does not belong to this permit\'s examination period.';
                    } elseif ($contextPeriodId !== null && $contextPeriodId > 0 && $contextPeriodId !== $periodId) {
                        $verdict = 'WRONG_PERIOD';
                        $message = 'QR token does not belong to the selected examination period.';
                    } elseif ($contextPeriodId !== null && $contextPeriodId > 0 && $contextPeriodId !== $sessionPeriodId) {
                        $verdict = 'WRONG_PERIOD';
                        $message = 'Selected exam session does not belong to the selected examination period.';
                    } elseif ($scannedAt < $startTs) {
                        $verdict = 'WRONG_PERIOD';
                        $message = 'Scan is before the permit validity window.';
                    } elseif ($scannedAt > $endTs) {
                        $verdict = 'EXPIRED';
                        $message = 'Scan is after the permit validity window.';
                    } elseif ($periodStatus !== 'open') {
                        $verdict = 'WRONG_PERIOD';
                        $message = 'Examination period is not open for scanning.';
                    } else {
                        $elig = PermitService::evaluateEligibility($pdo, $assessmentId);
                        $requiredOk = ($elig['ok'] ?? false) === true && ($elig['eligible'] ?? false) === true;
                        if (!$requiredOk) {
                            $reasons = is_array($elig['reasons'] ?? null) ? $elig['reasons'] : [];
                            $paidAmount = (string) ($elig['paid_amount'] ?? '0.00');
                            $requiredAmount = (string) ($elig['required_amount'] ?? '0.00');
                            $isPaidEnough = self::moneyGte($paidAmount, $requiredAmount);
                            $hasHard = self::hasHardEligibilityReason($reasons);
                            if (!$isPaidEnough && !$hasHard) {
                                if (self::moneyGt($paidAmount, '0.00')) {
                                    $verdict = 'PARTIAL';
                                    $message = 'Required payment has not been completed.';
                                } else {
                                    $verdict = 'UNPAID';
                                    $message = 'No confirmed payment has been recorded.';
                                }
                            } elseif (in_array('Student account is not active.', $reasons, true)) {
                                $verdict = 'NOT_ENROLLED';
                                $message = 'Student enrollment/account is not active.';
                            } elseif (in_array('Assessment is cancelled.', $reasons, true)) {
                                $verdict = 'CANCELLED';
                                $message = 'Assessment is cancelled.';
                            } elseif (in_array('Examination period is not open for permit issuance.', $reasons, true)) {
                                $verdict = 'WRONG_PERIOD';
                                $message = 'Examination period is not open for scanning.';
                            } else {
                                if (self::moneyGt($paidAmount, '0.00')) {
                                    $verdict = 'PARTIAL';
                                    $message = 'Required payment has not been completed.';
                                } else {
                                    $verdict = 'UNPAID';
                                    $message = 'No confirmed payment has been recorded.';
                                }
                            }
                        } else {
                            // Session-specific duplicate check + record (atomic via UNIQUE constraint).
                            $dup = $pdo->prepare('SELECT id, scanned_at FROM exam_session_scans WHERE exam_session_id = :sid AND permit_id = :pid LIMIT 1');
                            $dup->execute(['sid' => $examSessionId, 'pid' => $permitId]);
                            $existingScan = $dup->fetch();
                            if ($existingScan !== false) {
                                $verdict = 'ALREADY_SCANNED';
                                $message = 'This permit was already scanned for this exam session.';
                            } else {
                                try {
                                    $ins = $pdo->prepare('INSERT INTO exam_session_scans (exam_session_id, permit_id, qr_token_id, scanned_by_user_id, scanned_at) VALUES (:sid, :pid, :tid, :scanner, :scanned_at)');
                                    $ins->execute([
                                        'sid' => $examSessionId,
                                        'pid' => $permitId,
                                        'tid' => $tokenId,
                                        'scanner' => ($scannerUserId !== null && $scannerUserId > 0) ? $scannerUserId : null,
                                        'scanned_at' => $scannedAt,
                                    ]);
                                    $verdict = 'VALID';
                                    $message = 'Permit verified successfully for this exam session.';
                                } catch (PDOException $dupEx) {
                                    // Concurrent duplicate: UNIQUE(exam_session_id, permit_id) fired.
                                    if ((string) $dupEx->getCode() === '23000') {
                                        $verdict = 'ALREADY_SCANNED';
                                        $message = 'This permit was already scanned for this exam session.';
                                    } else {
                                        throw $dupEx;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            $mapped = self::mapResult($verdict);
            $notes = 'verdict=' . $verdict . '; session_id=' . $examSessionId . ($sessionName !== null ? '; session=' . $sessionName : '') . '; ' . $message;

            // IMPORTANT: Do NOT mark qr_tokens as used on valid session scan.
            // The same token remains valid for other sessions until expiry/revocation.

            $log = self::insertScanLog($pdo, $tokenId, $examSessionId, $attemptHash, $scannerUserId, $mapped, $notes, $ip, $ua, $scannedAt);
            if (!$log['ok']) {
                $pdo->rollBack();
                return self::fail('Unable to record scan.');
            }

            $pdo->commit();
            $result = self::scanResult($verdict === 'VALID', $verdict, $message, $tokenId, $permitId, $assessmentId, $studentId, $scannedAt, $examSessionId);
            if ($sessionName !== null && $sessionName !== '') {
                $result['exam_session_name'] = $sessionName;
            }
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('QRService error: scan validation failed.');
            return self::fail('Unable to validate QR token.');
        }
    }

    private static function insertScanLog(PDO $pdo, ?int $qrTokenId, ?int $examSessionId, ?string $tokenHashAttempted, ?int $scannedByUserId, string $result, ?string $notes, ?string $ip, ?string $ua, string $scannedAt): array
    {
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO scan_logs (qr_token_id, exam_session_id, token_hash_attempted, scanned_by_user_id, result, ip_address, user_agent, notes, scanned_at)
                 VALUES (:qr_token_id, :exam_session_id, :token_hash_attempted, :scanned_by_user_id, :result, :ip_address, :user_agent, :notes, :scanned_at)'
            );
            $stmt->execute([
                'qr_token_id' => $qrTokenId,
                'exam_session_id' => ($examSessionId !== null && $examSessionId > 0) ? $examSessionId : null,
                'token_hash_attempted' => $tokenHashAttempted,
                'scanned_by_user_id' => ($scannedByUserId !== null && $scannedByUserId > 0) ? $scannedByUserId : null,
                'result' => $result,
                'ip_address' => $ip,
                'user_agent' => $ua !== null ? mb_substr($ua, 0, 255) : null,
                'notes' => $notes !== null ? mb_substr($notes, 0, 255) : null,
                'scanned_at' => $scannedAt,
            ]);
            return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
        } catch (Throwable $e) {
            error_log('QRService error: scan log insert failed.');
            return ['ok' => false];
        }
    }

    /** @return array<string,mixed> */
    private static function scanResult(bool $ok, string $verdict, string $message, ?int $tokenId, ?int $permitId, ?int $assessmentId, ?int $studentId, string $scannedAt, ?int $examSessionId = null): array
    {
        $r = [
            'ok' => $ok,
            'verdict' => $verdict,
            'message' => $message,
            'scanned_at' => $scannedAt,
        ];
        if ($tokenId !== null) { $r['token_id'] = $tokenId; }
        if ($permitId !== null) { $r['permit_id'] = $permitId; }
        if ($assessmentId !== null) { $r['assessment_id'] = $assessmentId; }
        if ($studentId !== null) { $r['student_id'] = $studentId; }
        if ($examSessionId !== null && $examSessionId > 0) { $r['exam_session_id'] = $examSessionId; }
        return $r;
    }

    private static function mapResult(string $verdict): string
    {
        return match ($verdict) {
            'VALID' => 'valid',
            'ALREADY_USED' => 'already_used',
            'ALREADY_SCANNED' => 'already_used', // same permit already scanned for this session (scan_logs enum kept stable)
            'EXPIRED' => 'expired',
            'REVOKED' => 'revoked',
            default => 'invalid', // UNPAID, PARTIAL, WRONG_PERIOD, NOT_FOUND, NOT_ENROLLED, CANCELLED
        };
    }

    /** @return array<string,mixed>|null */
    private static function lockTokenByHash(PDO $pdo, string $hash): ?array
    {
        $stmt = $pdo->prepare('SELECT id, permit_id, token_hash, status, expires_at, used_at FROM qr_tokens WHERE token_hash = :hash LIMIT 1 FOR UPDATE');
        $stmt->execute(['hash' => $hash]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private static function lockPermitById(PDO $pdo, int $permitId): ?array
    {
        $stmt = $pdo->prepare('SELECT id, assessment_id, permit_number, status, issued_by_user_id, issued_at, valid_until, remarks FROM permits WHERE id = :id LIMIT 1 FOR UPDATE');
        $stmt->execute(['id' => $permitId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private static function lockAssessment(PDO $pdo, int $assessmentId): ?array
    {
        $stmt = $pdo->prepare('SELECT id, student_id, examination_period_id, fee_schedule_id, amount_due, status FROM assessments WHERE id = :id LIMIT 1 FOR UPDATE');
        $stmt->execute(['id' => $assessmentId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private static function getStudent(PDO $pdo, int $studentProfileId): ?array
    {
        $stmt = $pdo->prepare('SELECT sp.id, sp.user_id, u.status AS user_status, u.role FROM student_profiles sp INNER JOIN users u ON u.id = sp.user_id WHERE sp.id = :id LIMIT 1');
        $stmt->execute(['id' => $studentProfileId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private static function getPeriod(PDO $pdo, int $periodId): ?array
    {
        $stmt = $pdo->prepare('SELECT id, name, school_year, semester, exam_start_date, exam_end_date, permit_validity_start_date, permit_validity_end_date, status FROM examination_periods WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $periodId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private static function getExamSession(PDO $pdo, int $sessionId): ?array
    {
        $stmt = $pdo->prepare('SELECT id, examination_period_id, session_name, exam_date, start_time, end_time, is_active FROM exam_sessions WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $sessionId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @return array{ok:bool,message:string,start:?string,end:?string}
     */
    private static function permitWindow(PDO $pdo, int $assessmentId): array
    {
        $stmt = $pdo->prepare('SELECT ep.exam_start_date, ep.exam_end_date, ep.permit_validity_start_date, ep.permit_validity_end_date FROM assessments a INNER JOIN examination_periods ep ON ep.id = a.examination_period_id WHERE a.id = :id LIMIT 1');
        $stmt->execute(['id' => $assessmentId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return ['ok' => false, 'message' => 'Assessment/period not found.', 'start' => null, 'end' => null];
        }
        $w = self::resolvePeriodWindow($row);
        if (!$w['ok']) {
            return ['ok' => false, 'message' => 'Permit validity window is invalid.', 'start' => null, 'end' => null];
        }
        return ['ok' => true, 'message' => 'OK', 'start' => $w['start_date'] . ' 00:00:00', 'end' => $w['end_date'] . ' 23:59:59'];
    }

    /**
     * @param array<string,mixed> $period
     * @return array{ok:bool,start_date:?string,end_date:?string}
     */
    private static function resolvePeriodWindow(array $period): array
    {
        $permitStart = isset($period['permit_validity_start_date']) ? trim((string) $period['permit_validity_start_date']) : '';
        $permitEnd = isset($period['permit_validity_end_date']) ? trim((string) $period['permit_validity_end_date']) : '';
        $examStart = trim((string) ($period['exam_start_date'] ?? ''));
        $examEnd = trim((string) ($period['exam_end_date'] ?? ''));
        $start = $permitStart !== '' ? $permitStart : $examStart;
        $end = $permitEnd !== '' ? $permitEnd : $examEnd;
        if (($permitStart === '') !== ($permitEnd === '')) {
            return ['ok' => false, 'start_date' => null, 'end_date' => null];
        }
        $dt1 = DateTimeImmutable::createFromFormat('Y-m-d', $start);
        $dt2 = DateTimeImmutable::createFromFormat('Y-m-d', $end);
        if ($dt1 === false || $dt1->format('Y-m-d') !== $start || $dt2 === false || $dt2->format('Y-m-d') !== $end || $end < $start) {
            return ['ok' => false, 'start_date' => null, 'end_date' => null];
        }
        return ['ok' => true, 'start_date' => $start, 'end_date' => $end];
    }

    /** @param array<int,string> $reasons */
    private static function hasHardEligibilityReason(array $reasons): bool
    {
        foreach (['Student account is not active.', 'Assessment is cancelled.', 'Examination period is not open for permit issuance.', 'Examination period validity dates are invalid.'] as $hard) {
            if (in_array($hard, $reasons, true)) {
                return true;
            }
        }
        return false;
    }

    private static function moneyGte(string $a, string $b): bool { return bccomp($a, $b, 2) >= 0; }
    private static function moneyGt(string $a, string $b): bool { return bccomp($a, $b, 2) > 0; }

    private static function ensureBcmath(): void
    {
        if (!function_exists('bccomp')) {
            throw new RuntimeException('BCMath extension is required.');
        }
    }

    private static function nullableString(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $t = trim((string) $v);
        return $t === '' ? null : $t;
    }

    /** @return array<string,mixed> */
    private static function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
