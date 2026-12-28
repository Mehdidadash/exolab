-- 100_design_timer_and_family_coverage.sql
-- چرخه‌های ریست/تایمر مجدد طراحی + پوشش طراحی بین کیس اصلی و زیرمجموعه‌ها
CREATE TABLE IF NOT EXISTS `case_design_timer_resets` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `case_id` INT NOT NULL,
    `started_at` DATETIME NOT NULL,
    `note` VARCHAR(255) NULL,
    `created_by` INT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_cdtr_case_time` (`case_id`, `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `case_design_coverages` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `case_id` INT NOT NULL,
    `source_case_id` INT NOT NULL,
    `design_file_id` INT NULL,
    `uploaded_at` DATETIME NOT NULL,
    `created_by` INT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_cdc_case_file` (`case_id`, `design_file_id`),
    KEY `idx_cdc_case_time` (`case_id`, `uploaded_at`),
    KEY `idx_cdc_source` (`source_case_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- تیک «طراحی این کیس شامل کیس اصلی/زیرمجموعه‌ها هم هست»
ALTER TABLE `cases` ADD COLUMN IF NOT EXISTS `design_covers_family` TINYINT(1) NOT NULL DEFAULT 0;
