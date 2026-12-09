-- Phase 2 (additive): per-exam-session QR scan support.
-- Safe for existing databases: creates new tables and adds one nullable column to scan_logs.
-- No DROP/ALTER of existing data rows. No deletion of existing records.
-- Back up the real database before applying to a non-disposable environment.

CREATE TABLE IF NOT EXISTS exam_sessions (
    id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    examination_period_id INT UNSIGNED NOT NULL,
    session_name          VARCHAR(150) NOT NULL,
    exam_date             DATE NULL,
    start_time            TIME NULL,
    end_time              TIME NULL,
    is_active             TINYINT(1) NOT NULL DEFAULT 1,
    created_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at            TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_exam_sessions_period_active (examination_period_id, is_active),
    KEY idx_exam_sessions_period_date (examination_period_id, exam_date),
    CONSTRAINT fk_exam_sessions_period
        FOREIGN KEY (examination_period_id) REFERENCES examination_periods (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_exam_sessions_time
        CHECK (start_time IS NULL OR end_time IS NULL OR end_time >= start_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS exam_session_scans (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    exam_session_id    BIGINT UNSIGNED NOT NULL,
    permit_id          BIGINT UNSIGNED NOT NULL,
    qr_token_id        BIGINT UNSIGNED NULL,
    scanned_by_user_id INT UNSIGNED NULL,
    scanned_at         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_exam_session_scans_session_permit (exam_session_id, permit_id),
    KEY idx_exam_session_scans_permit (permit_id),
    KEY idx_exam_session_scans_token (qr_token_id),
    KEY idx_exam_session_scans_scanned_by (scanned_by_user_id),
    CONSTRAINT fk_exam_session_scans_session
        FOREIGN KEY (exam_session_id) REFERENCES exam_sessions (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_exam_session_scans_permit
        FOREIGN KEY (permit_id) REFERENCES permits (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_exam_session_scans_token
        FOREIGN KEY (qr_token_id) REFERENCES qr_tokens (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_exam_session_scans_user
        FOREIGN KEY (scanned_by_user_id) REFERENCES users (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add nullable exam_session_id to scan_logs for session-aware audit (backward compatible).
SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'scan_logs' AND COLUMN_NAME = 'exam_session_id'
);
SET @ddl := IF(@col_exists = 0,
    'ALTER TABLE scan_logs ADD COLUMN exam_session_id BIGINT UNSIGNED NULL AFTER qr_token_id, ADD KEY idx_scan_logs_session (exam_session_id), ADD CONSTRAINT fk_scan_logs_session FOREIGN KEY (exam_session_id) REFERENCES exam_sessions (id) ON UPDATE CASCADE ON DELETE RESTRICT',
    'SELECT 1'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
