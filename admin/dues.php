<?php
// مستحقات الأطباء الشهرية: نسبة من المقبوض، أو من قيمة العلاج، أو راتب ثابت
require __DIR__ . '/includes/admin_kit.php';

const CONTRACTS = ['collected' => 'نسبة من المقبوض', 'value' => 'نسبة من قيمة العلاج', 'salary' => 'راتب شهري ثابت'];

// مستحقات شهر YYYY-MM لكل طبيب
function monthDues($month) {
    $from = "$month-01";
    $to = date('Y-m-t', strtotime($from));
    $sums = fn($sql) => array_column(rows($sql, [$from, $to]), 'total', 'doctor_id');
    $collected = $sums('SELECT t.doctor_id, SUM(p.amount) AS total FROM payments p JOIN treatments t ON t.id = p.treatment_id
                        WHERE p.payment_date >= ? AND p.payment_date < DATE_ADD(?, INTERVAL 1 DAY) GROUP BY t.doctor_id');
    $value = $sums("SELECT doctor_id, SUM(cost) AS total FROM treatments WHERE treatment_date BETWEEN ? AND ? AND NOT (status <=> 'cancelled') GROUP BY doctor_id");
    $lab = $sums("SELECT doctor_id, SUM(cost) AS total FROM lab_orders WHERE sent_date BETWEEN ? AND ? AND status <> 'cancelled' GROUP BY doctor_id");
    $paid = array_column(rows('SELECT doctor_id, SUM(amount) AS total FROM expenses WHERE dues_month = ? AND deleted_at IS NULL GROUP BY doctor_id', [$month]), 'total', 'doctor_id');

    $list = [];
    foreach (rows("SELECT u.id, u.full_name, u.is_active, c.type, c.rate, c.deduct_lab FROM users u LEFT JOIN doctor_contracts c ON c.doctor_id = u.id
                   WHERE u.role = 'doctor' ORDER BY u.full_name") as $d) {
        $id = $d['id'];
        $d['collected'] = (float)($collected[$id] ?? 0);
        $d['value'] = (float)($value[$id] ?? 0);
        $d['lab'] = (float)($lab[$id] ?? 0);
        $d['paid'] = (float)($paid[$id] ?? 0);
        if (!$d['is_active'] && !$d['collected'] && !$d['value'] && !$d['paid']) continue;
        $d['due'] = null;
        if ($d['type'] === 'salary') $d['due'] = (float)$d['rate'];
        elseif ($d['type']) $d['due'] = round(max(0, $d[$d['type']] - ($d['deduct_lab'] ? $d['lab'] : 0)) * $d['rate'] / 100, 2);
        $d['left'] = $d['due'] === null ? null : round($d['due'] - $d['paid'], 2);
        $list[] = $d;
    }
    return $list;
}

$month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', textParam('month')) ? textParam('month') : date('Y-m');

handlePost([
    'contract' => function () {
        $doctor = row("SELECT id, full_name FROM users WHERE id = ? AND role = 'doctor'", [(int)input('doctor_id')]) ?: throw new FormError('الطبيب غير موجود');
        $type = choice('type', CONTRACTS, 'طريقة الحساب');
        $rate = amount('rate', $type === 'salary' ? 'الراتب' : 'النسبة');
        if ($type !== 'salary' && $rate > 100) throw new FormError('النسبة لا تتجاوز 100%');
        $lab = $type !== 'salary' && !empty($_POST['deduct_lab']) ? 1 : 0;
        query('INSERT INTO doctor_contracts (doctor_id, type, rate, deduct_lab) VALUES (?, ?, ?, ?)
               ON DUPLICATE KEY UPDATE type = VALUES(type), rate = VALUES(rate), deduct_lab = VALUES(deduct_lab)', [$doctor['id'], $type, $rate, $lab]);
        logAdmin('update', 'doctor_contracts', $doctor['id'], "اتفاق {$doctor['full_name']}: " . CONTRACTS[$type] . ' ' . num($rate) . ($type === 'salary' ? '' : '%'));
        return 'تم حفظ الاتفاق';
    },
    'pay' => function () use ($month, $me) {
        global $pdo;
        $id = (int)input('doctor_id');
        $sum = amount('amount', 'المبلغ');
        $method = choice('payment_method', PAYMENT_METHODS, 'طريقة الدفع');
        if ($month > date('Y-m')) throw new FormError('لا يُصرف عن شهر لم يبدأ');
        $pdo->beginTransaction();
        try {
            // قفل الاتفاق يمنع صرفين متزامنين يتجاوزان المستحق
            row('SELECT doctor_id FROM doctor_contracts WHERE doctor_id = ? FOR UPDATE', [$id]) ?: throw new FormError('حدّد اتفاق الطبيب أولاً');
            $d = current(array_filter(monthDues($month), fn($d) => (int)$d['id'] === $id)) ?: throw new FormError('الطبيب غير موجود');
            if ($sum > $d['left'] + 0.001) throw new FormError('المبلغ أكبر من المتبقي (' . money(max(0, $d['left'])) . ')');
            query("INSERT INTO expenses (category, description, amount, expense_date, payment_method, vendor, doctor_id, dues_month, created_by)
                   VALUES ('doctor_dues', ?, ?, CURDATE(), ?, ?, ?, ?, ?)", ["مستحقات {$d['full_name']} عن $month", $sum, $method, $d['full_name'], $id, $month, $me]);
            logAdmin('create', 'expenses', $pdo->lastInsertId(), "صرف مستحقات {$d['full_name']} عن $month: " . money($sum));
            $pdo->commit();
        } catch (Exception $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        return 'تم الصرف وتسجيله في المصروفات';
    },
]);

$doctors = monthDues($month);
pageStart('مستحقات الأطباء', 'fas fa-hand-holding-usd', 'حساب وصرف المستحقات الشهرية', 'financial');
?>
<div class="fin-print-head"><h1>EDSM — مستحقات الأطباء</h1><p>عن شهر <?= e($month) ?></p></div>
<section class="fin-card no-print">
    <form method="GET" class="fin-filters">
        <label>الشهر <input type="month" name="month" value="<?= e($month) ?>" max="<?= date('Y-m') ?>"></label>
        <button type="submit"><i class="fas fa-filter"></i> عرض</button>
        <button type="button" class="ak-btn is-pdf" onclick="window.print()"><?= icon('file-pdf') ?> PDF</button>
    </form>
</section>
<section class="fin-kpis">
<?php
kpi('المتبقي للصرف', money(array_sum(array_map(fn($d) => max(0, (float)$d['left']), $doctors))), 'عن ' . $month, 'is-main', 'wallet');
kpi('المستحق', money(array_sum(array_column($doctors, 'due'))), 'حسب الاتفاقات', 'is-warn', 'file-signature');
kpi('المصروف', money(array_sum(array_column($doctors, 'paid'))), 'دُفع للأطباء', 'is-good', 'check-circle');
kpi('المقبوض من علاجاتهم', money(array_sum(array_column($doctors, 'collected'))), 'خلال الشهر', '', 'coins');
?>
</section>
<section class="fin-card">
    <?php cardHead('الأطباء', 'user-md', count($doctors)); ?>
    <div class="fin-table"><table>
        <thead><tr><th>الطبيب</th><th>الاتفاق</th><th>المقبوض</th><th>قيمة العلاجات</th><th>المخبر</th><th>المستحق</th><th>المصروف</th><th>المتبقي</th><th class="no-print"></th></tr></thead>
        <tbody>
        <?php foreach ($doctors as $d): ?>
            <tr>
                <td><?= person($d['full_name'], $d['is_active'] ? '' : 'حساب معطّل') ?></td>
                <td><?php if ($d['type']): ?><?= CONTRACTS[$d['type']] ?><small><?= $d['type'] === 'salary' ? money($d['rate']) : num($d['rate']) . '%' . ($d['deduct_lab'] ? ' بعد خصم المخبر' : '') ?></small><?php else: ?><span class="ak-tag is-amber">لم يُحدَّد</span><?php endif; ?></td>
                <td><?= money($d['collected']) ?></td>
                <td><?= money($d['value']) ?></td>
                <td><?= money($d['lab']) ?></td>
                <td><span class="ak-money"><?= $d['due'] === null ? '—' : money($d['due']) ?></span></td>
                <td><?= money($d['paid']) ?><?= $d['due'] > 0 ? miniBar($d['paid'] / $d['due'] * 100, 'is-green') : '' ?></td>
                <td><?php if ($d['left'] === null): ?>—<?php elseif ($d['left'] > 0): ?><span class="ak-tag is-dot is-red"><?= money($d['left']) ?></span><?php elseif ($d['left'] < 0): ?><span class="ak-tag is-amber">زيادة <?= money(-$d['left']) ?></span><?php else: ?><span class="ak-tag is-green">مسدّد</span><?php endif; ?></td>
                <td class="no-print"><div class="ak-actions">
                    <?= dialogButton('contractDialog', icon('file-signature') . ' الاتفاق', ['doctor_id' => $d['id'], 'type' => $d['type'] ?: 'collected', 'rate' => $d['type'] ? num($d['rate']) : '', 'deduct_lab' => $d['deduct_lab']], 'ak-btn is-small') ?>
                    <?php if ($d['left'] > 0) echo dialogButton('payDialog', icon('money-bill-wave') . ' صرف', ['doctor_id' => $d['id'], 'amount' => num($d['left'])], 'ak-btn is-small is-primary'); ?>
                </div></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$doctors) emptyRow(9, 'user-md', 'لا يوجد أطباء', 'أضف طبيباً من «المستخدمون»'); ?>
        </tbody>
    </table></div>
</section>

<?php dialogStart('contractDialog', 'contract', 'file-signature', 'اتفاق الطبيب'); ?>
    <input type="hidden" name="doctor_id" data-record>
    <div class="ak-fields">
        <label>طريقة الحساب <select name="type"><?php foreach (CONTRACTS as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></label>
        <label>النسبة % أو الراتب <input name="rate" inputmode="decimal" data-money required></label>
        <label class="full check"><input type="checkbox" name="deduct_lab" value="1"> خصم كلفة المخبر قبل حساب النسبة</label>
    </div>
    <p class="ak-callout" style="margin:14px 0 0"><?= icon('info-circle') ?><span>يُطبَّق الاتفاق على كل الشهور المعروضة، وما صُرف سابقاً لا يتغير.</span></p>
<?php dialogEnd();
dialogStart('payDialog', 'pay', 'money-bill-wave', 'صرف مستحقات ' . $month); ?>
    <input type="hidden" name="doctor_id" data-record>
    <div class="ak-fields">
        <label>المبلغ (ل.س) <input name="amount" inputmode="decimal" data-money required></label>
        <label>طريقة الدفع <select name="payment_method"><?php foreach (PAYMENT_METHODS as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></label>
    </div>
<?php dialogEnd('تأكيد الصرف');
pageEnd();
