-- ملاحظة الكلفة المتفق عليها مع المريض لحالات إعادة التأهيل
-- نص للاطلاع فقط: لا يدخل في تكلفة العلاج ولا في رصيد المريض.
-- التنفيذ: مرة واحدة على كل قاعدة بيانات (phpMyAdmin أو mysql)، قبل رفع الملفات الجديدة.

SET NAMES utf8mb4;

ALTER TABLE treatments
    ADD COLUMN agreed_cost_note VARCHAR(500) NULL COMMENT 'الكلفة المتفق عليها (إعادة التأهيل)' AFTER cost;
