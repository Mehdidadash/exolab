-- 102_design_delay_waiver.sql
-- صفر کردن تأخیر طراحی توسط مدیر شعبه یا ادمین
ALTER TABLE `cases`
    ADD COLUMN IF NOT EXISTS `design_delay_waived_at` DATETIME NULL,
    ADD COLUMN IF NOT EXISTS `design_delay_waived_by` INT NULL,
    ADD COLUMN IF NOT EXISTS `design_delay_waived_note` VARCHAR(255) NULL;
