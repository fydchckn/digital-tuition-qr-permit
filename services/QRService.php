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
     * Period-based scan validation: requires examination_period_id.
     * Enforces one successful scan per permit per examination period.
     * Legacy exam_session_id context is accepted but ignored for validation.
     *
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    public static function validateAndRecordScan(PDO $pdo, string $rawToken, ?int $scannerUserId = null, array $context = []): array
    {
        $scannedAt = gmdate('Y-m-d H:i:s');
        $ip = self::nullableString($context['ip_address'] ?? null);
        $ua = self::nullableString($context['user_agent'] ?? null);
        $contextPeriodId = isset($context['examination_period_id']) ? (int) $context['examination_period_id'] : 0;
        $attemptHash = hash('sha256', trim($rawToken));

        if (trim($rawToken) === '') {
            try {
                $pdo->beginTransaction();
                $r = self::insertScanLog($pdo, null, null, $attemptHash, $scannerUserId, 'invalid', 'verdict=NOT_FOUND; period_id=' . $contextPeriodId . '; Empty token.', $ip, $ua, $scannedAt);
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
            return self::scanResult(false, 'NOT_FOUND', 'QR token is invalid.', null, null, null, null, $scannedAt, $contextPeriodId);
        }

        if ($contextPeriodId <= 0) {
            return self::scanResult(false, 'WRONG_PERIOD', 'Please select the examination period before scanning.', null, null, null, null, $scannedAt, null);
        }

        try {
            $pdo->beginTransaction();
            self::ensureBcmath();

            $token = self::lockTokenByHash($pdo, $attemptHash);
            if ($token === null) {
                $r = self::insertScanLog($pdo, null, null, $attemptHash, $scannerUserId, 'invalid', 'verdict=NOT_FOUND; period_id=' . $contextPeriodId . '; Token not found.', $ip, $ua, $scannedAt);
                if (!$r['ok']) {
                    $pdo->rollBack();
                    return self::fail('Unable to record scan.');
                }
                $pdo->commit();
                return self::scanResult(false, 'NOT_FOUND', 'QR token was not found.', null, null, null, null, $scannedAt, $contextPeriodId);
            }

            $permit = self::lockPermitById($pdo, (int) $token['permit_id']);
            if ($permit === null) {
                $r = self::insertScanLog($pdo, (int) $token['id'], null, $attemptHash, $scannerUserId, 'invalid', 'verdict=NOT_FOUND; period_id=' . $contextPeriodId . '; Permit not found.', $ip, $ua, $scannedAt);
                if (!$r['ok']) {
                    $pdo->rollBack();
                    return self::fail('Unable to record scan.');
                }
                $pdo->commit();
                return self::scanResult(false, 'NOT_FOUND', 'Permit record was not found.', (int) $token['id'], null, null, null, $scannedAt, $contextPeriodId);
            }

            $assessment = self::lockAssessment($pdo, (int) $permit['assessment_id']);
            if ($assessment === null) {
                $r = self::insertScanLog($pdo, (int) $token['id'], null, $attemptHash, $scannerUserId, 'invalid', 'verdict=NOT_FOUND; period_id=' . $contextPeriodId . '; Assessment not found.', $ip, $ua, $scannedAt);
                if (!$r['ok']) {
                    $pdo->rollBack();
                    return self::fail('Unable to record scan.');
                }
                $pdo->commit();
                return self::scanResult(false, 'NOT_FOUND', 'Assessment record was not found.', (int) $token['id'], (int) $permit['id'], null, null, $scannedAt, $contextPeriodId);
            }

            $student = self::getStudent($pdo, (int) $assessment['student_id']);
            $period = self::getPeriod($pdo, (int) $assessment['examination_period_id']);

            $tokenId = (int) $token['id'];
            $permitId = (int) $permit['id'];
            $assessmentId = (int) $assessment['id'];
            $studentId = (int) $assessment['student_id'];
            $periodId = (int) ($assessment['examination_period_id'] ?? 0);
            $periodName = $period !== null ? (string) ($period['name'] ?? '') : null;

            $verdict = null;
            $message = '';

            if ((string) $token['status'] === 'revoked' || (string) $permit['status'] === 'revoked') {
                $verdict = 'REVOKED';
                $message = 'This permit QR token has been revoked.';
            } elseif ((string) $token['status'] === 'expired' || (string) $token['expires_at'] <= $scannedAt || (string) $permit['status'] === 'expired' || ($permit['valid_until'] !== null && (string) $permit['valid_until'] < $scannedAt)) {
                $verdict = 'EXPIRED';
                $message = 'This permit QR token has expired.';
            } elseif ((string) $token['status'] === 'used') {
                $verdict = 'ALREADY_USED';
                $message = 'This QR token was already used under a previous one-time scan rule. Generate a new QR token for this permit (existing records are preserved).';
            } elseif ($student === null || (string) ($student['user_status'] ?? '') !== 'active') {
                $verdict = 'NOT_ENROLLED';
                $message = 'Student enrollment/account is not active.';
            } elseif ((string) $assessment['status'] === 'cancelled') {
                $verdict = 'CANCELLED';
                $message = 'Assessment is cancelled.';
            } elseif ($period === null) {
                $verdict = 'NOT_FOUND';
                $message = 'Examination period was not found.';
            } else {
                $window = self::resolveScanWindow($period, $permit);
                if (!$window['ok']) {
                    $verdict = 'WRONG_PERIOD';
                    $message = 'Examination period validity window is invalid.';
                } else {
                    $startTs = $window['start_date'] . ' 00:00:00';
                    $endTs = $window['end_date'] . ' 23:59:59';
                    $periodStatus = (string) ($period['status'] ?? '');

                    if ($contextPeriodId !== $periodId) {
                        $verdict = 'WRONG_PERIOD';
                        $message = 'QR token does not belong to the selected examination period.';
                    } elseif ($scannedAt < $startTs) {
                        $verdict = 'WRONG_PERIOD';
                        $message = 'Scan is before the QR scanning window. Scanning opens on ' . $window['start_date'] . '.';
                    } elseif ($scannedAt > $endTs) {
                        $verdict = 'EXPIRED';
                        $message = 'Scan is after the QR scanning window. The window ended on ' . $window['end_date'] . '.';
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
                            $duplicate = self::hasSuccessfulPeriodScan($pdo, $contextPeriodId, $permitId);
                            if ($duplicate) {
                                $verdict = 'ALREADY_USED';
                                $message = 'This permit was already scanned for this examination period.';
                            } else {
                                try {
                                    self::recordSuccessfulPeriodScan($pdo, $contextPeriodId, $permitId, $tokenId, $scannerUserId, $scannedAt);
                                    $verdict = 'VALID';
                                    $message = 'Permit verified successfully for this examination period.';
                                } catch (PDOException $dupEx) {
                                    if ((string) $dupEx->getCode() === '23000') {
                                        $verdict = 'ALREADY_USED';
                                        $message = 'This permit was already scanned for this examination period.';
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
            $notes = 'verdict=' . $verdict . '; period_id=' . $contextPeriodId . ($periodName !== null && $periodName !== '' ? '; period=' . $periodName : '') . '; ' . $message;

            $log = self::insertScanLog($pdo, $tokenId, null, $attemptHash, $scannerUserId, $mapped, $notes, $ip, $ua, $scannedAt);
            if (!$log['ok']) {
                $pdo->rollBack();
                return self::fail('Unable to record scan.');
            }

            $pdo->commit();
            $result = self::scanResult($verdict === 'VALID', $verdict, $message, $tokenId, $permitId, $assessmentId, $studentId, $scannedAt, $contextPeriodId);
            if ($periodName !== null && $periodName !== '') {
                $result['examination_period_name'] = $periodName;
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


    /**
     * Manual-entry validation by permit number (no raw QR token exposed).
     * Uses the same period/eligibility/duplicate rules as QR token scanning.
     *
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    public static function validateAndRecordPermitNumberScan(PDO $pdo, string $permitNumber, ?int $scannerUserId = null, array $context = []): array
    {
        $scannedAt = gmdate('Y-m-d H:i:s');
        $ip = self::nullableString($context['ip_address'] ?? null);
        $ua = self::nullableString($context['user_agent'] ?? null);
        $contextPeriodId = isset($context['examination_period_id']) ? (int) $context['examination_period_id'] : 0;
        $permitNumber = trim($permitNumber);

        if ($permitNumber === '') {
            try {
                $pdo->beginTransaction();
                $r = self::insertScanLog($pdo, null, null, null, $scannerUserId, 'invalid', 'verdict=NOT_FOUND; period_id=' . $contextPeriodId . '; Empty permit number.', $ip, $ua, $scannedAt);
                if (!$r['ok']) { $pdo->rollBack(); return self::fail('Unable to record scan.'); }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                error_log('QRService error: scan logging failed.');
            }
            return self::scanResult(false, 'NOT_FOUND', 'Permit number is invalid.', null, null, null, null, $scannedAt, $contextPeriodId);
        }

        if ($contextPeriodId <= 0) {
            return self::scanResult(false, 'WRONG_PERIOD', 'Please select the examination period before scanning.', null, null, null, null, $scannedAt, null);
        }

        try {
            $pdo->beginTransaction();
            self::ensureBcmath();

            $stmt = $pdo->prepare('SELECT id, assessment_id, permit_number, status, issued_by_user_id, issued_at, valid_until, remarks FROM permits WHERE permit_number = :permit_number LIMIT 1 FOR UPDATE');
            $stmt->execute(['permit_number' => $permitNumber]);
            $permit = $stmt->fetch();
            if ($permit === false) {
                $r = self::insertScanLog($pdo, null, null, null, $scannerUserId, 'invalid', 'verdict=NOT_FOUND; period_id=' . $contextPeriodId . '; Permit number not found.', $ip, $ua, $scannedAt);
                if (!$r['ok']) { $pdo->rollBack(); return self::fail('Unable to record scan.'); }
                $pdo->commit();
                return self::scanResult(false, 'NOT_FOUND', 'Permit number was not found.', null, null, null, null, $scannedAt, $contextPeriodId);
            }

            $permitId = (int) $permit['id'];
            $assessment = self::lockAssessment($pdo, (int) $permit['assessment_id']);
            if ($assessment === null) {
                $r = self::insertScanLog($pdo, null, null, null, $scannerUserId, 'invalid', 'verdict=NOT_FOUND; period_id=' . $contextPeriodId . '; permit_id=' . $permitId . '; Assessment not found.', $ip, $ua, $scannedAt);
                if (!$r['ok']) { $pdo->rollBack(); return self::fail('Unable to record scan.'); }
                $pdo->commit();
                return self::scanResult(false, 'NOT_FOUND', 'Assessment record was not found.', null, $permitId, null, null, $scannedAt, $contextPeriodId);
            }

            $student = self::getStudent($pdo, (int) $assessment['student_id']);
            $period = self::getPeriod($pdo, (int) $assessment['examination_period_id']);
            $tokenId = self::latestTokenIdForPermit($pdo, $permitId);

            $assessmentId = (int) $assessment['id'];
            $studentId = (int) $assessment['student_id'];
            $periodId = (int) ($assessment['examination_period_id'] ?? 0);
            $periodName = $period !== null ? (string) ($period['name'] ?? '') : null;

            $verdict = null;
            $message = '';

            if ((string) $permit['status'] === 'revoked') {
                $verdict = 'REVOKED';
                $message = 'This permit has been revoked.';
            } elseif ((string) $permit['status'] === 'expired' || ($permit['valid_until'] !== null && (string) $permit['valid_until'] < $scannedAt)) {
                $verdict = 'EXPIRED';
                $message = 'This permit has expired.';
            } elseif ($student === null || (string) ($student['user_status'] ?? '') !== 'active') {
                $verdict = 'NOT_ENROLLED';
                $message = 'Student enrollment/account is not active.';
            } elseif ((string) $assessment['status'] === 'cancelled') {
                $verdict = 'CANCELLED';
                $message = 'Assessment is cancelled.';
            } elseif ($period === null) {
                $verdict = 'NOT_FOUND';
                $message = 'Examination period was not found.';
            } else {
                $window = self::resolveScanWindow($period, $permit);
                if (!$window['ok']) {
                    $verdict = 'WRONG_PERIOD';
                    $message = 'Examination period validity window is invalid.';
                } else {
                    $startTs = $window['start_date'] . ' 00:00:00';
                    $endTs = $window['end_date'] . ' 23:59:59';
                    $periodStatus = (string) ($period['status'] ?? '');

                    if ($contextPeriodId !== $periodId) {
                        $verdict = 'WRONG_PERIOD';
                        $message = 'Permit does not belong to the selected examination period.';
                    } elseif ($scannedAt < $startTs) {
                        $verdict = 'WRONG_PERIOD';
                        $message = 'Scan is before the QR scanning window. Scanning opens on ' . $window['start_date'] . '.';
                    } elseif ($scannedAt > $endTs) {
                        $verdict = 'EXPIRED';
                        $message = 'Scan is after the QR scanning window. The window ended on ' . $window['end_date'] . '.';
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
                            $duplicate = self::hasSuccessfulPeriodScan($pdo, $contextPeriodId, $permitId);
                            if ($duplicate) {
                                $verdict = 'ALREADY_USED';
                                $message = 'This permit was already scanned for this examination period.';
                            } else {
                                try {
                                    self::recordSuccessfulPeriodScan($pdo, $contextPeriodId, $permitId, $tokenId, $scannerUserId, $scannedAt);
                                    $verdict = 'VALID';
                                    $message = 'Permit verified successfully for this examination period.';
                                } catch (PDOException $dupEx) {
                                    if ((string) $dupEx->getCode() === '23000') {
                                        $verdict = 'ALREADY_USED';
                                        $message = 'This permit was already scanned for this examination period.';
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
            $notes = 'verdict=' . $verdict . '; period_id=' . $contextPeriodId . '; permit_number=' . $permitNumber . ($periodName !== null && $periodName !== '' ? '; period=' . $periodName : '') . '; ' . $message;
            $log = self::insertScanLog($pdo, $tokenId, null, null, $scannerUserId, $mapped, $notes, $ip, $ua, $scannedAt);
            if (!$log['ok']) { $pdo->rollBack(); return self::fail('Unable to record scan.'); }

            $pdo->commit();
            $result = self::scanResult($verdict === 'VALID', $verdict, $message, $tokenId, $permitId, $assessmentId, $studentId, $scannedAt, $contextPeriodId);
            if ($periodName !== null && $periodName !== '') { $result['examination_period_name'] = $periodName; }
            $result['permit_number'] = (string) $permit['permit_number'];
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('QRService error: permit-number scan validation failed.');
            return self::fail('Unable to validate permit number.');
        }
    }
    private static function hasSuccessfulPeriodScan(PDO $pdo, int $periodId, int $permitId): bool
    {
        if (self::hasExamPeriodScansTable($pdo)) {
            $stmt = $pdo->prepare('SELECT id FROM exam_period_scans WHERE examination_period_id = :pid AND permit_id = :permit_id LIMIT 1');
            $stmt->execute(['pid' => $periodId, 'permit_id' => $permitId]);
            return $stmt->fetch() !== false;
        }

        // Fallback for environments where additive migration was not applied yet:
        // detect a prior VALID scan for the same permit in the same period.
        $stmt = $pdo->prepare(
            "SELECT sl.id
             FROM scan_logs sl
             INNER JOIN qr_tokens qt ON qt.id = sl.qr_token_id
             INNER JOIN permits p ON p.id = qt.permit_id
             INNER JOIN assessments a ON a.id = p.assessment_id
             WHERE sl.result = 'valid'
               AND p.id = :permit_id
               AND a.examination_period_id = :period_id
             LIMIT 1"
        );
        $stmt->execute(['permit_id' => $permitId, 'period_id' => $periodId]);
        return $stmt->fetch() !== false;
    }

    private static function recordSuccessfulPeriodScan(PDO $pdo, int $periodId, int $permitId, ?int $tokenId, ?int $scannerUserId, string $scannedAt): void
    {
        if (!self::hasExamPeriodScansTable($pdo)) {
            return; // fallback mode relies on scan_logs valid record
        }
        $stmt = $pdo->prepare(
            'INSERT INTO exam_period_scans (examination_period_id, permit_id, qr_token_id, scanned_by_user_id, scanned_at)
             VALUES (:pid, :permit_id, :token_id, :scanner, :scanned_at)'
        );
        $stmt->execute([
            'pid' => $periodId,
            'permit_id' => $permitId,
            'token_id' => ($tokenId !== null && $tokenId > 0) ? $tokenId : null,
            'scanner' => ($scannerUserId !== null && $scannerUserId > 0) ? $scannerUserId : null,
            'scanned_at' => $scannedAt,
        ]);
    }

    private static function latestTokenIdForPermit(PDO $pdo, int $permitId): ?int
    {
        $stmt = $pdo->prepare('SELECT id FROM qr_tokens WHERE permit_id = :permit_id ORDER BY id DESC LIMIT 1');
        $stmt->execute(['permit_id' => $permitId]);
        $row = $stmt->fetch();
        if ($row === false) {
            return null;
        }
        return (int) $row['id'];
    }

    private static function hasExamPeriodScansTable(PDO $pdo): bool
    {
        static $cache = [];
        $key = spl_object_id($pdo);
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        try {
            $stmt = $pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'exam_period_scans' LIMIT 1");
            $stmt->execute();
            $cache[$key] = $stmt->fetchColumn() !== false;
        } catch (Throwable $e) {
            $cache[$key] = false;
        }
        return $cache[$key];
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
    private static function scanResult(bool $ok, string $verdict, string $message, ?int $tokenId, ?int $permitId, ?int $assessmentId, ?int $studentId, string $scannedAt, ?int $examinationPeriodId = null): array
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
        if ($examinationPeriodId !== null && $examinationPeriodId > 0) { $r['examination_period_id'] = $examinationPeriodId; }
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

    /**
     * Resolve the window in which a permit may be scanned.
     *
     * Explicit QR scanning dates (permit_validity_start_date/end_date) always
     * win. When they are not configured, use the permit's own validity:
     * the date it was issued through its valid_until date. This keeps the
     * scanner consistent with the permit shown to the student, and avoids
     * blocking paid permits before the first exam day.
     *
     * @param array<string,mixed> $period
     * @param array<string,mixed>|null $permit
     * @return array{ok:bool,start_date:?string,end_date:?string}
     */
    private static function resolveScanWindow(array $period, ?array $permit = null): array
    {
        $permitStart = trim((string) ($period['permit_validity_start_date'] ?? ''));
        $permitEnd = trim((string) ($period['permit_validity_end_date'] ?? ''));

        if (($permitStart === '') !== ($permitEnd === '')) {
            return ['ok' => false, 'start_date' => null, 'end_date' => null];
        }

        if ($permitStart !== '' && $permitEnd !== '') {
            $start = $permitStart;
            $end = $permitEnd;
        } else {
            $issuedAt = $permit !== null ? trim((string) ($permit['issued_at'] ?? '')) : '';
            $validUntil = $permit !== null ? trim((string) ($permit['valid_until'] ?? '')) : '';
            $examStart = trim((string) ($period['exam_start_date'] ?? ''));
            $examEnd = trim((string) ($period['exam_end_date'] ?? ''));
            $start = $issuedAt !== '' ? substr($issuedAt, 0, 10) : $examStart;
            $end = $validUntil !== '' ? substr($validUntil, 0, 10) : $examEnd;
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

