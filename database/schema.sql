-- =====================================================================
-- DIGITAL TUITION PAYMENT AND QR EXAM PERMIT SYSTEM
-- Database schema for Task 1
-- =====================================================================
-- HOW TO IMPORT
--   1. Open phpMyAdmin.
--   2. Click the "Import" tab.
--   3. Choose this file (database/schema.sql) and click "Import".
--
-- The script creates the database if it does not exist. It expects the
-- database to be empty. To start over, drop the database in phpMyAdmin
-- and import this file again.
--
-- TROUBLESHOOTING:
--   ERROR 1050 (42S01): Table 'programs' already exists
--   This means the schema was already imported. You do NOT need to import
--   it again. Only drop the database and re-import if you intentionally
--   want to reset all data.
--
-- NOTE:
--   - All tables use InnoDB and utf8mb4.
--   - Timestamps are stored and handled in UTC.
--   - Money uses DECIMAL(12,2).
--   - Financial records and audit logs are protected by foreign keys
--     and DELETE-blocking triggers. Correct mistakes by voiding or
--     cancelling records instead of deleting them.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE DATABASE IF NOT EXISTS digital_tuition_qr_permit
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE digital_tuition_qr_permit;

-- ---------------------------------------------------------------------
-- 1. PROGRAMS
-- Academic programs offered by the school.
-- ---------------------------------------------------------------------
CREATE TABLE programs (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    code        VARCHAR(20) NOT NULL,
    name        VARCHAR(150) NOT NULL,
    description TEXT NULL,
    is_active   TINYINT(1) NOT NULL DEFAULT 1,
    created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_programs_code (code),
    KEY idx_programs_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 2. USERS
-- One login account per person. The role decides which module the
-- person will use in later tasks.
-- ---------------------------------------------------------------------
CREATE TABLE users (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    full_name     VARCHAR(150) NOT NULL,
    username      VARCHAR(50) NOT NULL,
    email         VARCHAR(150) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role          ENUM('admin', 'student', 'teacher', 'cashier') NOT NULL,
    status        ENUM('active', 'inactive', 'suspended') NOT NULL DEFAULT 'active',
    last_login_at TIMESTAMP NULL DEFAULT NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_users_username (username),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_role_status (role, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 3. STUDENT PROFILES
-- Extra information for users whose role is "student".
-- ---------------------------------------------------------------------
CREATE TABLE student_profiles (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id        INT UNSIGNED NOT NULL,
    student_number VARCHAR(30) NOT NULL,
    program_id     INT UNSIGNED NOT NULL,
    year_level     TINYINT UNSIGNED NOT NULL DEFAULT 1,
    section        VARCHAR(50) NULL,
    contact_number VARCHAR(30) NULL,
    address        VARCHAR(255) NULL,
    created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_student_profiles_user (user_id),
    UNIQUE KEY uq_student_profiles_number (student_number),
    KEY idx_student_profiles_program (program_id),

    CONSTRAINT fk_student_profiles_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_student_profiles_program
        FOREIGN KEY (program_id) REFERENCES programs (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 4. STAFF PROFILES
-- Extra information for users whose role is admin, teacher, or cashier.
-- ---------------------------------------------------------------------
CREATE TABLE staff_profiles (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id         INT UNSIGNED NOT NULL,
    employee_number VARCHAR(30) NOT NULL,
    position        VARCHAR(100) NULL,
    department      VARCHAR(100) NULL,
    contact_number  VARCHAR(30) NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_staff_profiles_user (user_id),
    UNIQUE KEY uq_staff_profiles_number (employee_number),

    CONSTRAINT fk_staff_profiles_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 5. EXAMINATION PERIODS
-- Example: "Preliminary Examination", "2026-2027", "first".
-- ---------------------------------------------------------------------
CREATE TABLE examination_periods (
    id                        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name                      VARCHAR(150) NOT NULL,
    school_year               VARCHAR(20) NOT NULL,
    semester                  ENUM('first', 'second', 'summer') NOT NULL,
    assessment_due_date       DATE NULL,
    payment_cutoff_date       DATE NULL,
    exam_start_date           DATE NOT NULL,
    exam_end_date             DATE NOT NULL,
    permit_validity_start_date DATE NULL,
    permit_validity_end_date  DATE NULL,
    status                    ENUM('draft', 'open', 'closed', 'completed') NOT NULL DEFAULT 'draft',
    created_at                TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at                TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_exam_periods_name_term (name, school_year, semester),
    KEY idx_exam_periods_status_dates (status, exam_start_date, exam_end_date),

    CONSTRAINT chk_exam_periods_dates
        CHECK (exam_end_date >= exam_start_date),
    CONSTRAINT chk_exam_periods_payment_dates
        CHECK (payment_cutoff_date IS NULL OR assessment_due_date IS NULL OR payment_cutoff_date >= assessment_due_date),
    CONSTRAINT chk_exam_periods_permit_dates
        CHECK (permit_validity_start_date IS NULL OR permit_validity_end_date IS NULL OR permit_validity_end_date >= permit_validity_start_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 6. FEE SCHEDULES
-- The examination fee for one program in one examination period.
-- Optional year_level/section scope allows program-specific differences.
-- NULL year_level/section means "all" for that dimension.
-- ---------------------------------------------------------------------
CREATE TABLE fee_schedules (
    id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    examination_period_id INT UNSIGNED NOT NULL,
    program_id            INT UNSIGNED NOT NULL,
    year_level            TINYINT UNSIGNED NULL,
    section               VARCHAR(50) NULL,
    year_level_key        TINYINT UNSIGNED GENERATED ALWAYS AS (COALESCE(year_level, 0)) STORED,
    section_key           VARCHAR(50) GENERATED ALWAYS AS (COALESCE(section, '')) STORED,
    name                  VARCHAR(100) NOT NULL DEFAULT 'Examination Fee',
    amount                DECIMAL(12,2) NOT NULL,
    is_active             TINYINT(1) NOT NULL DEFAULT 1,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_fee_schedules_scope (examination_period_id, program_id, year_level_key, section_key),
    KEY idx_fee_schedules_period (examination_period_id),
    KEY idx_fee_schedules_program (program_id),
    KEY idx_fee_schedules_active (is_active),

    CONSTRAINT fk_fee_schedules_period
        FOREIGN KEY (examination_period_id) REFERENCES examination_periods (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_fee_schedules_program
        FOREIGN KEY (program_id) REFERENCES programs (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_fee_schedules_amount
        CHECK (amount >= 0),
    CONSTRAINT chk_fee_schedules_year_level
        CHECK (year_level IS NULL OR (year_level >= 1 AND year_level <= 6))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 7. ASSESSMENTS
-- What a student must pay for one examination period.
-- A student can have only ONE assessment per examination period.
-- ---------------------------------------------------------------------
CREATE TABLE assessments (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id            INT UNSIGNED NOT NULL,
    examination_period_id INT UNSIGNED NOT NULL,
    fee_schedule_id       INT UNSIGNED NOT NULL,
    amount_due            DECIMAL(12,2) NOT NULL,
    status                ENUM('unpaid', 'partial', 'paid', 'cancelled') NOT NULL DEFAULT 'unpaid',
    remarks               VARCHAR(255) NULL,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_assessments_student_period (student_id, examination_period_id),
    KEY idx_assessments_period_status (examination_period_id, status),
    KEY idx_assessments_fee_schedule (fee_schedule_id),

    CONSTRAINT fk_assessments_student
        FOREIGN KEY (student_id) REFERENCES student_profiles (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_assessments_period
        FOREIGN KEY (examination_period_id) REFERENCES examination_periods (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_assessments_fee_schedule
        FOREIGN KEY (fee_schedule_id) REFERENCES fee_schedules (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_assessments_amount_due
        CHECK (amount_due >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 8. PAYMENTS
-- Each row is one payment. Partial payments are allowed by inserting
-- multiple payment rows for the same assessment. A payment does NOT
-- automatically create a permit.
-- ---------------------------------------------------------------------
CREATE TABLE payments (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    assessment_id       BIGINT UNSIGNED NOT NULL,
    received_by_user_id INT UNSIGNED NULL,
    amount              DECIMAL(12,2) NOT NULL,
    payment_method      ENUM('cash', 'gcash', 'bank_transfer', 'other') NOT NULL DEFAULT 'cash',
    provider_reference  VARCHAR(100) NULL,
    status              ENUM('confirmed', 'voided') NOT NULL DEFAULT 'confirmed',
    paid_at             TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    remarks             VARCHAR(255) NULL,
    created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_payments_provider_reference (provider_reference),
    KEY idx_payments_assessment_status (assessment_id, status),
    KEY idx_payments_paid_at (paid_at),
    KEY idx_payments_received_by (received_by_user_id),

    CONSTRAINT fk_payments_assessment
        FOREIGN KEY (assessment_id) REFERENCES assessments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_payments_received_by
        FOREIGN KEY (received_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_payments_amount
        CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 9. PAYMENT EVENTS
-- Append-only history of what happened to a payment (created, voided,
-- confirmed, or a note). This keeps a financial audit trail.
-- ---------------------------------------------------------------------
CREATE TABLE payment_events (
    id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    payment_id           BIGINT UNSIGNED NOT NULL,
    event_type           ENUM('created', 'confirmed', 'voided', 'note') NOT NULL DEFAULT 'created',
    performed_by_user_id INT UNSIGNED NULL,
    notes                VARCHAR(255) NULL,
    created_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_payment_events_payment_created (payment_id, created_at),
    KEY idx_payment_events_performed_by (performed_by_user_id),

    CONSTRAINT fk_payment_events_payment
        FOREIGN KEY (payment_id) REFERENCES payments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_payment_events_user
        FOREIGN KEY (performed_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 10. RECEIPTS
-- One receipt per payment. Receipt numbers must be unique.
-- ---------------------------------------------------------------------
CREATE TABLE receipts (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    payment_id         BIGINT UNSIGNED NOT NULL,
    receipt_number     VARCHAR(50) NOT NULL,
    issued_by_user_id  INT UNSIGNED NULL,
    issued_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_receipts_payment (payment_id),
    UNIQUE KEY uq_receipts_number (receipt_number),
    KEY idx_receipts_issued_by (issued_by_user_id),
    KEY idx_receipts_issued_at (issued_at),

    CONSTRAINT fk_receipts_payment
        FOREIGN KEY (payment_id) REFERENCES payments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_receipts_issued_by
        FOREIGN KEY (issued_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 11. PERMITS
-- One exam permit per assessment. A permit is issued only after the
-- assessment is fully paid (enforced by the future payment service and
-- the default setting permit_requires_full_payment = 1).
-- ---------------------------------------------------------------------
CREATE TABLE permits (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    assessment_id      BIGINT UNSIGNED NOT NULL,
    permit_number      VARCHAR(50) NOT NULL,
    status             ENUM('issued', 'revoked', 'expired') NOT NULL DEFAULT 'issued',
    issued_by_user_id  INT UNSIGNED NULL,
    issued_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    valid_until        TIMESTAMP NULL DEFAULT NULL,
    remarks            VARCHAR(255) NULL,
    created_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_permits_assessment (assessment_id),
    UNIQUE KEY uq_permits_number (permit_number),
    KEY idx_permits_status_valid_until (status, valid_until),
    KEY idx_permits_issued_by (issued_by_user_id),

    CONSTRAINT fk_permits_assessment
        FOREIGN KEY (assessment_id) REFERENCES assessments (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_permits_issued_by
        FOREIGN KEY (issued_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 12. QR TOKENS
-- Only the SHA-256 hash is stored. The raw QR token is never saved in
-- the database. A permit may have multiple tokens over time, but each
-- hash is unique.
-- ---------------------------------------------------------------------
CREATE TABLE qr_tokens (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    permit_id  BIGINT UNSIGNED NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status     ENUM('active', 'used', 'revoked', 'expired') NOT NULL DEFAULT 'active',
    expires_at TIMESTAMP NOT NULL,
    used_at    TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_qr_tokens_hash (token_hash),
    KEY idx_qr_tokens_permit_status (permit_id, status),
    KEY idx_qr_tokens_expires_at (expires_at),

    CONSTRAINT fk_qr_tokens_permit
        FOREIGN KEY (permit_id) REFERENCES permits (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 13. SCAN LOGS
-- Append-only record of every QR scan attempt, including failed ones.
-- ---------------------------------------------------------------------
CREATE TABLE scan_logs (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    qr_token_id           BIGINT UNSIGNED NULL,
    token_hash_attempted  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    scanned_by_user_id    INT UNSIGNED NULL,
    result                ENUM('valid', 'invalid', 'expired', 'revoked', 'already_used') NOT NULL,
    ip_address            VARCHAR(45) NULL,
    user_agent            VARCHAR(255) NULL,
    notes                 VARCHAR(255) NULL,
    scanned_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_scan_logs_token (qr_token_id),
    KEY idx_scan_logs_hash (token_hash_attempted),
    KEY idx_scan_logs_scanned_by (scanned_by_user_id),
    KEY idx_scan_logs_result_time (result, scanned_at),

    CONSTRAINT fk_scan_logs_token
        FOREIGN KEY (qr_token_id) REFERENCES qr_tokens (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_scan_logs_scanned_by
        FOREIGN KEY (scanned_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 14. NOTIFICATIONS
-- Simple in-system messages for users.
-- ---------------------------------------------------------------------
CREATE TABLE notifications (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id    INT UNSIGNED NOT NULL,
    title      VARCHAR(150) NOT NULL,
    message    TEXT NOT NULL,
    type       VARCHAR(50) NOT NULL DEFAULT 'general',
    is_read    TINYINT(1) NOT NULL DEFAULT 0,
    read_at    TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_notifications_user_read_created (user_id, is_read, created_at),

    CONSTRAINT fk_notifications_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 15. AUDIT LOGS
-- Append-only record of important system actions.
-- ---------------------------------------------------------------------
CREATE TABLE audit_logs (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id      INT UNSIGNED NULL,
    action       VARCHAR(50) NOT NULL,
    entity_type  VARCHAR(50) NULL,
    entity_id    BIGINT UNSIGNED NULL,
    old_values   JSON NULL,
    new_values   JSON NULL,
    ip_address   VARCHAR(45) NULL,
    user_agent   VARCHAR(255) NULL,
    created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    KEY idx_audit_logs_user_created (user_id, created_at),
    KEY idx_audit_logs_entity (entity_type, entity_id),
    KEY idx_audit_logs_action (action),

    CONSTRAINT fk_audit_logs_user
        FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
-- 16. SETTINGS
-- Simple key/value settings used by the system.
-- ---------------------------------------------------------------------
CREATE TABLE settings (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    setting_key   VARCHAR(100) NOT NULL,
    setting_value TEXT NOT NULL,
    description   VARCHAR(255) NULL,
    created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    PRIMARY KEY (id),
    UNIQUE KEY uq_settings_key (setting_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- DEFAULT SETTINGS
-- =====================================================================
INSERT INTO settings (setting_key, setting_value, description) VALUES
    ('system_name', 'Digital Tuition Payment and QR Exam Permit System', 'Name shown in the system interface.'),
    ('currency_code', 'PHP', 'Currency used for assessments and payments.'),
    ('permit_requires_full_payment', '1', 'When 1, a permit may only be issued for a fully paid assessment.'),
    ('default_timezone', 'UTC', 'All timestamps are stored and processed in UTC.');

-- =====================================================================
-- PROTECTIVE TRIGGERS
-- Financial records, permit records, scan logs, and audit logs must not
-- be casually deleted. Void, cancel, revoke, or expire records instead.
-- Triggers are used in addition to ON DELETE RESTRICT foreign keys.
-- =====================================================================
DELIMITER $$

CREATE TRIGGER trg_assessments_block_delete
BEFORE DELETE ON assessments
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Assessments cannot be deleted. Cancel the assessment instead.';
END$$

CREATE TRIGGER trg_payments_block_delete
BEFORE DELETE ON payments
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Payments cannot be deleted. Void the payment instead.';
END$$

CREATE TRIGGER trg_payment_events_block_update
BEFORE UPDATE ON payment_events
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Payment events are append-only and cannot be updated.';
END$$

CREATE TRIGGER trg_payment_events_block_delete
BEFORE DELETE ON payment_events
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Payment events are append-only and cannot be deleted.';
END$$

CREATE TRIGGER trg_receipts_block_update
BEFORE UPDATE ON receipts
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Receipts are append-only and cannot be updated.';
END$$

CREATE TRIGGER trg_receipts_block_delete
BEFORE DELETE ON receipts
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Receipts cannot be deleted.';
END$$

CREATE TRIGGER trg_permits_block_delete
BEFORE DELETE ON permits
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Permits cannot be deleted. Revoke the permit instead.';
END$$

CREATE TRIGGER trg_qr_tokens_block_delete
BEFORE DELETE ON qr_tokens
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'QR tokens cannot be deleted. Revoke or expire the token instead.';
END$$

CREATE TRIGGER trg_scan_logs_block_update
BEFORE UPDATE ON scan_logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Scan logs are append-only and cannot be updated.';
END$$

CREATE TRIGGER trg_scan_logs_block_delete
BEFORE DELETE ON scan_logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Scan logs are append-only and cannot be deleted.';
END$$

CREATE TRIGGER trg_audit_logs_block_update
BEFORE UPDATE ON audit_logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Audit logs are append-only and cannot be updated.';
END$$

CREATE TRIGGER trg_audit_logs_block_delete
BEFORE DELETE ON audit_logs
FOR EACH ROW
BEGIN
    SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Audit logs are append-only and cannot be deleted.';
END$$

DELIMITER ;

-- =====================================================================
-- END OF SCHEMA
-- =====================================================================
