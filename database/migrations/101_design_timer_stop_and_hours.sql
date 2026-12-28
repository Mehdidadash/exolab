-- 101_design_timer_stop_and_hours.sql
-- توقف تایمر طراحی توسط کارمند/لابراتوار + ساعت مهلت قابل‌ویرایش در تایمر جدید
ALTER TABLE `cases`
    ADD COLUMN IF NOT EXISTS `design_timer_stopped_at` DATETIME NULL,
    ADD COLUMN IF NOT EXISTS `design_timer_stop_reason` VARCHAR(30) NULL,
    ADD COLUMN IF NOT EXISTS `design_timer_stop_note` VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS `design_timer_stopped_by` INT NULL;

ALTER TABLE `case_design_timer_resets`
    ADD COLUMN IF NOT EXISTS `hours_override` SMALLINT NULL;
