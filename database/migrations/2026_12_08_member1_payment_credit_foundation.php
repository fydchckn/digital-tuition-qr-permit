<?php
declare(strict_types=1);

/**
 * Member 1 - Shared payment/credit foundation (v4.1 design).
 *
 * Safe additive migration:
 * - Extends payments for pending/confirmed/failed/voided lifecycle
 * - Adds cashier/gateway/credit source + expanded payment methods
 * - Adds currency_code (PHP default) and makes paid_at nullable
 * - Adds payment_gateway_events (provider event idempotency)
 * - Adds credit_refund_requests (refund workflow/idempotency)
 * - Adds student_credit_ledger (append-only, traceable credit movements)
 *
 * Does NOT:
 * - modify/delete existing payment/assessment/audit records
 * - drop/disable existing triggers
 * - modify Task 3B migration
 *
 * Run (CLI only):
 *   C:\xampp\php\php.exe database/migrations/2026_12_08_member1_payment_credit_foundation.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$configFile = __DIR__ . '/../../config/database.php';
if (!is_file($configFile)) {
    fwrite(STDERR, "Missing config/database.php\n");
    exit(1);
}

require $configFile;

$dbOverride = isset($argv[1]) && is_string($argv[1]) && trim($argv[1]) !== '' ? trim($argv[1]) : null;
if ($dbOverride !== null) {
    if (!preg_match('/^[A-Za-z0-9_]+$/', $dbOverride)) {
        fwrite(STDERR, "Invalid database name override.\n");
        exit(1);
    }
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', DB_HOST, DB_PORT, $dbOverride, DB_CHARSET);
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
} else {
    $pdo = getDatabaseConnection();
}
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();

function columnExists(PDO $pdo, string $db, string $table, string $column): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :table AND COLUMN_NAME = :column');
    $stmt->execute(['db' => $db, 'table' => $table, 'column' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function columnType(PDO $pdo, string $db, string $table, string $column): ?string
{
    $stmt = $pdo->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :table AND COLUMN_NAME = :column LIMIT 1');
    $stmt->execute(['db' => $db, 'table' => $table, 'column' => $column]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : (string) $value;
}

function isNullable(PDO $pdo, string $db, string $table, string $column): ?bool
{
    $stmt = $pdo->prepare('SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :table AND COLUMN_NAME = :column LIMIT 1');
    $stmt->execute(['db' => $db, 'table' => $table, 'column' => $column]);
    $value = $stmt->fetchColumn();
    if ($value === false) {
        return null;
    }
    return strtoupper((string) $value) === 'YES';
}

function indexExists(PDO $pdo, string $db, string $table, string $index): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :table AND INDEX_NAME = :index');
    $stmt->execute(['db' => $db, 'table' => $table, 'index' => $index]);
    return (int) $stmt->fetchColumn() > 0;
}

function tableExists(PDO $pdo, string $db, string $table): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :table');
    $stmt->execute(['db' => $db, 'table' => $table]);
    return (int) $stmt->fetchColumn() > 0;
}

function triggerExists(PDO $pdo, string $db, string $trigger): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = :db AND TRIGGER_NAME = :name');
    $stmt->execute(['db' => $db, 'name' => $trigger]);
    return (int) $stmt->fetchColumn() > 0;
}

function fkExists(PDO $pdo, string $db, string $table, string $constraint): bool
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = :db AND TABLE_NAME = :table AND CONSTRAINT_NAME = :name AND CONSTRAINT_TYPE = 'FOREIGN KEY'");
    $stmt->execute(['db' => $db, 'table' => $table, 'name' => $constraint]);
    return (int) $stmt->fetchColumn() > 0;
}

$changes = [];
$failures = [];

function runStep(string $label, callable $fn, array &$changes, array &$failures): void
{
    try {
        $result = $fn();
        if (is_string($result) && $result !== '') {
            $changes[] = $result;
        }
    } catch (Throwable $e) {
        $failures[] = $label . ': ' . $e->getMessage();
        fwrite(STDERR, "[FAIL] {$label}: {$e->getMessage()}\n");
    }
}

// ---------------------------------------------------------------------
// 1) Extend payments table
// ---------------------------------------------------------------------
runStep('payments.currency_code', function () use ($pdo, $dbName): ?string {
    if (columnExists($pdo, $dbName, 'payments', 'currency_code')) {
        return null;
    }
    $pdo->exec("ALTER TABLE payments ADD COLUMN currency_code CHAR(3) NOT NULL DEFAULT 'PHP' AFTER amount");
    return 'Added payments.currency_code';
}, $changes, $failures);

runStep('payments.payment_source', function () use ($pdo, $dbName): ?string {
    if (columnExists($pdo, $dbName, 'payments', 'payment_source')) {
        return null;
    }
    $pdo->exec("ALTER TABLE payments ADD COLUMN payment_source ENUM('cashier','gateway','credit') NOT NULL DEFAULT 'cashier' AFTER received_by_user_id");
    return 'Added payments.payment_source';
}, $changes, $failures);

runStep('payments.provider', function () use ($pdo, $dbName): ?string {
    if (columnExists($pdo, $dbName, 'payments', 'provider')) {
        return null;
    }
    $pdo->exec("ALTER TABLE payments ADD COLUMN provider VARCHAR(30) NULL DEFAULT NULL AFTER payment_method");
    return 'Added payments.provider';
}, $changes, $failures);

runStep('payments.payment_method enum', function () use ($pdo, $dbName): ?string {
    $expected = "enum('cash','gcash','maya','card','bank_transfer','credit','other')";
    $current = strtolower((string) columnType($pdo, $dbName, 'payments', 'payment_method'));
    if ($current === $expected) {
        return null;
    }
    $pdo->exec("ALTER TABLE payments MODIFY COLUMN payment_method ENUM('cash','gcash','maya','card','bank_transfer','credit','other') NOT NULL DEFAULT 'cash'");
    return 'Updated payments.payment_method enum';
}, $changes, $failures);

runStep('payments.status enum', function () use ($pdo, $dbName): ?string {
    $expected = "enum('pending','confirmed','failed','voided')";
    $current = strtolower((string) columnType($pdo, $dbName, 'payments', 'status'));
    if ($current === $expected) {
        return null;
    }
    $pdo->exec("ALTER TABLE payments MODIFY COLUMN status ENUM('pending','confirmed','failed','voided') NOT NULL DEFAULT 'confirmed'");
    return 'Updated payments.status enum';
}, $changes, $failures);

runStep('payments.paid_at nullable', function () use ($pdo, $dbName): ?string {
    $nullable = isNullable($pdo, $dbName, 'payments', 'paid_at');
    if ($nullable === true) {
        return null;
    }
    $pdo->exec("ALTER TABLE payments MODIFY COLUMN paid_at TIMESTAMP NULL DEFAULT NULL");
    return 'Updated payments.paid_at to nullable';
}, $changes, $failures);

runStep('payments.idx_payments_source_status', function () use ($pdo, $dbName): ?string {
    if (indexExists($pdo, $dbName, 'payments', 'idx_payments_source_status')) {
        return null;
    }
    $pdo->exec("ALTER TABLE payments ADD INDEX idx_payments_source_status (payment_source, status)");
    return 'Added idx_payments_source_status';
}, $changes, $failures);

// ---------------------------------------------------------------------
// 2) payment_gateway_events (idempotency / webhook processing)
// ---------------------------------------------------------------------
runStep('create payment_gateway_events', function () use ($pdo, $dbName): ?string {
    if (tableExists($pdo, $dbName, 'payment_gateway_events')) {
        return null;
    }
    $pdo->exec("CREATE TABLE payment_gateway_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        provider VARCHAR(30) NOT NULL,
        provider_event_id VARCHAR(100) NOT NULL,
        provider_reference VARCHAR(100) NULL,
        payment_id BIGINT UNSIGNED NULL,
        event_type VARCHAR(50) NOT NULL,
        payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        signature_valid TINYINT(1) NOT NULL DEFAULT 0,
        processing_status ENUM('received','processed','ignored','failed') NOT NULL DEFAULT 'received',
        received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        processed_at TIMESTAMP NULL DEFAULT NULL,
        notes VARCHAR(255) NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_gateway_events_provider_event (provider, provider_event_id),
        KEY idx_gateway_events_reference (provider, provider_reference),
        KEY idx_gateway_events_payment (payment_id),
        KEY idx_gateway_events_status_received (processing_status, received_at),
        CONSTRAINT fk_gateway_events_payment FOREIGN KEY (payment_id) REFERENCES payments (id)
            ON UPDATE CASCADE ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    return 'Created payment_gateway_events';
}, $changes, $failures);

// ---------------------------------------------------------------------
// 3) credit_refund_requests (workflow state; not a balance ledger)
// ---------------------------------------------------------------------
runStep('create credit_refund_requests', function () use ($pdo, $dbName): ?string {
    if (tableExists($pdo, $dbName, 'credit_refund_requests')) {
        return null;
    }
    $pdo->exec("CREATE TABLE credit_refund_requests (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        student_profile_id INT UNSIGNED NOT NULL,
        source_payment_id BIGINT UNSIGNED NOT NULL,
        source_assessment_id BIGINT UNSIGNED NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        currency_code CHAR(3) NOT NULL DEFAULT 'PHP',
        status ENUM('pending','issued','failed','cancelled') NOT NULL DEFAULT 'pending',
        idempotency_key VARCHAR(100) NOT NULL,
        provider_refund_reference VARCHAR(100) NULL,
        reason VARCHAR(255) NULL,
        requested_by_user_id INT UNSIGNED NULL,
        processed_by_user_id INT UNSIGNED NULL,
        requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        processed_at TIMESTAMP NULL DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_refund_request_idempotency (student_profile_id, idempotency_key),
        UNIQUE KEY uq_refund_request_provider_reference (provider_refund_reference),
        KEY idx_refund_request_student_status (student_profile_id, status, requested_at),
        KEY idx_refund_request_source_payment (source_payment_id),
        CONSTRAINT fk_refund_req_student FOREIGN KEY (student_profile_id) REFERENCES student_profiles (id) ON UPDATE CASCADE ON DELETE RESTRICT,
        CONSTRAINT fk_refund_req_source_payment FOREIGN KEY (source_payment_id) REFERENCES payments (id) ON UPDATE CASCADE ON DELETE RESTRICT,
        CONSTRAINT fk_refund_req_source_assessment FOREIGN KEY (source_assessment_id) REFERENCES assessments (id) ON UPDATE CASCADE ON DELETE RESTRICT,
        CONSTRAINT fk_refund_req_requested_by FOREIGN KEY (requested_by_user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL,
        CONSTRAINT fk_refund_req_processed_by FOREIGN KEY (processed_by_user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL,
        CONSTRAINT chk_refund_req_amount_positive CHECK (amount > 0)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    return 'Created credit_refund_requests';
}, $changes, $failures);

// ---------------------------------------------------------------------
// 4) student_credit_ledger (append-only credit movement ledger)
// ---------------------------------------------------------------------
runStep('create student_credit_ledger', function () use ($pdo, $dbName): ?string {
    if (tableExists($pdo, $dbName, 'student_credit_ledger')) {
        return null;
    }
    $pdo->exec("CREATE TABLE student_credit_ledger (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        student_profile_id INT UNSIGNED NOT NULL,
        source_payment_id BIGINT UNSIGNED NOT NULL,
        source_assessment_id BIGINT UNSIGNED NOT NULL,
        target_assessment_id BIGINT UNSIGNED NULL,
        resulting_payment_id BIGINT UNSIGNED NULL,
        refund_request_id BIGINT UNSIGNED NULL,
        refund_reference VARCHAR(100) NULL,
        refund_idempotency_key VARCHAR(100) NULL,
        entry_type ENUM('overpayment_credit','credit_applied','refund_issued','void_reversal') NOT NULL,
        direction ENUM('credit','debit') NOT NULL,
        amount DECIMAL(12,2) NOT NULL,
        reference_note VARCHAR(255) NULL,
        created_by_user_id INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_credit_student_created (student_profile_id, created_at),
        KEY idx_credit_source_payment (source_payment_id, entry_type, created_at),
        KEY idx_credit_source_remaining (student_profile_id, source_payment_id, entry_type),
        KEY idx_credit_resulting_payment (resulting_payment_id),
        KEY idx_credit_target_assessment (target_assessment_id),
        KEY idx_credit_refund_request (refund_request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    return 'Created student_credit_ledger';
}, $changes, $failures);
runStep('student_credit_ledger foreign keys', function () use ($pdo, $dbName): ?string {
    $fks = [
        'fk_credit_student' => "ALTER TABLE student_credit_ledger ADD CONSTRAINT fk_credit_student FOREIGN KEY (student_profile_id) REFERENCES student_profiles (id) ON UPDATE CASCADE ON DELETE RESTRICT",
        'fk_credit_source_payment' => "ALTER TABLE student_credit_ledger ADD CONSTRAINT fk_credit_source_payment FOREIGN KEY (source_payment_id) REFERENCES payments (id) ON UPDATE CASCADE ON DELETE RESTRICT",
        'fk_credit_source_assessment' => "ALTER TABLE student_credit_ledger ADD CONSTRAINT fk_credit_source_assessment FOREIGN KEY (source_assessment_id) REFERENCES assessments (id) ON UPDATE CASCADE ON DELETE RESTRICT",
        'fk_credit_target_assessment' => "ALTER TABLE student_credit_ledger ADD CONSTRAINT fk_credit_target_assessment FOREIGN KEY (target_assessment_id) REFERENCES assessments (id) ON UPDATE CASCADE ON DELETE RESTRICT",
        'fk_credit_resulting_payment' => "ALTER TABLE student_credit_ledger ADD CONSTRAINT fk_credit_resulting_payment FOREIGN KEY (resulting_payment_id) REFERENCES payments (id) ON UPDATE CASCADE ON DELETE RESTRICT",
        'fk_credit_refund_request' => "ALTER TABLE student_credit_ledger ADD CONSTRAINT fk_credit_refund_request FOREIGN KEY (refund_request_id) REFERENCES credit_refund_requests (id) ON UPDATE CASCADE ON DELETE RESTRICT",
        'fk_credit_created_by' => "ALTER TABLE student_credit_ledger ADD CONSTRAINT fk_credit_created_by FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON UPDATE CASCADE ON DELETE SET NULL",
    ];
    $added = 0;
    foreach ($fks as $name => $sql) {
        if (!fkExists($pdo, $dbName, 'student_credit_ledger', $name)) {
            $pdo->exec($sql);
            $added++;
        }
    }
    return $added > 0 ? ('Added student_credit_ledger foreign keys (' . $added . ')') : null;
}, $changes, $failures);

runStep('student_credit_ledger guard columns', function () use ($pdo, $dbName): ?string {
    $stmts = [];
    if (!columnExists($pdo, $dbName, 'student_credit_ledger', 'overpayment_guard')) {
        $stmts[] = "ALTER TABLE student_credit_ledger ADD COLUMN overpayment_guard BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN entry_type = 'overpayment_credit' THEN source_payment_id ELSE NULL END) VIRTUAL AFTER created_at";
    }
    if (!columnExists($pdo, $dbName, 'student_credit_ledger', 'void_reversal_guard')) {
        $stmts[] = "ALTER TABLE student_credit_ledger ADD COLUMN void_reversal_guard BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN entry_type = 'void_reversal' THEN source_payment_id ELSE NULL END) VIRTUAL AFTER overpayment_guard";
    }
    if (!columnExists($pdo, $dbName, 'student_credit_ledger', 'credit_applied_guard')) {
        $stmts[] = "ALTER TABLE student_credit_ledger ADD COLUMN credit_applied_guard BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN entry_type = 'credit_applied' THEN resulting_payment_id ELSE NULL END) VIRTUAL AFTER void_reversal_guard";
    }
    if (!columnExists($pdo, $dbName, 'student_credit_ledger', 'refund_guard')) {
        $stmts[] = "ALTER TABLE student_credit_ledger ADD COLUMN refund_guard BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN entry_type = 'refund_issued' THEN refund_request_id ELSE NULL END) VIRTUAL AFTER credit_applied_guard";
    }
    foreach ($stmts as $sql) { $pdo->exec($sql); }
    return $stmts !== [] ? ('Added student_credit_ledger guard columns (' . count($stmts) . ')') : null;
}, $changes, $failures);

runStep('student_credit_ledger guard indexes', function () use ($pdo, $dbName): ?string {
    $added = 0;
    $indexes = [
        'uq_credit_overpayment_source' => "ALTER TABLE student_credit_ledger ADD UNIQUE KEY uq_credit_overpayment_source (overpayment_guard)",
        'uq_credit_void_reversal_source' => "ALTER TABLE student_credit_ledger ADD UNIQUE KEY uq_credit_void_reversal_source (void_reversal_guard)",
        'uq_credit_allocation_result_source' => "ALTER TABLE student_credit_ledger ADD UNIQUE KEY uq_credit_allocation_result_source (credit_applied_guard, source_payment_id)",
        'uq_credit_refund_request' => "ALTER TABLE student_credit_ledger ADD UNIQUE KEY uq_credit_refund_request (refund_guard)",
    ];
    foreach ($indexes as $name => $sql) {
        if (!indexExists($pdo, $dbName, 'student_credit_ledger', $name)) {
            $pdo->exec($sql);
            $added++;
        }
    }
    return $added > 0 ? ('Added student_credit_ledger guard indexes (' . $added . ')') : null;
}, $changes, $failures);


runStep('trigger trg_credit_ledger_validate_insert', function () use ($pdo, $dbName): ?string {
    $existed = triggerExists($pdo, $dbName, 'trg_credit_ledger_validate_insert');
    $pdo->exec("DROP TRIGGER IF EXISTS trg_credit_ledger_validate_insert");
    $pdo->exec("CREATE TRIGGER trg_credit_ledger_validate_insert
BEFORE INSERT ON student_credit_ledger
FOR EACH ROW
BEGIN
    IF NEW.amount <= 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Credit ledger amount must be greater than zero.';
    END IF;
    IF NEW.entry_type = 'overpayment_credit' THEN
        IF NEW.direction <> 'credit' OR NEW.source_payment_id IS NULL OR NEW.source_assessment_id IS NULL OR NEW.target_assessment_id IS NOT NULL OR NEW.resulting_payment_id IS NOT NULL OR NEW.refund_request_id IS NOT NULL OR NEW.refund_reference IS NOT NULL OR NEW.refund_idempotency_key IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid overpayment_credit ledger row shape.';
        END IF;
    ELSEIF NEW.entry_type = 'credit_applied' THEN
        IF NEW.direction <> 'debit' OR NEW.source_payment_id IS NULL OR NEW.source_assessment_id IS NULL OR NEW.target_assessment_id IS NULL OR NEW.resulting_payment_id IS NULL OR NEW.refund_request_id IS NOT NULL OR NEW.refund_reference IS NOT NULL OR NEW.refund_idempotency_key IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid credit_applied ledger row shape.';
        END IF;
    ELSEIF NEW.entry_type = 'refund_issued' THEN
        IF NEW.direction <> 'debit' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid refund_issued ledger row shape.';
        END IF;
        IF NEW.source_payment_id IS NULL OR NEW.source_assessment_id IS NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid refund_issued ledger row shape.';
        END IF;
        IF NEW.target_assessment_id IS NOT NULL OR NEW.resulting_payment_id IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid refund_issued ledger row shape.';
        END IF;
        IF NEW.refund_request_id IS NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid refund_issued ledger row shape.';
        END IF;
        IF NEW.refund_reference IS NULL OR CHAR_LENGTH(TRIM(NEW.refund_reference)) = 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid refund_issued ledger row shape.';
        END IF;
        IF NEW.refund_idempotency_key IS NULL OR CHAR_LENGTH(TRIM(NEW.refund_idempotency_key)) = 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid refund_issued ledger row shape.';
        END IF;
    ELSEIF NEW.entry_type = 'void_reversal' THEN
        IF NEW.direction <> 'debit' OR NEW.source_payment_id IS NULL OR NEW.source_assessment_id IS NULL OR NEW.target_assessment_id IS NOT NULL OR NEW.resulting_payment_id IS NOT NULL OR NEW.refund_request_id IS NOT NULL OR NEW.refund_reference IS NOT NULL OR NEW.refund_idempotency_key IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid void_reversal ledger row shape.';
        END IF;
    ELSE
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Invalid credit ledger entry_type.';
    END IF;
END");
    return $existed ? null : 'Created trigger trg_credit_ledger_validate_insert';
}, $changes, $failures);

runStep('trigger trg_credit_ledger_block_update', function () use ($pdo, $dbName): ?string {
    if (triggerExists($pdo, $dbName, 'trg_credit_ledger_block_update')) {
        return null;
    }
    $pdo->exec("CREATE TRIGGER trg_credit_ledger_block_update
BEFORE UPDATE ON student_credit_ledger
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Student credit ledger rows are append-only and cannot be updated.';
END");
    return 'Created trigger trg_credit_ledger_block_update';
}, $changes, $failures);

runStep('trigger trg_credit_ledger_block_delete', function () use ($pdo, $dbName): ?string {
    if (triggerExists($pdo, $dbName, 'trg_credit_ledger_block_delete')) {
        return null;
    }
    $pdo->exec("CREATE TRIGGER trg_credit_ledger_block_delete
BEFORE DELETE ON student_credit_ledger
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Student credit ledger rows are append-only and cannot be deleted.';
END");
    return 'Created trigger trg_credit_ledger_block_delete';
}, $changes, $failures);

echo "Database: {$dbName}\n";
foreach ($changes as $change) {
    echo "- {$change}\n";
}
if ($changes === []) {
    echo "No changes needed. Schema already up to date.\n";
}
if ($failures !== []) {
    echo "Failures:\n";
    foreach ($failures as $failure) {
        echo "! {$failure}\n";
    }
    exit(1);
}

echo "Migration complete.\n";