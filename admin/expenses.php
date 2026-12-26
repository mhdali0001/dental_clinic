<?php
// المصروفات وصافي الربح. كلفة المخبر تُحتسب تلقائياً من طلبات المخبر (فلا تُدخل هنا مرة ثانية)
require __DIR__ . '/includes/admin_kit.php';
require __DIR__ . '/includes/expense_types.php';

handlePost([
    'save' => function () use ($me) {
        $id = (int)input('id');
        $data = [
            choice('category', EXPENSE_CATEGORIES, 'التصنيف'),
            required('description', 'البيان'),
            amount('amount', 'المبلغ'),
            dateInput('expense_date', 'التاريخ'),
            choice('payment_method', PAYMENT_METHODS, 'طريقة الدفع'),
            input('vendor', 100) ?: null,
        ];
        if ($data[3] > date('Y-m-d')) throw new FormError('تاريخ المصروف لا يكون في المستقبل');
        if ($id) {
            if (!value('SELECT COUNT(*) FROM expenses WHERE id = ? AND deleted_at IS NULL AND doctor_id IS NULL', [$id])) throw new FormError('لا يمكن تعديل هذا السجل');
            query('UPDATE expenses SET category = ?, description = ?, amount = ?, expense_date = ?, payment_method = ?, vendor = ? WHERE id = ?', [...$data, $id]);
            logAdmin('update', 'expenses', $id, "تعديل مصروف: {$data[1]} (" . money($data[2]) . ')');
            return 'تم تعديل المصروف';
        }
        global $pdo;
        query('INSERT INTO expenses (category, description, amount, expense_date, payment_method, vendor, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)', [...$data, $me]);
        logAdmin('create', 'expenses', $pdo->lastInsertId(), "مصروف: {$data[1]} (" . money($data[2]) . ')');
        return 'تمت إضافة المصروف';
    },
    'delete' => function () {
        $x = row('SELECT id, description, amount FROM expenses WHERE id = ? AND deleted_at IS NULL', [(int)input('id')]) ?: throw new FormError('السجل غير موجود');
        query('UPDATE expenses SET deleted_at = NOW() WHERE id = ?', [$x['id']]);
        logAdmin('delete', 'expenses', $x['id'], "حذف مصروف: {$x['description']} (" . money($x['amount']) . ')');
        return 'تم حذف المصروف';
    },
]);

[$from, $to] = periodParams();
$category = isset(EXPENSE_CATEGORIES[$_GET['category'] ?? '']) ? $_GET['category'] : '';
$all = rows('SELECT x.*, u.full_name AS by_name FROM expenses x LEFT JOIN users u ON u.id = x.created_by
             WHERE x.deleted_at IS NULL AND x.expense_date BETWEEN ? AND ? ORDER BY x.expense_date DESC, x.id DESC', [$from, $to]);
$list = $category ? array_values(array_filter($all, fn($x) => $x['category'] === $category)) : $all;

if (($_GET['export'] ?? '') === 'csv') {
    sendCsv('expenses', ['التاريخ', 'التصنيف', 'البيان', 'المورّد', 'طريقة الدفع', 'المبلغ'], array_map(fn($x) =>
        [$x['expense_date'], EXPENSE_CATEGORIES[$x['category']] ?? $x['category'], $x['description'], (string)$x['vendor'], PAYMENT_METHODS[$x['payment_method']] ?? '', (float)$x['amount']], $list));
}

$by_category = [];
foreach ($all as $x) $by_category[$x['category']] = ($by_category[$x['category']] ?? 0) + $x['amount'];
$lab = (float)value("SELECT COALESCE(SUM(cost), 0) FROM lab_orders WHERE status <> 'cancelled' AND sent_date BETWEEN ? AND ?", [$from, $to]);
if ($lab > 0) $by_category['lab'] = ($by_category['lab'] ?? 0) + $lab;
arsort($by_category);
$spent = array_sum($by_category);
$income = (float)value('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE payment_date >= ? AND payment_date < DATE_ADD(?, INTERVAL 1 DAY)', [$from, $to]);
$net = $income - $spent;

pageStart('المصروفات', 'fas fa-receipt', 'المصروفات وصافي الربح', 'financial');
?>
<div class="fin-print-head"><h1>EDSM — المصروفات وصافي الربح</h1><p>من <?= dmy($from) ?> إلى <?= dmy($to) ?></p></div>
<section class="fin-card no-print"><?php periodForm($from, $to, '<label>التصنيف <select name="category"><option value="">الكل</option>' . implode('', array_map(fn($k, $v) => '<option value="' . $k . '"' . ($category === $k ? ' selected' : '') . '>' . $v . '</option>', array_keys(EXPENSE_CATEGORIES), EXPENSE_CATEGORIES)) . '</select></label>'); ?></section>
<section class="fin-kpis">
<?php
kpi('صافي الربح', money($net), $income > 0 ? 'هامش ' . number_format($net / $income * 100) . '% من المقبوض' : 'المقبوض ناقص المصروف', 'is-main', 'chart-line');
kpi('المقبوض', money($income), 'دفعات المرضى في الفترة', 'is-good', 'arrow-down');
kpi('المصروف', money($spent), count($all) . ' سجل' . ($lab > 0 ? ' + المخبر' : ''), 'is-due', 'arrow-up');
kpi('أكبر بند', $by_category ? (EXPENSE_CATEGORIES[array_key_first($by_category)] ?? '') : '—', $by_category ? money(reset($by_category)) : 'لا مصروفات بعد', 'is-warn', 'tag');
?>
</section>
<?php if ($by_category): ?>
<section class="fin-card">
    <?php cardHead('أين يذهب المصروف', 'chart-pie'); ?>
    <div class="ak-split">
    <?php foreach ($by_category as $key => $sum): ?>
        <div>
            <span class="ak-h-icon"><?= icon(EXPENSE_ICONS[$key] ?? 'ellipsis-h') ?></span>
            <div><p><span><?= e(EXPENSE_CATEGORIES[$key] ?? $key) ?> <small><?= number_format($sum / $spent * 100) ?>%</small></span><b><?= money($sum) ?></b></p><?= miniBar($sum / $spent * 100) ?></div>
        </div>
    <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>
<section class="fin-card">
    <?php cardHead('السجلات', 'list', count($list),
        '<a class="ak-btn is-excel" href="?' . e(http_build_query(['date_from' => $from, 'date_to' => $to, 'category' => $category, 'export' => 'csv'])) . '">' . icon('file-excel') . ' Excel</a>'
        . '<button type="button" class="ak-btn is-pdf" onclick="window.print()">' . icon('file-pdf') . ' PDF</button>'
        . dialogButton('expenseDialog', icon('plus') . ' مصروف جديد', ['expense_date' => date('Y-m-d')], 'ak-btn is-primary')); ?>
    <?php if ($lab > 0): ?><p class="ak-callout"><?= icon('info-circle') ?><span>كلفة المخبر (<?= money($lab) ?>) محسوبة من <a href="lab.php" class="underline">طلبات المخبر</a> ضمن «المصروف»، ولا تظهر في هذا الجدول.</span></p><?php endif; ?>
    <div class="fin-table"><table>
        <thead><tr><th>التاريخ</th><th>التصنيف</th><th>البيان</th><th>المورّد</th><th>الطريقة</th><th>المبلغ</th><th class="no-print"></th></tr></thead>
        <tbody>
        <?php foreach ($list as $x): ?>
            <tr>
                <td><?= dmy($x['expense_date']) ?></td>
                <td><span class="ak-tag"><?= icon(EXPENSE_ICONS[$x['category']] ?? 'ellipsis-h') ?> <?= e(EXPENSE_CATEGORIES[$x['category']] ?? $x['category']) ?></span></td>
                <td class="wrap"><?= e($x['description']) ?><small>سجّله <?= e($x['by_name']) ?></small></td>
                <td><?= e($x['vendor'] ?: '—') ?></td>
                <td><?= e(PAYMENT_METHODS[$x['payment_method']] ?? '—') ?></td>
                <td><span class="ak-money"><?= money($x['amount']) ?></span></td>
                <td class="no-print"><div class="ak-actions">
                    <?php if ($x['doctor_id'] === null) echo dialogButton('expenseDialog', icon('pen'), ['id' => $x['id'], 'category' => $x['category'], 'description' => $x['description'], 'amount' => num($x['amount']), 'expense_date' => $x['expense_date'], 'payment_method' => $x['payment_method'], 'vendor' => $x['vendor']], 'ak-btn is-small is-icon', 'تعديل'); ?>
                    <?= actionButton('delete', ['id' => $x['id']], icon('trash'), 'ak-btn is-small is-icon is-danger', 'حذف هذا المصروف؟', 'حذف') ?>
                </div></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$list) emptyRow(7, 'receipt', 'لا توجد مصروفات في هذه الفترة', 'أضف أول مصروف من زر «مصروف جديد»'); ?>
        </tbody>
        <?php if ($list): ?><tfoot><tr><td colspan="5">المجموع</td><td><?= money(array_sum(array_column($list, 'amount'))) ?></td><td class="no-print"></td></tr></tfoot><?php endif; ?>
    </table></div>
</section>

<?php dialogStart('expenseDialog', 'save', 'receipt', 'مصروف جديد', 'تعديل المصروف'); ?>
    <input type="hidden" name="id" data-record>
    <div class="ak-fields">
        <label>التصنيف <select name="category"><?php foreach (EXPENSE_CATEGORIES as $k => $v): if ($k === 'doctor_dues' || $k === 'lab') continue; ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></label>
        <label>المبلغ (ل.س) <input name="amount" inputmode="decimal" data-money required></label>
        <label class="full">البيان <input name="description" maxlength="255" required placeholder="مثال: إيجار العيادة عن كانون الأول"></label>
        <label>التاريخ <input type="date" name="expense_date" max="<?= date('Y-m-d') ?>" required></label>
        <label>طريقة الدفع <select name="payment_method"><?php foreach (PAYMENT_METHODS as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></label>
        <label class="full">المورّد / المستلم (اختياري) <input name="vendor" maxlength="100"></label>
    </div>
<?php dialogEnd();
pageEnd();
