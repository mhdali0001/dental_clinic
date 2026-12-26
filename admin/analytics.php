<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/xlsx.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin('admin');

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

$success_message = '';
$error_message = '';

// فلترة التحليلات
$date_from = $_GET['date_from'] ?? date('Y-m-01'); // بداية الشهر الحالي
$date_to = $_GET['date_to'] ?? date('Y-m-d'); // اليوم الحالي
$doctor_id = $_GET['doctor_id'] ?? 'all';

// جلب قائمة الأطباء
try {
    $doctors = $pdo->query("
        SELECT id, full_name, username
        FROM users
        WHERE role = 'doctor' AND is_active = 1
        ORDER BY full_name
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $doctors = [];
    $error_message = "خطأ في جلب قائمة الأطباء: " . $e->getMessage();
}

// جلب البيانات التحليلية
$analytics_data = [];

try {
    // إحصائيات الأداء العامة
    // العلاجات والمواعيد تُجمع كل منها وحدها: ربطهما مباشرة يكرر كل علاج بعدد مواعيد الطبيب
    $analytics_data['performance'] = $pdo->prepare("
        SELECT
            u.id as user_id,
            u.full_name,
            u.username,
            COALESCE(t.unique_patients, 0) as unique_patients,
            COALESCE(t.total_treatments, 0) as total_treatments,
            COALESCE(a.total_appointments, 0) as total_appointments,
            COALESCE(t.total_revenue, 0) as total_revenue,
            COALESCE(t.avg_treatment_cost, 0) as avg_treatment_cost,
            COALESCE(a.completed_appointments, 0) as completed_appointments,
            COALESCE(a.cancelled_appointments, 0) as cancelled_appointments,
            a.completed_appointments * 100.0 / a.total_appointments as completion_rate
        FROM users u
        LEFT JOIN (
            SELECT doctor_id,
                   COUNT(DISTINCT patient_id) as unique_patients,
                   COUNT(*) as total_treatments,
                   SUM(cost) as total_revenue,
                   AVG(cost) as avg_treatment_cost
            FROM treatments
            WHERE treatment_date BETWEEN ? AND ?
            GROUP BY doctor_id
        ) t ON t.doctor_id = u.id
        LEFT JOIN (
            SELECT created_by,
                   COUNT(*) as total_appointments,
                   COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed_appointments,
                   COUNT(CASE WHEN status = 'cancelled' THEN 1 END) as cancelled_appointments
            FROM appointments
            WHERE appointment_date BETWEEN ? AND ?
            GROUP BY created_by
        ) a ON a.created_by = u.id
        WHERE u.role = 'doctor' AND u.is_active = 1
        " . ($doctor_id !== 'all' ? "AND u.id = ?" : "") . "
        ORDER BY total_treatments DESC, u.full_name
    ");

    $params = [$date_from, $date_to, $date_from, $date_to];
    if ($doctor_id !== 'all') {
        $params[] = $doctor_id;
    }
    $analytics_data['performance']->execute($params);
    $analytics_data['performance'] = $analytics_data['performance']->fetchAll(PDO::FETCH_ASSOC);

    // بيانات الأداء اليومي للرسم البياني
    $analytics_data['daily_performance'] = [];
    $date_range = [];
    $current_date = new DateTime($date_from);
    $end_date = new DateTime($date_to);

    while ($current_date <= $end_date) {
        $date = $current_date->format('Y-m-d');
        $date_range[] = $date;

        $daily_query = $pdo->prepare("
            SELECT
                u.id as user_id,
                u.full_name,
                (SELECT COUNT(*) FROM treatments t WHERE t.doctor_id = u.id AND t.treatment_date = ?) as treatments,
                (SELECT COUNT(*) FROM appointments a WHERE a.created_by = u.id AND a.appointment_date = ?) as appointments,
                (SELECT COALESCE(SUM(t.cost), 0) FROM treatments t WHERE t.doctor_id = u.id AND t.treatment_date = ?) as revenue
            FROM users u
            WHERE u.role = 'doctor' AND u.is_active = 1
            " . ($doctor_id !== 'all' ? "AND u.id = ?" : "") . "
        ");

        $daily_params = [$date, $date, $date];
        if ($doctor_id !== 'all') {
            $daily_params[] = $doctor_id;
        }
        $daily_query->execute($daily_params);
        $analytics_data['daily_performance'][$date] = $daily_query->fetchAll(PDO::FETCH_ASSOC);

        $current_date->add(new DateInterval('P1D'));
    }

    // تحليل أنواع العلاجات
    $analytics_data['treatment_types'] = $pdo->prepare("
        SELECT
            COALESCE(MAX(tt.name_ar), t.treatment_type) as treatment_type,
            u.full_name as doctor_name,
            COUNT(t.id) as count,
            COALESCE(SUM(t.cost), 0) as total_cost,
            COALESCE(AVG(t.cost), 0) as avg_cost
        FROM treatments t
        JOIN users u ON t.doctor_id = u.id
        LEFT JOIN treatment_types tt ON tt.code = t.treatment_type
        WHERE DATE(t.treatment_date) BETWEEN ? AND ?
        " . ($doctor_id !== 'all' ? "AND u.id = ?" : "") . "
        GROUP BY t.treatment_type, u.id, u.full_name
        ORDER BY count DESC
    ");

    $treatment_params = [$date_from, $date_to];
    if ($doctor_id !== 'all') {
        $treatment_params[] = $doctor_id;
    }
    $analytics_data['treatment_types']->execute($treatment_params);
    $analytics_data['treatment_types'] = $analytics_data['treatment_types']->fetchAll(PDO::FETCH_ASSOC);

    // تحليل معدلات الدفع
    $analytics_data['payment_analysis'] = $pdo->prepare("
        SELECT
            u.full_name as doctor_name,
            COUNT(t.id) as total_treatments,
            COUNT(CASE WHEN t.payment_status = 'paid' THEN 1 END) as paid_treatments,
            COUNT(CASE WHEN t.payment_status = 'partial' THEN 1 END) as partial_treatments,
            COUNT(CASE WHEN t.payment_status = 'unpaid' THEN 1 END) as unpaid_treatments,
            (COUNT(CASE WHEN t.payment_status = 'paid' THEN 1 END) * 100.0 / NULLIF(COUNT(t.id), 0)) as payment_rate
        FROM treatments t
        JOIN users u ON t.doctor_id = u.id
        WHERE DATE(t.treatment_date) BETWEEN ? AND ?
        " . ($doctor_id !== 'all' ? "AND u.id = ?" : "") . "
        GROUP BY u.id, u.full_name
        ORDER BY payment_rate DESC
    ");

    $payment_params = [$date_from, $date_to];
    if ($doctor_id !== 'all') {
        $payment_params[] = $doctor_id;
    }
    $analytics_data['payment_analysis']->execute($payment_params);
    $analytics_data['payment_analysis'] = $analytics_data['payment_analysis']->fetchAll(PDO::FETCH_ASSOC);

    // إحصائيات المواعيد والحضور
    $analytics_data['appointment_analysis'] = $pdo->prepare("
        SELECT
            u.full_name as doctor_name,
            COUNT(a.id) as total_appointments,
            COUNT(CASE WHEN a.status = 'completed' THEN 1 END) as completed,
            COUNT(CASE WHEN a.status = 'cancelled' THEN 1 END) as cancelled,
            COUNT(CASE WHEN a.status = 'no_show' THEN 1 END) as no_show,
            (COUNT(CASE WHEN a.status = 'completed' THEN 1 END) * 100.0 / NULLIF(COUNT(a.id), 0)) as completion_rate,
            (COUNT(CASE WHEN a.status = 'cancelled' THEN 1 END) * 100.0 / NULLIF(COUNT(a.id), 0)) as cancellation_rate
        FROM appointments a
        JOIN users u ON a.created_by = u.id
        WHERE DATE(a.appointment_date) BETWEEN ? AND ?
        " . ($doctor_id !== 'all' ? "AND u.id = ?" : "") . "
        GROUP BY u.id, u.full_name
        ORDER BY completion_rate DESC
    ");

    $appointment_params = [$date_from, $date_to];
    if ($doctor_id !== 'all') {
        $appointment_params[] = $doctor_id;
    }
    $analytics_data['appointment_analysis']->execute($appointment_params);
    $analytics_data['appointment_analysis'] = $analytics_data['appointment_analysis']->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    $error_message = "خطأ في جلب البيانات التحليلية: " . $e->getMessage();
    $analytics_data = [];
}

// تصدير أحد الجداول التفصيلية إلى Excel بنفس الفترة والطبيب المعروضين
$export = $_GET['export'] ?? '';
if ($analytics_data && in_array($export, ['payment', 'appointment', 'treatment'], true)) {
    $rate = fn($value) => number_format((float)$value, 1, '.', '') . '%';
    if ($export === 'payment') {
        $title = 'تحليل معدلات الدفع';
        $rows = [['الطبيب', 'إجمالي العلاجات', 'مدفوع', 'جزئي', 'غير مدفوع', 'معدل الدفع']];
        foreach ($analytics_data['payment_analysis'] as $p) {
            $rows[] = [$p['doctor_name'], (int)$p['total_treatments'], (int)$p['paid_treatments'], (int)$p['partial_treatments'], (int)$p['unpaid_treatments'], $rate($p['payment_rate'])];
        }
    } elseif ($export === 'appointment') {
        $title = 'تحليل المواعيد';
        $rows = [['الطبيب', 'إجمالي المواعيد', 'مكتمل', 'ملغي', 'لم يحضر', 'معدل الإنجاز', 'معدل الإلغاء']];
        foreach ($analytics_data['appointment_analysis'] as $a) {
            $rows[] = [$a['doctor_name'], (int)$a['total_appointments'], (int)$a['completed'], (int)$a['cancelled'], (int)$a['no_show'], $rate($a['completion_rate']), $rate($a['cancellation_rate'])];
        }
    } else {
        $title = 'تحليل أنواع العلاجات';
        $rows = [['نوع العلاج', 'الطبيب', 'العدد', 'إجمالي التكلفة (ل.س)', 'متوسط التكلفة (ل.س)']];
        foreach ($analytics_data['treatment_types'] as $t) {
            $rows[] = [$t['treatment_type'], $t['doctor_name'], (int)$t['count'], (float)$t['total_cost'], round((float)$t['avg_cost'], 2)];
        }
    }
    logActivity($_SESSION['user_id'], 'export', null, null, "تصدير $title للفترة $date_from إلى $date_to");
    sendXlsx("$title $date_from إلى $date_to", [$title => $rows]);
}
$export_url = fn($table) => htmlspecialchars('?' . http_build_query(['date_from' => $date_from, 'date_to' => $date_to, 'doctor_id' => $doctor_id, 'export' => $table]));

// تحضير البيانات للرسوم البيانية
$chart_data = [
    'dates' => [],
    'doctors' => [],
    'treatments' => [],
    'appointments' => [],
    'revenue' => []
];

if (!empty($analytics_data['daily_performance'])) {
    $chart_data['dates'] = array_keys($analytics_data['daily_performance']);

    // تجميع البيانات حسب الطبيب
    $doctors_chart_data = [];
    foreach ($analytics_data['daily_performance'] as $date => $doctors_data) {
        foreach ($doctors_data as $doctor) {
            if (!isset($doctors_chart_data[$doctor['full_name']])) {
                $doctors_chart_data[$doctor['full_name']] = [
                    'treatments' => [],
                    'appointments' => [],
                    'revenue' => []
                ];
            }
            $doctors_chart_data[$doctor['full_name']]['treatments'][] = $doctor['treatments'];
            $doctors_chart_data[$doctor['full_name']]['appointments'][] = $doctor['appointments'];
            $doctors_chart_data[$doctor['full_name']]['revenue'][] = $doctor['revenue'];
        }
    }
    $chart_data['doctors_data'] = $doctors_chart_data;
}
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تحليلات الأداء - إدارة العيادة</title>
    <script src="../assets/vendor/tailwind-play.js"></script>
    <link rel="stylesheet" href="../assets/vendor/fontawesome/css/all.min.css">
    <script src="../assets/vendor/chart.js"></script>
    <link rel="stylesheet" href="../assets/css/admin-analytics.css?v=<?= filemtime(__DIR__ . '/../assets/css/admin-analytics.css') ?>">
</head>
<body class="bg-gray-50">
    <?php
    $pageTitle = 'تحليلات الأداء المتقدمة';
    $pageIcon = 'fas fa-chart-line';
    $pageSubtitle = 'لوحة تحكم تحليلية شاملة';
    include 'includes/admin_header.php';
    ?>

    <main class="an max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        <?php if ($error_message): ?>
            <p class="an-error" role="alert"><?= htmlspecialchars($error_message) ?></p>
        <?php endif; ?>

        <section class="an-card">
            <h2><i class="fas fa-filter"></i> فلترة التحليلات</h2>
            <form method="GET" class="an-filters">
                <label>من تاريخ
                    <input type="date" name="date_from" value="<?= htmlspecialchars($date_from) ?>">
                </label>
                <label>إلى تاريخ
                    <input type="date" name="date_to" value="<?= htmlspecialchars($date_to) ?>">
                </label>
                <label>الطبيب
                    <select name="doctor_id">
                        <option value="all">جميع الأطباء</option>
                        <?php foreach ($doctors as $doctor): ?>
                            <option value="<?= $doctor['id'] ?>" <?= $doctor_id == $doctor['id'] ? 'selected' : '' ?>><?= htmlspecialchars($doctor['full_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button type="submit"><i class="fas fa-chart-line"></i> تحليل البيانات</button>
            </form>
        </section>

        <?php if (!empty($analytics_data['performance'])): ?>
            <div class="an-doctors">
                <?php foreach ($analytics_data['performance'] as $doctor): ?>
                    <article class="an-card">
                        <header class="an-person">
                            <span class="an-icon"><i class="fas fa-user-md"></i></span>
                            <div>
                                <h3><?= htmlspecialchars($doctor['full_name']) ?></h3>
                                <p dir="ltr">@<?= htmlspecialchars($doctor['username']) ?></p>
                            </div>
                        </header>
                        <dl class="an-stats">
                            <div><dt>المرضى</dt> <dd><?= $doctor['unique_patients'] ?></dd></div>
                            <div><dt>العلاجات</dt> <dd><?= $doctor['total_treatments'] ?></dd></div>
                            <div><dt>المواعيد</dt> <dd><?= $doctor['total_appointments'] ?></dd></div>
                            <div class="is-wide"><dt>قيمة العلاجات</dt> <dd><?= number_format($doctor['total_revenue']) ?> ل.س</dd></div>
                            <div class="is-wide"><dt>معدل الإنجاز</dt> <dd><?= number_format($doctor['completion_rate'] ?? 0, 1) ?>%</dd></div>
                        </dl>
                        <span class="an-bar is-good"><i style="width: <?= min($doctor['completion_rate'] ?? 0, 100) ?>%"></i></span>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="an-pair">
            <section class="an-card">
                <h2><i class="fas fa-chart-line"></i> الأداء اليومي</h2>
                <div class="an-chart"><canvas id="dailyPerformanceChart"></canvas></div>
            </section>
            <section class="an-card">
                <h2><i class="fas fa-chart-pie"></i> توزيع أنواع العلاجات</h2>
                <div class="an-chart"><canvas id="treatmentTypesChart"></canvas></div>
            </section>
        </div>

        <div class="an-pair">
            <section class="an-card">
                <div class="an-head">
                    <h2><i class="fas fa-credit-card"></i> تحليل معدلات الدفع</h2>
                    <a href="<?= $export_url('payment') ?>" class="an-btn"><i class="fas fa-download"></i> تصدير</a>
                </div>
                <div class="an-table overflow-x-auto">
                    <table>
                        <thead>
                            <tr><th>الطبيب</th><th>مدفوع</th><th>جزئي</th><th>غير مدفوع</th><th>المعدل</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($analytics_data['payment_analysis'] ?? [] as $payment): ?>
                                <tr>
                                    <td><b><?= htmlspecialchars($payment['doctor_name']) ?></b></td>
                                    <td><span class="an-pill is-good"><?= $payment['paid_treatments'] ?></span></td>
                                    <td><span class="an-pill is-warn"><?= $payment['partial_treatments'] ?></span></td>
                                    <td><span class="an-pill is-bad"><?= $payment['unpaid_treatments'] ?></span></td>
                                    <td>
                                        <div class="an-rate">
                                            <span class="an-bar"><i style="width: <?= (float)$payment['payment_rate'] ?>%"></i></span>
                                            <b><?= number_format($payment['payment_rate'], 1) ?>%</b>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (empty($analytics_data['payment_analysis'])): ?><p class="an-empty">لا توجد علاجات في هذه الفترة.</p><?php endif; ?>
            </section>

            <section class="an-card">
                <div class="an-head">
                    <h2><i class="fas fa-calendar-check"></i> تحليل المواعيد</h2>
                    <a href="<?= $export_url('appointment') ?>" class="an-btn"><i class="fas fa-download"></i> تصدير</a>
                </div>
                <div class="an-table overflow-x-auto">
                    <table>
                        <thead>
                            <tr><th>الطبيب</th><th>مكتمل</th><th>ملغي</th><th>لم يحضر</th><th>معدل الإنجاز</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($analytics_data['appointment_analysis'] ?? [] as $appointment): ?>
                                <tr>
                                    <td><b><?= htmlspecialchars($appointment['doctor_name']) ?></b></td>
                                    <td><span class="an-pill is-good"><?= $appointment['completed'] ?></span></td>
                                    <td><span class="an-pill is-bad"><?= $appointment['cancelled'] ?></span></td>
                                    <td><span class="an-pill"><?= $appointment['no_show'] ?? 0 ?></span></td>
                                    <td>
                                        <div class="an-rate">
                                            <span class="an-bar is-good"><i style="width: <?= (float)($appointment['completion_rate'] ?? 0) ?>%"></i></span>
                                            <b><?= number_format($appointment['completion_rate'] ?? 0, 1) ?>%</b>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (empty($analytics_data['appointment_analysis'])): ?><p class="an-empty">لا توجد مواعيد في هذه الفترة.</p><?php endif; ?>
            </section>
        </div>

        <section class="an-card">
            <div class="an-head">
                <h2><i class="fas fa-tooth"></i> تحليل أنواع العلاجات</h2>
                <a href="<?= $export_url('treatment') ?>" class="an-btn"><i class="fas fa-download"></i> تصدير</a>
            </div>
            <div class="an-table overflow-x-auto">
                <table id="treatmentTable">
                    <thead>
                        <tr>
                            <th>نوع العلاج</th>
                            <th>الطبيب</th>
                            <th><button type="button" data-sort="2">العدد <i class="fas fa-sort"></i></button></th>
                            <th><button type="button" data-sort="3">إجمالي التكلفة (ل.س) <i class="fas fa-sort"></i></button></th>
                            <th><button type="button" data-sort="4">متوسط التكلفة (ل.س) <i class="fas fa-sort"></i></button></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($analytics_data['treatment_types'] ?? [] as $treatment): ?>
                            <tr>
                                <td><b><?= htmlspecialchars($treatment['treatment_type']) ?></b></td>
                                <td><?= htmlspecialchars($treatment['doctor_name']) ?></td>
                                <td data-value="<?= (int)$treatment['count'] ?>"><?= (int)$treatment['count'] ?></td>
                                <td data-value="<?= (float)$treatment['total_cost'] ?>"><?= number_format($treatment['total_cost']) ?></td>
                                <td data-value="<?= (float)$treatment['avg_cost'] ?>"><?= number_format($treatment['avg_cost']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (empty($analytics_data['treatment_types'])): ?><p class="an-empty">لا توجد علاجات في هذه الفترة.</p><?php endif; ?>
        </section>
    </main>

    <?php
    // الرسم الدائري: شريحة واحدة لكل نوع (الجدول يفصل النوع حسب الطبيب)
    $type_totals = [];
    foreach ($analytics_data['treatment_types'] ?? [] as $t) {
        $type_totals[$t['treatment_type']] = ($type_totals[$t['treatment_type']] ?? 0) + (int)$t['count'];
    }
    arsort($type_totals);
    $daily_sum = fn($key) => array_map(fn($date) => array_sum(array_column($analytics_data['daily_performance'][$date] ?? [], $key)), $chart_data['dates']);
    ?>
    <script>
        const chartData = <?= json_encode([
            'dates' => array_map(fn($date) => date('m/d', strtotime($date)), $chart_data['dates']),
            'treatments' => $daily_sum('treatments'),
            'appointments' => $daily_sum('appointments'),
            'types' => array_map('strval', array_keys($type_totals)),
            'counts' => array_values($type_totals),
        ], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;

        Chart.defaults.font.family = 'Almarai, sans-serif';
        Chart.defaults.font.size = 12;
        const legend = position => ({ position, rtl: true, textDirection: 'rtl', labels: { boxWidth: 10, boxHeight: 10, padding: 16 } });
        const line = (label, data, color) => ({ label, data, borderColor: color, backgroundColor: color + '1a', fill: true, borderWidth: 2, pointRadius: 2, pointHoverRadius: 5, cubicInterpolationMode: 'monotone' });

        new Chart(document.getElementById('dailyPerformanceChart'), {
            type: 'line',
            data: { labels: chartData.dates, datasets: [line('العلاجات', chartData.treatments, '#2a78d6'), line('المواعيد', chartData.appointments, '#0f9f8f')] },
            options: {
                maintainAspectRatio: false,
                interaction: { intersect: false, mode: 'index' },
                plugins: { legend: legend('top'), tooltip: { rtl: true, textDirection: 'rtl' } },
                scales: { y: { beginAtZero: true, ticks: { precision: 0 } }, x: { grid: { display: false }, ticks: { maxTicksLimit: 10, maxRotation: 0 } } }
            }
        });

        new Chart(document.getElementById('treatmentTypesChart'), {
            type: 'doughnut',
            data: {
                labels: chartData.types,
                datasets: [{ data: chartData.counts, backgroundColor: ['#2a78d6', '#0f9f8f', '#e8a317', '#d9534f', '#7c6bd6', '#0891b2', '#65a30d', '#ea580c', '#db2777', '#64748b'], borderColor: '#fff', borderWidth: 2 }]
            },
            options: { maintainAspectRatio: false, cutout: '62%', plugins: { legend: legend('bottom'), tooltip: { rtl: true, textDirection: 'rtl' } } }
        });

        // ترتيب جدول الأنواع تنازلياً، وبالضغط ثانيةً تصاعدياً
        document.querySelectorAll('#treatmentTable [data-sort]').forEach(button => button.addEventListener('click', () => {
            const column = +button.dataset.sort, body = document.querySelector('#treatmentTable tbody');
            const direction = button.dataset.direction === 'desc' ? 1 : -1;
            button.dataset.direction = direction === 1 ? 'asc' : 'desc';
            [...body.rows].sort((a, b) => direction * (a.cells[column].dataset.value - b.cells[column].dataset.value)).forEach(row => body.appendChild(row));
        }));
    </script>
</body>
</html>