<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/audit.php';

class CreditService
{
    /**
     * Record overpayment credit from a confirmed payment.
     * Validates actual assessment overpayment (not just payment amount).
     *
     * @return array<string,mixed>
     */
    public static function recordOverpaymentCredit(PDO $pdo, int $sourcePaymentId, mixed $amount, ?int $actorUserId = null, ?string $note = null): array
    {
        $amountNorm = self::normalizeMoney($amount, false);
        if ($sourcePaymentId <= 0) {
            return self::fail('A valid source payment is required.');
        }
        if ($amountNorm === null) {
            return self::fail('Credit amount must be a valid positive amount with up to 2 decimal places.');
        }

        $ownsTx = !self::inTx($pdo);
        try {
            if ($ownsTx) { $pdo->beginTransaction(); }
            $result = self::recordOverpaymentCreditInternal($pdo, $sourcePaymentId, $amountNorm, $actorUserId, $note, true);
            if ($ownsTx) {
                if (!empty($result['ok'])) { $pdo->commit(); } else { $pdo->rollBack(); }
            }
            return $result;
        } catch (Throwable $e) {
            if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
            return self::fail('Unable to record overpayment credit.', $e);
        }
    }

    /**
     * Calculate and record actual overpayment credit for a confirmed payment.
     * Safe to call inside an existing transaction (does not commit/rollback caller tx).
     *
     * @return array<string,mixed>
     */
    public static function recordOverpaymentCreditForConfirmedPayment(PDO $pdo, int $sourcePaymentId, ?int $actorUserId = null, ?string $note = null): array
    {
        $ownsTx = !self::inTx($pdo);
        try {
            if ($ownsTx) { $pdo->beginTransaction(); }
            $result = self::recordOverpaymentCreditInternal($pdo, $sourcePaymentId, null, $actorUserId, $note, false);
            if ($ownsTx) {
                if (!empty($result['ok'])) { $pdo->commit(); } else { $pdo->rollBack(); }
            }
            return $result;
        } catch (Throwable $e) {
            if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
            return self::fail('Unable to record overpayment credit.', $e);
        }
    }

    /**
     * Internal overpayment credit recording. Assumes transaction is active.
     * When $amountOverride is provided, it is validated against allowable overpayment.
     * When null, the full remaining overage is credited (idempotent/no-op if none).
     *
     * @return array<string,mixed>
     */
    private static function recordOverpaymentCreditInternal(PDO $pdo, int $sourcePaymentId, ?string $amountOverride, ?int $actorUserId, ?string $note, bool $failWhenNone): array
    {
        self::ensureBcmath();
        if ($sourcePaymentId <= 0) {
            return self::fail('A valid source payment is required.');
        }

        $payment = self::lockPayment($pdo, $sourcePaymentId);
        if ($payment === null) {
            return self::fail('Source payment not found.');
        }
        if ((string) $payment['status'] !== 'confirmed') {
            return self::fail('Only a confirmed payment can create overpayment credit.');
        }

        $assessment = self::lockAssessment($pdo, (int) $payment['assessment_id']);
        if ($assessment === null) {
            return self::fail('Source assessment not found.');
        }

        $studentProfileId = (int) $assessment['student_id'];
        $sourceAssessmentId = (int) $assessment['id'];

        // Duplicate guard (lock existing row if any).
        $existingStmt = $pdo->prepare("SELECT id, amount FROM student_credit_ledger WHERE source_payment_id = :pid AND entry_type = 'overpayment_credit' LIMIT 1 FOR UPDATE");
        $existingStmt->execute(['pid' => $sourcePaymentId]);
        $existing = $existingStmt->fetch();
        if ($existing !== false) {
            return [
                'ok' => true,
                'message' => 'Overpayment credit already exists for this source payment.',
                'ledger_id' => (int) $existing['id'],
                'student_profile_id' => $studentProfileId,
                'amount' => self::formatMoneyString(self::normalizeMoney($existing['amount'], true) ?? '0.00'),
                'already_exists' => true,
            ];
        }

        $amountDue = self::normalizeMoney($assessment['amount_due'], true) ?? '0.00';
        $confirmedTotal = self::confirmedTotalForAssessment($pdo, $sourceAssessmentId);
        $overageTotal = bccomp($confirmedTotal, $amountDue, 2) > 0 ? bcsub($confirmedTotal, $amountDue, 2) : '0.00';
        $alreadyCredited = self::overpaymentCreditTotalForAssessment($pdo, $sourceAssessmentId);
        $remainingOverage = bccomp($overageTotal, $alreadyCredited, 2) > 0 ? bcsub($overageTotal, $alreadyCredited, 2) : '0.00';
        $paymentAmount = self::normalizeMoney($payment['amount'], true) ?? '0.00';
        $maxCreditable = bccomp($remainingOverage, $paymentAmount, 2) <= 0 ? $remainingOverage : $paymentAmount;

        if (bccomp($maxCreditable, '0.00', 2) <= 0) {
            if ($failWhenNone) {
                return self::fail('No actual overpayment is available to credit for this payment.');
            }
            return [
                'ok' => true,
                'message' => 'No overpayment credit needed.',
                'student_profile_id' => $studentProfileId,
                'amount' => '0.00',
                'created' => false,
            ];
        }

        $creditAmount = $amountOverride !== null ? $amountOverride : $maxCreditable;
        if (bccomp($creditAmount, $maxCreditable, 2) > 0) {
            return self::fail('Credit amount exceeds the actual remaining overpayment for this assessment.');
        }
        if (bccomp($creditAmount, '0.00', 2) <= 0) {
            return self::fail('Credit amount must be greater than zero.');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO student_credit_ledger
                (student_profile_id, source_payment_id, source_assessment_id, target_assessment_id, resulting_payment_id, refund_request_id, refund_reference, refund_idempotency_key, entry_type, direction, amount, reference_note, created_by_user_id)
             VALUES
                (:student_profile_id, :source_payment_id, :source_assessment_id, NULL, NULL, NULL, NULL, NULL, :entry_type, :direction, :amount, :reference_note, :created_by_user_id)'
        );
        $stmt->execute([
            'student_profile_id' => $studentProfileId,
            'source_payment_id' => $sourcePaymentId,
            'source_assessment_id' => $sourceAssessmentId,
            'entry_type' => 'overpayment_credit',
            'direction' => 'credit',
            'amount' => self::formatMoneyString($creditAmount),
            'reference_note' => self::nullableString($note) ?? 'Overpayment credit recorded.',
            'created_by_user_id' => ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null,
        ]);
        $ledgerId = (int) $pdo->lastInsertId();

        writeAuditLog($pdo, $actorUserId, 'overpayment_credit_recorded', 'student_credit_ledger', $ledgerId, null, [
            'student_profile_id' => $studentProfileId,
            'source_payment_id' => $sourcePaymentId,
            'source_assessment_id' => $sourceAssessmentId,
            'amount' => self::formatMoneyString($creditAmount),
            'entry_type' => 'overpayment_credit',
        ]);

        return [
            'ok' => true,
            'message' => 'Overpayment credit recorded.',
            'ledger_id' => $ledgerId,
            'student_profile_id' => $studentProfileId,
            'amount' => self::formatMoneyString($creditAmount),
            'created' => true,
        ];
    }

    /**
     * Get available credit balance for a student.
     *
     * @return array<string,mixed>
     */
    public static function getAvailableCreditBalance(PDO $pdo, int $studentProfileId): array
    {
        if ($studentProfileId <= 0) {
            return self::fail('A valid student is required.');
        }
        try {
            self::ensureBcmath();
            $stmt = $pdo->prepare(
                "SELECT
                    COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount ELSE 0 END), 0) AS credits,
                    COALESCE(SUM(CASE WHEN direction = 'debit' THEN amount ELSE 0 END), 0) AS debits
                 FROM student_credit_ledger
                 WHERE student_profile_id = :student_profile_id"
            );
            $stmt->execute(['student_profile_id' => $studentProfileId]);
            $row = $stmt->fetch() ?: ['credits' => '0.00', 'debits' => '0.00'];
            $credits = self::normalizeMoney($row['credits'], true) ?? '0.00';
            $debits = self::normalizeMoney($row['debits'], true) ?? '0.00';
            $available = bccomp($credits, $debits, 2) > 0 ? bcsub($credits, $debits, 2) : '0.00';
            return [
                'ok' => true,
                'student_profile_id' => $studentProfileId,
                'credits' => self::formatMoneyString($credits),
                'debits' => self::formatMoneyString($debits),
                'available_credit' => self::formatMoneyString($available),
            ];
        } catch (Throwable $e) {
            return self::fail('Unable to retrieve credit balance.', $e);
        }
    }

    /**
     * Apply available credit to an assessment (same student only).
     *
     * @return array<string,mixed>
     */
    public static function applyCreditToAssessment(PDO $pdo, int $studentProfileId, int $targetAssessmentId, mixed $amount, ?int $actorUserId = null, ?string $note = null): array
    {
        $amountNorm = self::normalizeMoney($amount, false);
        if ($studentProfileId <= 0) {
            return self::fail('A valid student is required.');
        }
        if ($targetAssessmentId <= 0) {
            return self::fail('A valid assessment is required.');
        }
        if ($amountNorm === null) {
            return self::fail('Credit amount must be a valid positive amount with up to 2 decimal places.');
        }

        $ownsTx = !self::inTx($pdo);
        try {
            if ($ownsTx) { $pdo->beginTransaction(); }
            self::ensureBcmath();

            $student = self::lockStudentProfile($pdo, $studentProfileId);
            if ($student === null) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Student not found.');
            }

            $assessment = self::lockAssessment($pdo, $targetAssessmentId);
            if ($assessment === null) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Target assessment not found.');
            }
            if ((int) $assessment['student_id'] !== $studentProfileId) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Credit cannot be applied to another student\'s assessment.');
            }
            if ((string) $assessment['status'] === 'cancelled') {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Cannot apply credit to a cancelled assessment.');
            }

            $amountDue = self::normalizeMoney($assessment['amount_due'], true) ?? '0.00';
            $confirmedTotal = self::confirmedTotalForAssessment($pdo, $targetAssessmentId);
            $balanceDue = bccomp($amountDue, $confirmedTotal, 2) > 0 ? bcsub($amountDue, $confirmedTotal, 2) : '0.00';
            if (bccomp($balanceDue, '0.00', 2) <= 0) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Assessment has no remaining balance.');
            }
            if (bccomp($amountNorm, $balanceDue, 2) > 0) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Credit amount exceeds the assessment balance.');
            }

            $available = self::lockAndGetAvailableCredit($pdo, $studentProfileId);
            if (bccomp($amountNorm, $available, 2) > 0) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Credit amount exceeds available credit.');
            }

            $source = self::selectCreditSource($pdo, $studentProfileId, $amountNorm);
            if ($source === null) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('No available credit source could be allocated.');
            }

            $payStmt = $pdo->prepare(
                "INSERT INTO payments
                    (assessment_id, received_by_user_id, payment_source, amount, currency_code, payment_method, provider, provider_reference, status, paid_at, remarks)
                 VALUES
                    (:assessment_id, :received_by_user_id, 'credit', :amount, :currency_code, 'credit', NULL, NULL, 'confirmed', :paid_at, :remarks)"
            );
            $payStmt->execute([
                'assessment_id' => $targetAssessmentId,
                'received_by_user_id' => ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null,
                'amount' => self::formatMoneyString($amountNorm),
                'currency_code' => 'PHP',
                'paid_at' => gmdate('Y-m-d H:i:s'),
                'remarks' => self::nullableString($note) ?? 'Credit applied from overpayment.',
            ]);
            $resultingPaymentId = (int) $pdo->lastInsertId();

            $thisEvent = $pdo->prepare('INSERT INTO payment_events (payment_id, event_type, performed_by_user_id, notes) VALUES (:pid, :type, :uid, :notes)');
            $thisEvent->execute(['pid' => $resultingPaymentId, 'type' => 'created', 'uid' => $actorUserId, 'notes' => 'Credit payment created.']);
            $thisEvent->execute(['pid' => $resultingPaymentId, 'type' => 'confirmed', 'uid' => $actorUserId, 'notes' => 'Credit payment confirmed.']);

            $ledgerStmt = $pdo->prepare(
                'INSERT INTO student_credit_ledger
                    (student_profile_id, source_payment_id, source_assessment_id, target_assessment_id, resulting_payment_id, refund_request_id, refund_reference, refund_idempotency_key, entry_type, direction, amount, reference_note, created_by_user_id)
                 VALUES
                    (:student_profile_id, :source_payment_id, :source_assessment_id, :target_assessment_id, :resulting_payment_id, NULL, NULL, NULL, :entry_type, :direction, :amount, :reference_note, :created_by_user_id)'
            );
            $ledgerStmt->execute([
                'student_profile_id' => $studentProfileId,
                'source_payment_id' => (int) $source['source_payment_id'],
                'source_assessment_id' => (int) $source['source_assessment_id'],
                'target_assessment_id' => $targetAssessmentId,
                'resulting_payment_id' => $resultingPaymentId,
                'entry_type' => 'credit_applied',
                'direction' => 'debit',
                'amount' => self::formatMoneyString($amountNorm),
                'reference_note' => self::nullableString($note) ?? 'Credit applied to assessment.',
                'created_by_user_id' => ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null,
            ]);
            $ledgerId = (int) $pdo->lastInsertId();

            $assessmentUpdate = self::recalculateAssessmentStatus($pdo, $targetAssessmentId);

            writeAuditLog($pdo, $actorUserId, 'credit_applied', 'student_credit_ledger', $ledgerId, null, [
                'student_profile_id' => $studentProfileId,
                'source_payment_id' => (int) $source['source_payment_id'],
                'target_assessment_id' => $targetAssessmentId,
                'resulting_payment_id' => $resultingPaymentId,
                'amount' => self::formatMoneyString($amountNorm),
            ]);
            writeAuditLog($pdo, $actorUserId, 'assessment_payment_status_updated', 'assessment', $targetAssessmentId, ['status' => $assessment['status']], [
                'status' => $assessmentUpdate['status'],
                'paid_amount' => $assessmentUpdate['paid_amount'],
                'balance_due' => $assessmentUpdate['balance_due'],
            ]);

            if ($ownsTx) { $pdo->commit(); }
            $bal = self::getAvailableCreditBalance($pdo, $studentProfileId);
            return [
                'ok' => true,
                'message' => 'Credit applied to assessment.',
                'ledger_id' => $ledgerId,
                'resulting_payment_id' => $resultingPaymentId,
                'assessment' => $assessmentUpdate,
                'available_credit' => $bal['available_credit'] ?? null,
            ];
        } catch (Throwable $e) {
            if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
            return self::fail('Unable to apply credit.', $e);
        }
    }

    /**
     * Create a refund request against available credit. Pending request does NOT deduct credit.
     *
     * @return array<string,mixed>
     */
    public static function createRefundRequest(PDO $pdo, array $data): array
    {
        $studentProfileId = (int) ($data['student_profile_id'] ?? 0);
        $sourcePaymentId = (int) ($data['source_payment_id'] ?? 0);
        $amountNorm = self::normalizeMoney($data['amount'] ?? null, false);
        $idempotencyKey = trim((string) ($data['idempotency_key'] ?? ''));
        $reason = self::nullableString($data['reason'] ?? null);
        $actorUserId = isset($data['actor_user_id']) ? (int) $data['actor_user_id'] : null;
        $currencyCode = strtoupper(trim((string) ($data['currency_code'] ?? 'PHP')));

        if ($studentProfileId <= 0 || $sourcePaymentId <= 0) {
            return self::fail('A valid student and source payment are required.');
        }
        if ($amountNorm === null) {
            return self::fail('Refund amount must be a valid positive amount with up to 2 decimal places.');
        }
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 100) {
            return self::fail('A valid idempotency key is required.');
        }
        if ($currencyCode === '' || strlen($currencyCode) !== 3) {
            return self::fail('A valid currency code is required.');
        }

        $ownsTx = !self::inTx($pdo);
        try {
            if ($ownsTx) { $pdo->beginTransaction(); }
            self::ensureBcmath();

            $student = self::lockStudentProfile($pdo, $studentProfileId);
            if ($student === null) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Student not found.');
            }
            $payment = self::lockPayment($pdo, $sourcePaymentId);
            if ($payment === null) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Source payment not found.');
            }
            if ((string) $payment['status'] !== 'confirmed') {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Refund requests can only be created for confirmed source payments.');
            }
            $assessment = self::lockAssessment($pdo, (int) $payment['assessment_id']);
            if ($assessment === null) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Source assessment not found.');
            }
            if ((int) $assessment['student_id'] !== $studentProfileId) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Source payment does not belong to this student.');
            }

            $creditRow = $pdo->prepare("SELECT id, amount FROM student_credit_ledger WHERE source_payment_id = :pid AND entry_type = 'overpayment_credit' LIMIT 1 FOR UPDATE");
            $creditRow->execute(['pid' => $sourcePaymentId]);
            $credit = $creditRow->fetch();
            if ($credit === false) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('No overpayment credit exists for this source payment.');
            }

            $remaining = self::remainingCreditForSource($pdo, $sourcePaymentId);
            if (bccomp($amountNorm, $remaining, 2) > 0) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Refund amount exceeds available credit for this source.');
            }

            $existing = $pdo->prepare('SELECT id, student_profile_id, source_payment_id, source_assessment_id, amount, currency_code, status, idempotency_key, provider_refund_reference, reason, requested_by_user_id, processed_by_user_id, requested_at, processed_at FROM credit_refund_requests WHERE student_profile_id = :sid AND idempotency_key = :k LIMIT 1 FOR UPDATE');
            $existing->execute(['sid' => $studentProfileId, 'k' => $idempotencyKey]);
            $row = $existing->fetch();
            if ($row !== false) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return ['ok' => true, 'message' => 'Refund request already exists (idempotent).', 'refund_request' => $row, 'already_exists' => true];
            }

            $stmt = $pdo->prepare(
                'INSERT INTO credit_refund_requests
                    (student_profile_id, source_payment_id, source_assessment_id, amount, currency_code, status, idempotency_key, provider_refund_reference, reason, requested_by_user_id, processed_by_user_id, requested_at, processed_at)
                 VALUES
                    (:student_profile_id, :source_payment_id, :source_assessment_id, :amount, :currency_code, :status, :idempotency_key, NULL, :reason, :requested_by_user_id, NULL, CURRENT_TIMESTAMP, NULL)'
            );
            $stmt->execute([
                'student_profile_id' => $studentProfileId,
                'source_payment_id' => $sourcePaymentId,
                'source_assessment_id' => (int) $assessment['id'],
                'amount' => self::formatMoneyString($amountNorm),
                'currency_code' => $currencyCode,
                'status' => 'pending',
                'idempotency_key' => $idempotencyKey,
                'reason' => $reason,
                'requested_by_user_id' => ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null,
            ]);
            $id = (int) $pdo->lastInsertId();
            $request = self::getRefundRequestById($pdo, $id, true);

            writeAuditLog($pdo, $actorUserId, 'refund_request_created', 'credit_refund_request', $id, null, [
                'student_profile_id' => $studentProfileId,
                'source_payment_id' => $sourcePaymentId,
                'amount' => self::formatMoneyString($amountNorm),
                'status' => 'pending',
                'idempotency_key' => $idempotencyKey,
            ]);

            if ($ownsTx) { $pdo->commit(); }
            return ['ok' => true, 'message' => 'Refund request created.', 'refund_request' => $request, 'already_exists' => false];
        } catch (Throwable $e) {
            if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
            return self::fail('Unable to create refund request.', $e);
        }
    }

    /**
     * Mark a refund as issued after successful payout (authorized caller). Deducts credit via ledger.
     *
     * @return array<string,mixed>
     */
    public static function markRefundIssued(PDO $pdo, int $refundRequestId, string $refundReference, ?int $actorUserId = null, ?string $idempotencyKey = null): array
    {
        $refundReference = trim($refundReference);
        if ($refundRequestId <= 0) {
            return self::fail('A valid refund request is required.');
        }
        if ($refundReference === '') {
            return self::fail('A refund reference is required.');
        }

        $ownsTx = !self::inTx($pdo);
        try {
            if ($ownsTx) { $pdo->beginTransaction(); }
            self::ensureBcmath();

            $request = self::getRefundRequestById($pdo, $refundRequestId, true);
            if ($request === null) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Refund request not found.');
            }

            $status = (string) $request['status'];
            if ($status === 'issued') {
                $existingLedger = $pdo->prepare("SELECT id FROM student_credit_ledger WHERE refund_request_id = :rid AND entry_type='refund_issued' LIMIT 1");
                $existingLedger->execute(['rid' => $refundRequestId]);
                $ledgerRow = $existingLedger->fetch();
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return ['ok' => true, 'message' => 'Refund request already issued.', 'refund_request' => $request, 'ledger_id' => $ledgerRow ? (int)$ledgerRow['id'] : null, 'already_issued' => true];
            }
            if ($status !== 'pending') {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Only a pending refund request can be marked as issued.');
            }

            $studentProfileId = (int) $request['student_profile_id'];
            $sourcePaymentId = (int) $request['source_payment_id'];
            $sourceAssessmentId = (int) $request['source_assessment_id'];
            $amount = self::normalizeMoney($request['amount'], false);
            if ($amount === null) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Refund request amount is invalid.');
            }
            $refundIdem = $idempotencyKey !== null && trim($idempotencyKey) !== '' ? trim($idempotencyKey) : (string) $request['idempotency_key'];

            self::lockStudentProfile($pdo, $studentProfileId);
            $payment = self::lockPayment($pdo, $sourcePaymentId);
            if ($payment === null) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Source payment not found.');
            }

            $remaining = self::remainingCreditForSource($pdo, $sourcePaymentId);
            if (bccomp($amount, $remaining, 2) > 0) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Refund amount exceeds available credit for this source.');
            }

            $upd = $pdo->prepare("UPDATE credit_refund_requests SET status='issued', provider_refund_reference = :ref, processed_by_user_id = :uid, processed_at = :processed_at WHERE id = :id AND status='pending'");
            $upd->execute([
                'ref' => $refundReference,
                'uid' => ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null,
                'processed_at' => gmdate('Y-m-d H:i:s'),
                'id' => $refundRequestId,
            ]);
            if ($upd->rowCount() !== 1) {
                if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
                return self::fail('Refund request could not be marked as issued (it may have already been processed).');
            }

            $ledgerStmt = $pdo->prepare(
                'INSERT INTO student_credit_ledger
                    (student_profile_id, source_payment_id, source_assessment_id, target_assessment_id, resulting_payment_id, refund_request_id, refund_reference, refund_idempotency_key, entry_type, direction, amount, reference_note, created_by_user_id)
                 VALUES
                    (:student_profile_id, :source_payment_id, :source_assessment_id, NULL, NULL, :refund_request_id, :refund_reference, :refund_idempotency_key, :entry_type, :direction, :amount, :reference_note, :created_by_user_id)'
            );
            $ledgerStmt->execute([
                'student_profile_id' => $studentProfileId,
                'source_payment_id' => $sourcePaymentId,
                'source_assessment_id' => $sourceAssessmentId,
                'refund_request_id' => $refundRequestId,
                'refund_reference' => $refundReference,
                'refund_idempotency_key' => $refundIdem,
                'entry_type' => 'refund_issued',
                'direction' => 'debit',
                'amount' => self::formatMoneyString($amount),
                'reference_note' => 'Refund issued.',
                'created_by_user_id' => ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null,
            ]);
            $ledgerId = (int) $pdo->lastInsertId();

            writeAuditLog($pdo, $actorUserId, 'refund_issued', 'credit_refund_request', $refundRequestId, ['status' => 'pending'], [
                'status' => 'issued',
                'refund_reference' => $refundReference,
                'amount' => self::formatMoneyString($amount),
                'ledger_id' => $ledgerId,
            ]);

            $requestAfter = self::getRefundRequestById($pdo, $refundRequestId, true);
            if ($ownsTx) { $pdo->commit(); }
            return [
                'ok' => true,
                'message' => 'Refund marked as issued and credit deducted.',
                'refund_request' => $requestAfter,
                'ledger_id' => $ledgerId,
                'already_issued' => false,
            ];
        } catch (Throwable $e) {
            if ($ownsTx && self::inTx($pdo)) { $pdo->rollBack(); }
            return self::fail('Unable to mark refund as issued.', $e);
        }
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function getRefundRequestById(PDO $pdo, int $id, bool $forUpdate): ?array
    {
        $sql = 'SELECT id, student_profile_id, source_payment_id, source_assessment_id, amount, currency_code, status, idempotency_key, provider_refund_reference, reason, requested_by_user_id, processed_by_user_id, requested_at, processed_at FROM credit_refund_requests WHERE id = :id LIMIT 1';
        if ($forUpdate) { $sql .= ' FOR UPDATE'; }
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    private static function selectCreditSource(PDO $pdo, int $studentProfileId, string $amountNeeded): ?array
    {
        $stmt = $pdo->prepare("SELECT id, source_payment_id, source_assessment_id, amount FROM student_credit_ledger WHERE student_profile_id = :sid AND entry_type='overpayment_credit' ORDER BY id FOR UPDATE");
        $stmt->execute(['sid' => $studentProfileId]);
        $sources = $stmt->fetchAll();
        foreach ($sources as $src) {
            $remaining = self::remainingCreditForSource($pdo, (int) $src['source_payment_id']);
            if (bccomp($remaining, $amountNeeded, 2) >= 0) {
                return $src;
            }
        }
        return null;
    }

    private static function remainingCreditForSource(PDO $pdo, int $sourcePaymentId): string
    {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN direction='credit' THEN amount ELSE 0 END),0) AS credits, COALESCE(SUM(CASE WHEN direction='debit' THEN amount ELSE 0 END),0) AS debits FROM student_credit_ledger WHERE source_payment_id = :pid");
        $stmt->execute(['pid' => $sourcePaymentId]);
        $row = $stmt->fetch() ?: ['credits' => '0.00', 'debits' => '0.00'];
        $credits = self::normalizeMoney($row['credits'], true) ?? '0.00';
        $debits = self::normalizeMoney($row['debits'], true) ?? '0.00';
        $remaining = bcsub($credits, $debits, 2);
        return bccomp($remaining, '0.00', 2) > 0 ? $remaining : '0.00';
    }

    private static function overpaymentCreditTotalForAssessment(PDO $pdo, int $assessmentId): string
    {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount),0) AS total FROM student_credit_ledger WHERE source_assessment_id = :aid AND entry_type='overpayment_credit' FOR UPDATE");
        $stmt->execute(['aid' => $assessmentId]);
        $row = $stmt->fetch() ?: ['total' => '0.00'];
        return self::normalizeMoney($row['total'], true) ?? '0.00';
    }

    private static function lockAndGetAvailableCredit(PDO $pdo, int $studentProfileId): string
    {
        $lock = $pdo->prepare('SELECT id FROM student_credit_ledger WHERE student_profile_id = :sid FOR UPDATE');
        $lock->execute(['sid' => $studentProfileId]);
        $lock->fetchAll();
        $bal = self::getAvailableCreditBalance($pdo, $studentProfileId);
        return self::normalizeMoney($bal['available_credit'] ?? '0.00', true) ?? '0.00';
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function lockStudentProfile(PDO $pdo, int $studentProfileId): ?array
    {
        $stmt = $pdo->prepare('SELECT id, user_id FROM student_profiles WHERE id = :id LIMIT 1 FOR UPDATE');
        $stmt->execute(['id' => $studentProfileId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function lockPayment(PDO $pdo, int $paymentId): ?array
    {
        $stmt = $pdo->prepare('SELECT id, assessment_id, amount, currency_code, status, payment_source FROM payments WHERE id = :id LIMIT 1 FOR UPDATE');
        $stmt->execute(['id' => $paymentId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function lockAssessment(PDO $pdo, int $assessmentId): ?array
    {
        $stmt = $pdo->prepare('SELECT id, student_id, amount_due, status FROM assessments WHERE id = :id LIMIT 1 FOR UPDATE');
        $stmt->execute(['id' => $assessmentId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    private static function confirmedTotalForAssessment(PDO $pdo, int $assessmentId): string
    {
        $stmt = $pdo->prepare("SELECT amount FROM payments WHERE assessment_id = :assessment_id AND status = 'confirmed' FOR UPDATE");
        $stmt->execute(['assessment_id' => $assessmentId]);
        $total = '0.00';
        foreach ($stmt->fetchAll() as $row) {
            $total = bcadd($total, self::normalizeMoney($row['amount'], true) ?? '0.00', 2);
        }
        return $total;
    }

    /**
     * @return array<string,mixed>
     */
    private static function recalculateAssessmentStatus(PDO $pdo, int $assessmentId): array
    {
        $assessment = self::lockAssessment($pdo, $assessmentId);
        if ($assessment === null) {
            throw new RuntimeException('Assessment not found for recalculation.');
        }
        $amountDue = self::normalizeMoney($assessment['amount_due'], true) ?? '0.00';
        $paidAmount = self::confirmedTotalForAssessment($pdo, $assessmentId);
        $currentStatus = (string) $assessment['status'];

        if ($currentStatus === 'cancelled') {
            $newStatus = 'cancelled';
        } elseif (bccomp($paidAmount, '0.00', 2) <= 0) {
            $newStatus = 'unpaid';
        } elseif (bccomp($paidAmount, $amountDue, 2) < 0) {
            $newStatus = 'partial';
        } else {
            $newStatus = 'paid';
        }
        if ($newStatus !== $currentStatus) {
            $upd = $pdo->prepare('UPDATE assessments SET status = :status WHERE id = :id');
            $upd->execute(['status' => $newStatus, 'id' => $assessmentId]);
        }
        $balanceDue = bccomp($amountDue, $paidAmount, 2) > 0 ? bcsub($amountDue, $paidAmount, 2) : '0.00';
        return [
            'id' => $assessmentId,
            'status' => $newStatus,
            'amount_due' => self::formatMoneyString($amountDue),
            'paid_amount' => self::formatMoneyString($paidAmount),
            'balance_due' => self::formatMoneyString($balanceDue),
        ];
    }

    private static function ensureBcmath(): void
    {
        if (!function_exists('bcadd') || !function_exists('bcsub') || !function_exists('bccomp')) {
            throw new RuntimeException('BCMath extension is required for monetary calculations.');
        }
    }

    private static function inTx(PDO $pdo): bool
    {
        return $pdo->inTransaction();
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

        // DECIMAL(12,2) max is 9999999999.99
        if (strlen($whole) > 10) {
            return null;
        }
        if (bccomp($normalized, '0.00', 2) < 0) {
            return null;
        }
        if (!$allowZero && bccomp($normalized, '0.00', 2) <= 0) {
            return null;
        }
        return $normalized;
    }

    private static function formatMoneyString(string $value): string
    {
        // $value is already canonical/validated.
        return $value;
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null) { return null; }
        $text = trim((string) $value);
        return $text === '' ? null : $text;
    }

    /**
     * @return array<string,mixed>
     */
    private static function fail(string $message, ?Throwable $e = null): array
    {
        if ($e !== null) {
            error_log('CreditService error: ' . $e->getMessage());
        }
        return ['ok' => false, 'message' => $message];
    }
}
