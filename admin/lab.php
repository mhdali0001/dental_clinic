<?php
// طلبات المخبر: أُرسلت ← استُلمت ← سُلّمت للمريض
require __DIR__ . '/includes/admin_kit.php';

const LAB_STATUS = ['sent' => ['عند المخبر', 'is-blue'], 'received' => ['استُلمت', 'is-amber'], 'delivered' => ['رُكّبت للمريض', 'is-green'], 'cancelled' => ['ملغاة', '']];

handlePost([
    'save' => function () use ($me) {
        global $pdo;
        $id = (int)input('id');
        $patient = input('patient_id');
        $doctor = (int)input('doctor_id');
        if (!ctype_digit($patient) || !value("SELECT COUNT(*) FROM patients WHERE id = ? AND status <> 'deleted'", [$patient])) throw new FormError('اختر المريض من القائمة');
        if (!value("SELECT COUNT(*) FROM users WHERE id = ? AND role = 'doctor'", [$doctor])) throw new FormError('اختر الطبيب');
        $data = [(int)$patient, $doctor, required('lab_name', 'المخبر', 100), required('work_type', 'نوع العمل', 100), input('teeth', 100) ?: null, input('shade', 20) ?: null,
                 dateInput('sent_date', 'الإرسال'), dateInput('due_date', 'الموعد المتوقع', true), amount('cost', 'الكلفة', true), input('notes', 500) ?: null];
        if ($data[7] !== null && $data[7] < $data[6]) throw new FormError('الموعد المتوقع قبل تاريخ الإرسال');
        if ($id) {
            if (!value('SELECT COUNT(*) FROM lab_orders WHERE id = ?', [$id])) throw new FormError('الطلب غير موجود');
            query('UPDATE lab_orders SET patient_id = ?, doctor_id = ?, lab_name = ?, work_type = ?, teeth = ?, shade = ?, sent_date = ?, due_date = ?, cost = ?, notes = ? WHERE id = ?', [...$data, $id]);
            logAdmin('update', 'lab_orders', $id, "تعديل طلب مخبر: {$data[3]} ({$data[2]})");
            return 'تم تعديل الطلب';
        }
        query('INSERT INTO lab_orders (patient_id, doctor_id, lab_name, work_type, teeth, shade, sent_date, due_date, cost, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [...$data, $me]);
        logAdmin('create', 'lab_orders', $pdo->lastInsertId(), "طلب مخبر: {$data[3]} ({$data[2]})");
        return 'تم تسجيل الطلب';
    },
    'status' => function () {
        $o = row('SELECT id, work_type, status FROM lab_orders WHERE id = ?', [(int)input('id')]) ?: throw new FormError('الطلب غير موجود');
        $to = input('to');
        // الانتقالات المسموحة فقط
        $allowed = ['sent' => ['received', 'cancelled'], 'received' => ['delivered', 'sent'], 'delivered' => ['received'], 'cancelled' => ['sent']];
        if (!in_array($to, $allowed[$o['status']] ?? [], true)) throw new FormError('لا يمكن هذا التغيير');
        $dates = ['sent' => 'received_date = NULL, delivered_date = NULL', 'received' => 'received_date = COALESCE(received_date, CURDATE()), delivered_date = NULL',
                  'delivered' => 'delivered_date = CURDATE()', 'cancelled' => 'received_date = NULL'];
        query("UPDATE lab_orders SET status = ?, {$dates[$to]} WHERE id = ?", [$to, $o['id']]);
        logAdmin('update', 'lab_orders', $o['id'], "{$o['work_type']}: " . LAB_STATUS[$to][0]);
        return 'تم تحديث حالة الطلب';
    },
]);

$status = textParam('status') ?: 'open';
$search = textParam('search');
$params = [];
$where = [searchCondition($search, ['p.name', 'o.lab_name', 'o.work_type'], $params)];
if ($status === 'open') $where[] = "o.status IN ('sent', 'received')";
elseif ($status === 'late') $where[] = "o.status = 'sent' AND o.due_date < CURDATE()";
elseif (isset(LAB_STATUS[$status])) { $where[] = 'o.status = ?'; $params[] = $status; }
$orders = rows('SELECT o.*, p.name AS patient_name, u.full_name AS doctor_name FROM lab_orders o
                JOIN patients p ON p.id = o.patient_id LEFT JOIN users u ON u.id = o.doctor_id
                WHERE ' . implode(' AND ', $where) . " ORDER BY (o.status = 'sent') DESC, o.due_date IS NULL, o.due_date, o.id DESC LIMIT 300", $params);
$sum = row("SELECT SUM(status = 'sent') AS sent, SUM(status = 'sent' AND due_date < CURDATE()) AS late, SUM(status = 'received') AS received,
                   SUM(IF(status <> 'cancelled' AND sent_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01'), cost, 0)) AS month_cost FROM lab_orders");
$counts = array_column(rows('SELECT status, COUNT(*) AS n FROM lab_orders GROUP BY status'), 'n', 'status');
$chips = ['open' => ['المفتوحة', ($counts['sent'] ?? 0) + ($counts['received'] ?? 0)], 'late' => ['المتأخرة', (int)$sum['late']]];
foreach (LAB_STATUS as $k => $s) $chips[$k] = [$s[0], $counts[$k] ?? 0];
$chips['all'] = ['الكل', array_sum($counts)];
$patients = rows("SELECT id, name, phone FROM patients WHERE status = 'active' ORDER BY name");
$doctors = rows("SELECT id, full_name FROM users WHERE role = 'doctor' AND is_active = 1 ORDER BY full_name");
$labs = query('SELECT DISTINCT lab_name FROM lab_orders ORDER BY lab_name')->fetchAll(PDO::FETCH_COLUMN);

pageStart('طلبات المخبر', 'fas fa-flask', 'التيجان والجسور والأجهزة المرسلة للمخبر', 'clinic');
echo '<section class="fin-kpis">';
kpi('عند المخبر', (int)$sum['sent'], 'بانتظار الاستلام', '', 'paper-plane');
kpi('متأخرة', (int)$sum['late'], 'تجاوزت موعدها', $sum['late'] ? 'is-due' : 'is-good', 'clock');
kpi('بانتظار التركيب', (int)$sum['received'], 'استُلمت ولم تُركَّب', 'is-warn', 'tooth');
kpi('كلفة هذا الشهر', money($sum['month_cost']), 'تدخل في المصروفات تلقائياً', '', 'coins');
echo '</section>';
?>
<section class="fin-card">
    <?php cardHead('الطلبات', 'flask', count($orders), dialogButton('labDialog', icon('plus') . ' طلب جديد', ['sent_date' => date('Y-m-d')], 'ak-btn is-primary')); ?>
    <nav class="ak-chips" aria-label="تصفية حسب الحالة">
        <?php foreach ($chips as $k => [$label, $n]): ?>
            <a href="?<?= e(http_build_query(['status' => $k, 'search' => $search])) ?>" class="<?= $status === (string)$k ? 'on' : '' ?>"><?= $label ?> <b><?= (int)$n ?></b></a>
        <?php endforeach; ?>
    </nav>
    <form method="GET" class="fin-filters ak-toolbar">
        <input type="hidden" name="status" value="<?= e($status) ?>">
        <label>بحث <input type="search" name="search" value="<?= e($search) ?>" placeholder="المريض، المخبر، العمل"></label>
        <button type="submit"><?= icon('search') ?> بحث</button>
    </form>
    <div class="fin-table"><table>
        <thead><tr><th>المريض</th><th>العمل</th><th>المخبر</th><th>أُرسل</th><th>المتوقع</th><th>الكلفة</th><th>الحالة</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($orders as $o): $late = $o['status'] === 'sent' && $o['due_date'] && $o['due_date'] < date('Y-m-d'); ?>
            <tr class="<?= $late ? 'is-alert' : '' ?>">
                <td><?= person($o['patient_name'], (string)$o['doctor_name']) ?></td>
                <td class="wrap"><?= e($o['work_type']) ?><small><?= e(implode(' · ', array_filter([$o['teeth'] ? 'الأسنان: ' . $o['teeth'] : '', $o['shade'] ? 'اللون: ' . $o['shade'] : '', $o['notes']]))) ?></small></td>
                <td><?= e($o['lab_name']) ?></td>
                <td><?= dmy($o['sent_date']) ?></td>
                <td><?= $late ? '<span class="ak-tag is-red">متأخر: ' . dmy($o['due_date']) . '</span>' : dmy($o['due_date']) ?></td>
                <td><?= money($o['cost']) ?></td>
                <td><span class="ak-tag is-dot <?= LAB_STATUS[$o['status']][1] ?>"><?= LAB_STATUS[$o['status']][0] ?></span></td>
                <td><div class="ak-actions">
                    <?php
                    if ($o['status'] === 'sent') echo actionButton('status', ['id' => $o['id'], 'to' => 'received'], 'استلام', 'ak-btn is-small is-primary');
                    if ($o['status'] === 'received') echo actionButton('status', ['id' => $o['id'], 'to' => 'delivered'], 'تم التركيب', 'ak-btn is-small is-primary');
                    if ($o['status'] === 'received') echo actionButton('status', ['id' => $o['id'], 'to' => 'sent'], 'إعادة للمخبر', 'ak-btn is-small', 'إعادة العمل إلى المخبر؟');
                    echo dialogButton('labDialog', icon('pen'), array_intersect_key($o, array_flip(['id', 'patient_id', 'doctor_id', 'lab_name', 'work_type', 'teeth', 'shade', 'sent_date', 'due_date', 'notes'])) + ['cost' => num($o['cost'])], 'ak-btn is-small is-icon', 'تعديل');
                    if ($o['status'] === 'sent') echo actionButton('status', ['id' => $o['id'], 'to' => 'cancelled'], icon('ban'), 'ak-btn is-small is-icon is-danger', 'إلغاء هذا الطلب؟', 'إلغاء الطلب');
                    ?>
                </div></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$orders) emptyRow(8, 'flask', 'لا توجد طلبات هنا', 'سجّل ما ترسله للمخبر لتتابع موعد استلامه'); ?>
        </tbody>
    </table></div>
</section>

<?php dialogStart('labDialog', 'save', 'flask', 'طلب مخبر جديد', 'تعديل الطلب'); ?>
    <input type="hidden" name="id" data-record>
    <div class="ak-fields">
        <label>المريض <select name="patient_id" required><option value="">اختر…</option><?php foreach ($patients as $p): ?><option value="<?= $p['id'] ?>"><?= e($p['name'] . ' — ' . $p['phone']) ?></option><?php endforeach; ?></select></label>
        <label>الطبيب <select name="doctor_id" required><?php foreach ($doctors as $d): ?><option value="<?= $d['id'] ?>"><?= e($d['full_name']) ?></option><?php endforeach; ?></select></label>
        <label>المخبر <input name="lab_name" maxlength="100" required list="labNames"></label>
        <label>نوع العمل <input name="work_type" maxlength="100" required list="workTypes"></label>
        <label>أرقام الأسنان <input name="teeth" maxlength="100" dir="ltr" placeholder="14, 15, 16"></label>
        <label>اللون <input name="shade" maxlength="20" dir="ltr" placeholder="A2"></label>
        <label>تاريخ الإرسال <input type="date" name="sent_date" required></label>
        <label>الموعد المتوقع <input type="date" name="due_date"></label>
        <label>الكلفة (ل.س) <input name="cost" inputmode="decimal" data-money></label>
        <label class="full">ملاحظات <textarea name="notes" maxlength="500" rows="2"></textarea></label>
    </div>
    <datalist id="labNames"><?php foreach ($labs as $l): ?><option value="<?= e($l) ?>"><?php endforeach; ?></datalist>
    <datalist id="workTypes"><?php foreach (['تاج خزف', 'تاج زيركون', 'جسر', 'جهاز متحرك كامل', 'جهاز متحرك جزئي', 'فينير', 'وتد وقلب', 'واقي ليلي'] as $w): ?><option value="<?= $w ?>"><?php endforeach; ?></datalist>
<?php dialogEnd();
pageEnd();
