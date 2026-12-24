<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin('nurse');

// Set page variables for header
$pageTitle = 'لوحة تحكم الممرضة';
$pageIcon = 'fas fa-user-nurse';
$pageSubtitle = 'مرحباً بك في نظام إدارة العيادة';
$currentPage = 'dashboard';

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();
// جلب الإحصائيات
try {
    // إحصائيات اليوم
    $today = date('Y-m-d');
    
    // عدد المواعيد اليوم
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE DATE(appointment_date) = ?");
    $stmt->execute([$today]);
    $todayAppointments = $stmt->fetchColumn();
    
    // عدد المرضى الجدد هذا الأسبوع
    $weekStart = date('Y-m-d', strtotime('monday this week'));
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM patients WHERE DATE(registration_date) >= ?");
    $stmt->execute([$weekStart]);
    $newPatients = $stmt->fetchColumn();
    
    // عدد المرضى في قائمة الانتظار
    $stmt = $pdo->query("SELECT COUNT(*) FROM waiting_list WHERE status = 'waiting'");
    $waitingPatients = $stmt->fetchColumn();
    
    // إجمالي المرضى النشطين
    $stmt = $pdo->query("SELECT COUNT(*) FROM patients WHERE status = 'active'");
    $totalActivePatients = $stmt->fetchColumn();

    // إحصائيات المتابعات
    $stmt = $pdo->query("SELECT COUNT(*) FROM follow_ups WHERE status IN ('pending', 'rescheduled')");
    $pendingFollowups = $stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM follow_ups WHERE status IN ('pending', 'rescheduled') AND follow_up_date = CURDATE()");
    $todayFollowups = $stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM follow_ups WHERE status IN ('pending', 'rescheduled') AND follow_up_date < CURDATE()");
    $overdueFollowups = $stmt->fetchColumn();
    
    // مواعيد اليوم بالتفصيل
    $stmt = $pdo->prepare("
        SELECT a.*, p.name as patient_name, p.phone 
        FROM appointments a 
        JOIN patients p ON a.patient_id = p.id 
        WHERE DATE(a.appointment_date) = ? 
        ORDER BY a.appointment_time
    ");
    $stmt->execute([$today]);
    $todayAppointmentsList = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // قائمة الانتظار
    $stmt = $pdo->prepare("
        SELECT wl.*, p.name as patient_name, p.phone 
        FROM waiting_list wl 
        JOIN patients p ON wl.patient_id = p.id 
        WHERE wl.status = 'waiting' 
        ORDER BY wl.priority = 'emergency' DESC, 
                 wl.priority = 'urgent' DESC, 
                 wl.arrival_time ASC
    ");
    $stmt->execute();
    $waitingList = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // متابعات اليوم والمتأخرة
    $stmt = $pdo->prepare("
        SELECT f.*, p.name as patient_name, p.phone
        FROM follow_ups f
        JOIN patients p ON f.patient_id = p.id
        WHERE f.status IN ('pending', 'rescheduled') AND f.follow_up_date <= ?
        ORDER BY f.follow_up_date ASC, f.priority DESC
        LIMIT 10
    ");
    $stmt->execute([$today]);
    $todayFollowupsList = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // آخر النشاطات
    $stmt = $pdo->prepare("
        SELECT 'appointment' as type, a.id, p.name as patient_name, a.appointment_time as time, a.status
        FROM appointments a
        JOIN patients p ON a.patient_id = p.id
        WHERE DATE(a.appointment_date) = ?
        UNION ALL
        SELECT 'waiting' as type, wl.id, p.name as patient_name, wl.arrival_time as time, wl.status
        FROM waiting_list wl
        JOIN patients p ON wl.patient_id = p.id
        WHERE DATE(wl.arrival_time) = ?
        UNION ALL
        SELECT 'followup' as type, f.id, p.name as patient_name, f.follow_up_date as time, f.status
        FROM follow_ups f
        JOIN patients p ON f.patient_id = p.id
        WHERE DATE(f.follow_up_date) = ? AND f.status IN ('pending', 'rescheduled')
        ORDER BY time DESC
        LIMIT 10
    ");
    $stmt->execute([$today, $today, $today]);
    $recentActivities = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    $error = "خطأ في قاعدة البيانات: " . $e->getMessage();
}
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>لوحة تحكم الممرضة - عيادة الأسنان</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/tailwindcss/2.2.19/tailwind.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-gray-50">

<?php include 'includes/nurse_header.php'; ?>
<link href="../assets/css/dashboard.css?v=<?= filemtime(__DIR__ . '/../assets/css/dashboard.css') ?>" rel="stylesheet">

    <?php
    // أول حرف من أول كلمتين، للصورة الرمزية للمريض
    $initials = function ($name) {
        $words = preg_split('/\s+/u', trim((string)$name), -1, PREG_SPLIT_NO_EMPTY);
        return htmlspecialchars(implode("\u{200C}", array_map(fn($w) => mb_substr(preg_replace('/^ال(?=..)/u', '', $w), 0, 1), array_slice($words, 0, 2))));
    };

    $statusTexts = ['scheduled' => 'مجدول', 'confirmed' => 'مؤكد', 'completed' => 'مكتمل', 'cancelled' => 'ملغي'];
    $statusTags = ['scheduled' => 'edsm-tag-warning', 'confirmed' => '', 'completed' => 'edsm-tag-success', 'cancelled' => 'edsm-tag-danger'];
    $waitingTexts = ['waiting' => 'ينتظر', 'called' => 'تم استدعاؤه', 'completed' => 'انتهى'];

    $nextWaiting = $waitingList[0] ?? null;
    $nextAppointment = current(array_filter($todayAppointmentsList ?? [], fn($a) => in_array($a['status'], ['scheduled', 'confirmed'], true) && $a['appointment_time'] >= date('H:i:s')));

    $statCards = [
        ['tone' => 'blue', 'icon' => 'fas fa-calendar-check', 'label' => 'مواعيد اليوم', 'value' => $todayAppointments, 'note' => 'إجمالي مواعيد اليوم', 'url' => 'appointments.php'],
        ['tone' => 'amber', 'icon' => 'fas fa-clock', 'label' => 'في الانتظار', 'value' => $waitingPatients, 'note' => 'داخل العيادة الآن', 'url' => 'waiting_list.php'],
        ['tone' => 'teal', 'icon' => 'fas fa-calendar-alt', 'label' => 'متابعات اليوم', 'value' => $todayFollowups, 'note' => 'مستحقة اليوم', 'url' => 'follow_ups.php?date=' . date('Y-m-d')],
        ['tone' => 'violet', 'icon' => 'fas fa-exclamation-triangle', 'label' => 'متابعات متأخرة', 'value' => $overdueFollowups, 'note' => 'تحتاج إلى اتصال', 'url' => 'follow_ups.php'],
    ];

    $quickActions = [
        ['url' => 'patients.php?action=add', 'icon' => 'fas fa-user-plus', 'label' => 'إضافة مريض جديد'],
        ['url' => 'appointments.php?action=add', 'icon' => 'fas fa-calendar-plus', 'label' => 'حجز موعد'],
        ['url' => 'waiting_list.php?action=add', 'icon' => 'fas fa-plus-circle', 'label' => 'إضافة للانتظار'],
        ['url' => 'patient_balance.php?action=add_payment', 'icon' => 'fas fa-wallet', 'label' => 'تسجيل دفعة'],
        ['url' => 'patients.php', 'icon' => 'fas fa-users', 'label' => 'قائمة المرضى'],
        ['url' => 'follow_ups.php', 'icon' => 'fas fa-user-clock', 'label' => 'إدارة المتابعات'],
    ];
    ?>

    <div class="dash max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        <?php if (isset($error)): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded-lg">
                <i class="fas fa-exclamation-triangle ml-1"></i>
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <!-- Hero -->
        <section class="dash-hero fade-in">
            <img src="../assets/img/edsm-icon-light.png" alt="" class="dash-hero-mark">
            <div>
                <span class="dash-hero-greet" id="dashGreet">مرحباً</span>
                <h1><?= htmlspecialchars($nurse_name) ?></h1>
                <ul class="dash-hero-summary">
                    <li><i class="fas fa-calendar-check"></i> مواعيد اليوم: <b class="edsm-num"><?= (int)$todayAppointments ?></b></li>
                    <li><i class="fas fa-hourglass-half"></i> في الانتظار: <b class="edsm-num"><?= (int)$waitingPatients ?></b></li>
                    <li class="<?= $overdueFollowups ? 'is-alert' : '' ?>"><i class="fas fa-bell"></i> متابعات متأخرة: <b class="edsm-num"><?= (int)$overdueFollowups ?></b></li>
                </ul>
                <div class="dash-hero-buttons">
                    <a href="appointments.php?action=add" class="dash-hero-btn is-primary"><i class="fas fa-calendar-plus"></i> حجز موعد</a>
                    <a href="patients.php?action=add" class="dash-hero-btn"><i class="fas fa-user-plus"></i> إضافة مريض</a>
                </div>
            </div>

            <div class="dash-next">
                <?php if ($nextWaiting): ?>
                    <span class="dash-next-title">التالي في الانتظار</span>
                    <div class="dash-next-patient">
                        <span class="dash-next-avatar"><?= $initials($nextWaiting['patient_name']) ?></span>
                        <div class="min-w-0">
                            <strong><?= htmlspecialchars($nextWaiting['patient_name']) ?></strong>
                            <small><?= ['emergency' => 'حالة طارئة', 'urgent' => 'حالة مستعجلة'][$nextWaiting['priority']] ?? 'في العيادة الآن' ?></small>
                        </div>
                    </div>
                    <div class="dash-next-buttons">
                        <a href="waiting_list.php?action=call&id=<?= (int)$nextWaiting['id'] ?>" class="is-primary"><i class="fas fa-volume-up"></i> استدعاء</a>
                        <a href="patient_details.php?id=<?= (int)$nextWaiting['patient_id'] ?>">ملف المريض</a>
                    </div>
                <?php elseif ($nextAppointment): ?>
                    <span class="dash-next-title">الموعد التالي</span>
                    <div class="dash-next-patient">
                        <span class="dash-next-avatar"><?= $initials($nextAppointment['patient_name']) ?></span>
                        <div class="min-w-0">
                            <strong><?= htmlspecialchars($nextAppointment['patient_name']) ?></strong>
                            <small>الساعة <?= date('H:i', strtotime($nextAppointment['appointment_time'])) ?></small>
                        </div>
                    </div>
                    <div class="dash-next-buttons">
                        <a href="waiting_list.php?action=add&patient_id=<?= (int)$nextAppointment['patient_id'] ?>" class="is-primary"><i class="fas fa-plus"></i> إضافة للانتظار</a>
                        <a href="patient_details.php?id=<?= (int)$nextAppointment['patient_id'] ?>">ملف المريض</a>
                    </div>
                <?php else: ?>
                    <span class="dash-next-title">المريض التالي</span>
                    <p><i class="fas fa-check-circle"></i> لا يوجد مرضى بالانتظار حالياً</p>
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
            <?php foreach ($quickActions as $quick): ?>
                <a href="<?= $quick['url'] ?>" class="dash-action">
                    <span class="dash-action-icon"><i class="<?= $quick['icon'] ?>"></i></span>
                    <span><?= $quick['label'] ?></span>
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
                        <div class="edsm-empty-icon"><i class="fas fa-calendar-day"></i></div>
                        <p>لا توجد مواعيد لليوم</p>
                        <a href="appointments.php?action=add" class="edsm-btn edsm-btn-lg"><i class="fas fa-plus"></i> حجز موعد جديد</a>
                    </div>
                <?php else: ?>
                    <div class="edsm-list">
                        <?php foreach ($todayAppointmentsList as $appointment): ?>
                            <div class="edsm-row">
                                <div class="edsm-row-main">
                                    <div class="dash-time edsm-num"><?= date('H:i', strtotime($appointment['appointment_time'])) ?></div>
                                    <div class="min-w-0">
                                        <div class="edsm-row-title flex items-center gap-2">
                                            <?= htmlspecialchars($appointment['patient_name']) ?>
                                            <span class="edsm-tag <?= $statusTags[$appointment['status']] ?? '' ?>"><?= $statusTexts[$appointment['status']] ?? htmlspecialchars($appointment['status']) ?></span>
                                        </div>
                                        <div class="edsm-row-meta">
                                            <?= htmlspecialchars($appointment['treatment_type'] ?: 'موعد') ?>
                                            <?php if ($appointment['phone']): ?>
                                                · <a href="tel:<?= htmlspecialchars($appointment['phone']) ?>" class="edsm-num"><?= htmlspecialchars($appointment['phone']) ?></a>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (trim((string)$appointment['notes']) !== ''): ?>
                                            <div class="edsm-row-note"><i class="far fa-sticky-note"></i><?= htmlspecialchars(trim($appointment['notes'])) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="edsm-row-actions">
                                    <a href="patient_details.php?id=<?= (int)$appointment['patient_id'] ?>" class="edsm-btn edsm-btn-ghost" title="ملف المريض"><i class="fas fa-user-circle"></i></a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Follow-ups Widget -->
            <div class="edsm-card fade-in">
                <div class="edsm-card-head">
                    <h3 class="edsm-card-title"><i class="far fa-clock"></i> متابعات اليوم والمتأخرة</h3>
                    <a href="follow_ups.php" class="edsm-link">عرض الكل <i class="fas fa-chevron-left text-xs"></i></a>
                </div>
                <?php if (empty($todayFollowupsList)): ?>
                    <div class="edsm-empty">
                        <div class="edsm-empty-icon"><i class="fas fa-calendar-alt"></i></div>
                        <p>لا توجد متابعات لليوم</p>
                        <a href="follow_ups.php" class="edsm-btn edsm-btn-lg"><i class="fas fa-plus"></i> إضافة متابعة جديدة</a>
                    </div>
                <?php else: ?>
                    <div class="edsm-list">
                        <?php foreach ($todayFollowupsList as $followup): ?>
                            <?php $is_overdue = $followup['follow_up_date'] < date('Y-m-d'); ?>
                            <div class="edsm-row <?= $is_overdue ? 'is-danger' : '' ?>">
                                <div class="edsm-row-main">
                                    <div class="edsm-avatar-soft dash-initials"><?= $initials($followup['patient_name']) ?></div>
                                    <div class="min-w-0">
                                        <div class="edsm-row-title flex items-center gap-2">
                                            <?= htmlspecialchars($followup['patient_name']) ?>
                                            <?php if ($followup['priority'] === 'urgent'): ?>
                                                <span class="edsm-tag edsm-tag-danger">عاجل</span>
                                            <?php elseif ($followup['priority'] === 'high'): ?>
                                                <span class="edsm-tag edsm-tag-warning">عالي</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="edsm-row-meta">
                                            <span class="edsm-num"><?= date('d/m/Y', strtotime($followup['follow_up_date'])) ?></span>
                                            (<?= $is_overdue ? 'متأخر' : 'اليوم' ?>)
                                            <?php if (!empty($followup['follow_up_reason'])): ?> · <?= htmlspecialchars($followup['follow_up_reason']) ?><?php endif; ?>
                                            <?php if ($followup['phone']): ?>
                                                · <a href="tel:<?= htmlspecialchars($followup['phone']) ?>" class="edsm-num"><?= htmlspecialchars($followup['phone']) ?></a>
                                            <?php endif; ?>
                                        </div>
                                        <?php if (trim((string)$followup['notes']) !== ''): ?>
                                            <div class="edsm-row-note"><i class="far fa-sticky-note"></i><?= htmlspecialchars(trim($followup['notes'])) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="edsm-row-actions">
                                    <a href="follow_ups.php?status=pending" class="edsm-btn edsm-btn-teal"><i class="fas fa-check"></i> إكمال</a>
                                    <a href="patient_details.php?id=<?= (int)$followup['patient_id'] ?>" class="edsm-btn edsm-btn-ghost" title="ملف المريض"><i class="fas fa-user-circle"></i></a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            </div>

            <div class="dash-col">
            <!-- Waiting List -->
            <div class="edsm-card fade-in">
                <div class="edsm-card-head">
                    <h3 class="edsm-card-title"><i class="fas fa-hourglass-half"></i> قائمة الانتظار</h3>
                    <a href="waiting_list.php" class="edsm-link">عرض الكل <i class="fas fa-chevron-left text-xs"></i></a>
                </div>
                <?php if (empty($waitingList)): ?>
                    <div class="edsm-empty">
                        <div class="edsm-empty-icon"><i class="fas fa-clock"></i></div>
                        <p>لا يوجد مرضى في قائمة الانتظار</p>
                        <a href="waiting_list.php?action=add" class="edsm-btn edsm-btn-lg"><i class="fas fa-plus"></i> إضافة مريض للانتظار</a>
                    </div>
                <?php else: ?>
                    <div class="edsm-list">
                        <?php foreach ($waitingList as $index => $patient): ?>
                            <div class="edsm-row <?= $patient['priority'] === 'emergency' ? 'is-danger' : ($patient['priority'] === 'urgent' ? 'is-warning' : '') ?>">
                                <div class="edsm-row-main">
                                    <div class="edsm-avatar-soft dash-initials edsm-num"><?= $index + 1 ?></div>
                                    <div class="min-w-0">
                                        <div class="edsm-row-title flex items-center gap-2">
                                            <?= htmlspecialchars($patient['patient_name']) ?>
                                            <?php if ($patient['priority'] === 'emergency'): ?>
                                                <span class="edsm-tag edsm-tag-danger">طارئ</span>
                                            <?php elseif ($patient['priority'] === 'urgent'): ?>
                                                <span class="edsm-tag edsm-tag-warning">مستعجل</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="edsm-row-meta">وصل <span class="edsm-num"><?= date('H:i', strtotime($patient['arrival_time'])) ?></span></div>
                                        <?php if (trim((string)$patient['notes']) !== ''): ?>
                                            <div class="edsm-row-note"><i class="far fa-sticky-note"></i><?= htmlspecialchars(trim($patient['notes'])) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="edsm-row-actions">
                                    <a href="waiting_list.php?action=call&id=<?= (int)$patient['id'] ?>" class="edsm-btn edsm-btn-teal"><i class="fas fa-volume-up"></i> استدعاء</a>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Recent Activities -->
            <div class="edsm-card fade-in">
                <div class="edsm-card-head">
                    <h3 class="edsm-card-title"><i class="fas fa-history"></i> آخر النشاطات</h3>
                </div>
                <?php if (empty($recentActivities)): ?>
                    <div class="edsm-empty">
                        <div class="edsm-empty-icon"><i class="fas fa-history"></i></div>
                        <p>لا توجد أنشطة حديثة</p>
                    </div>
                <?php else: ?>
                    <div>
                        <?php foreach ($recentActivities as $activity): ?>
                            <?php
                            $name = htmlspecialchars($activity['patient_name']);
                            [$icon, $title, $state] = [
                                'appointment' => ['fa-calendar-check', 'موعد مع ' . $name, $statusTexts[$activity['status']] ?? $activity['status']],
                                'followup' => ['fa-calendar-alt', 'متابعة مع ' . $name, 'معلقة'],
                                'waiting' => ['fa-clock', $name . ' في الانتظار', $waitingTexts[$activity['status']] ?? $activity['status']],
                            ][$activity['type']];
                            ?>
                            <div class="dash-record">
                                <div class="edsm-row-main">
                                    <div class="edsm-avatar-soft"><i class="fas <?= $icon ?>"></i></div>
                                    <div class="min-w-0">
                                        <div class="edsm-row-title"><?= $title ?></div>
                                        <div class="edsm-row-meta"><?= htmlspecialchars($state) ?></div>
                                    </div>
                                </div>
                                <?php if ($activity['type'] !== 'followup'): ?>
                                    <span class="edsm-row-meta edsm-num"><?= date('H:i', strtotime($activity['time'])) ?></span>
                                <?php endif; ?>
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

        // تحديث الصفحة كل 5 دقائق
        setTimeout(function() {
            location.reload();
        }, 300000);
        
        // إشعار صوتي للحالات الطارئة
        const emergencyPatients = <?= count(array_filter($waitingList, fn($p) => $p['priority'] === 'emergency')) ?>;
        if (emergencyPatients > 0 && !sessionStorage.getItem('emergencyAlerted')) {
            // تشغيل صوت تنبيه
            const audio = new Audio('data:audio/wav;base64,UklGRnoGAABXQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YQoGAACBhYqFbF1fdJivrJBhNjVgodDbq2EcBj+a2/LDciUFLIHO8tiJNwgZaLvt559NEAxQp+PwtmMcBjiR1/LMeSwFJHfH8N2QQAoUXrTp66hVFApGn+DyvmwhCC6Y2v');
            audio.play().catch(() => {});
            
            sessionStorage.setItem('emergencyAlerted', 'true');
            setTimeout(() => sessionStorage.removeItem('emergencyAlerted'), 600000); // إعادة التنبيه بعد 10 دقائق
        }
    </script>
</body>
</html>