-- إعادة حساب حالة الدفع (payment_status) لكل العلاجات المسجلة سابقاً
-- السبب: كانت حالة كل علاج تُحسب من دفعاته وحدها، فيبقى "غير مدفوع" رغم وجود رصيد زائد للمريض من علاج آخر.
-- القاعدة نفسها في treatmentPaidAmounts() و updatePatientPaymentStatuses() في includes/functions.php:
--   تُخصم الدفعة من علاجها أولاً، ثم يُخصم الزائد من بقية علاجات المريض (الأقدم أولاً).
-- لا يغيّر أي دفعة أو تكلفة أو رصيد، بل حالة الدفع فقط.
-- التنفيذ: مرة واحدة على كل قاعدة بيانات (phpMyAdmin أو mysql)، بعد رفع الملفات الجديدة. وتكراره لا يضر.

SET NAMES utf8mb4;

UPDATE treatments t
JOIN (
    SELECT s.id,
           CASE
               WHEN s.cost IS NULL THEN IF(s.linked > 0, 'paid', 'unpaid')
               WHEN s.linked + GREATEST(0, s.credit - s.older_due) >= s.cost THEN 'paid'
               WHEN s.linked + GREATEST(0, s.credit - s.older_due) > 0 THEN 'partial'
               ELSE 'unpaid'
           END AS payment_status
    FROM (
        SELECT a.id, a.cost,
               -- دفعات العلاج نفسه
               (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.treatment_id = a.id) AS linked,
               -- رصيد المريض الزائد: كل دفعاته ناقص ما خُصم منها لعلاجاتها
               (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.patient_id = a.patient_id)
               - (SELECT SUM(LEAST(COALESCE(b.cost, 0), (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.treatment_id = b.id)))
                  FROM treatments b WHERE b.patient_id = a.patient_id) AS credit,
               -- المستحق على علاجات المريض الأقدم، وله الأولوية في الرصيد الزائد
               (SELECT COALESCE(SUM(GREATEST(0, COALESCE(o.cost, 0) - (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.treatment_id = o.id))), 0)
                FROM treatments o
                WHERE o.patient_id = a.patient_id
                  AND (o.treatment_date < a.treatment_date OR (o.treatment_date = a.treatment_date AND o.id < a.id))) AS older_due
        FROM treatments a
    ) s
) x ON x.id = t.id
SET t.payment_status = x.payment_status,
    t.updated_at = t.updated_at -- إعادة الحساب ليست تعديلاً على العلاج
WHERE NOT (t.payment_status <=> x.payment_status);
