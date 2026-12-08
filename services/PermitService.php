<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/audit.php';

class PermitService
{
    /**
     * Read-only eligibility evaluation for an assessment.
     *
     * @return array<string,mixed>
     */
    public static function evaluateEligibility(PDO $pdo, int $assessmentId): array
    {
        try {
            self::ensureBcmath();
            $data = self::loadEligibilityData($pdo, $assessmentId, false);
            if (!empty($data['error'])) {
                return [
                    'ok' => false,
                    'eligible' => false,
                    'message' => (string) $data['error'],
                    'reasons' => [(string) $data['error']],
                    'assessment_id' => $assessmentId,
                    'student_id' => null,
                    'examination_period_id' => null,
                    'amount_due' => null,
                    'paid_amount' => null,
                    'balance_due' => null,
                    'required_percent' => null,
                    'required_amount' => null,
                    'permit' => null,
                ];
            }

            return $data['result'];
        } catch (Throwable $e) {
            error_log('PermitService error: ' . $e->getMessage());
            return [
                'ok' => false,
                'eligible' => false,
                'message' => 'Unable to evaluate permit eligibility.',
                'reasons' => ['Unable to evaluate permit eligibility.'],
                'assessment_id' => $assessmentId,
                'student_id' => null,
                'examination_period_id' => null,
                'amount_due' => null,
                'paid_amount' => null,
                'balance_due' => null,
                'required_percent' => null,
                'required_amount' => null,
                'permit' => null,
            ];
        }
    }

    /**
     * Issue or reissue a permit for an eligible assessment.
     *
     * @return array<string,mixed>
     */
    public static function issuePermit(PDO $pdo, int $assessmentId, ?int $actorUserId = null, ?string $remarks = null, ?string $overrideReason = null): array
    {
        if ($assessmentId <= 0) {
            return self::fail('A valid assessment is required.');
        }

        try {
            $pdo->beginTransaction();
            self::ensureBcmath();

            $assessment = self::lockAssessment($pdo, $assessmentId);
            if ($assessment === null) {
                $pdo->rollBack();
                return self::fail('Assessment not found.');
            }

            $data = self::loadEligibilityData($pdo, $assessmentId, true);
            if (!empty($data['error'])) {
                $pdo->rollBack();
                return self::fail((string) $data['error']);
            }

            /** @var array<string,mixed> $result */
            $result = $data['result'];
            $reasons = is_array($result['reasons'] ?? null) ? $result['reasons'] : [];
            $eligible = ($result['eligible'] ?? false) === true;
            $overrideUsed = false;
            $overrideReason = self::nullableString($overrideReason);

            if (!$eligible) {
                $hardBlockers = self::hardBlockers($reasons);
                if ($overrideReason !== null) {
                    if (!self::isManualOverrideEnabled($pdo)) {
                        $pdo->rollBack();
                        return self::fail('Manual override is not enabled.');
                    }
                    if (!empty($hardBlockers)) {
                        $pdo->rollBack();
                        return self::fail('Manual override cannot bypass this eligibility restriction.');
                    }
                    $overrideUsed = true;
                } else {
                    $pdo->rollBack();
                    return [
                        'ok' => false,
                        'message' => (string) ($result['message'] ?? 'Assessment is not eligible for permit issuance.'),
                        'reasons' => $reasons,
                        'eligibility' => $result,
                    ];
                }
            } else {
                if ($overrideReason !== null) {
                    // No override needed; ignore reason but do not fail.
                    $overrideReason = null;
                }
            }

            $existingPermit = self::lockPermitByAssessmentId($pdo, $assessmentId);
            $nowUtc = gmdate('Y-m-d H:i:s');
            $validUntil = self::computeValidUntil((array) ($data['period'] ?? []));

            if ($existingPermit !== null) {
                $existingStatus = (string) $existingPermit['status'];
                $existingValidUntil = $existingPermit['valid_until'] !== null ? (string) $existingPermit['valid_until'] : null;
                $isStillValidIssued = $existingStatus === 'issued' && ($existingValidUntil === null || $existingValidUntil >= $nowUtc);

                if ($isStillValidIssued) {
                    $pdo->rollBack();
                    $existing = self::getPermitByIdInternal($pdo, (int) $existingPermit['id']);
                    return [
                        'ok' => true,
                        'message' => 'An active permit already exists for this assessment.',
                        'permit' => $existing,
                        'reissued' => false,
                        'already_exists' => true,
                    ];
                }

                // Reissue by updating existing row (revoked/expired/issued-but-past-valid_until).
                // Revoke active QR tokens for this permit before reissue (Phase 4B safety).
                $revokeTokens = $pdo->prepare("UPDATE qr_tokens SET status = 'revoked' WHERE permit_id = :permit_id AND status = 'active'");
                $revokeTokens->execute(['permit_id' => (int) $existingPermit['id']]);

                $newPermitNumber = self::generateUniquePermitNumber($pdo);
                $oldValues = [
                    'permit_number' => $existingPermit['permit_number'],
                    'status' => $existingPermit['status'],
                    'issued_by_user_id' => $existingPermit['issued_by_user_id'],
                    'issued_at' => $existingPermit['issued_at'],
                    'valid_until' => $existingPermit['valid_until'],
                    'remarks' => $existingPermit['remarks'],
                ];

                $stmt = $pdo->prepare(
                    "UPDATE permits
                     SET permit_number = :permit_number,
                         status = 'issued',
                         issued_by_user_id = :issued_by_user_id,
                         issued_at = :issued_at,
                         valid_until = :valid_until,
                         remarks = :remarks
                     WHERE id = :id"
                );
                $stmt->execute([
                    'permit_number' => $newPermitNumber,
                    'issued_by_user_id' => ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null,
                    'issued_at' => $nowUtc,
                    'valid_until' => $validUntil,
                    'remarks' => self::nullableString($remarks),
                    'id' => (int) $existingPermit['id'],
                ]);

                $newValues = [
                    'permit_number' => $newPermitNumber,
                    'status' => 'issued',
                    'issued_by_user_id' => ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null,
                    'issued_at' => $nowUtc,
                    'valid_until' => $validUntil,
                    'remarks' => self::nullableString($remarks),
                    'override_used' => $overrideUsed,
                    'override_reason' => $overrideReason,
                ];
                writeAuditLog($pdo, $actorUserId, 'permit_reissued', 'permit', (int) $existingPermit['id'], $oldValues, $newValues);
                if ($overrideUsed) {
                    writeAuditLog($pdo, $actorUserId, 'permit_override_used', 'permit', (int) $existingPermit['id'], null, [
                        'reason' => $overrideReason,
                        'assessment_id' => $assessmentId,
                    ]);
                }

                $pdo->commit();
                return [
                    'ok' => true,
                    'message' => 'Permit reissued successfully.',
                    'permit' => self::getPermitByIdInternal($pdo, (int) $existingPermit['id']),
                    'reissued' => true,
                    'already_exists' => false,
                    'override_used' => $overrideUsed,
                ];
            }

            $permitNumber = self::generateUniquePermitNumber($pdo);
            $stmt = $pdo->prepare(
                "INSERT INTO permits (assessment_id, permit_number, status, issued_by_user_id, issued_at, valid_until, remarks)
                 VALUES (:assessment_id, :permit_number, 'issued', :issued_by_user_id, :issued_at, :valid_until, :remarks)"
            );
            $stmt->execute([
                'assessment_id' => $assessmentId,
                'permit_number' => $permitNumber,
                'issued_by_user_id' => ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null,
                'issued_at' => $nowUtc,
                'valid_until' => $validUntil,
                'remarks' => self::nullableString($remarks),
            ]);
            $permitId = (int) $pdo->lastInsertId();

            $newValues = [
                'assessment_id' => $assessmentId,
                'permit_number' => $permitNumber,
                'status' => 'issued',
                'issued_by_user_id' => ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null,
                'issued_at' => $nowUtc,
                'valid_until' => $validUntil,
                'remarks' => self::nullableString($remarks),
                'override_used' => $overrideUsed,
                'override_reason' => $overrideReason,
            ];
            writeAuditLog($pdo, $actorUserId, 'permit_issued', 'permit', $permitId, null, $newValues);
            if ($overrideUsed) {
                writeAuditLog($pdo, $actorUserId, 'permit_override_used', 'permit', $permitId, null, [
                    'reason' => $overrideReason,
                    'assessment_id' => $assessmentId,
                ]);
            }

            $pdo->commit();
            return [
                'ok' => true,
                'message' => 'Permit issued successfully.',
                'permit' => self::getPermitByIdInternal($pdo, $permitId),
                'reissued' => false,
                'already_exists' => false,
                'override_used' => $overrideUsed,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('PermitService error: ' . $e->getMessage());
            return self::fail('Unable to issue permit.');
        }
    }
    /**
     * Revoke a permit and its active QR tokens.
     *
     * @return array<string,mixed>
     */
    public static function revokePermit(PDO $pdo, int $permitId, ?int $actorUserId = null, ?string $reason = null): array
    {
        if ($permitId <= 0) {
            return self::fail('A valid permit is required.');
        }
        $reason = self::nullableString($reason);

        try {
            $pdo->beginTransaction();

            $permit = self::lockPermitById($pdo, $permitId);
            if ($permit === null) {
                $pdo->rollBack();
                return self::fail('Permit not found.');
            }

            if ((string) $permit['status'] === 'revoked') {
                $pdo->rollBack();
                return [
                    'ok' => true,
                    'message' => 'Permit is already revoked.',
                    'permit' => self::getPermitByIdInternal($pdo, $permitId),
                    'already_revoked' => true,
                    'revoked_token_count' => 0,
                ];
            }

            $oldValues = [
                'status' => $permit['status'],
                'remarks' => $permit['remarks'],
            ];

            $newRemarks = $reason !== null ? $reason : $permit['remarks'];
            $stmt = $pdo->prepare("UPDATE permits SET status = 'revoked', remarks = :remarks WHERE id = :id");
            $stmt->execute([
                'remarks' => $newRemarks,
                'id' => $permitId,
            ]);

            $tokenStmt = $pdo->prepare("UPDATE qr_tokens SET status = 'revoked' WHERE permit_id = :permit_id AND status = 'active'");
            $tokenStmt->execute(['permit_id' => $permitId]);
            $revokedTokenCount = $tokenStmt->rowCount();

            writeAuditLog($pdo, $actorUserId, 'permit_revoked', 'permit', $permitId, $oldValues, [
                'status' => 'revoked',
                'reason' => $reason,
                'revoked_token_count' => $revokedTokenCount,
            ]);

            $pdo->commit();
            return [
                'ok' => true,
                'message' => 'Permit revoked successfully.',
                'permit' => self::getPermitByIdInternal($pdo, $permitId),
                'already_revoked' => false,
                'revoked_token_count' => $revokedTokenCount,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('PermitService error: ' . $e->getMessage());
            return self::fail('Unable to revoke permit.');
        }
    }

    /**
     * @return array<string,mixed>
     */
    public static function getPermitByAssessmentId(PDO $pdo, int $assessmentId): array
    {
        if ($assessmentId <= 0) {
            return self::fail('A valid assessment is required.');
        }
        try {
            $stmt = $pdo->prepare(self::permitSelectSql() . ' WHERE p.assessment_id = :assessment_id LIMIT 1');
            $stmt->execute(['assessment_id' => $assessmentId]);
            $row = $stmt->fetch();
            if ($row === false) {
                return self::fail('Permit not found.');
            }
            return ['ok' => true, 'permit' => $row];
        } catch (Throwable $e) {
            error_log('PermitService error: ' . $e->getMessage());
            return self::fail('Unable to retrieve permit.');
        }
    }

    /**
     * @return array<string,mixed>
     */
    public static function getPermitById(PDO $pdo, int $permitId): array
    {
        if ($permitId <= 0) {
            return self::fail('A valid permit is required.');
        }
        try {
            $permit = self::getPermitByIdInternal($pdo, $permitId);
            if ($permit === null) {
                return self::fail('Permit not found.');
            }
            return ['ok' => true, 'permit' => $permit];
        } catch (Throwable $e) {
            error_log('PermitService error: ' . $e->getMessage());
            return self::fail('Unable to retrieve permit.');
        }
    }

    /** @return array<string,mixed>|null */
    private static function getPermitByIdInternal(PDO $pdo, int $permitId): ?array
    {
        $stmt = $pdo->prepare(self::permitSelectSql() . ' WHERE p.id = :id LIMIT 1');
        $stmt->execute(['id' => $permitId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    private static function permitSelectSql(): string
    {
        return 'SELECT p.id, p.assessment_id, p.permit_number, p.status, p.issued_by_user_id, p.issued_at, p.valid_until, p.remarks, p.created_at, p.updated_at,
                       a.student_id, a.examination_period_id, a.amount_due, a.status AS assessment_status
                FROM permits p
                INNER JOIN assessments a ON a.id = p.assessment_id';
    }

    /**
     * Load eligibility data. When $forUpdate is true, locks assessment row.
     *
     * @return array<string,mixed>
     */
    private static function loadEligibilityData(PDO $pdo, int $assessmentId, bool $forUpdate): array
    {
        $assessment = self::getAssessment($pdo, $assessmentId, $forUpdate);
        if ($assessment === null) {
            return ['error' => 'Assessment not found.'];
        }

        $student = self::getStudent($pdo, (int) $assessment['student_id'], $forUpdate);
        if ($student === null) {
            return ['error' => 'Student profile not found.'];
        }

        $period = self::getExaminationPeriod($pdo, (int) $assessment['examination_period_id']);
        if ($period === null) {
            return ['error' => 'Examination period not found.'];
        }

        $amountDue = self::normalizeMoney($assessment['amount_due'] ?? '0.00', true);
        if ($amountDue === null) {
            return ['error' => 'Assessment amount is invalid.'];
        }
        $paidAmount = self::confirmedTotalForAssessment($pdo, $assessmentId, $forUpdate);
        $balanceDue = bccomp($amountDue, $paidAmount, 2) > 0 ? bcsub($amountDue, $paidAmount, 2) : '0.00';

        $requiredPercent = self::requiredPercent($pdo);
        $requiredAmount = self::computeRequiredAmount($amountDue, $requiredPercent);

        $permit = self::getPermitByAssessmentIdInternal($pdo, $assessmentId, $forUpdate);

        $reasons = [];
        if ((string) ($student['user_status'] ?? '') !== 'active') {
            $reasons[] = 'Student account is not active.';
        }
        if ((string) $assessment['status'] === 'cancelled') {
            $reasons[] = 'Assessment is cancelled.';
        }
        $periodStatus = (string) ($period['status'] ?? '');
        if ($periodStatus !== 'open') {
            $reasons[] = 'Examination period is not open for permit issuance.';
        }

        $validity = self::resolveValidityWindow($period);
        if (!$validity['ok']) {
            $reasons[] = (string) $validity['message'];
        }

        $isPaidEnough = bccomp($paidAmount, $requiredAmount, 2) >= 0;
        if (!$isPaidEnough) {
            $reasons[] = 'Confirmed payments do not meet the required permit payment threshold.';
        }

        $eligible = empty($reasons);
        $message = $eligible ? 'Assessment is eligible for permit issuance.' : (string) $reasons[0];

        return [
            'result' => [
                'ok' => true,
                'eligible' => $eligible,
                'message' => $message,
                'reasons' => $reasons,
                'assessment_id' => $assessmentId,
                'student_id' => (int) $assessment['student_id'],
                'examination_period_id' => (int) $assessment['examination_period_id'],
                'amount_due' => $amountDue,
                'paid_amount' => $paidAmount,
                'balance_due' => $balanceDue,
                'required_percent' => $requiredPercent,
                'required_amount' => $requiredAmount,
                'permit' => $permit,
            ],
            'period' => $period,
            'assessment' => $assessment,
            'student' => $student,
        ];
    }

    /** @return array<string,mixed>|null */
    private static function getAssessment(PDO $pdo, int $assessmentId, bool $forUpdate): ?array
    {
        $sql = 'SELECT id, student_id, examination_period_id, fee_schedule_id, amount_due, status, remarks FROM assessments WHERE id = :id LIMIT 1';
        if ($forUpdate) { $sql .= ' FOR UPDATE'; }
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['id' => $assessmentId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private static function lockAssessment(PDO $pdo, int $assessmentId): ?array
    {
        return self::getAssessment($pdo, $assessmentId, true);
    }

    /** @return array<string,mixed>|null */
    private static function getStudent(PDO $pdo, int $studentProfileId, bool $forUpdate): ?array
    {
        $sql = 'SELECT sp.id, sp.user_id, sp.student_number, u.full_name, u.status AS user_status, u.role
                FROM student_profiles sp
                INNER JOIN users u ON u.id = sp.user_id
                WHERE sp.id = :id LIMIT 1';
        if ($forUpdate) { $sql .= ' FOR UPDATE'; }
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['id' => $studentProfileId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private static function getExaminationPeriod(PDO $pdo, int $periodId): ?array
    {
        $stmt = $pdo->prepare('SELECT id, name, school_year, semester, exam_start_date, exam_end_date, permit_validity_start_date, permit_validity_end_date, status FROM examination_periods WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $periodId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private static function getPermitByAssessmentIdInternal(PDO $pdo, int $assessmentId, bool $forUpdate): ?array
    {
        $sql = 'SELECT id, assessment_id, permit_number, status, issued_by_user_id, issued_at, valid_until, remarks, created_at, updated_at FROM permits WHERE assessment_id = :assessment_id LIMIT 1';
        if ($forUpdate) { $sql .= ' FOR UPDATE'; }
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['assessment_id' => $assessmentId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string,mixed>|null */
    private static function lockPermitByAssessmentId(PDO $pdo, int $assessmentId): ?array
    {
        return self::getPermitByAssessmentIdInternal($pdo, $assessmentId, true);
    }

    /** @return array<string,mixed>|null */
    private static function lockPermitById(PDO $pdo, int $permitId): ?array
    {
        $stmt = $pdo->prepare('SELECT id, assessment_id, permit_number, status, issued_by_user_id, issued_at, valid_until, remarks FROM permits WHERE id = :id LIMIT 1 FOR UPDATE');
        $stmt->execute(['id' => $permitId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }
    private static function confirmedTotalForAssessment(PDO $pdo, int $assessmentId, bool $forUpdate): string
    {
        $sql = "SELECT amount FROM payments WHERE assessment_id = :assessment_id AND status = 'confirmed'";
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['assessment_id' => $assessmentId]);
        $total = '0.00';
        foreach ($stmt->fetchAll() as $row) {
            $amount = self::normalizeMoney($row['amount'] ?? '0.00', true);
            $total = bcadd($total, $amount ?? '0.00', 2);
        }
        return $total;
    }

    private static function requiredPercent(PDO $pdo): string
    {
        $fullRequired = self::getSetting($pdo, 'permit_requires_full_payment', '1');
        $isFullRequired = self::settingIsEnabled($fullRequired, true);
        if ($isFullRequired) {
            return '100';
        }

        $percentRaw = self::getSetting($pdo, 'permit_minimum_payment_percent', null);
        if ($percentRaw === null) {
            return '100';
        }
        $percentRaw = trim($percentRaw);
        if (!preg_match('/^(100|[1-9][0-9]?)$/', $percentRaw)) {
            return '100';
        }
        return $percentRaw;
    }

    private static function computeRequiredAmount(string $amountDue, string $requiredPercent): string
    {
        if ($requiredPercent === '100') {
            return $amountDue;
        }
        // required = amountDue * percent / 100, rounded up to centavo precision? No - use exact 2dp calculation.
        // Use bcmul/bcdiv with scale 4 then quantize to 2dp ceiling not needed; keep standard decimal.
        $product = bcmul($amountDue, $requiredPercent, 4);
        $required = bcdiv($product, '100', 2);
        // If there is any remainder beyond 2 decimals, round up to nearest cent to avoid under-requiring.
        $remainder = bcsub($product, bcmul($required, '100', 2), 4);
        if (bccomp($remainder, '0', 4) > 0) {
            $required = bcadd($required, '0.01', 2);
        }
        if (bccomp($required, $amountDue, 2) > 0) {
            $required = $amountDue;
        }
        if (bccomp($required, '0.00', 2) < 0) {
            $required = '0.00';
        }
        return self::formatMoneyString($required);
    }

    /**
     * @param array<string,mixed> $period
     * @return array{ok:bool,message:string,start_date:?string,end_date:?string}
     */
    private static function resolveValidityWindow(array $period): array
    {
        $permitStart = isset($period['permit_validity_start_date']) ? trim((string) $period['permit_validity_start_date']) : '';
        $permitEnd = isset($period['permit_validity_end_date']) ? trim((string) $period['permit_validity_end_date']) : '';
        $examStart = trim((string) ($period['exam_start_date'] ?? ''));
        $examEnd = trim((string) ($period['exam_end_date'] ?? ''));

        $start = $permitStart !== '' ? $permitStart : $examStart;
        $end = $permitEnd !== '' ? $permitEnd : $examEnd;

        if ($start === '' || $end === '' || !self::isValidDate($start) || !self::isValidDate($end)) {
            return ['ok' => false, 'message' => 'Examination period validity dates are invalid.', 'start_date' => null, 'end_date' => null];
        }
        if ($end < $start) {
            return ['ok' => false, 'message' => 'Examination period validity dates are invalid.', 'start_date' => null, 'end_date' => null];
        }

        // If permit dates are partially configured, treat as invalid.
        if (($permitStart === '') !== ($permitEnd === '')) {
            return ['ok' => false, 'message' => 'Examination period validity dates are invalid.', 'start_date' => null, 'end_date' => null];
        }

        return ['ok' => true, 'message' => 'OK', 'start_date' => $start, 'end_date' => $end];
    }

    /**
     * @param array<string,mixed> $period
     */
    private static function computeValidUntil(array $period): ?string
    {
        $window = self::resolveValidityWindow($period);
        if (!$window['ok'] || $window['end_date'] === null) {
            return null;
        }
        return $window['end_date'] . ' 23:59:59';
    }

    private static function isManualOverrideEnabled(PDO $pdo): bool
    {
        $value = self::getSetting($pdo, 'permit_allow_manual_override', '0');
        return self::settingIsEnabled($value, false);
    }

    private static function getSetting(PDO $pdo, string $key, ?string $default): ?string
    {
        $stmt = $pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = :key LIMIT 1');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch();
        if ($row === false) {
            return $default;
        }
        return isset($row['setting_value']) ? (string) $row['setting_value'] : $default;
    }

    private static function settingIsEnabled(?string $value, bool $default): bool
    {
        if ($value === null) {
            return $default;
        }
        $v = strtolower(trim($value));
        if ($v === '1' || $v === 'true' || $v === 'yes' || $v === 'on') {
            return true;
        }
        if ($v === '0' || $v === 'false' || $v === 'no' || $v === 'off') {
            return false;
        }
        return $default;
    }

    private static function isValidDate(string $value): bool
    {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $value);
        return $dt !== false && $dt->format('Y-m-d') === $value;
    }

    /**
     * @param array<int,string> $reasons
     * @return array<int,string>
     */
    private static function hardBlockers(array $reasons): array
    {
        $hard = [];
        foreach ($reasons as $reason) {
            if ($reason === 'Student account is not active.'
                || $reason === 'Assessment is cancelled.'
                || $reason === 'Examination period is not open for permit issuance.'
                || $reason === 'Examination period validity dates are invalid.') {
                $hard[] = $reason;
            }
        }
        return $hard;
    }

    private static function generateUniquePermitNumber(PDO $pdo): string
    {
        for ($i = 0; $i < 8; $i++) {
            $candidate = 'PRMT-' . gmdate('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
            $stmt = $pdo->prepare('SELECT id FROM permits WHERE permit_number = :permit_number LIMIT 1');
            $stmt->execute(['permit_number' => $candidate]);
            if ($stmt->fetch() === false) {
                return $candidate;
            }
        }
        throw new RuntimeException('Unable to generate a unique permit number.');
    }

    private static function ensureBcmath(): void
    {
        if (!function_exists('bcadd') || !function_exists('bcsub') || !function_exists('bccomp') || !function_exists('bcmul') || !function_exists('bcdiv')) {
            throw new RuntimeException('BCMath extension is required for monetary calculations.');
        }
    }

    private static function normalizeMoney(mixed $value, bool $allowZero): ?string
    {
        if ($value === null || is_bool($value) || is_float($value)) {
            return null;
        }
        if (is_int($value)) {
            $str = (string) $value;
        } elseif (is_string($value)) {
            $str = trim($value);
        } else {
            return null;
        }
        if ($str === '' || !preg_match('/^\d+(\.\d{1,2})?$/', $str)) {
            return null;
        }
        $parts = explode('.', $str, 2);
        $whole = ltrim($parts[0], '0');
        if ($whole === '') { $whole = '0'; }
        $frac = str_pad($parts[1] ?? '0', 2, '0');
        $normalized = $whole . '.' . $frac;
        if (strlen($whole) > 10) {
            return null;
        }
        if (!$allowZero && bccomp($normalized, '0.00', 2) <= 0) {
            return null;
        }
        return $normalized;
    }

    private static function formatMoneyString(string $value): string
    {
        if (preg_match('/^\d+\.\d{2}$/', $value)) {
            return $value;
        }
        $n = self::normalizeMoney($value, true);
        return $n ?? '0.00';
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        return $text === '' ? null : $text;
    }

    /**
     * @return array<string,mixed>
     */
    private static function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
