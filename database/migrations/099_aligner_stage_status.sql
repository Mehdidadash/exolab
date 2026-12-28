-- 099_aligner_stage_status.sql
-- وضعیت مراحل ساخت الاینر شفاف برای هر مرحله از هر فک
-- (ارسال به ساخت / ارسال به وکیوم / تحویل شد / تکرار ساخت)
CREATE TABLE IF NOT EXISTS `case_aligner_stage_status` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `case_id` INT NOT NULL,
    `jaw` ENUM('upper','lower') NOT NULL,
    `stage_no` SMALLINT NOT NULL,
    `status` VARCHAR(30) NOT NULL,
    `note` VARCHAR(255) NULL,
    `updated_by` INT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cass_stage` (`case_id`, `jaw`, `stage_no`),
    KEY `idx_cass_case` (`case_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
