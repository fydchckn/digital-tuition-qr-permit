<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/audit.php';

class ReceiptService
{
    /**
     * Issue a receipt for a confirmed payment. Returns existing receipt if already issued.
     *
     * @return array<string,mixed>
     */
    public static function issueReceipt(PDO $pdo, int $paymentId, ?int $actorUserId = null): array
    {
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

            $existing = self::findReceiptByPaymentId($pdo, $paymentId, true);
            if ($existing !== null) {
                $pdo->commit();
                return [
                    'ok' => true,
                    'message' => 'Receipt already exists for this payment.',
                    'receipt' => $existing,
                    'already_exists' => true,
                ];
            }

            if ((string) $payment['status'] !== 'confirmed') {
                $pdo->rollBack();
                return self::fail('Receipt can only be issued for a confirmed payment.');
            }

            $receiptNumber = self::generateUniqueReceiptNumber($pdo);
            $issuedAt = gmdate('Y-m-d H:i:s');

            $stmt = $pdo->prepare(
                'INSERT INTO receipts (payment_id, receipt_number, issued_by_user_id, issued_at)
                 VALUES (:payment_id, :receipt_number, :issued_by_user_id, :issued_at)'
            );
            $stmt->execute([
                'payment_id' => $paymentId,
                'receipt_number' => $receiptNumber,
                'issued_by_user_id' => ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null,
                'issued_at' => $issuedAt,
            ]);

            $receiptId = (int) $pdo->lastInsertId();
            $receipt = self::findReceiptById($pdo, $receiptId, true);

            writeAuditLog($pdo, $actorUserId, 'receipt_issued', 'receipt', $receiptId, null, [
                'payment_id' => $paymentId,
                'receipt_number' => $receiptNumber,
                'issued_by_user_id' => ($actorUserId !== null && $actorUserId > 0) ? $actorUserId : null,
            ]);

            $pdo->commit();
            return [
                'ok' => true,
                'message' => 'Receipt issued.',
                'receipt' => $receipt,
                'already_exists' => false,
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            // If a concurrent insert created the receipt, return existing record.
            if ($e instanceof PDOException) {
                $existing = self::findReceiptByPaymentId($pdo, $paymentId, false);
                if ($existing !== null) {
                    return [
                        'ok' => true,
                        'message' => 'Receipt already exists for this payment.',
                        'receipt' => $existing,
                        'already_exists' => true,
                    ];
                }
            }

            return self::fail('Unable to issue receipt.', $e);
        }
    }

    /**
     * @return array<string,mixed>
     */
    public static function getReceiptByPaymentId(PDO $pdo, int $paymentId): array
    {
        if ($paymentId <= 0) {
            return self::fail('A valid payment is required.');
        }

        try {
            $receipt = self::findReceiptByPaymentId($pdo, $paymentId, false);
            if ($receipt === null) {
                return self::fail('Receipt not found for this payment.');
            }
            return ['ok' => true, 'message' => 'Receipt found.', 'receipt' => $receipt];
        } catch (Throwable $e) {
            return self::fail('Unable to retrieve receipt.', $e);
        }
    }

    /**
     * @return array<string,mixed>
     */
    public static function getReceiptByNumber(PDO $pdo, string $receiptNumber): array
    {
        $receiptNumber = trim($receiptNumber);
        if ($receiptNumber === '') {
            return self::fail('A valid receipt number is required.');
        }

        try {
            $stmt = $pdo->prepare('SELECT id, payment_id, receipt_number, issued_by_user_id, issued_at, created_at FROM receipts WHERE receipt_number = :receipt_number LIMIT 1');
            $stmt->execute(['receipt_number' => $receiptNumber]);
            $row = $stmt->fetch();
            if ($row === false) {
                return self::fail('Receipt not found.');
            }
            return ['ok' => true, 'message' => 'Receipt found.', 'receipt' => $row];
        } catch (Throwable $e) {
            return self::fail('Unable to retrieve receipt.', $e);
        }
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function getPaymentById(PDO $pdo, int $paymentId, bool $forUpdate): ?array
    {
        $sql = 'SELECT id, assessment_id, status, amount, currency_code, paid_at FROM payments WHERE id = :id LIMIT 1';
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
    private static function findReceiptByPaymentId(PDO $pdo, int $paymentId, bool $forUpdate): ?array
    {
        $sql = 'SELECT id, payment_id, receipt_number, issued_by_user_id, issued_at, created_at FROM receipts WHERE payment_id = :payment_id LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['payment_id' => $paymentId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function findReceiptById(PDO $pdo, int $receiptId, bool $forUpdate): ?array
    {
        $sql = 'SELECT id, payment_id, receipt_number, issued_by_user_id, issued_at, created_at FROM receipts WHERE id = :id LIMIT 1';
        if ($forUpdate) {
            $sql .= ' FOR UPDATE';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute(['id' => $receiptId]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    private static function generateUniqueReceiptNumber(PDO $pdo): string
    {
        for ($i = 0; $i < 5; $i++) {
            $candidate = 'RCPT-' . gmdate('Ymd-His') . '-' . strtoupper(bin2hex(random_bytes(3)));
            $stmt = $pdo->prepare('SELECT id FROM receipts WHERE receipt_number = :receipt_number LIMIT 1');
            $stmt->execute(['receipt_number' => $candidate]);
            if ($stmt->fetch() === false) {
                return $candidate;
            }
            usleep(1000);
        }

        throw new RuntimeException('Unable to generate a unique receipt number.');
    }

    /**
     * @return array<string,mixed>
     */
    private static function fail(string $message, ?Throwable $e = null): array
    {
        if ($e !== null) {
            error_log('ReceiptService error: ' . $e->getMessage());
        }
        return ['ok' => false, 'message' => $message];
    }
}
