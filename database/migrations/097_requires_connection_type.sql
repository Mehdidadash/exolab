-- 097_requires_connection_type.sql
-- پرچم مستقلِ «نیازمند انتخاب نحوهٔ اتصال» روی خدمات (site_prices)
-- تا فیلد «نوع اتصال» در فرم کیس برای هر خدمتی که لازم دارد نمایش داده شود.

ALTER TABLE `site_prices`
  ADD COLUMN IF NOT EXISTS `requires_connection_type` TINYINT(1) NOT NULL DEFAULT 0 AFTER `requires_fixture_type`;

-- حفظ رفتار قبلی: خدماتی که پیش‌تر نیازمند «نوع اسکن‌بادی» بودند، «نوع اتصال» هم داشتند.
UPDATE `site_prices`
SET `requires_connection_type` = 1
WHERE `requires_scan_body` = 1 AND `requires_connection_type` = 0;
