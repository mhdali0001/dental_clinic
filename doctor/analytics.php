<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin('doctor');

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

try {
    $doctor_id = $_SESSION['user_id'];
    
    // إحصائيات الأشهر الـ 12 الماضية
    $month_names = ['كانون الثاني', 'شباط', 'آذار', 'نيسان', 'أيار', 'حزيران', 'تموز', 'آب', 'أيلول', 'تشرين الأول', 'تشرين الثاني', 'كانون الأول'];
    $monthlyStats = [];
    for ($i = 11; $i >= 0; $i--) {
        $month = date('Y-m', strtotime("first day of -$i month"));
        $time = strtotime("first day of -$i month");
        $monthName = $month_names[(int)date('n', $time) - 1];
        $monthYear = date('Y', $time);

        // علاجات الشهر
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as count, SUM(COALESCE(cost, 0)) as revenue 
            FROM treatments 
            WHERE doctor_id = ? AND DATE_FORMAT(COALESCE(treatment_date, created_at), '%Y-%m') = ?
        ");
        $stmt->execute([$doctor_id, $month]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $monthlyStats[] = [
            'month' => $monthName,
            'year' => $monthYear,
            'treatments' => $result['count'] ?? 0,
            'revenue' => $result['revenue'] ?? 0
        ];
    }
    
    // إحصائيات أنواع العلاجات (بالاسم العربي للنوع)
    $stmt = $pdo->prepare("
        SELECT COALESCE(tt.name_ar, t.treatment_type) AS treatment_type, COUNT(*) as count, SUM(COALESCE(t.cost, 0)) as revenue
        FROM treatments t
        LEFT JOIN treatment_types tt ON tt.code = t.treatment_type
        WHERE t.doctor_id = ?
        GROUP BY COALESCE(tt.name_ar, t.treatment_type)
        ORDER BY count DESC, revenue DESC
    ");
    $stmt->execute([$doctor_id]);
    $treatmentTypes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // إحصائيات المرضى حسب العمر
    $stmt = $pdo->prepare("
        SELECT 
            CASE 
                WHEN p.age < 18 THEN 'أقل من 18'
                WHEN p.age BETWEEN 18 AND 30 THEN '18-30'
                WHEN p.age BETWEEN 31 AND 50 THEN '31-50'
                WHEN p.age > 50 THEN 'أكثر من 50'
                ELSE 'غير محدد'
            END as age_group,
            COUNT(DISTINCT t.patient_id) as patient_count
        FROM treatments t
        JOIN patients p ON t.patient_id = p.id
        WHERE t.doctor_id = ?
        GROUP BY age_group
        ORDER BY patient_count DESC
    ");
    $stmt->execute([$doctor_id]);
    $ageGroups = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // إحصائيات الجنس
    $stmt = $pdo->prepare("
        SELECT p.gender, COUNT(DISTINCT t.patient_id) as patient_count
        FROM treatments t
        JOIN patients p ON t.patient_id = p.id
        WHERE t.doctor_id = ?
        GROUP BY p.gender
    ");
    $stmt->execute([$doctor_id]);
    $genderStats = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // توزيع أيام الأسبوع (1 = الأحد)
    $stmt = $pdo->prepare("
        SELECT DAYOFWEEK(COALESCE(treatment_date, created_at)) as day, COUNT(*) as count
        FROM treatments 
        WHERE doctor_id = ?
        GROUP BY day
    ");
    $stmt->execute([$doctor_id]);
    $weekDays = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    
    // إحصائيات الساعات
    $stmt = $pdo->prepare("
        SELECT HOUR(created_at) as hour, COUNT(*) as count
        FROM treatments 
        WHERE doctor_id = ?
        GROUP BY HOUR(created_at)
        ORDER BY hour
    ");
    $stmt->execute([$doctor_id]);
    $hourlyStats = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    $error = "خطأ في قاعدة البيانات: " . $e->getMessage();
    $monthlyStats = $treatmentTypes = $ageGroups = $genderStats = $weekDays = $hourlyStats = [];
}

// ---------- تجهيز بيانات العرض ----------
$money = fn($v) => number_format((float)$v, 0);
// رقم مختصر فوق الأعمدة وعلى المحور
$short = fn($v) => $v >= 1e9 ? round($v / 1e9, 1) . ' مليار' : ($v >= 1e6 ? round($v / 1e6, 1) . ' م' : ($v >= 1e3 ? round($v / 1e3, 1) . ' ألف' : (string)round($v)));

$year_value = array_sum(array_column($monthlyStats, 'revenue'));
$year_count = array_sum(array_column($monthlyStats, 'treatments'));
$current = $monthlyStats[11] ?? ['revenue' => 0, 'treatments' => 0];
$previous = $monthlyStats[10] ?? ['revenue' => 0, 'treatments' => 0];
$total_patients = array_sum(array_column($ageGroups, 'patient_count'));
$total_treatments = array_sum(array_column($treatmentTypes, 'count'));
$total_value = array_sum(array_column($treatmentTypes, 'revenue'));

// التغيّر عن الشهر الماضي: [الصنف، النص]
$delta = function ($now, $before) {
    if ($before <= 0) {
        return ['', $now > 0 ? 'لا توجد بيانات للشهر الماضي' : 'لا توجد حركة بعد'];
    }
    $p = (int)round(($now - $before) / $before * 100);
    return [$p > 0 ? 'is-up' : ($p < 0 ? 'is-down' : ''), ($p > 0 ? '▲ ' : ($p < 0 ? '▼ ' : '')) . abs($p) . '% عن الشهر الماضي'];
};

// أعلى المحور: أقرب رقم "مستدير" فوق أكبر قيمة
$ceil_axis = function ($max) {
    if ($max <= 0) return 1;
    $unit = pow(10, floor(log10($max)));
    foreach ([1, 2, 4, 5, 8, 10] as $step) {
        if ($step * $unit >= $max) return $step * $unit;
    }
};

// أعمدة: [التسمية، القيمة، سطر التلميح، التسمية الفرعية]
$columns = function (array $items, $label_all = false, $class = '') use ($ceil_axis, $short) {
    $values = array_column($items, 1);
    $top = $ceil_axis($values ? max($values) : 0);
    $peak = $values ? max($values) : 0;
    echo '<div class="an-chart ' . $class . '"><div class="an-axis" aria-hidden="true"><span>' . $short($top) . '</span><span>' . ($top >= 2 ? $short($top / 2) : '') . '</span><span>0</span></div><div class="an-cols">';
    foreach ($items as $i => [$label, $value, $tip, $sub]) {
        $show = $value > 0 && ($label_all || $value == $peak || $i === count($items) - 1);
        echo '<div class="an-col" tabindex="0" data-tip="' . htmlspecialchars($tip) . '" aria-label="' . htmlspecialchars($tip) . '">'
           . '<div class="an-plot"><div class="an-bar" style="--v:' . round($value / $top * 100, 2) . '%">'
           . '<b' . ($show ? '' : ' class="is-extra"') . '>' . ($value > 0 ? $short($value) : '0') . '</b></div></div>'
           . '<span>' . htmlspecialchars($label) . ($sub !== '' ? '<small>' . htmlspecialchars($sub) . '</small>' : '') . '</span></div>';
    }
    echo '</div></div>';
};

// أشرطة أفقية: [الاسم، العدد، تفصيل]
$bars = function (array $items, $total) {
    $max = $items ? max(array_column($items, 1)) : 0;
    echo '<ul class="an-hbars">';
    foreach ($items as [$name, $count, $extra]) {
        echo '<li><div><span>' . htmlspecialchars($name) . '</span><b>' . $count . ' <small>' . ($total ? round($count / $total * 100) : 0) . '%</small></b></div>'
           . '<i><i style="width:' . ($max ? round($count / $max * 100, 2) : 0) . '%"></i></i>'
           . ($extra !== '' ? '<em>' . htmlspecialchars($extra) . '</em>' : '') . '</li>';
    }
    echo '</ul>';
};

$month_columns = array_map(fn($m) => [$m['month'], (float)$m['revenue'], $m['month'] . ' ' . $m['year'] . ': ' . $money($m['revenue']) . ' ل.س · ' . $m['treatments'] . ' علاج', $m['year']], $monthlyStats);

$types_rows = array_map(fn($t) => [$t['treatment_type'] ?: 'غير محدد', (int)$t['count'], ''], $treatmentTypes);
if (count($types_rows) > 7) {
    $rest = array_slice($types_rows, 6);
    $types_rows = array_merge(array_slice($types_rows, 0, 6), [['أنواع أخرى (' . count($rest) . ')', array_sum(array_column($rest, 1)), '']]);
}

$ages = array_column($ageGroups, 'patient_count', 'age_group');
$age_rows = [];
foreach (['أقل من 18', '18-30', '31-50', 'أكثر من 50', 'غير محدد'] as $group) {
    if ($group !== 'غير محدد' || isset($ages[$group])) {
        $age_rows[] = [$group === 'غير محدد' ? $group : $group . ' سنة', (int)($ages[$group] ?? 0), ''];
    }
}

$genders = array_column($genderStats, 'patient_count', 'gender');
$male = (int)($genders['male'] ?? 0);
$female = (int)($genders['female'] ?? 0);

// أيام الأسبوع بترتيبها بدءاً من السبت
$day_columns = [];
foreach ([7 => 'السبت', 1 => 'الأحد', 2 => 'الاثنين', 3 => 'الثلاثاء', 4 => 'الأربعاء', 5 => 'الخميس', 6 => 'الجمعة'] as $n => $name) {
    $count = (int)($weekDays[$n] ?? 0);
    $day_columns[] = [$name, $count, "$name: $count علاج", ''];
}
$hour_columns = array_map(fn($h) => [$h['hour'] . ':00', (int)$h['count'], 'الساعة ' . $h['hour'] . ':00 — ' . $h['count'] . ' علاج', ''], $hourlyStats);
$busiest = fn($cols) => $cols && max(array_column($cols, 1)) > 0 ? $cols[array_search(max(array_column($cols, 1)), array_column($cols, 1))][0] : null;

// Header configuration
$pageTitle = 'التحليلات والإحصائيات';
$pageIcon = 'fas fa-chart-line';
$pageSubtitle = 'أداؤك في العيادة: القيمة والعلاجات والمرضى وأوقات العمل';
$currentPage = 'analytics';
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $pageTitle ?> - عيادة الأسنان</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/tailwindcss/2.2.19/tailwind.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/analytics.css?v=<?= filemtime(__DIR__ . '/../assets/css/analytics.css') ?>" rel="stylesheet">
</head>
<body class="bg-gray-50">
    <?php include 'includes/doctor_header.php'; ?>

    <main class="an max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">

        <?php if (isset($error)): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-6">
                <i class="fas fa-exclamation-triangle ml-1"></i>
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <!-- المؤشرات الرئيسية -->
        <section class="an-kpis">
            <?php [$class, $text] = $delta($current['revenue'], $previous['revenue']); ?>
            <div class="an-card an-kpi">
                <span class="an-icon"><i class="fas fa-coins"></i></span>
                <p>قيمة علاجات هذا الشهر</p>
                <strong><?= $money($current['revenue']) ?> <small>ل.س</small></strong>
                <em class="<?= $class ?>"><?= $text ?></em>
            </div>
            <?php [$class, $text] = $delta($current['treatments'], $previous['treatments']); ?>
            <div class="an-card an-kpi">
                <span class="an-icon"><i class="fas fa-tooth"></i></span>
                <p>علاجات هذا الشهر</p>
                <strong><?= (int)$current['treatments'] ?></strong>
                <em class="<?= $class ?>"><?= $text ?></em>
            </div>
            <div class="an-card an-kpi">
                <span class="an-icon"><i class="fas fa-chart-line"></i></span>
                <p>القيمة خلال 12 شهراً</p>
                <strong><?= $money($year_value) ?> <small>ل.س</small></strong>
                <em><?= $year_count ?> علاج · متوسط <?= $money($year_count ? $year_value / $year_count : 0) ?></em>
            </div>
            <div class="an-card an-kpi">
                <span class="an-icon"><i class="fas fa-users"></i></span>
                <p>إجمالي المرضى</p>
                <strong class="an-patients"><?= $total_patients ?></strong>
                <em><?= $total_treatments ?> علاج منذ البداية</em>
            </div>
        </section>

        <!-- القيمة الشهرية -->
        <section class="an-card">
            <header><h2>قيمة العلاجات الشهرية</h2><span>آخر 12 شهراً · ل.س</span></header>
            <?php $columns($month_columns, false, 'an-months'); ?>
            <details class="an-data">
                <summary>عرض الأرقام في جدول</summary>
                <div class="an-scroll"><table>
                    <thead><tr><th>الشهر</th><th>العلاجات</th><th>القيمة (ل.س)</th></tr></thead>
                    <tbody>
                        <?php foreach (array_reverse($monthlyStats) as $m): ?>
                            <tr><td><?= $m['month'] . ' ' . $m['year'] ?></td><td><?= (int)$m['treatments'] ?></td><td><?= $money($m['revenue']) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
            </details>
        </section>

        <div class="an-two">
            <section class="an-card">
                <header><h2>أنواع العلاجات</h2><span>منذ البداية · عدد الحالات</span></header>
                <?php if ($types_rows) { $bars($types_rows, $total_treatments); } else { echo '<p class="an-empty">لا توجد علاجات بعد.</p>'; } ?>
            </section>

            <section class="an-card">
                <header><h2>المرضى حسب العمر والجنس</h2><span>منذ البداية</span></header>
                <?php if ($total_patients): ?>
                    <?php $bars($age_rows, $total_patients); ?>
                    <?php if ($male + $female): ?>
                        <div class="an-split" role="img" aria-label="ذكور <?= $male ?>، إناث <?= $female ?>">
                            <?php if ($male): ?><i class="is-male" style="flex-grow: <?= $male ?>"></i><?php endif; ?>
                            <?php if ($female): ?><i class="is-female" style="flex-grow: <?= $female ?>"></i><?php endif; ?>
                        </div>
                        <div class="an-legend">
                            <span><i class="is-male"></i>ذكور <b><?= $male ?></b> <small><?= round($male / ($male + $female) * 100) ?>%</small></span>
                            <span><i class="is-female"></i>إناث <b><?= $female ?></b> <small><?= round($female / ($male + $female) * 100) ?>%</small></span>
                        </div>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="an-empty">لا يوجد مرضى بعد.</p>
                <?php endif; ?>
            </section>

            <section class="an-card">
                <header><h2>أيام الأسبوع</h2><span><?= $busiest($day_columns) ? 'الأكثر ازدحاماً: ' . $busiest($day_columns) : 'منذ البداية' ?></span></header>
                <?php $columns($day_columns, true); ?>
            </section>

            <section class="an-card">
                <header><h2>ساعات العمل</h2><span><?= $busiest($hour_columns) ? 'ذروة التسجيل: ' . $busiest($hour_columns) : 'حسب وقت تسجيل العلاج' ?></span></header>
                <?php if ($hour_columns) { $columns($hour_columns, count($hour_columns) <= 10); } else { echo '<p class="an-empty">لا توجد علاجات بعد.</p>'; } ?>
            </section>
        </div>

        <section class="an-card">
            <header><h2>تفاصيل أنواع العلاجات</h2><span>منذ البداية</span></header>
            <?php if (!$treatmentTypes): ?>
                <p class="an-empty">لا توجد علاجات بعد.</p>
            <?php else: ?>
                <div class="an-scroll"><table>
                    <thead><tr><th>نوع العلاج</th><th>عدد الحالات</th><th>إجمالي القيمة (ل.س)</th><th>متوسط التكلفة</th><th>حصته من القيمة</th></tr></thead>
                    <tbody>
                        <?php foreach ($treatmentTypes as $type): $share = $total_value > 0 ? round($type['revenue'] / $total_value * 100) : 0; ?>
                            <tr>
                                <td><b><?= htmlspecialchars($type['treatment_type'] ?: 'غير محدد') ?></b></td>
                                <td><?= (int)$type['count'] ?></td>
                                <td><?= $money($type['revenue']) ?></td>
                                <td><?= $money($type['revenue'] / $type['count']) ?></td>
                                <td><span class="an-share"><i><i style="width: <?= $share ?>%"></i></i><?= $share ?>%</span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php endif; ?>
        </section>
    </main>
</body>
</html>
