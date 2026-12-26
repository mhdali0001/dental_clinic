-- إغلاق كل العلاجات التي تاريخها قبل 7/10/2026: العلاج مكتمل ومدفوع بالكامل.
-- خذ نسخة احتياطية من قاعدة البيانات قبل التنفيذ.
-- العلاجات الموقوفة (cancelled) لا تتغيّر. وتكرار التنفيذ لا يضيف دفعات مرتين.

SET NAMES utf8mb4;
SET @cutoff = '2026-10-07';

START TRANSACTION;

-- 1) دفعة بقيمة المتبقي لكل علاج قديم، بتاريخ العلاج نفسه.
--    المتبقي محسوب بقاعدة treatmentPaidAmounts(): الرصيد الزائد للمريض يُخصم أولاً (الأقدم فالأحدث).
INSERT INTO payments (patient_id, treatment_id, amount, payment_method, payment_date, notes, created_by)
SELECT patient_id, id, remaining, 'cash', TIMESTAMP(treatment_date, '12:00:00'), 'تسوية العلاجات السابقة', doctor_id
FROM (
    SELECT s.id, s.patient_id, s.doctor_id, s.treatment_date, s.status,
           s.due - LEAST(s.due, GREATEST(0, s.credit - s.older_due)) AS remaining
    FROM (
        SELECT a.id, a.patient_id, a.doctor_id, a.treatment_date, a.status,
               GREATEST(0, COALESCE(a.cost, 0) - (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.treatment_id = a.id)) AS due,
               (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.patient_id = a.patient_id)
               - (SELECT SUM(LEAST(COALESCE(b.cost, 0), (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.treatment_id = b.id)))
                  FROM treatments b WHERE b.patient_id = a.patient_id) AS credit,
               (SELECT COALESCE(SUM(GREATEST(0, COALESCE(o.cost, 0) - (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.treatment_id = o.id))), 0)
                FROM treatments o
                WHERE o.patient_id = a.patient_id
                  AND (o.treatment_date < a.treatment_date OR (o.treatment_date = a.treatment_date AND o.id < a.id))) AS older_due
        FROM treatments a
    ) s
) x
WHERE x.treatment_date < @cutoff
  AND NOT (x.status <=> 'cancelled')
  AND x.remaining > 0;

-- 2) العلاج وكل مراحله مكتملة، وحالة الدفع "مدفوع"
UPDATE treatments
-- دون CAST(... AS JSON) لأن MariaDB لا تدعمها. تُستبدل الصيغتان: MySQL تكتب مسافة بعد النقطتين، وMariaDB تحفظ نص PHP دونها.
SET treatment_stages =
        REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(CAST(treatment_stages AS CHAR),
            '"completed": false', '"completed": true'),
            '"completed":false', '"completed":true'),
            '"completedDate": null', CONCAT('"completedDate": "', treatment_date, '"')),
            '"completedDate":null', CONCAT('"completedDate":"', treatment_date, '"')),
            '"current": true', '"current": false'),
            '"current":true', '"current":false'),
    status = 'completed',
    completed_at = COALESCE(completed_at, TIMESTAMP(treatment_date, '12:00:00')),
    payment_status = IF(cost IS NULL, payment_status, 'paid'),
    updated_at = updated_at
WHERE treatment_date < @cutoff
  AND NOT (status <=> 'cancelled');

-- 3) متابعات هذه العلاجات المعلّقة تُعتبر منجزة
UPDATE follow_ups f
JOIN treatments t ON t.id = f.treatment_id
SET f.status = 'completed', f.completed_at = NOW()
WHERE t.treatment_date < @cutoff
  AND t.status = 'completed'
  AND f.status IN ('pending', 'rescheduled');

COMMIT;

-- للتأكد: يجب أن تكون النتيجة 0
SELECT COUNT(*) AS not_closed
FROM treatments
WHERE treatment_date < @cutoff
  AND NOT (status <=> 'cancelled')
  AND (NOT (status <=> 'completed') OR (cost IS NOT NULL AND NOT (payment_status <=> 'paid')));
