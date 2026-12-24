-- حساب سعر بعض الخيارات بالفك وليس بالسن (الجهاز الأكريلي)
-- price_unit: tooth = السعر × عدد الأسنان، jaw = السعر × عدد الفكوك التي تقع فيها الأسنان المحددة (1 أو 2).
-- تُغيَّر وحدة أي خيار من حساب الإدارة: العلاجات والأسعار > خيارات العلاج.
-- التنفيذ: مرة واحدة على كل قاعدة بيانات (phpMyAdmin أو mysql).

SET NAMES utf8mb4;

ALTER TABLE treatment_options
    ADD COLUMN price_unit ENUM('tooth', 'jaw') NOT NULL DEFAULT 'tooth' AFTER price;

-- إن كان الجهاز الأكريلي مسجلاً مسبقاً يُحوَّل إلى الحساب بالفك
UPDATE treatment_options SET price_unit = 'jaw' WHERE name_ar LIKE '%كريل%';

-- وإلا يُضاف بلا سعر (يُحدَّد من حساب الإدارة: العلاجات والأسعار)
INSERT IGNORE INTO treatment_types (code, name_ar, name_en, description_ar, description_en, icon_class, icon_color, display_order)
SELECT 'dentures', 'تعويضات متحركة', 'Removable Prosthodontics', 'أجهزة تعويض الأسنان المتحركة', 'Removable dental appliances', 'fas fa-teeth', 'text-pink-500', 11
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM treatment_options WHERE name_ar LIKE '%كريل%');

INSERT INTO treatment_options (treatment_type_code, option_code, name_ar, name_en, description_ar, price, price_unit, display_order)
SELECT 'dentures', 'acrylic_appliance', 'جهاز أكريلي', 'Acrylic Appliance', 'جهاز متحرك أكريلي، يُحسب سعره بالفك', 0, 'jaw', 1
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM (SELECT id FROM treatment_options WHERE name_ar LIKE '%كريل%') AS existing);
