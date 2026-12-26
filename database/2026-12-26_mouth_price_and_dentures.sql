-- وحدة سعر «للفم كاملاً» (تقليح/إزالة جير)، وحساب التعويضات المتحركة بالفك
-- التنفيذ: مرة واحدة على كل قاعدة بيانات (phpMyAdmin أو mysql)، بعد ملف 2026-12-24_jaw_pricing.sql.
-- راجع أسعار هذه الخيارات بعده من حساب الإدارة: العلاجات والأسعار (السعر يصبح للفم كله وليس للسن).

SET NAMES utf8mb4;

ALTER TABLE treatment_options MODIFY price_unit ENUM('tooth', 'jaw', 'mouth') NOT NULL DEFAULT 'tooth';

UPDATE treatment_options SET price_unit = 'jaw' WHERE treatment_type_code = 'dentures';

UPDATE treatment_options SET price_unit = 'mouth' WHERE name_ar LIKE '%الجير%' OR name_ar LIKE '%تقليح%';
