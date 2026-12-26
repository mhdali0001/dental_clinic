<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/treatment_helpers.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin('doctor');

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

// التحقق من وجود معرف العلاج
$treatment_id = $_GET['id'] ?? 0;
if (!$treatment_id) {
    header('Location: treatments.php');
    exit;
}

$doctor_id = $_SESSION['user_id'];

// جلب بيانات العلاج
try {
    $stmt = $pdo->prepare("
        SELECT t.*, p.name as patient_name, p.phone, p.age, p.gender, p.address,
               p.medical_history, p.allergies, p.blood_type, p.emergency_contact,
               a.appointment_time, a.appointment_date,
               d.full_name as doctor_name,
               COALESCE(SUM(pay.amount), 0) as total_paid
        FROM treatments t 
        JOIN patients p ON t.patient_id = p.id 
        LEFT JOIN appointments a ON t.appointment_id = a.id
        LEFT JOIN users d ON t.doctor_id = d.id
        LEFT JOIN payments pay ON t.id = pay.treatment_id
        WHERE t.id = ?
        GROUP BY t.id
    ");
    $stmt->execute([$treatment_id]);
    $treatment = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$treatment) {
        header('Location: treatments.php');
        exit;
    }

    // المدفوع من تكلفة العلاج: دفعاته المباشرة، مع ما خُصم له من دفعات المريض الأخرى
    $direct_paid = (float)$treatment['total_paid'];
    $treatment['total_paid'] = treatmentPaidAmounts($treatment['patient_id'])[$treatment['id']];
    $shared_paid = round($treatment['total_paid'] - $direct_paid, 2);
} catch (PDOException $e) {
    $error_message = "خطأ في قاعدة البيانات: " . $e->getMessage();
    $treatment = null;
}

// جلب تاريخ الدفعات
try {
    $stmt = $pdo->prepare("
        SELECT pay.*, u.full_name as created_by_name
        FROM payments pay
        LEFT JOIN users u ON pay.created_by = u.id
        WHERE pay.treatment_id = ?
        ORDER BY pay.payment_date DESC
    ");
    $stmt->execute([$treatment_id]);
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $payments = [];
}

// جلب العلاجات السابقة للمريض
try {
    $stmt = $pdo->prepare("
        SELECT t.*, d.full_name as doctor_name
        FROM treatments t
        LEFT JOIN users d ON t.doctor_id = d.id
        WHERE t.patient_id = ? AND t.id != ?
        ORDER BY t.treatment_date DESC
        LIMIT 5
    ");
    $stmt->execute([$treatment['patient_id'], $treatment_id]);
    $previous_treatments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $previous_treatments = [];
}

// جلب مراحل العلاج إذا كانت موجودة
$treatment_stages = [];
if (!empty($treatment['treatment_stages'])) {
    $stages_json = $treatment['treatment_stages'];
    if (is_string($stages_json)) {
        $decoded = json_decode($stages_json, true); // قد تكون قيمة مفردة لا قائمة
        $treatment_stages = is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
    }
}

// حساب التقدم في المراحل
$stages_progress = [
    'total' => count($treatment_stages),
    'completed' => 0,
    'percentage' => 0
];

foreach ($treatment_stages as $stage) {
    if (isset($stage['completed']) && $stage['completed']) {
        $stages_progress['completed']++;
    }
}

if ($stages_progress['total'] > 0) {
    $stages_progress['percentage'] = round(($stages_progress['completed'] / $stages_progress['total']) * 100);
}

// حساب المبالغ
$remaining_balance = ($treatment['cost'] ?? 0) - $treatment['total_paid'];

// أسماء أنواع العلاجات من الإعدادات؛ القائمة الثابتة للأنواع القديمة غير الموجودة فيها
$treatment_types = [
    'cleaning' => 'تنظيف الأسنان',
    'filling' => 'حشو الأسنان',
    'extraction' => 'قلع الأسنان',
    'root_canal' => 'علاج عصب',
    'crown' => 'تاج الأسنان',
    'bridge' => 'جسر الأسنان',
    'implant' => 'زراعة الأسنان',
    'orthodontics' => 'تقويم الأسنان',
    'whitening' => 'تبييض الأسنان',
    'dentures' => 'طقم أسنان',
    'scaling' => 'تقليح الأسنان',
    'consultation' => 'استشارة',
    'emergency' => 'علاج طارئ',
    'surgery' => 'جراحة الفم',
    'periodontal' => 'علاج اللثة',
    'preventive' => 'علاج وقائي',
    'cosmetic' => 'علاج تجميلي',
    'other' => 'أخرى'
];

// الحصول على اسم نوع العلاج
try {
    $treatment_types = $pdo->query("SELECT code, name_ar FROM treatment_types")->fetchAll(PDO::FETCH_KEY_PAIR) + $treatment_types;
} catch (PDOException $e) {
    // تبقى القائمة الثابتة
}
$treatment_type_name = $treatment_types[$treatment['treatment_type']] ?? $treatment['treatment_type'];

// Header configuration
$pageTitle = 'تفاصيل العلاج';
$pageIcon = 'fas fa-file-medical-alt';
$pageSubtitle = 'معلومات مفصلة عن العلاج';
$currentPage = 'treatments';

// ---------- تجهيز بيانات العرض ----------
$money = fn($v) => number_format((float)$v, round((float)$v, 2) == round((float)$v) ? 0 : 2);
$date = fn($v) => date('d/m/Y', strtotime($v));

$statuses = ['completed' => 'مكتمل', 'in_progress' => 'قيد التنفيذ', 'scheduled' => 'مجدول', 'cancelled' => 'موقوف'];
$payment_texts = ['paid' => 'مدفوع بالكامل', 'partial' => 'مدفوع جزئياً', 'unpaid' => 'غير مدفوع'];
$methods = ['cash' => 'نقداً', 'card' => 'بطاقة ائتمانية', 'bank_transfer' => 'تحويل بنكي', 'insurance' => 'تأمين'];

if ($treatment) {
    $cost = (float)($treatment['cost'] ?? 0);
    $due = max(0, round($remaining_balance, 2));
    $paid_percentage = $cost > 0 ? (int)min(100, round($treatment['total_paid'] / $cost * 100)) : 0;
    $add_payment_url = "../nurse/patient_balance.php?action=add_payment&patient_id={$treatment['patient_id']}&treatment_id={$treatment['id']}";
    $can_continue = !in_array($treatment['status'], ['completed', 'cancelled'], true) && $treatment_stages && $stages_progress['percentage'] < 100;
    $agreed_note = (string)($treatment['agreed_cost_note'] ?? '');

    // السجل السريري: [العنوان، الأيقونة، النص]
    $record = array_filter([
        ['الأعراض', 'fa-comment-medical', $treatment['symptoms']],
        ['التشخيص', 'fa-stethoscope', $treatment['diagnosis']],
        ['العلاج المقدَّم', 'fa-hand-holding-medical', $treatment['treatment_details']],
        ['الأدوية الموصوفة', 'fa-prescription-bottle-alt', $treatment['medications']],
        ['ملاحظات إضافية', 'fa-sticky-note', $treatment['notes']],
        ['ملاحظات الإكمال', 'fa-check-circle', $treatment['completion_notes']],
    ], fn($row) => trim((string)$row[2]) !== '');

    $decoded = json_decode((string)($treatment['teeth_numbers'] ?? ''), true) ?? $treatment['teeth_numbers'];
    $teeth_numbers = array_map('strval', array_values(array_filter((array)$decoded, 'is_scalar')));
    $teeth_numbers = array_values(array_filter($teeth_numbers, 'ctype_digit'));
    $primary_count = count(array_filter($teeth_numbers, fn($n) => $n >= 51));
    $dentition = !$primary_count ? 'perm' : ($primary_count === count($teeth_numbers) ? 'prim' : 'mixed');

    $next_date = $treatment['next_appointment_date'];
    $next_state = null;
    if ($next_date) {
        if (strtotime($next_date) < strtotime('today')) {
            $next_state = ['is-danger', 'متأخر'];
        } elseif (strtotime($next_date) <= strtotime('+3 days')) {
            $next_state = ['is-warning', 'قريب'];
        } else {
            $next_state = ['is-info', 'قادم'];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $pageTitle ?> - عيادة الأسنان</title>
    <link href="../assets/vendor/tailwind-2.2.19.min.css" rel="stylesheet">
    <link href="../assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/treatment-form.css?v=<?= filemtime(__DIR__ . '/../assets/css/treatment-form.css') ?>" rel="stylesheet">
    <link href="../assets/css/treatment-details.css?v=<?= filemtime(__DIR__ . '/../assets/css/treatment-details.css') ?>" rel="stylesheet">
</head>
<body class="bg-gray-50">
    <?php include 'includes/doctor_header.php'; ?>

    <main class="trx max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">

        <?php if (isset($error_message)): ?>
            <div class="trx-flash is-error"><i class="fas fa-exclamation-triangle"></i> <?= htmlspecialchars($error_message) ?></div>
        <?php endif; ?>

        <?php if (isset($_GET['updated']) || isset($_GET['deleted'])): ?>
            <div class="trx-flash no-print"><i class="fas fa-check-circle"></i> <?= isset($_GET['deleted']) ? 'تم حذف الدفعة' : 'تم حفظ التعديلات بنجاح' ?></div>
        <?php endif; ?>

        <?php if (!$treatment): ?>
            <div class="trx-card text-center">
                <p class="mb-4">لم يتم العثور على العلاج المطلوب.</p>
                <a href="treatments.php" class="trx-btn is-solid">العودة لقائمة العلاجات</a>
            </div>
        <?php else: ?>

        <div class="trx-print-head">
            <strong>تقرير علاج — عيادة الأسنان</strong>
            <span>تاريخ الطباعة: <?= date('d/m/Y') ?></span>
        </div>

        <!-- رأس الصفحة -->
        <header class="trx-hero">
            <img class="trx-hero-mark" src="../assets/img/edsm-icon-light.png" alt="">

            <div class="trx-hero-bar no-print">
                <nav class="trx-crumbs" aria-label="المسار">
                    <a href="treatments.php"><i class="fas fa-arrow-right"></i> العلاجات</a>
                    <span>/</span>
                    <span>تفاصيل العلاج</span>
                </nav>
                <div class="trx-hero-actions">
                    <?php if ($can_continue): ?>
                        <a href="treatment_new.php?complete_id=<?= $treatment['id'] ?>" class="trx-btn is-teal"><i class="fas fa-play"></i> متابعة العلاج</a>
                    <?php endif; ?>
                    <a href="treatments.php?action=edit&amp;id=<?= $treatment['id'] ?>&amp;back=details" class="trx-btn is-white"><i class="fas fa-pen"></i> تعديل العلاج</a>
                    <button type="button" onclick="window.print()" class="trx-btn"><i class="fas fa-print"></i> طباعة التقرير</button>
                </div>
            </div>

            <div class="trx-hero-main">
                <span class="trx-hero-icon"><i class="fas fa-tooth"></i></span>
                <div class="trx-hero-text">
                    <div class="trx-hero-title">
                        <h1><?= htmlspecialchars($treatment_type_name) ?></h1>
                        <span class="trx-badge is-<?= htmlspecialchars((string)($treatment['status'] ?: 'none')) ?>"><?= $statuses[$treatment['status']] ?? 'غير محدد' ?></span>
                    </div>
                    <ul class="trx-meta">
                        <li><i class="fas fa-user"></i>
                            <a href="patient_profile.php?id=<?= $treatment['patient_id'] ?>"><?= htmlspecialchars($treatment['patient_name']) ?></a></li>
                        <li><i class="fas fa-calendar-day"></i>
                            <?= ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'][(int)date('w', strtotime($treatment['treatment_date']))] ?>
                            <?= $date($treatment['treatment_date']) ?></li>
                        <?php if ($treatment['appointment_time']): ?>
                            <li><i class="fas fa-clock"></i> <?= date('H:i', strtotime($treatment['appointment_time'])) ?></li>
                        <?php endif; ?>
                        <li><i class="fas fa-user-md"></i> د. <?= htmlspecialchars(preg_replace('/^د\.\s*/u', '', (string)$treatment['doctor_name'])) ?></li>
                    </ul>
                </div>
            </div>
        </header>

        <!-- المؤشرات -->
        <section class="trx-stats" aria-label="ملخص العلاج">
            <div class="trx-stat">
                <span class="trx-stat-icon"><i class="fas fa-file-invoice"></i></span>
                <div>
                    <span class="trx-stat-label">تكلفة العلاج</span>
                    <strong><?= $cost > 0 ? $money($cost) : '—' ?></strong>
                    <small><?= $cost > 0 ? 'ليرة سورية' : 'لم تُحدَّد' ?></small>
                </div>
            </div>
            <div class="trx-stat tone-teal">
                <span class="trx-stat-icon"><i class="fas fa-hand-holding-usd"></i></span>
                <div>
                    <span class="trx-stat-label">المدفوع</span>
                    <strong><?= $money($treatment['total_paid']) ?></strong>
                    <small><?= $cost > 0 ? $paid_percentage . '% من التكلفة' : 'ليرة سورية' ?></small>
                </div>
            </div>
            <div class="trx-stat <?= $due > 0 ? 'tone-red' : 'tone-teal' ?>">
                <span class="trx-stat-icon"><i class="fas <?= $due > 0 ? 'fa-hourglass-half' : 'fa-check' ?>"></i></span>
                <div>
                    <span class="trx-stat-label">المتبقي</span>
                    <strong><?= $money($due) ?></strong>
                    <small><?= $payment_texts[$treatment['payment_status']] ?? 'غير محدد' ?></small>
                </div>
            </div>
            <div class="trx-stat tone-violet">
                <span class="trx-stat-icon"><i class="fas <?= $treatment_stages ? 'fa-tasks' : 'fa-tooth' ?>"></i></span>
                <div>
                    <?php if ($treatment_stages): ?>
                        <span class="trx-stat-label">مراحل العلاج</span>
                        <strong><?= $stages_progress['completed'] ?> / <?= $stages_progress['total'] ?></strong>
                        <small><?= $stages_progress['percentage'] ?>% مكتمل</small>
                    <?php else: ?>
                        <span class="trx-stat-label">الأسنان المعالجة</span>
                        <strong><?= count($teeth_numbers) ?: '—' ?></strong>
                        <small><?= $teeth_numbers ? 'حسب ترقيم FDI' : 'لم تُحدَّد' ?></small>
                    <?php endif; ?>
                </div>
            </div>
        </section>

        <!-- التنبيهات الطبية: قبل أي محتوى آخر -->
        <?php if ($treatment['allergies'] || $treatment['medical_history']): ?>
            <section class="trx-alert" role="alert">
                <span class="trx-alert-icon"><i class="fas fa-exclamation-triangle"></i></span>
                <?php if ($treatment['allergies']): ?>
                    <div><b>الحساسية</b><p><?= nl2br(htmlspecialchars($treatment['allergies'])) ?></p></div>
                <?php endif; ?>
                <?php if ($treatment['medical_history']): ?>
                    <div><b>التاريخ المرضي</b><p><?= nl2br(htmlspecialchars($treatment['medical_history'])) ?></p></div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <div class="trx-grid">
            <div class="trx-col">

                <!-- السجل السريري -->
                <section class="trx-card">
                    <h2 class="trx-title"><i class="fas fa-notes-medical"></i> السجل السريري</h2>
                    <?php if ($record): ?>
                        <dl class="trx-record">
                            <?php foreach ($record as [$label, $icon, $text]): ?>
                                <div>
                                    <dt><i class="fas <?= $icon ?>"></i> <?= $label ?></dt>
                                    <dd><?= nl2br(htmlspecialchars($text)) ?></dd>
                                </div>
                            <?php endforeach; ?>
                        </dl>
                    <?php else: ?>
                        <p class="trx-empty">لم تُسجَّل أي ملاحظات سريرية لهذا العلاج.</p>
                    <?php endif; ?>
                </section>

                <!-- الأسنان: نفس مخطط صفحة إنشاء العلاج (assets/js/dental-chart.js) للعرض فقط -->
                <?php if ($teeth_numbers): ?>
                    <section class="trx-card trx-teeth tx">
                        <h2 class="trx-title"><i class="fas fa-tooth"></i> الأسنان المعالجة
                            <span class="trx-count" id="dcCount"><?= count($teeth_numbers) ?></span></h2>
                        <div id="dentalChart" data-readonly data-dentition="<?= $dentition ?>"
                             data-teeth="<?= htmlspecialchars(json_encode(array_map('intval', $teeth_numbers))) ?>"
                             data-colors="<?= htmlspecialchars(json_encode((object)array_fill_keys(array_map('intval', $teeth_numbers), treatmentColor($treatment['treatment_type'])))) ?>">
                            <div class="dc-body">
                                <div class="chart">
                                    <svg id="dcSvg" viewBox="0 0 760 700" role="group" aria-label="مخطط الأسنان"></svg>
                                    <div class="legend">
                                        <span><i class="sw"></i>سن دائم</span>
                                        <span><i class="sw m"></i>سن لبني</span>
                                        <span><i class="sw s"></i>معالَج</span>
                                    </div>
                                </div>
                                <ul class="list" id="dcList"></ul>
                            </div>
                        </div>
                    </section>
                <?php endif; ?>

                <!-- مراحل العلاج -->
                <?php if ($treatment_stages): ?>
                    <section class="trx-card">
                        <h2 class="trx-title"><i class="fas fa-tasks"></i> مراحل العلاج
                            <span class="trx-count"><?= $stages_progress['completed'] ?> / <?= $stages_progress['total'] ?></span></h2>
                        <div class="trx-bar"><i style="width: <?= $stages_progress['percentage'] ?>%"></i></div>

                        <ol class="trx-stages">
                            <?php foreach ($treatment_stages as $index => $stage): ?>
                                <?php
                                    $is_completed = !empty($stage['completed']);
                                    // مرحلة أُغلقت عند إنهاء العلاج دون أن تُنفَّذ
                                    $is_skipped = $is_completed && !empty($stage['skipped']);
                                    $is_current = !$is_completed && ($index == 0 || !empty($treatment_stages[$index - 1]['completed']));
                                    [$state, $state_text] = $is_skipped ? ['skipped', 'لم تُنفَّذ']
                                        : ($is_completed ? ['done', 'مكتملة'] : ($is_current ? ['current', 'جاري العمل'] : ['waiting', 'في الانتظار']));
                                    $completed_on = normalizeStageDate($stage['completedDate'] ?? null);
                                ?>
                                <li class="is-<?= $state ?>">
                                    <span class="trx-stage-mark">
                                        <?php if ($state === 'done'): ?><i class="fas fa-check"></i>
                                        <?php elseif ($state === 'skipped'): ?><i class="fas fa-minus"></i>
                                        <?php else: ?><?= $index + 1 ?><?php endif; ?>
                                    </span>
                                    <div class="trx-stage-body">
                                        <div class="trx-stage-head">
                                            <h3><?= htmlspecialchars($stage['title'] ?? 'مرحلة غير محددة') ?></h3>
                                            <span class="trx-state"><?= $state_text ?></span>
                                        </div>
                                        <?php if (!empty($stage['description'])): ?>
                                            <p><?= htmlspecialchars($stage['description']) ?></p>
                                        <?php endif; ?>
                                        <div class="trx-stage-info">
                                            <?php if (!empty($stage['duration'])): ?>
                                                <span><i class="fas fa-clock"></i> المدة المتوقعة: <?= htmlspecialchars($stage['duration']) ?></span>
                                            <?php endif; ?>
                                            <?php if ($state === 'done' && $completed_on): ?>
                                                <span><i class="fas fa-calendar-check"></i> تم الإكمال: <?= $date($completed_on) ?></span>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (!empty($stage['notes'])): ?>
                                            <div class="trx-stage-note"><?= htmlspecialchars($stage['notes']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    </section>
                <?php endif; ?>

                <!-- الدفعات -->
                <?php if ($cost > 0 || $agreed_note !== '' || $payments): ?>
                    <section class="trx-card">
                        <div class="trx-head">
                            <h2 class="trx-title"><i class="fas fa-wallet"></i> الدفعات</h2>
                            <?php if ($due > 0): ?>
                                <a href="<?= htmlspecialchars($add_payment_url) ?>" class="trx-btn is-solid no-print"><i class="fas fa-plus"></i> إضافة دفعة</a>
                            <?php endif; ?>
                        </div>

                        <?php if ($agreed_note !== ''): ?>
                            <div class="trx-agreed">
                                <b><i class="fas fa-handshake"></i> الكلفة المتفق عليها (إعادة التأهيل)</b>
                                <p><?= nl2br(htmlspecialchars($agreed_note)) ?></p>
                            </div>
                        <?php endif; ?>

                        <?php if ($cost > 0): ?>
                            <div class="trx-bar is-money"><i style="width: <?= $paid_percentage ?>%"></i></div>
                            <div class="trx-bar-caption">
                                <span>مدفوع <b><?= $money($treatment['total_paid']) ?></b></span>
                                <span>من <b><?= $money($cost) ?></b> ليرة سورية</span>
                            </div>
                        <?php endif; ?>
                        <?php if ($shared_paid > 0): ?>
                            <p class="trx-hint">منها <?= $money($shared_paid) ?> من الرصيد الزائد للمريض</p>
                        <?php elseif ($shared_paid < 0): ?>
                            <p class="trx-hint">الزيادة <?= $money(-$shared_paid) ?> محتسبة في رصيد المريض</p>
                        <?php endif; ?>

                        <?php if (!$payments): ?>
                            <p class="trx-empty">لم يتم تسجيل أي دفعات لهذا العلاج.</p>
                        <?php else: ?>
                            <div class="trx-table-wrap overflow-x-auto">
                                <table class="trx-table">
                                    <thead>
                                        <tr>
                                            <th>التاريخ</th>
                                            <th>المبلغ (ل.س)</th>
                                            <th>طريقة الدفع</th>
                                            <th>رقم الإيصال</th>
                                            <th>المسجل بواسطة</th>
                                            <th class="no-print">تعديل</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($payments as $payment): ?>
                                            <tr>
                                                <td><?= $date($payment['payment_date']) ?> <small><?= date('H:i', strtotime($payment['payment_date'])) ?></small></td>
                                                <td>
                                                    <b class="trx-amount"><?= $money($payment['amount']) ?></b>
                                                    <?php if ($payment['notes']): ?><small class="trx-note"><?= htmlspecialchars($payment['notes']) ?></small><?php endif; ?>
                                                </td>
                                                <td><?= htmlspecialchars((string)($methods[$payment['payment_method']] ?? $payment['payment_method'])) ?></td>
                                                <td><?= htmlspecialchars((string)($payment['receipt_number'] ?: '-')) ?></td>
                                                <td><?= htmlspecialchars($payment['created_by_name'] ?: 'غير معروف') ?></td>
                                                <td class="no-print">
                                                    <a href="../nurse/patient_balance.php?action=edit_payment&amp;payment_id=<?= $payment['id'] ?>&amp;back=details" class="trx-icon-btn" title="تعديل الدفعة" aria-label="تعديل الدفعة"><i class="fas fa-pen"></i></a>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <td>إجمالي دفعات هذا العلاج</td>
                                            <td colspan="5"><b class="trx-amount"><?= $money($direct_paid) ?></b> ليرة سورية</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endif; ?>
            </div>

            <aside class="trx-col">

                <!-- المريض -->
                <section class="trx-card">
                    <div class="trx-patient">
                        <span class="trx-avatar"><?= htmlspecialchars(mb_substr(trim($treatment['patient_name']), 0, 1)) ?></span>
                        <div>
                            <strong><?= htmlspecialchars($treatment['patient_name']) ?></strong>
                            <small><?= implode(' · ', array_filter([
                                $treatment['gender'] === 'male' ? 'ذكر' : ($treatment['gender'] === 'female' ? 'أنثى' : ''),
                                $treatment['age'] ? (int)$treatment['age'] . ' سنة' : '',
                            ])) ?></small>
                        </div>
                    </div>
                    <dl class="trx-rows">
                        <?php if ($treatment['phone']): ?>
                            <div><dt>الهاتف</dt><dd><a href="tel:<?= htmlspecialchars((string)$treatment['phone']) ?>" dir="ltr"><?= htmlspecialchars((string)$treatment['phone']) ?></a></dd></div>
                        <?php endif; ?>
                        <?php if ($treatment['emergency_contact']): ?>
                            <div><dt>هاتف الطوارئ</dt><dd><a href="tel:<?= htmlspecialchars((string)$treatment['emergency_contact']) ?>" dir="ltr" class="is-danger"><?= htmlspecialchars((string)$treatment['emergency_contact']) ?></a></dd></div>
                        <?php endif; ?>
                        <?php if ($treatment['blood_type']): ?>
                            <div><dt>فصيلة الدم</dt><dd class="is-danger" dir="ltr"><?= htmlspecialchars($treatment['blood_type']) ?></dd></div>
                        <?php endif; ?>
                        <?php if ($treatment['address']): ?>
                            <div><dt>العنوان</dt><dd><?= htmlspecialchars($treatment['address']) ?></dd></div>
                        <?php endif; ?>
                    </dl>
                    <div class="trx-buttons no-print">
                        <a href="patient_profile.php?id=<?= $treatment['patient_id'] ?>" class="trx-btn is-solid"><i class="fas fa-user-circle"></i> ملف المريض</a>
                        <a href="treatment_new.php?patient_id=<?= $treatment['patient_id'] ?>" class="trx-btn is-outline"><i class="fas fa-plus"></i> علاج جديد</a>
                    </div>
                </section>

                <!-- موعد المتابعة -->
                <?php if ($next_state): ?>
                    <section class="trx-card trx-follow <?= $next_state[0] ?>">
                        <span class="trx-stat-icon"><i class="fas fa-calendar-check"></i></span>
                        <div>
                            <span class="trx-stat-label">موعد المتابعة</span>
                            <strong><?= $date($next_date) ?></strong>
                        </div>
                        <span class="trx-state"><?= $next_state[1] ?></span>
                    </section>
                <?php endif; ?>

                <!-- علاجات سابقة -->
                <?php if ($previous_treatments): ?>
                    <section class="trx-card no-print">
                        <div class="trx-head">
                            <h2 class="trx-title"><i class="fas fa-history"></i> علاجات أخرى للمريض</h2>
                            <a href="patient_profile.php?id=<?= $treatment['patient_id'] ?>#treatments" class="trx-link">عرض الكل</a>
                        </div>
                        <ul class="trx-history">
                            <?php foreach ($previous_treatments as $prev): ?>
                                <li>
                                    <a href="treatment_details.php?id=<?= $prev['id'] ?>">
                                        <span>
                                            <b><?= htmlspecialchars($treatment_types[$prev['treatment_type']] ?? $prev['treatment_type']) ?></b>
                                            <small><?= $date($prev['treatment_date']) ?> · د. <?= htmlspecialchars(preg_replace('/^د\.\s*/u', '', (string)$prev['doctor_name'])) ?></small>
                                        </span>
                                        <?php if ($prev['cost'] > 0): ?>
                                            <span class="trx-history-cost">
                                                <b><?= $money($prev['cost']) ?></b>
                                                <small class="is-<?= htmlspecialchars((string)$prev['payment_status']) ?>"><?= $payment_texts[$prev['payment_status']] ?? 'غير محدد' ?></small>
                                            </span>
                                        <?php endif; ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endif; ?>

                <?= stopTreatmentButton($treatment, 'trx-btn is-danger', '<i class="fas fa-ban"></i> إيقاف العلاج (المريض لم يعد)', 'details') ?>

                <!-- الحذف (للطبيب المعالج) -->
                <?= deleteTreatmentButton($treatment, $treatment_type_name, 'trx-btn is-danger', '<i class="fas fa-trash-alt"></i> حذف العلاج') ?>
            </aside>
        </div>

        <?php endif; ?>
    </main>
    <script src="../assets/js/dental-chart.js?v=<?= filemtime(__DIR__ . '/../assets/js/dental-chart.js') ?>"></script>
</body>
</html>
