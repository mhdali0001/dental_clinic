-- خيار «وتد» ضمن تاج الأسنان (لبية + وتد + تاج من شاشة واحدة). التنفيذ مرة واحدة، وتكراره لا يضيف نسخة.
-- حدّد سعره ومراحله من حساب الإدارة: العلاجات والأسعار.
SET NAMES utf8mb4;

INSERT INTO treatment_options (treatment_type_code, option_code, name_ar, name_en, price, price_unit, display_order, is_active)
SELECT 'crown', 'post', 'وتد', 'Post', 0, 'tooth', 10, 1 FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM treatment_options WHERE name_ar = 'وتد');
