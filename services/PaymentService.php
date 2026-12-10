<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/CreditService.php';

class PaymentService
{
    /**
     * Record a cashier-posted payment as confirmed.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function recordCashierPayment(PDO $pdo, array $data): array
    {
        $assessmentId = (int) ($data['assessment_id'] ?? 0);
        $actorUserId = isset($data['actor_user_id']) ? (int) $data['actor_user_id'] : null;
        $receivedByUserId = isset($data['received_by_user_id']) ? (int) $data['received_by_user_id'] : $actorUserId;
        $amount = self::normalizeMoney($data['amount'] ?? null, false);
        $currencyCode = strtoupper(trim((string) ($data['currency_code'] ?? 'PHP')));
        $paymentMethod = trim((string) ($data['payment_method'] ?? 'cash'));
        $providerReference = self::nullableString($data['provider_reference'] ?? null);
        $remarks = self::nullableString($data['remarks'] ?? null);

        if ($assessmentId <= 0) {
            return self::fail('A valid assessment is required.');
        }
        if ($amount === null) {
            return self::fail('Payment amount must be a valid positive amount with up to 2 decimal places.');
        }
        if ($currencyCode === '' || strlen($currencyCode) !== 3) {
            return self::fail('A valid currency code is required.');
        }
        if (!self::isAllowedCashierMethod($paymentMethod)) {
            return self::fail('Invalid cashier payment method.');
        }

        try {
            $pdo->beginTransaction();
            self::ensureBcmath();

            $assessment = self::lockAssessment($pdo, $assessmentId);
            if ($assessment === null) {
                $pdo->rollBack();
                return self::fail('Assessment not found.');
            }
            if ((string) $assessment['status'] === 'cancelled') {
                $pdo->rollBack();
                return self::fail('Cannot record payment for a cancelled assessment.');
            }

            // Defense-in-depth: cashier/service must not record overpayments.
            $amountDue = self::normalizeMoney($assessment['amount_due'] ?? '0.00', true) ?? '0.00';
            $confirmedPaid = self::confirmedTotalForAssessment($pdo, $assessmentId, true);
            $remainingBalance = bccomp($amountDue, $confirmedPaid, 2) > 0 ? bcsub($amountDue, $confirmedPaid, 2) : '0.00';
            if (bccomp($remainingBalance, '0.00', 2) <= 0) {
                $pdo->rollBack();
                return self::fail('This assessment has no remaining balance.');
            }
            if (bccomp($amount, $remainingBalance, 2) > 0) {
                $pdo->rollBack();
                return self::fail('Payment amount cannot exceed the remaining balance.');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO payments
                    (assessment_id, received_by_user_id, payment_source, amount, currency_code, payment_method, provider, provider_reference, status, paid_at, remarks)
                 VALUES
                    (:assessment_id, :received_by_user_id, :payment_source, :amount, :currency_code, :payment_method, NULL, :provider_reference, :status, :paid_at, :remarks)'
            );
            $stmt->execute([
                'assessment_id' => $assessmentId,
                'received_by_user_id' => $receivedByUserId,
                'payment_source' => 'cashier',
                'amount' => self::formatMoneyString($amount),
                'currency_code' => $currencyCode,
                'payment_method' => $paymentMethod,
                'provider_reference' => $providerReference,
                'status' => 'confirmed',
                'paid_at' => gmdate('Y-m-d H:i:s'),
                'remarks' => $remarks,
            ]);

            $paymentId = (int) $pdo->lastInsertId();
            $payment = self::getPaymentById($pdo, $paymentId, true);

            self::insertPaymentEvent($pdo, $paymentId, 'created', $actorUserId, 'Cashier payment recorded.');
            self::insertPaymentEvent($pdo, $paymentId, 'confirmed', $actorUserId, 'Cashier payment confirmed.');

            $assessmentUpdate = self::recalculateAssessmentPaymentStatusInternal($pdo, $assessmentId);
            $creditResult = CreditService::recordOverpaymentCreditForConfirmedPayment($pdo, $paymentId, $actorUserId, 'Overpayment credit from cashier payment.');
            if (empty($creditResult['ok'])) {
                $pdo->rollBack();
                return self::fail((string) ($creditResult['message'] ?? 'Unable to record overpayment credit.'));
            }

            writeAuditLog($pdo, $actorUserId, 'payment_recorded', 'payment', $paymentId, null, [
                'assessment_id' => $assessmentId,
                'amount' => self::formatMoneyString($amount),
                'currency_code' => $currencyCode,
                'payment_method' => $paymentMethod,
                'payment_source' => 'cashier',
                'status' => 'confirmed',
            ]);
            writeAuditLog($pdo, $actorUserId, 'assessment_payment_status_updated', 'assessment', $assessmentId, ['status' => $assessment['status']], [
                'status' => $assessmentUpdate['status'],
                'paid_amount' => $assessmentUpdate['paid_amount'],
                'balance_due' => $assessmentUpdate['balance_due'],
            ]);

            $pdo->commit();
            return [
                'ok' => true,
                'message' => 'Payment recorded successfully.',
                'payment' => $payment,
                'assessment' => $assessmentUpdate,
                'overpayment_credit' => $creditResult,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return self::fail('Unable to record cashier payment.', $e);
        }
    }

    /**
     * Create a pending gateway-initiated payment.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function createPendingGatewayPayment(PDO $pdo, array $data): array
    {
        $assessmentId = (int) ($data['assessment_id'] ?? 0);
        $actorUserId = isset($data['actor_user_id']) ? (int) $data['actor_user_id'] : null;
        $amount = self::normalizeMoney($data['amount'] ?? null, false);
        $currencyCode = strtoupper(trim((string) ($data['currency_code'] ?? 'PHP')));
        $paymentMethod = trim((string) ($data['payment_method'] ?? 'gcash'));
        $provider = self::nullableString($data['provider'] ?? null);
        $providerReference = self::nullableString($data['provider_reference'] ?? null);
        $remarks = self::nullableString($data['remarks'] ?? null);

        if ($assessmentId <= 0) {
            return self::fail('A valid assessment is required.');
        }
        if ($amount === null) {
            return self::fail('Payment amount must be a valid positive amount with up to 2 decimal places.');
        }
        if ($currencyCode === '' || strlen($currencyCode) !== 3) {
            return self::fail('A valid currency code is required.');
        }
        if (!self::isAllowedGatewayMethod($paymentMethod)) {
            return self::fail('Invalid gateway payment method.');
        }
        if ($provider === null || $providerReference === null) {
            return self::fail('Gateway provider and provider reference are required.');
        }

        try {
            $pdo->beginTransaction();
            self::ensureBcmath();

            $assessment = self::lockAssessment($pdo, $assessmentId);
            if ($assessment === null) {
                $pdo->rollBack();
                return self::fail('Assessment not found.');
            }
            if ((string) $assessment['status'] === 'cancelled') {
                $pdo->rollBack();
                return self::fail('Cannot create a pending payment for a cancelled assessment.');
            }

            // Defense-in-depth: prevent creating pending payments that exceed the current remaining balance.
            $amountDue = self::normalizeMoney($assessment['amount_due'] ?? '0.00', true) ?? '0.00';
            $confirmedPaid = self::confirmedTotalForAssessment($pdo, $assessmentId, true);
            $remainingBalance = bccomp($amountDue, $confirmedPaid, 2) > 0 ? bcsub($amountDue, $confirmedPaid, 2) : '0.00';
            if (bccomp($remainingBalance, '0.00', 2) <= 0) {
                $pdo->rollBack();
                return self::fail('This assessment has no remaining balance.');
            }
            if (bccomp($amount, $remainingBalance, 2) > 0) {
                $pdo->rollBack();
                return self::fail('Payment amount cannot exceed the remaining balance.');
            }

            $stmt = $pdo->prepare(
                'INSERT INTO payments
                    (assessment_id, received_by_user_id, payment_source, amount, currency_code, payment_method, provider, provider_reference, status, paid_at, remarks)
                 VALUES
                    (:assessment_id, NULL, :payment_source, :amount, :currency_code, :payment_method, :provider, :provider_reference, :status, NULL, :remarks)'
            );
            $stmt->execute([
                'assessment_id' => $assessmentId,
                'payment_source' => 'gateway',
                'amount' => self::formatMoneyString($amount),
                'currency_code' => $currencyCode,
                'payment_method' => $paymentMethod,
                'provider' => $provider,
                'provider_reference' => $providerReference,
                'status' => 'pending',
                'remarks' => $remarks,
            ]);

            $paymentId = (int) $pdo->lastInsertId();
            $payment = self::getPaymentById($pdo, $paymentId, true);
            self::insertPaymentEvent($pdo, $paymentId, 'created', $actorUserId, 'Pending gateway payment created.');

            writeAuditLog($pdo, $actorUserId, 'payment_pending_created', 'payment', $paymentId, null, [
                'assessment_id' => $assessmentId,
                'amount' => self::formatMoneyString($amount),
                'currency_code' => $currencyCode,
                'payment_method' => $paymentMethod,
                'payment_source' => 'gateway',
                'provider' => $provider,
                'provider_reference' => $providerReference,
                'status' => 'pending',
            ]);

            $pdo->commit();
            return [
                'ok' => true,
                'message' => 'Pending gateway payment created.',
                'payment' => $payment,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return self::fail('Unable to create pending gateway payment.', $e);
        }
    }

    /**
     * Confirm a pending payment.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function confirmPendingPayment(PDO $pdo, int $paymentId, array $data = []): array
    {
        $actorUserId = isset($data['actor_user_id']) ? (int) $data['actor_user_id'] : null;
        $providerReference = self::nullableString($data['provider_reference'] ?? null);
        $provider = self::nullableString($data['provider'] ?? null);
        $notes = self::nullableString($data['notes'] ?? null);

        if ($paymentId <= 0) {
            return self::fail('A valid payment is required.');
        }

        try {
            $pdo->beginTransaction();
            self::ensureBcmath();

            $payment = self::getPaymentById($pdo, $paymentId, true);
            if ($payment === null) {
                $pdo->rollBack();
                return self::fail('Payment not found.');
            }
            if ((string) $payment['status'] === 'confirmed') {
                $pdo->rollBack();
                return [
                    'ok' => true,
                    'message' => 'Payment is already confirmed.',
                    'payment' => $payment,
                    'already_confirmed' => true,
                ];
            }
            if ((string) $payment['status'] !== 'pending') {
                $pdo->rollBack();
                return self::fail('Only pending payments can be confirmed.');
            }

            $assessment = self::lockAssessment($pdo, (int) $payment['assessment_id']);
            if ($assessment === null) {
                $pdo->rollBack();
                return self::fail('Assessment not found.');
            }
            if ((string) $assessment['status'] === 'cancelled') {
                $pdo->rollBack();
                return self::fail('Cannot confirm payment for a cancelled assessment.');
            }

            // Defense-in-depth (mandatory): recalculate remaining balance at confirmation time.
            // Multiple pending payments may exist for the same balance; only one that still fits may be confirmed.
            $amountDue = self::normalizeMoney($assessment['amount_due'] ?? '0.00', true) ?? '0.00';
            $confirmedPaid = self::confirmedTotalForAssessment($pdo, (int) $payment['assessment_id'], true);
            $remainingBalance = bccomp($amountDue, $confirmedPaid, 2) > 0 ? bcsub($amountDue, $confirmedPaid, 2) : '0.00';
            $paymentAmount = self::normalizeMoney($payment['amount'] ?? null, false);
            if ($paymentAmount === null) {
                $pdo->rollBack();
                return self::fail('Pending payment amount is invalid.');
            }
            if (bccomp($remainingBalance, '0.00', 2) <= 0) {
                $pdo->rollBack();
                return self::fail('This assessment has no remaining balance. The pending payment cannot be confirmed.');
            }
            if (bccomp($paymentAmount, $remainingBalance, 2) > 0) {
                $pdo->rollBack();
                return self::fail('This pending payment exceeds the current remaining balance and cannot be confirmed.');
            }

            $resolvedProvider = $provider ?? self::nullableString($payment['provider'] ?? null);
            $resolvedProviderReference = $providerReference ?? self::nullableString($payment['provider_reference'] ?? null);

            $stmt = $pdo->prepare(
                'UPDATE payments
                 SET status = :status,
                     paid_at = :paid_at,
                     provider = :provider,
                     provider_reference = :provider_reference
                 WHERE id = :id
                   AND status = :pending_status'
            );
            $stmt->execute([
                'status' => 'confirmed',
                'paid_at' => gmdate('Y-m-d H:i:s'),
                'provider' => $resolvedProvider,
                'provider_reference' => $resolvedProviderReference,
                'id' => $paymentId,
                'pending_status' => 'pending',
            ]);

            if ($stmt->rowCount() !== 1) {
                $pdo->rollBack();
                return self::fail('Payment confirmation could not be completed.');
            }

            $confirmedPayment = self::getPaymentById($pdo, $paymentId, true);
            self::insertPaymentEvent($pdo, $paymentId, 'confirmed', $actorUserId, $notes ?? 'Payment confirmed.');

            $assessmentUpdate = self::recalculateAssessmentPaymentStatusInternal($pdo, (int) $payment['assessment_id']);
            $creditResult = CreditService::recordOverpaymentCreditForConfirmedPayment($pdo, $paymentId, $actorUserId, 'Overpayment credit from confirmed gateway payment.');
            if (empty($creditResult['ok'])) {
                $pdo->rollBack();
                return self::fail((string) ($creditResult['message'] ?? 'Unable to record overpayment credit.'));
            }

            writeAuditLog($pdo, $actorUserId, 'payment_confirmed', 'payment', $paymentId, [
                'status' => $payment['status'],
                'paid_at' => $payment['paid_at'],
                'provider' => $payment['provider'],
                'provider_reference' => $payment['provider_reference'],
            ], [
                'status' => 'confirmed',
                'paid_at' => $confirmedPayment['paid_at'] ?? null,
                'provider' => $resolvedProvider,
                'provider_reference' => $resolvedProviderReference,
            ]);
            writeAuditLog($pdo, $actorUserId, 'assessment_payment_status_updated', 'assessment', (int) $payment['assessment_id'], ['status' => $assessment['status']], [
                'status' => $assessmentUpdate['status'],
                'paid_amount' => $assessmentUpdate['paid_amount'],
                'balance_due' => $assessmentUpdate['balance_due'],
            ]);

            $pdo->commit();
            return [
                'ok' => true,
                'message' => 'Payment confirmed successfully.',
                'payment' => $confirmedPayment,
                'assessment' => $assessmentUpdate,
                'overpayment_credit' => $creditResult,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return self::fail('Unable to confirm payment.', $e);
        }
    }

        /**
     * Mark a pending payment as failed.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function markPaymentFailed(PDO $pdo, int $paymentId, array $data = []): array
    {
        $data['target_status'] = 'failed';
        $data['default_message'] = 'Payment marked as failed.';
        $data['already_message'] = 'Payment is already marked as failed.';
        $data['default_note'] = 'Payment marked as failed.';
        $data['audit_action'] = 'payment_failed';
        return self::markPendingPaymentAs($pdo, $paymentId, $data);
    }

    /**
     * Mark a pending payment as voided/cancelled (local simulation cancel).
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function markPaymentVoided(PDO $pdo, int $paymentId, array $data = []): array
    {
        $data['target_status'] = 'voided';
        $data['default_message'] = 'Payment was cancelled.';
        $data['already_message'] = 'Payment is already voided.';
        $data['default_note'] = 'Payment cancelled by student (simulated checkout).';
        $data['audit_action'] = 'payment_voided';
        return self::markPendingPaymentAs($pdo, $paymentId, $data);
    }

    /**
     * Internal helper for pending -> failed/voided transitions.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function markPendingPaymentAs(PDO $pdo, int $paymentId, array $data): array
    {
        $actorUserId = isset($data['actor_user_id']) ? (int) $data['actor_user_id'] : null;
        $notes = self::nullableString($data['notes'] ?? null);
        $targetStatus = (string) ($data['target_status'] ?? 'failed');
        $defaultMessage = (string) ($data['default_message'] ?? 'Payment updated.');
        $alreadyMessage = (string) ($data['already_message'] ?? 'Payment already updated.');
        $defaultNote = (string) ($data['default_note'] ?? 'Payment updated.');
        $auditAction = (string) ($data['audit_action'] ?? 'payment_failed');

        if (!in_array($targetStatus, ['failed', 'voided'], true)) {
            return self::fail('Unsupported payment status transition.');
        }
        if ($paymentId <= 0) {
            return self::fail('A valid payment is required.');
        }

        try {
            $pdo->beginTransaction();

            $payment = self::getPaymentById($pdo, $paymentId, true);
            if ($payment === null) {
                $pdo->rollBack();
                return self::fail('Payment not found.');
            }
            if ((string) $payment['status'] === $targetStatus) {
                $pdo->rollBack();
                return [
                    'ok' => true,
                    'message' => $alreadyMessage,
                    'payment' => $payment,
                    'already_processed' => true,
                ];
            }
            if ((string) $payment['status'] !== 'pending') {
                $pdo->rollBack();
                return self::fail('Only pending payments can be updated.');
            }

            $stmt = $pdo->prepare(
                "UPDATE payments
                 SET status = :status,
                     paid_at = NULL
                 WHERE id = :id
                   AND status = 'pending'"
            );
            $stmt->execute(['status' => $targetStatus, 'id' => $paymentId]);
            if ($stmt->rowCount() !== 1) {
                $pdo->rollBack();
                return self::fail('Payment could not be updated.');
            }

            $updatedPayment = self::getPaymentById($pdo, $paymentId, true);
            self::insertPaymentEvent($pdo, $paymentId, 'note', $actorUserId, $notes ?? $defaultNote);

            $assessmentUpdate = self::recalculateAssessmentPaymentStatusInternal($pdo, (int) $payment['assessment_id']);

            writeAuditLog($pdo, $actorUserId, $auditAction, 'payment', $paymentId, [
                'status' => $payment['status'],
                'paid_at' => $payment['paid_at'],
            ], [
                'status' => $targetStatus,
                'paid_at' => null,
            ]);
            writeAuditLog($pdo, $actorUserId, 'assessment_payment_status_updated', 'assessment', (int) $payment['assessment_id'], null, [
                'status' => $assessmentUpdate['status'],
                'paid_amount' => $assessmentUpdate['paid_amount'],
                'balance_due' => $assessmentUpdate['balance_due'],
            ]);

            $pdo->commit();
            return [
                'ok' => true,
                'message' => $defaultMessage,
                'payment' => $updatedPayment,
                'assessment' => $assessmentUpdate,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return self::fail('Unable to update payment.', $e);
        }
    }

/**
     * Recalculate assessment status from confirmed payments only.
     *
     * @return array<string,mixed>
     */
    public static function recalculateAssessmentPaymentStatus(PDO $pdo, int $assessmentId): array
    {
        try {
            $pdo->beginTransaction();
            $result = self::recalculateAssessmentPaymentStatusInternal($pdo, $assessmentId);
            $pdo->commit();
            return [
                'ok' => true,
                'message' => 'Assessment payment status recalculated.',
                'assessment' => $result,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return self::fail('Unable to recalculate assessment payment status.', $e);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private static function recalculateAssessmentPaymentStatusInternal(PDO $pdo, int $assessmentId): array
    {
        $assessment = self::lockAssessment($pdo, $assessmentId);
        if ($assessment === null) {
            throw new RuntimeException('Assessment not found for recalculation.');
        }
        self::ensureBcmath();

        $confirmedTotal = self::confirmedTotalForAssessment($pdo, $assessmentId, true);
        $amountDue = self::normalizeMoney($assessment['amount_due'], true) ?? '0.00';
        $currentStatus = (string) $assessment['status'];

        if ($currentStatus === 'cancelled') {
            $newStatus = 'cancelled';
        } elseif (bccomp($confirmedTotal, '0.00', 2) <= 0) {
            $newStatus = 'unpaid';
        } elseif (bccomp($confirmedTotal, $amountDue, 2) < 0) {
            $newStatus = 'partial';
        } else {
            $newStatus = 'paid';
        }

        if ($newStatus !== $currentStatus) {
            $update = $pdo->prepare('UPDATE assessments SET status = :status WHERE id = :id');
            $update->execute([
                'status' => $newStatus,
                'id' => $assessmentId,
            ]);
        }

        $balanceDue = bccomp($amountDue, $confirmedTotal, 2) > 0 ? bcsub($amountDue, $confirmedTotal, 2) : '0.00';
        return [
            'id' => $assessmentId,
            'status' => $newStatus,
            'amount_due' => self::formatMoneyString($amountDue),
            'paid_amount' => self::formatMoneyString($confirmedTotal),
            'balance_due' => self::formatMoneyString($balanceDue),
        ];
    }

    private static function insertPaymentEvent(PDO $pdo, int $paymentId, string $eventType, ?int $actorUserId, ?string $notes): void
    {
        if ($eventType === 'created' || $eventType === 'confirmed') {
            $check = $pdo->prepare(
                'SELECT id FROM payment_events WHERE payment_id = :payment_id AND event_type = :event_type LIMIT 1'
            );
            $check->execute([
                'payment_id' => $paymentId,
                'event_type' => $eventType,
            ]);
            if ($check->fetch() !== false) {
                return;
            }
        }

        $stmt = $pdo->prepare(
            'INSERT INTO payment_events (payment_id, event_type, performed_by_user_id, notes)
             VALUES (:payment_id, :event_type, :performed_by_user_id, :notes)'
        );
        $stmt->execute([
            'payment_id' => $paymentId,
            'event_type' => $eventType,
            'performed_by_user_id' => $actorUserId,
            'notes' => $notes,
        ]);
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function getPaymentById(PDO $pdo, int $paymentId, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT id, assessment_id, received_by_user_id, payment_source, amount, currency_code, payment_method, provider, provider_reference, status, paid_at, remarks, created_at, updated_at FROM payments WHERE id = :id LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $pdo->prepare($sql);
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

    private static function confirmedTotalForAssessment(PDO $pdo, int $assessmentId, bool $forUpdate = false): string
    {
        $sql = "SELECT amount FROM payments WHERE assessment_id = :assessment_id AND status = 'confirmed'";
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['assessment_id' => $assessmentId]);
        $total = '0.00';
        foreach ($stmt->fetchAll() as $row) {
            $total = bcadd($total, self::normalizeMoney($row['amount'], true) ?? '0.00', 2);
        }
        return $total;
    }

    private static function isAllowedCashierMethod(string $method): bool
    {
        return in_array($method, ['cash', 'gcash', 'maya', 'card', 'bank_transfer', 'other'], true);
    }

    private static function isAllowedGatewayMethod(string $method): bool
    {
        return in_array($method, ['gcash', 'maya', 'card', 'bank_transfer', 'other'], true);
    }

    private static function ensureBcmath(): void
    {
        if (!function_exists('bcadd') || !function_exists('bcsub') || !function_exists('bccomp')) {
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
        return $value;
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
    private static function fail(string $message, ?Throwable $e = null): array
    {
        if ($e !== null) {
            error_log('PaymentService error: ' . $e->getMessage());
        }
        return [
            'ok' => false,
            'message' => $message,
        ];
    }
}
