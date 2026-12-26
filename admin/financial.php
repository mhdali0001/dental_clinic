<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/treatment_helpers.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin('admin');
$pdo = getDB()->getConnection();
$error_message = '';

// ---------- الفترة والفلاتر ----------
$date_param = function ($name, $default) {
    $value = is_string($_GET[$name] ?? null) ? $_GET[$name] : '';
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $value : $default;
};
$today = date('Y-m-d');
$date_from = $date_param('date_from', date('Y-m-01'));
$date_to = $date_param('date_to', $today);
if ($date_from > $date_to) [$date_from, $date_to] = [$date_to, $date_from];
$doctor_id = ctype_digit((string)($_GET['doctor_id'] ?? '')) ? (int)$_GET['doctor_id'] : 'all';
$payment_method = isset(PAYMENT_METHODS[$_GET['payment_method'] ?? '']) ? $_GET['payment_method'] : 'all';
$view_type = in_array($_GET['view_type'] ?? '', ['daily', 'detailed'], true) ? $_GET['view_type'] : 'overview';

$saturday = date('Y-m-d', strtotime('-' . ((date('w') + 1) % 7) . ' days')); // أسبوع العيادة يبدأ السبت
$ranges = [
    'اليوم' => [$today, $today],
    'أمس' => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
    'هذا الأسبوع' => [$saturday, $today],
    'هذا الشهر' => [date('Y-m-01'), $today],
    'الشهر الماضي' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('first day of last month'))],
    'هذه السنة' => [date('Y-01-01'), $today],
];
$link = fn(array $changes) => 'financial.php?' . http_build_query(array_merge(
    ['date_from' => $date_from, 'date_to' => $date_to, 'doctor_id' => $doctor_id, 'payment_method' => $payment_method, 'view_type' => $view_type], $changes));

// دفعات فترة مع الفلاتر؛ الإيراد يتبع الطبيب المعالج ولو سجّلت السكرتيرة الدفعة
function periodPayments(PDO $pdo, $from, $to, $doctor_id, $method) {
    $where = ['p.payment_date >= ?', 'p.payment_date < DATE_ADD(?, INTERVAL 1 DAY)'];
    $params = [$from, $to];
    if ($doctor_id !== 'all') { $where[] = 't.doctor_id = ?'; $params[] = $doctor_id; }
    if ($method !== 'all') { $where[] = 'p.payment_method = ?'; $params[] = $method; }
    $stmt = $pdo->prepare("
        SELECT p.id, p.patient_id, p.amount, p.payment_method, p.payment_date, p.receipt_number, p.notes,
               pt.name AS patient_name, pt.phone AS patient_phone, u.full_name AS staff_name,
               t.doctor_id, d.full_name AS doctor_name, t.cost AS treatment_cost,
               COALESCE(tt.name_ar, t.treatment_type) AS type_name, t.treatment_type
        FROM payments p
        JOIN patients pt ON pt.id = p.patient_id
        LEFT JOIN users u ON u.id = p.created_by
        LEFT JOIN treatments t ON t.id = p.treatment_id
        LEFT JOIN users d ON d.id = t.doctor_id
        LEFT JOIN treatment_types tt ON tt.code = t.treatment_type
        WHERE " . implode(' AND ', $where) . "
        ORDER BY p.payment_date DESC, p.id DESC");
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// تجميع الدفعات حسب مفتاح: [المفتاح => [count, total, patients, methods]]
function groupPayments(array $payments, callable $key) {
    $groups = [];
    foreach ($payments as $p) {
        $k = $key($p);
        if ($k === null) continue;
        $g = $groups[$k] ?? ['count' => 0, 'total' => 0, 'patients' => [], 'methods' => array_fill_keys(array_keys(PAYMENT_METHODS), 0)];
        $g['count']++;
        $g['total'] += $p['amount'];
        $g['patients'][$p['patient_id']] = true;
        $g['methods'][$p['payment_method']] += $p['amount'];
        $groups[$k] = $g;
    }
    return $groups;
}

$doctors = $payments = $previous = $debtors = [];
$treatments_value = $treatments_paid = $unpaid_count = $treatments_count = 0;
$days = (new DateTime($date_from))->diff(new DateTime($date_to))->days + 1;
try {
    $doctors = $pdo->query("SELECT id, full_name FROM users WHERE role = 'doctor' AND is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    $payments = periodPayments($pdo, $date_from, $date_to, $doctor_id, $payment_method);
    // الفترة السابقة بالطول نفسه، للمقارنة
    $previous = periodPayments($pdo, date('Y-m-d', strtotime("$date_from -$days days")), date('Y-m-d', strtotime("$date_from -1 day")), $doctor_id, $payment_method);

    // علاجات الفترة: قيمتها والمدفوع منها
    $doctor_sql = $doctor_id !== 'all' ? ' AND doctor_id = ?' : '';
    $stmt = $pdo->prepare("SELECT id, patient_id, cost FROM treatments WHERE treatment_date BETWEEN ? AND ?$doctor_sql");
    $stmt->execute(array_merge([$date_from, $date_to], $doctor_id !== 'all' ? [$doctor_id] : []));
    $period_treatments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $treatments_count = count($period_treatments);
    $treatments_value = array_sum(array_column($period_treatments, 'cost'));
    $treatments_paid = sumTreatmentsPaid($period_treatments);

    // المستحقات القائمة على كل المرضى (لا ترتبط بالفترة)
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM treatments WHERE payment_status = 'unpaid' AND cost > 0$doctor_sql");
    $stmt->execute($doctor_id !== 'all' ? [$doctor_id] : []);
    $unpaid_count = (int)$stmt->fetchColumn();
    if ($view_type === 'overview' && $doctor_id === 'all') {
        $debtors = $pdo->query("
            SELECT p.id, p.name, p.phone, c.total - COALESCE(x.total, 0) AS balance
            FROM (SELECT patient_id, SUM(cost) AS total FROM treatments GROUP BY patient_id) c
            JOIN patients p ON p.id = c.patient_id
            LEFT JOIN (SELECT patient_id, SUM(amount) AS total FROM payments GROUP BY patient_id) x ON x.patient_id = c.patient_id
            WHERE c.total - COALESCE(x.total, 0) > 0
            ORDER BY balance DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (PDOException $e) {
    error_log('financial: ' . $e->getMessage());
    $error_message = 'خطأ في جلب البيانات المالية';
}

$total = array_sum(array_column($payments, 'amount'));
$previous_total = array_sum(array_column($previous, 'amount'));
$count = count($payments);
$delta = $previous_total > 0 ? ($total - $previous_total) / $previous_total * 100 : null;
$by_day = groupPayments($payments, fn($p) => substr($p['payment_date'], 0, 10));

// أعمدة الرسم: يوم لكل عمود، أو شهر إن طالت الفترة
$monthly = $days > 62;
$bars = [];
for ($d = new DateTime($date_from); $d->format('Y-m-d') <= $date_to; $d->modify('+1 day')) {
    $key = $d->format($monthly ? 'Y-m' : 'Y-m-d');
    $bars[$key] = ($bars[$key] ?? 0) + ($by_day[$d->format('Y-m-d')]['total'] ?? 0);
    if (count($bars) > 120) break;
}
$max_bar = max(array_merge([1], array_values($bars)));

$money = fn($v) => number_format((float)$v) . ' ل.س';
$date_label = fn($v) => date('d/m/Y', strtotime($v));
$day_names = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
$patient_label = fn($p) => $p['patient_name'] === WALKIN_NAME ? 'زيارة عابرة' . ($p['notes'] ? ' — ' . $p['notes'] : '') : $p['patient_name'];
$period_label = $date_from === $date_to ? $date_label($date_from) : 'من ' . $date_label($date_from) . ' إلى ' . $date_label($date_to);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>المالية <?= htmlspecialchars("$date_from إلى $date_to") ?></title>
    <script src="../assets/vendor/tailwind-play.js"></script>
    <link rel="stylesheet" href="../assets/vendor/fontawesome/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/financial.css?v=<?= filemtime(__DIR__ . '/../assets/css/financial.css') ?>">
</head>
<body class="bg-gray-50">
    <?php
    $pageTitle = 'المالية';
    $pageIcon = 'fas fa-dollar-sign';
    $pageSubtitle = 'المقبوضات والمستحقات';
    include 'includes/admin_header.php';
    ?>

    <main class="fin max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        <?php if ($error_message): ?>
            <p class="fin-error" role="alert"><?= htmlspecialchars($error_message) ?></p>
        <?php endif; ?>

        <div class="fin-print-head">
            <h1>EDSM — التقرير المالي</h1>
            <p><?= $period_label ?> · الطبيب: <?= htmlspecialchars($doctors[$doctor_id] ?? 'جميع الأطباء') ?> · طريقة الدفع: <?= PAYMENT_METHODS[$payment_method] ?? 'الكل' ?></p>
            <p>صدر في <?= date('d/m/Y H:i') ?></p>
        </div>

        <section class="fin-card no-print">
            <div class="fin-ranges">
                <?php foreach ($ranges as $label => [$from, $to]): ?>
                    <a href="<?= htmlspecialchars($link(['date_from' => $from, 'date_to' => $to])) ?>" class="<?= $from === $date_from && $to === $date_to ? 'on' : '' ?>"><?= $label ?></a>
                <?php endforeach; ?>
            </div>
            <form method="GET" class="fin-filters">
                <input type="hidden" name="view_type" value="<?= $view_type ?>">
                <label>من تاريخ <input type="date" name="date_from" value="<?= $date_from ?>"></label>
                <label>إلى تاريخ <input type="date" name="date_to" value="<?= $date_to ?>"></label>
                <label>الطبيب
                    <select name="doctor_id">
                        <option value="all">جميع الأطباء</option>
                        <?php foreach ($doctors as $id => $name): ?>
                            <option value="<?= $id ?>" <?= $doctor_id === (int)$id ? 'selected' : '' ?>><?= htmlspecialchars($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>طريقة الدفع
                    <select name="payment_method">
                        <option value="all">جميع الطرق</option>
                        <?php foreach (PAYMENT_METHODS as $value => $label): ?>
                            <option value="<?= $value ?>" <?= $payment_method === $value ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit"><i class="fas fa-filter"></i> عرض</button>
            </form>
        </section>

        <section class="fin-kpis">
            <article class="fin-kpi is-main">
                <span>المقبوض في الفترة</span>
                <strong><?= $money($total) ?></strong>
                <small><?= $period_label ?></small>
                <?php if ($delta !== null): ?>
                    <small class="<?= $delta >= 0 ? 'up' : 'down' ?>"><i class="fas fa-arrow-<?= $delta >= 0 ? 'up' : 'down' ?>"></i> <?= number_format(abs($delta)) ?>% عن الفترة السابقة (<?= $money($previous_total) ?>)</small>
                <?php endif; ?>
            </article>
            <article class="fin-kpi">
                <span>عدد الدفعات</span>
                <strong><?= number_format($count) ?></strong>
                <small>متوسط الدفعة <?= $money($count ? $total / $count : 0) ?></small>
            </article>
            <article class="fin-kpi">
                <span>قيمة علاجات الفترة</span>
                <strong><?= $money($treatments_value) ?></strong>
                <small><?= number_format($treatments_count) ?> علاج، المسدد منها <?= $money($treatments_paid) ?></small>
            </article>
            <article class="fin-kpi is-due">
                <span>المتبقي على علاجات الفترة</span>
                <strong><?= $money($treatments_value - $treatments_paid) ?></strong>
                <small>علاجات غير مدفوعة (كل الأوقات): <?= number_format($unpaid_count) ?></small>
            </article>
        </section>

        <div class="fin-toolbar no-print">
            <nav class="fin-tabs" aria-label="نوع العرض">
                <?php foreach (['overview' => 'الملخص', 'daily' => 'يومي', 'detailed' => 'الدفعات'] as $key => $label): ?>
                    <a href="<?= htmlspecialchars($link(['view_type' => $key])) ?>" class="<?= $view_type === $key ? 'on' : '' ?>"><?= $label ?></a>
                <?php endforeach; ?>
            </nav>
            <button type="button" class="fin-pdf" onclick="window.print()" title="اختر «حفظ بتنسيق PDF» من نافذة الطباعة"><i class="fas fa-file-pdf"></i> تصدير PDF</button>
        </div>

        <?php if (!$payments && $view_type !== 'overview'): ?>
            <section class="fin-card fin-empty">لا توجد دفعات في هذه الفترة.</section>

        <?php elseif ($view_type === 'overview'): ?>
            <section class="fin-card">
                <h2>المقبوضات <?= $monthly ? 'شهرياً' : 'يومياً' ?></h2>
                <div class="fin-chart" role="img" aria-label="المقبوضات خلال الفترة">
                    <?php $i = 0; $step = max(1, (int)ceil(count($bars) / 12)); ?>
                    <?php foreach ($bars as $key => $value): ?>
                        <div title="<?= ($monthly ? $key : $date_label($key)) . ': ' . $money($value) ?>">
                            <i style="height: <?= round($value / $max_bar * 100, 2) ?>%"></i>
                            <small><?= $i++ % $step ? '&nbsp;' : ($monthly ? substr($key, 5) . '/' . substr($key, 2, 2) : date('d/m', strtotime($key))) ?></small>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>

            <div class="fin-pair">
                <section class="fin-card">
                    <h2>حسب طريقة الدفع</h2>
                    <?php $by_method = groupPayments($payments, fn($p) => $p['payment_method']); ?>
                    <?php foreach (PAYMENT_METHODS as $value => $label): $sum = $by_method[$value]['total'] ?? 0; ?>
                        <div class="fin-meter">
                            <div><span><?= $label ?></span><b><?= $money($sum) ?></b></div>
                            <i><u style="width: <?= $total ? round($sum / $total * 100, 2) : 0 ?>%"></u></i>
                        </div>
                    <?php endforeach; ?>
                </section>
                <section class="fin-card">
                    <h2>حسب نوع العلاج</h2>
                    <?php $by_type = groupPayments($payments, fn($p) => $p['type_name'] ?? 'دفعات غير مرتبطة بعلاج'); uasort($by_type, fn($a, $b) => $b['total'] <=> $a['total']); ?>
                    <?php foreach ($by_type as $label => $g): ?>
                        <div class="fin-meter">
                            <div><span><?= htmlspecialchars($label) ?></span><b><?= $money($g['total']) ?></b></div>
                            <i><u style="width: <?= $total ? round($g['total'] / $total * 100, 2) : 0 ?>%"></u></i>
                        </div>
                    <?php endforeach; ?>
                    <?php if (!$by_type): ?><p class="fin-empty">لا توجد دفعات في هذه الفترة.</p><?php endif; ?>
                </section>
            </div>

            <section class="fin-card">
                <h2>الإيرادات حسب الطبيب</h2>
                <?php
                $names = array_column($payments, 'doctor_name', 'doctor_id');
                $by_doctor = groupPayments($payments, fn($p) => $p['doctor_id'] ?? 0);
                uasort($by_doctor, fn($a, $b) => $b['total'] <=> $a['total']);
                ?>
                <div class="fin-table">
                    <table>
                        <thead><tr><th>الطبيب</th><th>عدد الدفعات</th><th>المقبوض</th><th>المرضى</th><th>متوسط الدفعة</th><th>من الإجمالي</th></tr></thead>
                        <tbody>
                            <?php foreach ($by_doctor as $id => $g): ?>
                                <tr>
                                    <td><?= htmlspecialchars($id ? $names[$id] : 'غير مرتبطة بطبيب') ?></td>
                                    <td><?= $g['count'] ?></td>
                                    <td><b><?= $money($g['total']) ?></b></td>
                                    <td><?= count($g['patients']) ?></td>
                                    <td><?= $money($g['total'] / $g['count']) ?></td>
                                    <td><?= number_format($g['total'] / $total * 100) ?>%</td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <?php if ($debtors): ?>
                <section class="fin-card">
                    <h2>أعلى المبالغ المستحقة على المرضى <small>(كل الأوقات)</small></h2>
                    <div class="fin-table">
                        <table>
                            <thead><tr><th>المريض</th><th>الهاتف</th><th>المستحق</th></tr></thead>
                            <tbody>
                                <?php foreach ($debtors as $d): ?>
                                    <tr><td><?= htmlspecialchars($d['name']) ?></td><td><span class="edsm-phone"><?= htmlspecialchars($d['phone']) ?></span></td><td><b><?= $money($d['balance']) ?></b></td></tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </section>
            <?php endif; ?>

        <?php elseif ($view_type === 'daily'): ?>
            <section class="fin-card">
                <h2>التقرير اليومي</h2>
                <div class="fin-table">
                    <table>
                        <thead><tr><th>اليوم</th><th>الدفعات</th><th>المرضى</th>
                            <?php foreach (PAYMENT_METHODS as $label): ?><th><?= $label ?></th><?php endforeach; ?>
                            <th>المجموع</th></tr></thead>
                        <tbody>
                            <?php foreach ($by_day as $day => $g): ?>
                                <tr>
                                    <td><?= $day_names[date('w', strtotime($day))] ?> <?= $date_label($day) ?></td>
                                    <td><?= $g['count'] ?></td>
                                    <td><?= count($g['patients']) ?></td>
                                    <?php foreach ($g['methods'] as $sum): ?><td><?= number_format($sum) ?></td><?php endforeach; ?>
                                    <td><b><?= $money($g['total']) ?></b></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr><td>مجموع الفترة</td><td><?= $count ?></td><td><?= count(array_unique(array_column($payments, 'patient_id'))) ?></td>
                            <?php foreach (PAYMENT_METHODS as $value => $label): ?><td><?= number_format(array_sum(array_map(fn($g) => $g['methods'][$value], $by_day))) ?></td><?php endforeach; ?>
                            <td><?= $money($total) ?></td></tr></tfoot>
                    </table>
                </div>
            </section>

        <?php else: ?>
            <section class="fin-card">
                <h2>تفاصيل الدفعات</h2>
                <div class="fin-table">
                    <table>
                        <thead><tr><th>التاريخ</th><th>المريض</th><th>العلاج</th><th>الطبيب</th><th>الطريقة</th><th>الإيصال</th><th>سجّلها</th><th>المبلغ</th></tr></thead>
                        <tbody>
                            <?php foreach ($payments as $p): ?>
                                <tr>
                                    <td><?= date('d/m/Y H:i', strtotime($p['payment_date'])) ?></td>
                                    <td><?= htmlspecialchars($patient_label($p)) ?></td>
                                    <td><?= htmlspecialchars($p['type_name'] ?? 'غير محدد') ?></td>
                                    <td><?= htmlspecialchars($p['doctor_name'] ?? '—') ?></td>
                                    <td><?= PAYMENT_METHODS[$p['payment_method']] ?></td>
                                    <td><?= htmlspecialchars($p['receipt_number'] ?: '—') ?></td>
                                    <td><?= htmlspecialchars($p['staff_name'] ?? '—') ?></td>
                                    <td><b><?= $money($p['amount']) ?></b></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot><tr><td colspan="7">المجموع (<?= $count ?> دفعة)</td><td><?= $money($total) ?></td></tr></tfoot>
                    </table>
                </div>
            </section>
        <?php endif; ?>
    </main>
</body>
</html>
