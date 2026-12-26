<?php
// المستخدمون: كل الحسابات (أطباء، ممرضات، إدارة)
require __DIR__ . '/includes/admin_kit.php';
$roles = ['doctor' => 'طبيب', 'nurse' => 'ممرضة', 'admin' => 'مدير'];

// لا يبقى النظام بلا مدير فعّال
function assertAdminRemains($id) {
    if (!value("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1 AND id <> ?", [$id])) throw new FormError('لا يمكن: هذا هو المدير الفعّال الوحيد');
}

handlePost([
    'save' => function () use ($roles, $me) {
        $id = (int)input('id');
        $username = required('username', 'اسم المستخدم', 50);
        $full = required('full_name', 'الاسم الكامل', 100);
        $role = choice('role', $roles, 'الدور');
        $phone = input('phone', 20);
        $password = (string)($_POST['password'] ?? '');
        if (preg_match('/\s/u', $username)) throw new FormError('اسم المستخدم لا يحتوي فراغات');
        if (($password !== '' || !$id) && strlen($password) < 6) throw new FormError('كلمة المرور 6 محارف على الأقل');
        if (value('SELECT COUNT(*) FROM users WHERE username = ? AND id <> ?', [$username, $id])) throw new FormError('اسم المستخدم مستخدم مسبقاً');
        if ($id) {
            $old = row('SELECT role FROM users WHERE id = ?', [$id]) ?: throw new FormError('الحساب غير موجود');
            if ($old['role'] !== $role) {
                if ($id === $me) throw new FormError('لا يمكنك تغيير دور حسابك');
                if ($old['role'] === 'admin') assertAdminRemains($id);
                if ($old['role'] === 'doctor' && value('SELECT COUNT(*) FROM treatments WHERE doctor_id = ?', [$id])) throw new FormError('لهذا الطبيب علاجات مسجلة، فلا يتغير دوره');
            }
            query('UPDATE users SET username = ?, full_name = ?, role = ?, phone = ? WHERE id = ?', [$username, $full, $role, $phone ?: null, $id]);
            if ($password !== '') query('UPDATE users SET password = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $id]);
            logAdmin('update', 'users', $id, "تعديل حساب $username" . ($password !== '' ? ' وتغيير كلمة المرور' : ''));
            return 'تم تحديث الحساب';
        }
        query('INSERT INTO users (username, password, full_name, role, phone, is_active) VALUES (?, ?, ?, ?, ?, 1)',
            [$username, password_hash($password, PASSWORD_DEFAULT), $full, $role, $phone ?: null]);
        global $pdo;
        logAdmin('create', 'users', $pdo->lastInsertId(), "إضافة حساب $username ({$roles[$role]})");
        return 'تم إنشاء الحساب';
    },
    'toggle' => function () use ($me) {
        $u = row('SELECT id, username, role, is_active FROM users WHERE id = ?', [(int)input('id')]) ?: throw new FormError('الحساب غير موجود');
        if ((int)$u['id'] === $me) throw new FormError('لا يمكنك تعطيل حسابك');
        if ($u['is_active'] && $u['role'] === 'admin') assertAdminRemains($u['id']);
        query('UPDATE users SET is_active = ? WHERE id = ?', [$u['is_active'] ? 0 : 1, $u['id']]);
        logAdmin('update', 'users', $u['id'], ($u['is_active'] ? 'تعطيل' : 'تفعيل') . " حساب {$u['username']}");
        return $u['is_active'] ? 'تم تعطيل الحساب' : 'تم تفعيل الحساب';
    },
]);

$search = textParam('search');
$role = isset($roles[$_GET['role'] ?? '']) ? $_GET['role'] : '';
$params = [];
$where = [searchCondition($search, ['u.full_name', 'u.username'], $params)];
if ($role) { $where[] = 'u.role = ?'; $params[] = $role; }
$users = rows("SELECT u.id, u.username, u.full_name, u.role, u.phone, u.is_active,
                      (SELECT MAX(a.created_at) FROM activity_log a WHERE a.user_id = u.id AND a.action = 'login') AS last_login
               FROM users u WHERE " . implode(' AND ', $where) . " ORDER BY u.is_active DESC, FIELD(u.role, 'admin', 'doctor', 'nurse'), u.full_name", $params);
$counts = [];
foreach (rows('SELECT role, COUNT(*) n FROM users WHERE is_active = 1 GROUP BY role') as $c) $counts[$c['role']] = $c['n'];

pageStart('المستخدمون', 'fas fa-users-cog', 'حسابات الدخول وصلاحياتها', 'system');
echo '<section class="fin-kpis">';
kpi('الأطباء', $counts['doctor'] ?? 0, 'حسابات فعّالة', '', 'user-md');
kpi('الممرضات', $counts['nurse'] ?? 0, 'حسابات فعّالة', 'is-good', 'user-nurse');
kpi('المدراء', $counts['admin'] ?? 0, 'حسابات فعّالة', 'is-warn', 'user-shield');
kpi('المعطّلة', value('SELECT COUNT(*) FROM users WHERE is_active = 0'), 'لا تستطيع الدخول', 'is-due', 'user-slash');
echo '</section>';
?>
<section class="fin-card">
    <?php cardHead('الحسابات', 'users', count($users), dialogButton('userDialog', icon('user-plus') . ' حساب جديد', [], 'ak-btn is-primary')); ?>
    <form method="GET" class="fin-filters ak-toolbar">
        <label>بحث <input type="search" name="search" value="<?= e($search) ?>" placeholder="الاسم أو اسم المستخدم"></label>
        <label>الدور <select name="role"><option value="">الكل</option><?php foreach ($roles as $k => $v): ?><option value="<?= $k ?>" <?= $role === $k ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
        <button type="submit"><?= icon('search') ?> عرض</button>
    </form>
    <div class="fin-table"><table>
        <thead><tr><th>الاسم</th><th>اسم المستخدم</th><th>الدور</th><th>الهاتف</th><th>آخر دخول</th><th>الحالة</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): ?>
            <tr class="<?= $u['is_active'] ? '' : 'is-off' ?>">
                <td><?= person($u['full_name'], (int)$u['id'] === $me ? 'حسابك الحالي' : '') ?></td>
                <td dir="ltr" style="text-align:right"><?= e($u['username']) ?></td>
                <td><span class="ak-tag <?= ['admin' => 'is-red', 'doctor' => 'is-blue', 'nurse' => 'is-green'][$u['role']] ?>"><?= $roles[$u['role']] ?></span></td>
                <td dir="ltr" style="text-align:right"><?= e($u['phone'] ?: '—') ?></td>
                <td><?= $u['last_login'] ? date('d/m/Y H:i', strtotime($u['last_login'])) : 'لم يدخل بعد' ?></td>
                <td><span class="ak-tag is-dot <?= $u['is_active'] ? 'is-green' : '' ?>"><?= $u['is_active'] ? 'فعّال' : 'معطّل' ?></span></td>
                <td><div class="ak-actions">
                    <?= dialogButton('userDialog', icon('pen') . ' تعديل', array_intersect_key($u, array_flip(['id', 'username', 'full_name', 'role', 'phone'])), 'ak-btn is-small') ?>
                    <?php if ((int)$u['id'] !== $me): ?>
                        <?= actionButton('toggle', ['id' => $u['id']], $u['is_active'] ? 'تعطيل' : 'تفعيل', 'ak-btn is-small' . ($u['is_active'] ? ' is-danger' : ''), $u['is_active'] ? "تعطيل حساب {$u['full_name']}؟" : '') ?>
                    <?php endif; ?>
                </div></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$users) emptyRow(7, 'user-friends', 'لا توجد حسابات مطابقة', 'غيّر كلمة البحث أو الدور'); ?>
        </tbody>
    </table></div>
</section>

<?php dialogStart('userDialog', 'save', 'user-cog', 'حساب جديد', 'تعديل الحساب'); ?>
    <input type="hidden" name="id" data-record>
    <div class="ak-fields">
        <label>الاسم الكامل <input name="full_name" maxlength="100" required></label>
        <label>اسم المستخدم <input name="username" maxlength="50" required dir="ltr" autocomplete="off"></label>
        <label>الدور <select name="role"><?php foreach ($roles as $k => $v): ?><option value="<?= $k ?>" <?= $k === 'nurse' ? 'selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
        <label>الهاتف <input name="phone" maxlength="20" dir="ltr"></label>
        <label class="full">كلمة المرور <input type="password" name="password" minlength="6" autocomplete="new-password" placeholder="عند التعديل: اتركها فارغة لتبقى كما هي"></label>
    </div>
<?php dialogEnd();
pageEnd();
