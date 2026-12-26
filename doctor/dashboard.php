<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin('doctor');

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

// جلب الإحصائيات
try {
    $today = date('Y-m-d');
    $doctor_id = $_SESSION['user_id'];
    
    // Initialize default values
    $todayAppointments = 0;
    $treatmentsThisWeek = 0;
    $followupNeeded = 0;
    $totalPatientsTreated = 0;
    $todayAppointmentsList = [];
    $waitingList = [];
    $recentTreatments = [];
    $monthlyRevenue = 0;
    
    // مواعيد اليوم للطبيب - عرض جميع المواعيد المجدولة لليوم
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM appointments a 
        WHERE DATE(a.appointment_date) = ? 
        AND a.status IN ('scheduled', 'confirmed')
    ");
    $stmt->execute([$today]);
    $todayAppointments = $stmt->fetchColumn();
    
    // العلاجات المكتملة هذا الأسبوع
    $weekStart = date('Y-m-d', strtotime('monday this week'));
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM treatments 
        WHERE doctor_id = ? AND treatment_date >= ?
    ");
    $stmt->execute([$doctor_id, $weekStart]);
    $treatmentsThisWeek = $stmt->fetchColumn();
    
    // المرضى الذين يحتاجون متابعة
    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT t.patient_id) FROM treatments t 
        WHERE t.doctor_id = ? 
        AND t.next_appointment_date IS NOT NULL 
        AND t.next_appointment_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)
        AND NOT EXISTS (
            SELECT 1 FROM appointments a 
            WHERE a.patient_id = t.patient_id 
            AND a.appointment_date >= CURDATE()
        )
    ");
    $stmt->execute([$doctor_id]);
    $followupNeeded = $stmt->fetchColumn();
    
    // إجمالي المرضى المعالجين
    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT patient_id) FROM treatments WHERE doctor_id = ?
    ");
    $stmt->execute([$doctor_id]);
    $totalPatientsTreated = $stmt->fetchColumn();
    
    // مواعيد اليوم بالتفصيل - عرض جميع المواعيد المجدولة لليوم
    $stmt = $pdo->prepare("
        SELECT a.*, 
               p.name as patient_name,
               p.phone, p.age, p.gender, p.medical_history, p.allergies,
               t.id as treatment_id, t.diagnosis, t.treatment_details
        FROM appointments a 
        JOIN patients p ON a.patient_id = p.id 
        -- علاج واحد لكل موعد حتى لا يتكرر الموعد في القائمة
        LEFT JOIN treatments t ON t.id = (SELECT MIN(t2.id) FROM treatments t2 WHERE t2.appointment_id = a.id)
        WHERE DATE(a.appointment_date) = ?
        AND a.status IN ('scheduled', 'confirmed')
        ORDER BY COALESCE(a.appointment_time, a.appointment_date)
    ");
    $stmt->execute([$today]);
    $todayAppointmentsList = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // المرضى في قائمة الانتظار (with fallback if table doesn't exist)
    try {
        $stmt = $pdo->prepare("
            SELECT wl.*, 
                   p.name as patient_name,
                   p.phone, p.medical_history, p.allergies
            FROM waiting_list wl 
            JOIN patients p ON wl.patient_id = p.id 
            -- من استُدعي اليوم يبقى ظاهراً للطبيب مع ملاحظته
            WHERE wl.status = 'waiting' OR (wl.status = 'called' AND DATE(wl.arrival_time) = CURDATE())
            ORDER BY COALESCE(wl.priority = 'emergency', 0) DESC, 
                     COALESCE(wl.priority = 'urgent', 0) DESC, 
                     wl.arrival_time ASC
            LIMIT 10
        ");
        $stmt->execute();
        $waitingList = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $waitingList = []; // Fallback if waiting_list table doesn't exist
    }
    
    // آخر العلاجات المسجلة
    $stmt = $pdo->prepare("
        SELECT t.*, 
               p.name as patient_name,
               p.phone
        FROM treatments t 
        JOIN patients p ON t.patient_id = p.id 
        WHERE t.doctor_id = ? 
        ORDER BY t.created_at DESC 
        LIMIT 5
    ");
    $stmt->execute([$doctor_id]);
    $recentTreatments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // الإيرادات الشهرية
    $stmt = $pdo->prepare("
        SELECT SUM(COALESCE(t.cost, 0)) FROM treatments t
        WHERE t.doctor_id = ?
        AND MONTH(COALESCE(t.treatment_date, t.created_at)) = MONTH(CURDATE())
        AND YEAR(COALESCE(t.treatment_date, t.created_at)) = YEAR(CURDATE())
    ");
    $stmt->execute([$doctor_id]);
    $monthlyRevenue = $stmt->fetchColumn() ?: 0;

    // Follow-up system statistics (with fallback if table doesn't exist)
    $followUpStats = [
        'today' => 0,
        'overdue' => 0,
        'upcoming' => 0,
        'total_pending' => 0
    ];
    $upcomingFollowUps = [];

    try {
        // Today's follow-ups
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM follow_ups
            WHERE follow_up_date = CURDATE() AND status IN ('pending', 'rescheduled')
        ");
        $stmt->execute();
        $followUpStats['today'] = $stmt->fetchColumn();

        // Overdue follow-ups
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM follow_ups
            WHERE follow_up_date < CURDATE() AND status IN ('pending', 'rescheduled')
        ");
        $stmt->execute();
        $followUpStats['overdue'] = $stmt->fetchColumn();

        // Upcoming follow-ups (next 7 days)
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM follow_ups
            WHERE follow_up_date BETWEEN DATE_ADD(CURDATE(), INTERVAL 1 DAY) AND DATE_ADD(CURDATE(), INTERVAL 7 DAY)
            AND status IN ('pending', 'rescheduled')
        ");
        $stmt->execute();
        $followUpStats['upcoming'] = $stmt->fetchColumn();

        // Total pending follow-ups
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM follow_ups
            WHERE status IN ('pending', 'rescheduled')
        ");
        $stmt->execute();
        $followUpStats['total_pending'] = $stmt->fetchColumn();

        // Get upcoming follow-ups details (next 5)
        $stmt = $pdo->prepare("
            SELECT fu.*, p.name as patient_name, p.phone
            FROM follow_ups fu
            JOIN patients p ON fu.patient_id = p.id
            WHERE fu.status IN ('pending', 'rescheduled') AND fu.follow_up_date >= CURDATE()
            ORDER BY fu.follow_up_date ASC, fu.priority = 'urgent' DESC, fu.priority = 'high' DESC
            LIMIT 5
        ");
        $stmt->execute();
        $upcomingFollowUps = $stmt->fetchAll(PDO::FETCH_ASSOC);

    } catch (PDOException $e) {
        // Fallback if follow_ups table doesn't exist
        $followUpStats = ['today' => 0, 'overdue' => 0, 'upcoming' => 0, 'total_pending' => 0];
        $upcomingFollowUps = [];
    }
    
} catch (PDOException $e) {
    $error = "خطأ في قاعدة البيانات: " . $e->getMessage();
}

// Header configuration
$pageTitle = 'لوحة التحكم';
$pageIcon = 'fas fa-tachometer-alt';
$pageSubtitle = 'مرحباً د. ' . (preg_replace('/^د\.\s*/u', '', $_SESSION['user_name'] ?? $_SESSION['full_name'] ?? '') ?: 'الطبيب');
$currentPage = 'dashboard';
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $pageTitle ?> - عيادة الأسنان</title>
    <link href="../assets/vendor/tailwind-2.2.19.min.css" rel="stylesheet">
    <link href="../assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-gray-50">
    <?php include 'includes/doctor_header.php'; ?>
    <link href="../assets/css/dashboard.css?v=<?= filemtime(__DIR__ . '/../assets/css/dashboard.css') ?>" rel="stylesheet">

    <?php
    $arabicMonths = [1 => 'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];

    // أول حرف من أول كلمتين، للصورة الرمزية للمريض
    $initials = function ($name) {
        $words = preg_split('/\s+/u', trim((string)$name), -1, PREG_SPLIT_NO_EMPTY);
        return htmlspecialchars(implode("\u{200C}", array_map(fn($w) => mb_substr(preg_replace('/^ال(?=..)/u', '', $w), 0, 1), array_slice($words, 0, 2))));
    };

    $heroName = preg_replace('/^د\.\s*/u', '', $_SESSION['user_name'] ?? $_SESSION['full_name'] ?? '') ?: 'الطبيب';
    $nextWaiting = current(array_filter($waitingList, fn($p) => $p['status'] === 'waiting'));
    $nextAppointment = current(array_filter($todayAppointmentsList, fn($a) => !$a['treatment_id']));
    $next = null;
    if ($nextWaiting) {
        $next = [
            'title' => 'التالي في الانتظار',
            'name' => $nextWaiting['patient_name'],
            'meta' => ['emergency' => 'حالة طارئة', 'urgent' => 'حالة عاجلة'][$nextWaiting['priority']] ?? 'في العيادة الآن',
            'url' => 'treatment_new.php?patient_id=' . (int)$nextWaiting['patient_id'] . '&from_waiting=1',
            'patient_id' => (int)$nextWaiting['patient_id'],
        ];
    } elseif ($nextAppointment) {
        $at = $nextAppointment['appointment_time'] ?: $nextAppointment['appointment_date'];
        $next = [
            'title' => 'الموعد التالي',
            'name' => $nextAppointment['patient_name'],
            'meta' => 'الساعة ' . date('H:i', strtotime($at)),
            'url' => 'treatment_new.php?appointment_id=' . (int)$nextAppointment['id'] . '&patient_id=' . (int)$nextAppointment['patient_id'],
            'patient_id' => (int)$nextAppointment['patient_id'],
        ];
    }

    $statCards = [
        ['tone' => 'blue', 'icon' => 'fas fa-calendar-check', 'label' => 'مواعيد اليوم', 'value' => $todayAppointments, 'note' => 'إجمالي مواعيد اليوم', 'url' => 'appointments.php'],
        ['tone' => 'teal', 'icon' => 'fas fa-tooth', 'label' => 'علاجات هذا الأسبوع', 'value' => $treatmentsThisWeek, 'note' => 'منذ بداية الأسبوع', 'url' => 'treatments.php?filter=recent'],
        ['tone' => 'amber', 'icon' => 'fas fa-user-clock', 'label' => 'يحتاجون متابعة', 'value' => $followupNeeded, 'note' => 'خلال 7 أيام', 'url' => 'patients.php?filter=followup'],
        ['tone' => 'violet', 'icon' => 'fas fa-users', 'label' => 'مرضى عالجتهم', 'value' => $totalPatientsTreated, 'note' => 'إجمالي المرضى', 'url' => 'patients.php'],
    ];

    // ميزات السكرتاريا (nurse/) متاحة للطبيب أيضاً
    $quickActions = [
        ['url' => '../nurse/patients.php?action=add', 'icon' => 'fas fa-user-plus', 'label' => 'إضافة مريض جديد'],
        ['url' => '../nurse/patient_balance.php', 'icon' => 'fas fa-wallet', 'label' => 'تسجيل دفعة'],
        ['url' => 'appointments.php', 'icon' => 'fas fa-calendar-alt', 'label' => 'جدول المواعيد'],
        ['url' => 'follow_ups.php', 'icon' => 'fas fa-user-clock', 'label' => 'إدارة المتابعات'],
        ['url' => 'treatments.php?filter=recent', 'icon' => 'fas fa-history', 'label' => 'العلاجات الأخيرة'],
        ['url' => 'reports.php', 'icon' => 'fas fa-file-medical-alt', 'label' => 'التقارير الطبية'],
    ];
    ?>

    <div class="dash max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        <?php if (isset($error)): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded-lg">
                <i class="fas fa-exclamation-triangle ml-1"></i>
                <?= $error ?>
            </div>
        <?php endif; ?>

        <!-- Hero -->
        <section class="dash-hero fade-in">
            <img src="../assets/img/edsm-icon-light.png" alt="" class="dash-hero-mark">
            <div class="dash-hero-main">
                <span class="dash-hero-greet" id="dashGreet">مرحباً</span>
                <h1>د. <?= htmlspecialchars($heroName) ?></h1>
                <ul class="dash-hero-summary">
                    <li><i class="fas fa-calendar-check"></i> مواعيد اليوم: <b class="edsm-num"><?= (int)$todayAppointments ?></b></li>
                    <li><i class="fas fa-hourglass-half"></i> في الانتظار: <b class="edsm-num"><?= count(array_filter($waitingList, fn($p) => $p['status'] === 'waiting')) ?></b></li>
                    <li class="<?= !empty($followUpStats['overdue']) ? 'is-alert' : '' ?>"><i class="fas fa-bell"></i> متابعات متأخرة: <b class="edsm-num"><?= (int)($followUpStats['overdue'] ?? 0) ?></b></li>
                </ul>
                <div class="dash-hero-buttons">
                    <a href="treatment_new.php" class="dash-hero-btn is-primary"><i class="fas fa-plus"></i> إضافة علاج جديد</a>
                    <a href="../nurse/patients.php?action=add" class="dash-hero-btn"><i class="fas fa-user-plus"></i> مريض جديد</a>
                    <a href="../nurse/appointments.php?action=add" class="dash-hero-btn"><i class="fas fa-calendar-plus"></i> حجز موعد</a>
                </div>
            </div>

            <div class="dash-next">
                <?php if ($next): ?>
                    <span class="dash-next-title"><?= $next['title'] ?></span>
                    <div class="dash-next-patient">
                        <span class="dash-next-avatar"><?= $initials($next['name']) ?></span>
                        <div class="min-w-0">
                            <strong><?= htmlspecialchars($next['name']) ?></strong>
                            <small><?= $next['meta'] ?></small>
                        </div>
                    </div>
                    <div class="dash-next-buttons">
                        <a href="<?= $next['url'] ?>" class="is-primary"><i class="fas fa-play"></i> بدء العلاج</a>
                        <a href="patient_profile.php?id=<?= $next['patient_id'] ?>">ملف المريض</a>
                    </div>
                <?php else: ?>
                    <span class="dash-next-title">المريض التالي</span>
                    <p><i class="fas fa-check-circle"></i> لا يوجد مرضى بانتظارك حالياً</p>
                <?php endif; ?>
            </div>
        </section>

        <!-- Statistics -->
        <div class="dash-stats fade-in">
            <?php foreach ($statCards as $card): ?>
                <a href="<?= $card['url'] ?>" class="dash-stat dash-<?= $card['tone'] ?>">
                    <span class="dash-stat-icon"><i class="<?= $card['icon'] ?>"></i></span>
                    <div class="min-w-0">
                        <div class="edsm-stat-label"><?= $card['label'] ?></div>
                        <div class="edsm-stat-value"><?= (int)$card['value'] ?></div>
                        <div class="edsm-stat-note"><?= $card['note'] ?></div>
                    </div>
                </a>
            <?php endforeach; ?>
        </div>

        <!-- Quick Actions -->
        <nav class="dash-actions fade-in" aria-label="إجراءات سريعة">
            <?php foreach ($quickActions as $action): ?>
                <a href="<?= $action['url'] ?>" class="dash-action">
                    <span class="dash-action-icon"><i class="<?= $action['icon'] ?>"></i></span>
                    <span><?= $action['label'] ?></span>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="dash-grid">
            <div class="dash-col">
            <!-- Today's Appointments -->
            <div class="edsm-card fade-in">
                <div class="edsm-card-head">
                    <h3 class="edsm-card-title"><i class="fas fa-calendar-day"></i> مواعيد اليوم</h3>
                    <a href="appointments.php" class="edsm-link">عرض الكل <i class="fas fa-chevron-left text-xs"></i></a>
                </div>
                <?php if (empty($todayAppointmentsList)): ?>
                    <div class="edsm-empty">
                        <div class="edsm-empty-icon"><i class="far fa-calendar-alt"></i></div>
                        <p>لا توجد مواعيد لليوم</p>
                        <a href="../nurse/appointments.php?action=add" class="edsm-btn edsm-btn-lg"><i class="fas fa-plus"></i> إنشاء موعد جديد</a>
                    </div>
                <?php else: ?>
                    <div class="edsm-list">
                        <?php foreach ($todayAppointmentsList as $appointment): ?>
                            <?php
                            $time = '';
                            if (!empty($appointment['appointment_time'])) {
                                $time = date('H:i', strtotime($appointment['appointment_time']));
                            } elseif (!empty($appointment['appointment_date'])) {
                                $time = date('H:i', strtotime($appointment['appointment_date']));
                            }
                            ?>
                            <div class="edsm-row">
                                <div class="edsm-row-main">
                                    <div class="dash-time edsm-num"><?= $time ?: '--:--' ?></div>
                                    <div class="min-w-0">
                                        <div class="edsm-row-title"><?= htmlspecialchars($appointment['patient_name']) ?></div>
                                        <div class="edsm-row-meta">
                                            <?= htmlspecialchars($appointment['treatment_type'] ?: 'موعد') ?>
                                        </div>
                                        <?php if (trim((string)$appointment['notes']) !== ''): ?>
                                            <div class="edsm-row-note"><i class="far fa-sticky-note"></i><?= htmlspecialchars(trim($appointment['notes'])) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="edsm-row-actions">
                                    <?php if (!$appointment['treatment_id']): ?>
                                        <a href="treatment_new.php?appointment_id=<?= $appointment['id'] ?>&patient_id=<?= $appointment['patient_id'] ?>" class="edsm-btn edsm-btn-teal">
                                            <i class="fas fa-plus"></i> علاج
                                        </a>
                                    <?php else: ?>
                                        <a href="treatment_details.php?id=<?= $appointment['treatment_id'] ?>" class="edsm-btn">
                                            <i class="fas fa-eye"></i> عرض
                                        </a>
                                    <?php endif; ?>
                                    <a href="patient_profile.php?id=<?= $appointment['patient_id'] ?>" class="edsm-btn edsm-btn-ghost" title="ملف المريض">
                                        <i class="fas fa-user-circle"></i>
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Waiting List -->
            <div class="edsm-card fade-in">
                <div class="edsm-card-head">
                    <h3 class="edsm-card-title"><i class="fas fa-hourglass-half"></i> قائمة الانتظار</h3>
                    <span class="edsm-chip"><span class="edsm-num"><?= count($waitingList) ?></span> مريض</span>
                </div>
                <?php if (empty($waitingList)): ?>
                    <div class="edsm-empty">
                        <div class="edsm-empty-icon"><i class="fas fa-users"></i></div>
                        <p>لا يوجد مرضى في قائمة الانتظار</p>
                    </div>
                <?php else: ?>
                    <div class="edsm-list">
                        <?php foreach ($waitingList as $patient): ?>
                            <div class="edsm-row <?= $patient['priority'] === 'emergency' ? 'is-danger' : ($patient['priority'] === 'urgent' ? 'is-warning' : '') ?>">
                                <div class="edsm-row-main">
                                    <div class="edsm-avatar-soft dash-initials"><?= $initials($patient['patient_name']) ?></div>
                                    <div class="min-w-0">
                                        <div class="edsm-row-title flex items-center gap-2">
                                            <?= htmlspecialchars($patient['patient_name']) ?>
                                            <?php if ($patient['priority'] === 'emergency'): ?>
                                                <span class="edsm-tag edsm-tag-danger">طارئ</span>
                                            <?php elseif ($patient['priority'] === 'urgent'): ?>
                                                <span class="edsm-tag edsm-tag-warning">عاجل</span>
                                            <?php endif; ?>
                                            <?php if ($patient['status'] === 'called'): ?>
                                                <span class="edsm-tag edsm-tag-success">تم استدعاؤه</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="edsm-row-meta">
                                            <i class="fas fa-phone-alt text-xs ml-1"></i><span class="edsm-num edsm-phone"><?= htmlspecialchars($patient['phone'] ?? 'غير محدد') ?></span>
                                            · وصل: <span class="edsm-num"><?= $patient['arrival_time'] ? date('H:i', strtotime($patient['arrival_time'])) : 'غير محدد' ?></span>
                                            <?php if (!empty($patient['reason'])): ?>
                                                · <?= htmlspecialchars($patient['reason']) ?>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (trim((string)$patient['notes']) !== ''): ?>
                                            <div class="edsm-row-note"><i class="far fa-sticky-note"></i><?= htmlspecialchars(trim($patient['notes'])) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($patient['medical_history'])): ?>
                                            <div class="text-xs text-red-600 mt-1">
                                                <i class="fas fa-exclamation-triangle ml-1"></i>تاريخ مرضي: <?= htmlspecialchars($patient['medical_history']) ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($patient['allergies'])): ?>
                                            <div class="text-xs text-red-600">
                                                <i class="fas fa-allergies ml-1"></i>حساسية: <?= htmlspecialchars($patient['allergies']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="edsm-row-actions">
                                    <a href="treatment_new.php?patient_id=<?= $patient['patient_id'] ?>&from_waiting=1" class="edsm-btn edsm-btn-teal">
                                        <i class="fas fa-play"></i> بدء العلاج
                                    </a>
                                    <a href="patient_profile.php?id=<?= $patient['patient_id'] ?>" class="edsm-btn edsm-btn-ghost" title="ملف المريض">
                                        <i class="fas fa-user-circle"></i>
                                    </a>
                                    <?php if (isset($patient['id'])): ?>
                                        <button type="button" onclick="removeFromWaitingList(<?= $patient['id'] ?>)" class="edsm-btn edsm-btn-danger" title="إزالة من القائمة">
                                            <i class="fas fa-times"></i>
                                        </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Recent Treatments -->
            <div class="edsm-card fade-in">
            <div class="edsm-card-head">
                <h3 class="edsm-card-title"><i class="fas fa-history"></i> آخر العلاجات</h3>
                <a href="treatments.php" class="edsm-link">عرض الكل <i class="fas fa-chevron-left text-xs"></i></a>
            </div>
            <?php if (empty($recentTreatments)): ?>
                <div class="edsm-empty">
                    <div class="edsm-empty-icon"><i class="fas fa-file-medical"></i></div>
                    <p>لا توجد علاجات مسجلة حديثاً</p>
                    <a href="treatment_new.php" class="edsm-btn edsm-btn-teal edsm-btn-lg"><i class="fas fa-plus"></i> إضافة أول علاج</a>
                </div>
            <?php else: ?>
                <div>
                    <?php foreach ($recentTreatments as $treatment): ?>
                        <div class="dash-record">
                            <div class="edsm-row-main">
                                <div class="edsm-avatar-soft"><i class="fas fa-tooth"></i></div>
                                <div class="min-w-0">
                                    <div class="edsm-row-title"><?= htmlspecialchars($treatment['patient_name']) ?></div>
                                    <div class="edsm-row-meta">
                                        <?= htmlspecialchars($treatment['treatment_details'] ?: ($treatment['treatment_type'] ?? 'غير محدد')) ?>
                                        <?php
                                        $treatmentDate = $treatment['treatment_date'] ?? $treatment['created_at'] ?? '';
                                        if ($treatmentDate) {
                                            echo ' · <span class="edsm-num">' . date('d/m/Y', strtotime($treatmentDate)) . '</span>';
                                        }
                                        $cost = $treatment['cost'] ?? 0;
                                        if ($cost > 0) {
                                            echo ' · <span class="edsm-num">' . number_format($cost, 2) . '</span> ليرة سورية';
                                        }
                                        ?>
                                    </div>
                                </div>
                            </div>
                            <div class="edsm-row-actions">
                                <a href="treatment_details.php?id=<?= $treatment['id'] ?>" class="edsm-btn"><i class="fas fa-eye"></i> عرض</a>
                                <a href="patient_profile.php?id=<?= $treatment['patient_id'] ?>" class="edsm-btn edsm-btn-ghost" title="ملف المريض">
                                    <i class="fas fa-user-circle"></i>
                                </a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            </div>
            </div>

            <div class="dash-col">
            <!-- Monthly Revenue -->
            <div class="dash-revenue fade-in">
                <div class="dash-revenue-head">
                    <h3><i class="fas fa-chart-line"></i> قيمة العلاجات الشهرية</h3>
                    <span><?= $arabicMonths[(int)date('n')] . ' ' . date('Y') ?></span>
                </div>
                <div class="dash-revenue-value">
                    <span class="edsm-num"><?= number_format((float)($monthlyRevenue ?? 0), 2) ?></span>
                    <small>ليرة سورية</small>
                </div>
                <p>إجمالي تكلفة علاجاتك هذا الشهر</p>
                <div class="dash-revenue-links">
                    <a href="walkin.php"><i class="fas fa-cash-register"></i><span>دفعة بدون ملف مريض</span><i class="fas fa-chevron-left"></i></a>
                    <a href="treatments.php?filter=unpaid"><i class="fas fa-exclamation-circle"></i><span>العلاجات غير المدفوعة</span><i class="fas fa-chevron-left"></i></a>
                    <a href="patients.php?filter=followup"><i class="fas fa-user-clock"></i><span>مواعيد المتابعة</span><i class="fas fa-chevron-left"></i></a>
                    <a href="reports.php"><i class="fas fa-chart-bar"></i><span>التقارير التفصيلية</span><i class="fas fa-chevron-left"></i></a>
                </div>
            </div>

            <!-- Follow-up Statistics -->
            <div class="edsm-card fade-in">
                <div class="edsm-card-head">
                    <h3 class="edsm-card-title"><i class="fas fa-chart-bar"></i> ملخص المتابعات</h3>
                    <a href="follow_ups.php" class="edsm-link">إدارة المتابعات <i class="fas fa-chevron-left text-xs"></i></a>
                </div>
                <div class="edsm-mini-grid">
                    <a href="follow_ups.php?filter=overdue" class="edsm-mini edsm-mini-danger">
                        <div><strong><?= (int)$followUpStats['overdue'] ?></strong><small>متأخرة</small></div>
                        <i class="fas fa-exclamation-triangle"></i>
                    </a>
                    <a href="follow_ups.php?filter=today" class="edsm-mini edsm-mini-teal">
                        <div><strong><?= (int)$followUpStats['today'] ?></strong><small>اليوم</small></div>
                        <i class="far fa-calendar-check"></i>
                    </a>
                    <div class="edsm-mini edsm-mini-blue">
                        <div><strong><?= (int)$followUpStats['upcoming'] ?></strong><small>الأسبوع القادم</small></div>
                        <i class="far fa-clock"></i>
                    </div>
                    <div class="edsm-mini edsm-mini-gray">
                        <div><strong><?= (int)$followUpStats['total_pending'] ?></strong><small>المجموع</small></div>
                        <i class="fas fa-users"></i>
                    </div>
                </div>
            </div>

            <!-- Upcoming Follow-ups -->
            <div class="edsm-card fade-in">
                <div class="edsm-card-head">
                    <h3 class="edsm-card-title"><i class="far fa-clock"></i> المتابعات القادمة</h3>
                    <span class="edsm-chip"><span class="edsm-num"><?= count($upcomingFollowUps) ?></span> متابعة</span>
                </div>
                <?php if (empty($upcomingFollowUps)): ?>
                    <div class="edsm-empty">
                        <div class="edsm-empty-icon"><i class="far fa-calendar-plus"></i></div>
                        <p>لا توجد متابعات مجدولة</p>
                        <a href="follow_ups.php?action=add" class="edsm-btn edsm-btn-teal edsm-btn-lg"><i class="fas fa-plus"></i> إضافة متابعة جديدة</a>
                    </div>
                <?php else: ?>
                    <div class="edsm-list">
                        <?php foreach ($upcomingFollowUps as $followup): ?>
                            <div class="edsm-row <?= $followup['priority'] === 'urgent' ? 'is-danger' : ($followup['priority'] === 'high' ? 'is-warning' : '') ?>">
                                <div class="edsm-row-main">
                                    <div class="edsm-avatar-soft">
                                        <i class="fas fa-<?= $followup['follow_up_type'] === 'birthday' ? 'birthday-cake' : ($followup['follow_up_type'] === 'treatment' ? 'tooth' : 'user-clock') ?>"></i>
                                    </div>
                                    <div class="min-w-0">
                                        <div class="edsm-row-title flex items-center gap-2">
                                            <?= htmlspecialchars($followup['patient_name']) ?>
                                            <?php if ($followup['priority'] === 'urgent'): ?>
                                                <span class="edsm-tag edsm-tag-danger">عاجل</span>
                                            <?php elseif ($followup['priority'] === 'high'): ?>
                                                <span class="edsm-tag edsm-tag-warning">مهم</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="edsm-row-meta">
                                            <span class="edsm-num"><?= date('d/m/Y', strtotime($followup['follow_up_date'])) ?></span>
                                            <?php if ($followup['follow_up_date'] === date('Y-m-d')): ?>
                                                <span class="edsm-tag edsm-tag-success">اليوم</span>
                                            <?php elseif ($followup['follow_up_date'] === date('Y-m-d', strtotime('+1 day'))): ?>
                                                <span class="edsm-tag edsm-tag-success">غداً</span>
                                            <?php endif; ?>
                                            · <?= htmlspecialchars($followup['follow_up_reason'] ?? 'متابعة عامة') ?>
                                        </div>
                                        <?php if (trim((string)$followup['notes']) !== ''): ?>
                                            <div class="edsm-row-note"><i class="far fa-sticky-note"></i><?= htmlspecialchars(trim($followup['notes'])) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="edsm-row-actions">
                                    <!-- إكمال المتابعة مباشرة (نفس إجراء صفحة المتابعات) -->
                                    <form method="POST" action="follow_ups.php">
                                        <input type="hidden" name="action" value="complete_followup">
                                        <input type="hidden" name="followup_id" value="<?= (int)$followup['id'] ?>">
                                        <button type="submit" class="edsm-btn edsm-btn-teal"><i class="fas fa-check"></i> إكمال</button>
                                    </form>
                                    <a href="patient_profile.php?id=<?= $followup['patient_id'] ?>" class="edsm-btn edsm-btn-ghost" title="ملف المريض">
                                        <i class="fas fa-user-circle"></i>
                                    </a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            </div>
        </div>
    </div>
    <!-- Auto-refresh script -->
    <script>
        document.getElementById('dashGreet').textContent = new Date().getHours() < 12 ? 'صباح الخير' : 'مساء الخير';

        // تحديث الصفحة كل 10 دقائق
        setTimeout(function() {
            location.reload();
        }, 600000);
        
        // تنبيهات لوحة التحكم تُعرض في زاوية واحدة فوق بعضها
        function dashboardToast(html, tone, ms) {
            let box = document.querySelector('.edsm-toasts');
            if (!box) { box = document.createElement('div'); box.className = 'edsm-toasts'; document.body.appendChild(box); }
            const toast = document.createElement('div');
            toast.className = 'edsm-toast edsm-toast-' + tone;
            toast.innerHTML = html;
            box.appendChild(toast);
            setTimeout(() => toast.remove(), ms);
        }

        // إظهار تنبيه للحالات الطارئة في قائمة الانتظار
        const emergencyPatients = <?= count(array_filter($waitingList, fn($p) => $p['priority'] === 'emergency')) ?>;
        if (emergencyPatients > 0) {
            dashboardToast(`<i class="fas fa-exclamation-triangle"></i><span>يوجد ${emergencyPatients} حالة طارئة في قائمة الانتظار!</span>`, 'danger', 5000);
        }
        
        // تمييز العلاجات التي تحتاج متابعة
        const followupCount = <?= $followupNeeded ?>;
        if (followupCount > 0) {
            console.log(`تذكير: يوجد ${followupCount} مريض يحتاج متابعة هذا الأسبوع`);
        }

        // إظهار تنبيهات المتابعة
        const overdueFollowUps = <?= $followUpStats['overdue'] ?>;
        const todayFollowUps = <?= $followUpStats['today'] ?>;

        if (overdueFollowUps > 0) {
            dashboardToast(`<i class="fas fa-exclamation-triangle"></i><span>يوجد ${overdueFollowUps} متابعة متأخرة!</span><a href="follow_ups.php?filter=overdue">عرض</a>`, 'danger', 8000);
        }

        if (todayFollowUps > 0) {
            dashboardToast(`<i class="fas fa-calendar-check"></i><span>يوجد ${todayFollowUps} متابعة اليوم</span><a href="follow_ups.php?filter=today">عرض</a>`, 'teal', 6000);
        }

        // إزالة مريض من قائمة الانتظار
        function removeFromWaitingList(waitingListId) {
            if (confirm('هل أنت متأكد من إزالة هذا المريض من قائمة الانتظار؟')) {
                fetch('includes/remove_from_waiting_list.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({
                        waiting_list_id: waitingListId
                    })
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        location.reload();
                    } else {
                        alert('حدث خطأ أثناء إزالة المريض من قائمة الانتظار');
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('حدث خطأ أثناء إزالة المريض من قائمة الانتظار');
                });
            }
        }
    </script>
</body>
</html>  