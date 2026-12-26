<?php
// سجل النشاط: من فعل ماذا ومتى
require __DIR__ . '/includes/admin_kit.php';

$actions = ['create' => ['إضافة', 'is-green'], 'update' => ['تعديل', 'is-blue'], 'delete' => ['حذف', 'is-red'], 'login' => ['دخول', ''],
            'logout' => ['خروج', ''], 'failed_login' => ['محاولة دخول فاشلة', 'is-amber'], 'export' => ['تصدير', ''], 'backup' => ['نسخة احتياطية', 'is-blue']];
$tables = ['users' => 'الحسابات', 'patients' => 'المرضى', 'treatments' => 'العلاجات', 'payments' => 'الدفعات', 'appointments' => 'المواعيد',
           'expenses' => 'المصروفات', 'lab_orders' => 'المخبر', 'inventory_items' => 'المخزون', 'doctor_contracts' => 'اتفاقات الأطباء',
           'follow_ups' => 'المتابعات', 'waiting_list' => 'قائمة الانتظار', 'tasks' => 'المهام'];

[$from, $to] = periodParams();
$search = textParam('search');
$user = ctype_digit(textParam('user')) ? (int)textParam('user') : 0;
$action = isset($actions[textParam('type')]) ? textParam('type') : '';
$params = [$from, $to];
$where = ['a.created_at >= ?', 'a.created_at < DATE_ADD(?, INTERVAL 1 DAY)'];
if ($user) { $where[] = 'a.user_id = ?'; $params[] = $user; }
if ($action) { $where[] = 'a.action = ?'; $params[] = $action; }
if ($search !== '') $where[] = searchCondition($search, ["COALESCE(a.description, '')"], $params);
$from_sql = 'FROM activity_log a LEFT JOIN users u ON u.id = a.user_id WHERE ' . implode(' AND ', $where);
$select = "SELECT a.*, u.full_name $from_sql ORDER BY a.id DESC";

if (($_GET['export'] ?? '') === 'csv') {
    logAdmin('export', 'activity_log', null, "تصدير سجل النشاط من $from إلى $to");
    sendCsv('activity', ['الوقت', 'المستخدم', 'العملية', 'القسم', 'التفاصيل', 'العنوان'], array_map(fn($r) =>
        [$r['created_at'], (string)$r['full_name'], $actions[$r['action']][0] ?? $r['action'], $tables[$r['table_name']] ?? (string)$r['table_name'], (string)$r['description'], (string)$r['ip_address']],
        rows("$select LIMIT 10000", $params)));
}

$per = 50;
$total = (int)value("SELECT COUNT(*) $from_sql", $params);
$pages = max(1, (int)ceil($total / $per));
$page = min($pages, max(1, (int)textParam('page')));
$list = rows("$select LIMIT $per OFFSET " . ($page - 1) * $per, $params);
$users = rows('SELECT id, full_name FROM users ORDER BY full_name');
$query = ['date_from' => $from, 'date_to' => $to, 'user' => $user ?: '', 'type' => $action, 'search' => $search];
$count = fn($a) => (int)value("SELECT COUNT(*) $from_sql AND a.action = ?", [...$params, $a]);

pageStart('سجل النشاط', 'fas fa-history', 'كل العمليات المسجلة في النظام', 'system');
echo '<section class="fin-kpis">';
kpi('العمليات', number_format($total), 'في الفترة المحددة', '', 'stream');
kpi('حذف', $count('delete'), 'عمليات حذف', $count('delete') ? 'is-due' : 'is-good', 'trash-alt');
kpi('تعديل', $count('update'), 'عمليات تعديل', 'is-warn', 'pen');
kpi('دخول فاشل', $count('failed_login'), 'كلمة مرور خاطئة', $count('failed_login') ? 'is-due' : 'is-good', 'lock');
echo '</section>';
?>
<section class="fin-card">
<?php
$options = fn($list, $selected) => implode('', array_map(fn($k, $v) => '<option value="' . e($k) . '"' . ((string)$selected === (string)$k ? ' selected' : '') . '>' . e($v) . '</option>', array_keys($list), $list));
periodForm($from, $to,
    '<label>المستخدم <select name="user"><option value="">الكل</option>' . $options(array_column($users, 'full_name', 'id'), $user) . '</select></label>'
  . '<label>العملية <select name="type"><option value="">الكل</option>' . $options(array_map(fn($a) => $a[0], $actions), $action) . '</select></label>'
  . '<label>بحث في التفاصيل <input type="search" name="search" value="' . e($search) . '"></label>');
?>
</section>
<section class="fin-card">
    <?php cardHead('السجلات', 'history', number_format($total), '<a class="ak-btn is-excel" href="?' . e(http_build_query($query + ['export' => 'csv'])) . '">' . icon('file-excel') . ' Excel</a>'); ?>
    <div class="fin-table"><table>
        <thead><tr><th>الوقت</th><th>المستخدم</th><th>العملية</th><th>القسم</th><th>التفاصيل</th><th>العنوان</th></tr></thead>
        <tbody>
        <?php foreach ($list as $r): $a = $actions[$r['action']] ?? [$r['action'], '']; ?>
            <tr><td><?= date('d/m/Y H:i', strtotime($r['created_at'])) ?></td><td><?= person($r['full_name'] ?? '—') ?></td>
                <td><span class="ak-tag is-dot <?= $a[1] ?>"><?= e($a[0]) ?></span></td><td><?= e($tables[$r['table_name']] ?? $r['table_name'] ?? '—') ?></td>
                <td class="wrap"><?= e($r['description'] ?? '') ?></td><td dir="ltr" style="text-align:right"><?= e($r['ip_address']) ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$list) emptyRow(6, 'history', 'لا توجد سجلات', 'وسّع الفترة أو أزل الفلاتر'); ?>
        </tbody>
    </table></div>
    <?php if ($pages > 1): ?>
        <div class="ak-pager">
            <?php if ($page > 1): ?><a class="ak-btn is-small" href="?<?= e(http_build_query($query + ['page' => $page - 1])) ?>">السابق</a><?php endif; ?>
            <span>صفحة <?= $page ?> من <?= $pages ?></span>
            <?php if ($page < $pages): ?><a class="ak-btn is-small" href="?<?= e(http_build_query($query + ['page' => $page + 1])) ?>">التالي</a><?php endif; ?>
        </div>
    <?php endif; ?>
</section>
<?php pageEnd();
