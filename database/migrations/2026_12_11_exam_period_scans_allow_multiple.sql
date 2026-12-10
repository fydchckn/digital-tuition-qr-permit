-- Additive/safe migration: allow unlimited successful scans per permit per examination period.
-- Drops the old unique constraint (if present) and keeps a non-unique lookup index.
-- No tables/columns dropped. Historical scan rows preserved.

SET @idx_exists := (
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'exam_period_scans' AND index_name = 'uq_exam_period_scans_period_permit'
);
SET @ddl := IF(@idx_exists > 0,
    'ALTER TABLE exam_period_scans DROP INDEX uq_exam_period_scans_period_permit, ADD INDEX idx_exam_period_scans_period_permit (examination_period_id, permit_id)',
    'SELECT 1'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Ensure non-unique lookup index exists when unique was never created.
SET @idx2_exists := (
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = 'exam_period_scans' AND index_name = 'idx_exam_period_scans_period_permit'
);
SET @ddl2 := IF(@idx2_exists = 0,
    'ALTER TABLE exam_period_scans ADD INDEX idx_exam_period_scans_period_permit (examination_period_id, permit_id)',
    'SELECT 1'
);
PREPARE stmt2 FROM @ddl2;
EXECUTE stmt2;
DEALLOCATE PREPARE stmt2;
