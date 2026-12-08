<?php
declare(strict_types=1);

/**
 * Task 3B safe schema update.
 *
 * Adds examination period fields required by the brief:
 * - payment_cutoff_date
 * - permit_validity_start_date
 * - permit_validity_end_date
 *
 * Adds fee schedule dimensions:
 * - year_level (nullable = all year levels)
 * - section (nullable = all sections)
 * - generated scope keys + unique index for duplicate/conflict prevention
 *
 * Safe for existing data:
 * - additive columns only (NULL defaults)
 * - existing fee schedules remain valid (NULL scope = general/all)
 * - no data deletion, no audit trigger changes
 *
 * Run:
 *   C:\xampp\php\php.exe database/migrations/2026_12_08_task3b_schema_updates.php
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
$pdo = getDatabaseConnection();
$dbName = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();

function columnExists(PDO $pdo, string $db, string $table, string $column): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :table AND COLUMN_NAME = :column');
    $stmt->execute(['db' => $db, 'table' => $table, 'column' => $column]);
    return (int) $stmt->fetchColumn() > 0;
}

function indexExists(PDO $pdo, string $db, string $table, string $index): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = :db AND TABLE_NAME = :table AND INDEX_NAME = :index');
    $stmt->execute(['db' => $db, 'table' => $table, 'index' => $index]);
    return (int) $stmt->fetchColumn() > 0;
}

$changes = [];

if (!columnExists($pdo, $dbName, 'examination_periods', 'payment_cutoff_date')) {
    $pdo->exec("ALTER TABLE examination_periods ADD COLUMN payment_cutoff_date DATE NULL AFTER assessment_due_date");
    $changes[] = 'Added examination_periods.payment_cutoff_date';
}
if (!columnExists($pdo, $dbName, 'examination_periods', 'permit_validity_start_date')) {
    $pdo->exec("ALTER TABLE examination_periods ADD COLUMN permit_validity_start_date DATE NULL AFTER exam_end_date");
    $changes[] = 'Added examination_periods.permit_validity_start_date';
}
if (!columnExists($pdo, $dbName, 'examination_periods', 'permit_validity_end_date')) {
    $pdo->exec("ALTER TABLE examination_periods ADD COLUMN permit_validity_end_date DATE NULL AFTER permit_validity_start_date");
    $changes[] = 'Added examination_periods.permit_validity_end_date';
}

if (!columnExists($pdo, $dbName, 'fee_schedules', 'year_level')) {
    $pdo->exec("ALTER TABLE fee_schedules ADD COLUMN year_level TINYINT UNSIGNED NULL AFTER program_id");
    $changes[] = 'Added fee_schedules.year_level';
}
if (!columnExists($pdo, $dbName, 'fee_schedules', 'section')) {
    $pdo->exec("ALTER TABLE fee_schedules ADD COLUMN section VARCHAR(50) NULL AFTER year_level");
    $changes[] = 'Added fee_schedules.section';
}
if (!columnExists($pdo, $dbName, 'fee_schedules', 'year_level_key')) {
    $pdo->exec("ALTER TABLE fee_schedules ADD COLUMN year_level_key TINYINT UNSIGNED GENERATED ALWAYS AS (COALESCE(year_level, 0)) STORED AFTER section");
    $changes[] = 'Added fee_schedules.year_level_key (generated)';
}
if (!columnExists($pdo, $dbName, 'fee_schedules', 'section_key')) {
    $pdo->exec("ALTER TABLE fee_schedules ADD COLUMN section_key VARCHAR(50) GENERATED ALWAYS AS (COALESCE(section, '')) STORED AFTER year_level_key");
    $changes[] = 'Added fee_schedules.section_key (generated)';
}

// Ensure FK-supporting index exists before dropping the old unique index.
if (!indexExists($pdo, $dbName, 'fee_schedules', 'idx_fee_schedules_period')) {
    $pdo->exec("ALTER TABLE fee_schedules ADD INDEX idx_fee_schedules_period (examination_period_id)");
    $changes[] = 'Added idx_fee_schedules_period';
}

if (indexExists($pdo, $dbName, 'fee_schedules', 'uq_fee_schedules_period_program')) {
    $pdo->exec("ALTER TABLE fee_schedules DROP INDEX uq_fee_schedules_period_program");
    $changes[] = 'Dropped old unique index uq_fee_schedules_period_program';
}
if (!indexExists($pdo, $dbName, 'fee_schedules', 'uq_fee_schedules_scope')) {
    $pdo->exec("ALTER TABLE fee_schedules ADD UNIQUE KEY uq_fee_schedules_scope (examination_period_id, program_id, year_level_key, section_key)");
    $changes[] = 'Added unique index uq_fee_schedules_scope (period+program+year+section scope)';
}

if ($changes === []) {
    echo "No changes needed. Schema already up to date.\n";
} else {
    foreach ($changes as $change) {
        echo "- {$change}\n";
    }
    echo "Migration complete.\n";
}