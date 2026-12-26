<?php
// المخزون: المواد، حركات الإدخال والصرف، وتنبيه النقص وانتهاء الصلاحية
require __DIR__ . '/includes/admin_kit.php';

handlePost([
    'save' => function () {
        global $pdo;
        $id = (int)input('id');
        $data = [required('name', 'اسم المادة', 120), input('category', 60) ?: null, required('unit', 'الوحدة', 30), amount('min_quantity', 'حد التنبيه', true), dateInput('expiry_date', 'الصلاحية', true)];
        if (value('SELECT COUNT(*) FROM inventory_items WHERE name = ? AND id <> ? AND is_active = 1', [$data[0], $id])) throw new FormError('توجد مادة بهذا الاسم');
        if ($id) {
            query('UPDATE inventory_items SET name = ?, category = ?, unit = ?, min_quantity = ?, expiry_date = ? WHERE id = ?', [...$data, $id]);
            logAdmin('update', 'inventory_items', $id, "تعديل مادة: {$data[0]}");
            return 'تم تعديل المادة';
        }
        query('INSERT INTO inventory_items (name, category, unit, min_quantity, expiry_date) VALUES (?, ?, ?, ?, ?)', $data);
        logAdmin('create', 'inventory_items', $pdo->lastInsertId(), "مادة جديدة: {$data[0]}");
        return 'تمت إضافة المادة، سجّل كميتها بزر «حركة»';
    },
    'move' => function () use ($me) {
        global $pdo;
        $kind = choice('kind', ['in' => 1, 'out' => 1, 'count' => 1], 'نوع الحركة');
        $qty = amount('quantity', 'الكمية', $kind === 'count');
        $cost = amount('cost', 'كلفة الشراء', true);
        $pdo->beginTransaction();
        try {
            $item = row('SELECT id, name, unit, quantity FROM inventory_items WHERE id = ? AND is_active = 1 FOR UPDATE', [(int)input('id')]) ?: throw new FormError('المادة غير موجودة');
            $change = $kind === 'in' ? $qty : ($kind === 'out' ? -$qty : $qty - $item['quantity']);
            $balance = round($item['quantity'] + $change, 2);
            if ($balance < 0) throw new FormError('الكمية المصروفة أكبر من الرصيد (' . num($item['quantity']) . ' ' . $item['unit'] . ')');
            query('UPDATE inventory_items SET quantity = ? WHERE id = ?', [$balance, $item['id']]);
            query('INSERT INTO inventory_moves (item_id, change_qty, balance, note, user_id) VALUES (?, ?, ?, ?, ?)', [$item['id'], $change, $balance, input('note') ?: null, $me]);
            // الشراء بكلفة يُسجَّل مصروفاً في الحركة نفسها
            if ($kind === 'in' && $cost > 0) {
                query("INSERT INTO expenses (category, description, amount, expense_date, created_by) VALUES ('materials', ?, ?, CURDATE(), ?)",
                    ["شراء {$item['name']} × " . num($qty), $cost, $me]);
            }
            logAdmin('update', 'inventory_items', $item['id'], "{$item['name']}: " . ($change >= 0 ? '+' : '') . num($change) . " ← الرصيد " . num($balance));
            $pdo->commit();
        } catch (Exception $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        return 'تم تسجيل الحركة' . ($kind === 'in' && $cost > 0 ? ' وإضافتها للمصروفات' : '');
    },
    'archive' => function () {
        $item = row('SELECT id, name FROM inventory_items WHERE id = ?', [(int)input('id')]) ?: throw new FormError('المادة غير موجودة');
        query('UPDATE inventory_items SET is_active = 0 WHERE id = ?', [$item['id']]);
        logAdmin('delete', 'inventory_items', $item['id'], "أرشفة مادة: {$item['name']}");
        return 'أُرشفت المادة';
    },
]);

$search = textParam('search');
$filter = textParam('filter');
$params = [];
$where = ['is_active = 1', searchCondition($search, ['name', "COALESCE(category, '')"], $params)];
$low = 'quantity <= min_quantity';
$soon = 'expiry_date <= DATE_ADD(CURDATE(), INTERVAL 60 DAY)';
if ($filter === 'low') $where[] = $low;
if ($filter === 'expiry') $where[] = $soon;
$items = rows('SELECT * FROM inventory_items WHERE ' . implode(' AND ', $where) . " ORDER BY ($low) DESC, name", $params);
$sum = row("SELECT COUNT(*) AS n, SUM($low) AS low, SUM($soon) AS soon FROM inventory_items WHERE is_active = 1");
$moves = rows('SELECT m.*, i.name, i.unit, u.full_name FROM inventory_moves m JOIN inventory_items i ON i.id = m.item_id LEFT JOIN users u ON u.id = m.user_id ORDER BY m.id DESC LIMIT 20');
$categories = query('SELECT DISTINCT category FROM inventory_items WHERE category IS NOT NULL ORDER BY category')->fetchAll(PDO::FETCH_COLUMN);

pageStart('المخزون', 'fas fa-boxes', 'المواد والمستلزمات', 'clinic');
echo '<section class="fin-kpis">';
kpi('المواد', (int)$sum['n'], 'مادة مسجلة', '', 'boxes');
kpi('تحتاج طلباً', (int)$sum['low'], 'وصلت حد التنبيه', $sum['low'] ? 'is-due' : 'is-good', 'exclamation-triangle');
kpi('صلاحيتها قريبة', (int)$sum['soon'], 'خلال 60 يوماً أو منتهية', $sum['soon'] ? 'is-warn' : 'is-good', 'hourglass-half');
kpi('حركات اليوم', value('SELECT COUNT(*) FROM inventory_moves WHERE DATE(created_at) = CURDATE()'), 'إدخال وصرف', '', 'exchange-alt');
echo '</section>';
?>
<section class="fin-card">
    <?php cardHead('المواد', 'boxes', count($items), dialogButton('itemDialog', icon('plus') . ' مادة جديدة', ['unit' => 'قطعة'], 'ak-btn is-primary')); ?>
    <nav class="ak-chips" aria-label="تصفية المواد">
        <?php foreach (['' => ['كل المواد', $sum['n']], 'low' => ['الناقصة', $sum['low']], 'expiry' => ['قريبة الانتهاء', $sum['soon']]] as $k => [$label, $n]): ?>
            <a href="?<?= e(http_build_query(['filter' => $k, 'search' => $search])) ?>" class="<?= $filter === (string)$k ? 'on' : '' ?>"><?= $label ?> <b><?= (int)$n ?></b></a>
        <?php endforeach; ?>
    </nav>
    <form method="GET" class="fin-filters ak-toolbar">
        <input type="hidden" name="filter" value="<?= e($filter) ?>">
        <label>بحث <input type="search" name="search" value="<?= e($search) ?>" placeholder="اسم المادة أو تصنيفها"></label>
        <button type="submit"><?= icon('search') ?> بحث</button>
    </form>
    <div class="fin-table"><table>
        <thead><tr><th>المادة</th><th>التصنيف</th><th>الرصيد</th><th>حد التنبيه</th><th>الصلاحية</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($items as $i): ?>
            <?php $isLow = $i['quantity'] <= $i['min_quantity']; // الشريط ممتلئ عند ثلاثة أضعاف حد التنبيه
                  $fill = $i['min_quantity'] > 0 ? $i['quantity'] / ($i['min_quantity'] * 3) * 100 : ($i['quantity'] > 0 ? 100 : 0); ?>
            <tr class="<?= $isLow ? 'is-alert' : '' ?>">
                <td><?= person($i['name']) ?></td>
                <td><?= e($i['category'] ?: '—') ?></td>
                <td><span class="ak-tag is-dot <?= $isLow ? 'is-red' : 'is-green' ?>"><?= num($i['quantity']) ?> <?= e($i['unit']) ?></span><?= miniBar($fill, $isLow ? 'is-red' : 'is-green') ?></td>
                <td><?= num($i['min_quantity']) ?></td>
                <td><?= $i['expiry_date'] && $i['expiry_date'] <= date('Y-m-d', strtotime('+60 days')) ? '<span class="ak-tag is-amber">' . dmy($i['expiry_date']) . '</span>' : dmy($i['expiry_date']) ?></td>
                <td><div class="ak-actions">
                    <?= dialogButton('moveDialog', icon('exchange-alt') . ' حركة', ['id' => $i['id'], 'kind' => 'out'], 'ak-btn is-small is-primary') ?>
                    <?= dialogButton('itemDialog', icon('pen'), ['id' => $i['id'], 'name' => $i['name'], 'category' => $i['category'], 'unit' => $i['unit'], 'min_quantity' => num($i['min_quantity']), 'expiry_date' => $i['expiry_date']], 'ak-btn is-small is-icon', 'تعديل') ?>
                    <?= actionButton('archive', ['id' => $i['id']], icon('archive'), 'ak-btn is-small is-icon is-danger', "أرشفة «{$i['name']}»؟", 'أرشفة') ?>
                </div></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$items) emptyRow(6, 'boxes', 'لا توجد مواد هنا', 'أضف المادة ثم سجّل كميتها بزر «حركة»'); ?>
        </tbody>
    </table></div>
</section>
<?php if ($moves): ?>
<section class="fin-card">
    <?php cardHead('آخر الحركات', 'history'); ?>
    <div class="fin-table"><table>
        <thead><tr><th>الوقت</th><th>المادة</th><th>الحركة</th><th>الرصيد بعدها</th><th>ملاحظة</th><th>المستخدم</th></tr></thead>
        <tbody><?php foreach ($moves as $m): ?>
            <tr><td><?= date('d/m H:i', strtotime($m['created_at'])) ?></td><td><?= e($m['name']) ?></td>
                <td dir="ltr" style="text-align:right"><span class="ak-tag <?= $m['change_qty'] < 0 ? 'is-amber' : 'is-green' ?>"><?= ($m['change_qty'] > 0 ? '+' : '') . num($m['change_qty']) ?></span></td>
                <td><?= num($m['balance']) ?> <?= e($m['unit']) ?></td><td class="wrap"><?= e($m['note'] ?: '—') ?></td><td><?= e($m['full_name']) ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
</section>
<?php endif; ?>

<?php dialogStart('itemDialog', 'save', 'box-open', 'مادة جديدة', 'تعديل المادة'); ?>
    <input type="hidden" name="id" data-record>
    <div class="ak-fields">
        <label class="full">اسم المادة <input name="name" maxlength="120" required></label>
        <label>التصنيف <input name="category" maxlength="60" list="itemCategories"></label>
        <label>الوحدة <input name="unit" maxlength="30" required></label>
        <label>حد التنبيه <input name="min_quantity" inputmode="decimal" data-money></label>
        <label>تاريخ الصلاحية <input type="date" name="expiry_date"></label>
    </div>
    <datalist id="itemCategories"><?php foreach ($categories as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?></datalist>
<?php dialogEnd();
dialogStart('moveDialog', 'move', 'exchange-alt', 'حركة مخزون'); ?>
    <input type="hidden" name="id" data-record>
    <div class="ak-fields">
        <label>النوع <select name="kind"><option value="out">صرف</option><option value="in">إدخال (شراء)</option><option value="count">جرد: الرصيد الفعلي</option></select></label>
        <label>الكمية <input name="quantity" inputmode="decimal" data-money required></label>
        <label class="full">كلفة الشراء (للإدخال فقط، تُضاف للمصروفات) <input name="cost" inputmode="decimal" data-money></label>
        <label class="full">ملاحظة <input name="note" maxlength="255"></label>
    </div>
<?php dialogEnd('تسجيل');
pageEnd();
