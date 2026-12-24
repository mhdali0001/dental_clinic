<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin(['nurse', 'doctor']);

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

// معالجة الإجراءات
$action = $_GET['action'] ?? '';
$success_message = '';
$error_message = '';

// إضافة مريض لقائمة الانتظار
if ($_POST && $action === 'add') {
    try {
        // التحقق من عدم وجود المريض في القائمة بالفعل
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM waiting_list WHERE patient_id = ? AND status = 'waiting'");
        $stmt->execute([$_POST['patient_id']]);
        
        if ($stmt->fetchColumn() > 0) {
            $error_message = "المريض موجود بالفعل في قائمة الانتظار!";
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO waiting_list (patient_id, priority, notes, arrival_time, status) 
                VALUES (?, ?, ?, NOW(), 'waiting')
            ");
            
            $result = $stmt->execute([
                $_POST['patient_id'],
                $_POST['priority'] ?? 'normal',
                $_POST['notes'] ?? ''
            ]);
            
            if ($result) {
                $success_message = "تم إضافة المريض لقائمة الانتظار بنجاح";
                $action = ''; // إخفاء النموذج
            }
        }
    } catch (PDOException $e) {
        $error_message = "خطأ في إضافة المريض: " . $e->getMessage();
    }
}

// استدعاء مريض
if ($action === 'call' && isset($_GET['id'])) {
    try {
        $stmt = $pdo->prepare("UPDATE waiting_list SET status = 'called' WHERE id = ?");
        $result = $stmt->execute([$_GET['id']]);
        if ($result) {
            $success_message = "تم استدعاء المريض بنجاح";
        }
    } catch (PDOException $e) {
        $error_message = "خطأ في استدعاء المريض: " . $e->getMessage();
    }
}

// حذف من قائمة الانتظار
if ($action === 'remove' && isset($_GET['id'])) {
    try {
        $stmt = $pdo->prepare("DELETE FROM waiting_list WHERE id = ?");
        $result = $stmt->execute([$_GET['id']]);
        if ($result) {
            $success_message = "تم حذف المريض من قائمة الانتظار";
        }
    } catch (PDOException $e) {
        $error_message = "خطأ في حذف المريض: " . $e->getMessage();
    }
}

// تغيير الأولوية
if ($action === 'change_priority' && isset($_GET['id']) && isset($_GET['priority'])) {
    try {
        $stmt = $pdo->prepare("UPDATE waiting_list SET priority = ? WHERE id = ?");
        $result = $stmt->execute([$_GET['priority'], $_GET['id']]);
        if ($result) {
            $success_message = "تم تغيير الأولوية بنجاح";
        }
    } catch (PDOException $e) {
        $error_message = "خطأ في تغيير الأولوية: " . $e->getMessage();
    }
}

// مسح جميع قائمة الانتظار
if ($action === 'clear_all' && isset($_GET['confirm'])) {
    try {
        $stmt = $pdo->prepare("DELETE FROM waiting_list WHERE status = 'waiting'");
        $result = $stmt->execute();
        if ($result) {
            $success_message = "تم مسح جميع قائمة الانتظار";
        }
    } catch (PDOException $e) {
        $error_message = "خطأ في مسح القائمة: " . $e->getMessage();
    }
}

// جلب قائمة الانتظار مصنفة حسب الأولوية
try {
    $stmt = $pdo->prepare("
        SELECT wl.*, p.name as patient_name, p.phone, p.age, p.gender,
               p.medical_history, p.allergies, p.blood_type
        FROM waiting_list wl 
        JOIN patients p ON wl.patient_id = p.id 
        WHERE wl.status = 'waiting' 
        ORDER BY 
            CASE wl.priority 
                WHEN 'emergency' THEN 1 
                WHEN 'urgent' THEN 2 
                WHEN 'normal' THEN 3 
            END,
            wl.arrival_time ASC
    ");
    $stmt->execute();
    $waiting_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // تصنيف المرضى حسب الأولوية
    $emergency_patients = array_filter($waiting_list, fn($p) => $p['priority'] === 'emergency');
    $urgent_patients = array_filter($waiting_list, fn($p) => $p['priority'] === 'urgent');
    $normal_patients = array_filter($waiting_list, fn($p) => $p['priority'] === 'normal');
    
} catch (PDOException $e) {
    $error_message = "خطأ في قاعدة البيانات: " . $e->getMessage();
    $waiting_list = [];
    $emergency_patients = $urgent_patients = $normal_patients = [];
}

// جلب قائمة المرضى للنموذج
try {
    $patients_stmt = $pdo->query("SELECT id, name, phone FROM patients WHERE status = 'active' ORDER BY name");
    $patients_list = $patients_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $patients_list = [];
}

// مريض محدد مسبقاً
$preselected_patient = (int)($_GET['patient_id'] ?? 0) ?: null;

// حساب الإحصائيات
$emergency_count = count($emergency_patients);
$urgent_count = count($urgent_patients);
$normal_count = count($normal_patients);
$total_waiting = count($waiting_list);

// Set page variables for header
$pageTitle = 'قائمة الانتظار';
$pageIcon = 'fas fa-clock';
$pageSubtitle = 'إجمالي المنتظرين: ' . $total_waiting;
$currentPage = 'waiting_list';

// دالة لعرض بطاقة المريض
function renderPatientCard($patient, $position, $priority) {
    $tone = ['emergency' => 'is-due', 'urgent' => 'is-wait', 'normal' => 'is-clear'][$priority];
    $next_priority = ['emergency' => 'urgent', 'urgent' => 'normal', 'normal' => 'emergency'][$priority];
    $phone = htmlspecialchars($patient['phone'] ?? '');

    $html = '
    <article class="record-card ' . $tone . '">
        <div class="bc-who">
            <span class="bc-avatar edsm-num" aria-hidden="true">' . $position . '</span>
            <div>
                <div class="bc-name"><h4>' . htmlspecialchars($patient['patient_name']) . '</h4></div>
                <ul class="bc-meta">
                    <li><i class="fas fa-phone"></i> <a href="tel:' . $phone . '" dir="ltr">' . $phone . '</a></li>
                    <li><i class="fas fa-clock"></i> انتظار: ' . getWaitingTime($patient['arrival_time']) . '</li>
                    <li>' . ($patient['age'] ? (int)$patient['age'] . ' سنة - ' : '') . ($patient['gender'] === 'male' ? 'ذكر' : 'أنثى') . '</li>
                </ul>
            </div>
        </div>';

    // Medical alerts
    if ($patient['medical_history'] || $patient['allergies']) {
        $alert = [];
        if ($patient['allergies']) {
            $alert[] = 'حساسية: ' . htmlspecialchars($patient['allergies']);
        }
        if ($patient['medical_history']) {
            $alert[] = htmlspecialchars(mb_substr($patient['medical_history'], 0, 30)) . (mb_strlen($patient['medical_history']) > 30 ? '...' : '');
        }
        $html .= '<div class="bc-note is-red"><i class="fas fa-exclamation-triangle"></i><span><strong>تنبيه طبي:</strong> ' . implode(' | ', $alert) . '</span></div>';
    }

    // Notes
    if ($patient['notes']) {
        $html .= '<div class="bc-note"><i class="fas fa-sticky-note"></i><span>' . htmlspecialchars($patient['notes']) . '</span></div>';
    }

    // Action buttons
    $html .= '
        <footer class="bc-foot">
            <div class="bc-actions">
                <a href="?action=call&id=' . $patient['id'] . '" class="bc-btn is-primary"><i class="fas fa-volume-up"></i> استدعاء</a>
                <a href="patient_details.php?id=' . $patient['patient_id'] . '" class="bc-btn" title="ملف المريض"><i class="fas fa-user"></i> الملف</a>
                <a href="?action=change_priority&id=' . $patient['id'] . '&priority=' . $next_priority . '" class="bc-btn" title="تغيير الأولوية"><i class="fas fa-sort"></i> الأولوية</a>
                <a href="?action=remove&id=' . $patient['id'] . '" onclick="return confirm(\'هل أنت متأكد من حذف هذا المريض من قائمة الانتظار؟\')" class="bc-btn is-red"><i class="fas fa-trash"></i> حذف</a>
            </div>
        </footer>
    </article>';

    return $html;
}

// دالة حساب وقت الانتظار
function getWaitingTime($arrival_time) {
    $arrival = new DateTime($arrival_time);
    $now = new DateTime();
    $diff = $now->diff($arrival);
    
    if ($diff->h > 0) {
        return $diff->h . ':' . str_pad($diff->i, 2, '0', STR_PAD_LEFT) . ' ساعة';
    } else {
        return $diff->i . ' دقيقة';
    }
}
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>قائمة الانتظار - عيادة الأسنان</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/tailwindcss/2.2.19/tailwind.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/record-list.css?v=<?= filemtime(__DIR__ . '/../assets/css/record-list.css') ?>" rel="stylesheet">
</head>
<body class="bg-gray-50">

<?php include 'includes/role_header.php'; ?>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
        
        <!-- Success/Error Messages -->
        <?php if ($success_message): ?>
            <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-6 fade-in">
                <i class="fas fa-check-circle ml-1"></i>
                <?= $success_message ?>
            </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-6 fade-in">
                <i class="fas fa-exclamation-triangle ml-1"></i>
                <?= $error_message ?>
            </div>
        <?php endif; ?>

        <!-- Statistics -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-5 mb-6 fade-in">
            <?php foreach ([
                ['red', 'fas fa-exclamation-triangle', 'حالات طارئة', $emergency_count],
                ['amber', 'fas fa-exclamation', 'حالات مستعجلة', $urgent_count],
                ['green', 'fas fa-check-circle', 'حالات عادية', $normal_count],
                ['blue', 'fas fa-users', 'إجمالي المنتظرين', $total_waiting],
            ] as [$tone, $icon, $label, $value]): ?>
                <div class="edsm-card edsm-stat edsm-tone-<?= $tone ?>">
                    <div>
                        <div class="edsm-stat-label"><?= $label ?></div>
                        <div class="edsm-stat-value"><?= (int)$value ?></div>
                    </div>
                    <div class="edsm-stat-icon"><i class="<?= $icon ?>"></i></div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- Quick Actions -->
        <div class="edsm-card mb-6 fade-in">
            <div class="flex flex-wrap items-center gap-2">
                <a href="?action=add<?= $preselected_patient ? '&patient_id=' . $preselected_patient : '' ?>" class="edsm-btn edsm-btn-teal edsm-btn-lg">
                    <i class="fas fa-plus"></i> إضافة للانتظار
                </a>
                <?php if ($total_waiting > 0): ?>
                    <a href="?action=call&id=<?= $waiting_list[0]['id'] ?? '' ?>" class="edsm-btn edsm-btn-lg">
                        <i class="fas fa-volume-up"></i> استدعاء التالي
                    </a>
                <?php endif; ?>
                <button type="button" onclick="window.print()" class="edsm-btn edsm-btn-ghost edsm-btn-lg" style="margin-inline-start: auto;" title="طباعة" aria-label="طباعة"><i class="fas fa-print"></i></button>
                <?php if ($total_waiting > 0): ?>
                    <a href="?action=clear_all&confirm=1" onclick="return confirm('هل أنت متأكد من مسح جميع قائمة الانتظار؟\nهذا الإجراء لا يمكن التراجع عنه.')" class="edsm-btn edsm-btn-outline-red edsm-btn-lg">
                        <i class="fas fa-trash"></i> مسح الكل
                    </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Add to Waiting List Form -->
        <?php if ($action === 'add'): ?>
            <div class="edsm-card mb-6 fade-in">
                <div class="edsm-card-head">
                    <h3 class="edsm-card-title"><i class="fas fa-plus"></i> إضافة مريض لقائمة الانتظار</h3>
                    <a href="?" class="edsm-icon-action" aria-label="إغلاق"><i class="fas fa-times"></i></a>
                </div>

                <form method="POST">
                    <input type="hidden" name="action" value="add">

                    <!-- Patient Selection -->
                    <label for="waitingPatientSearch" class="edsm-label">المريض *</label>
                    <select name="patient_id" id="waitingPatientSelect" required class="edsm-field">
                        <option value="">اختر مريض...</option>
                        <?php foreach ($patients_list as $patient): ?>
                            <option value="<?= $patient['id'] ?>" data-name="<?= htmlspecialchars($patient['name']) ?>"
                                    data-phone="<?= htmlspecialchars($patient['phone'] ?? '') ?>" <?= $preselected_patient == $patient['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($patient['name']) ?> - <?= htmlspecialchars($patient['phone'] ?? '') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (empty($patients_list)): ?>
                        <p class="text-red-600 text-sm mt-1">
                            لا توجد مرضى مسجلين.
                            <a href="patients.php?action=add" class="underline">إضافة مريض جديد</a>
                        </p>
                    <?php endif; ?>

                    <!-- Priority Selection -->
                    <div class="edsm-label mt-4">الأولوية *</div>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                        <?php foreach ([
                            ['normal', '🟢', 'عادي', 'حالة روتينية - الأولوية الطبيعية'],
                            ['urgent', '🟡', 'مستعجل', 'يحتاج اهتمام سريع - أولوية متوسطة'],
                            ['emergency', '🔴', 'طارئ', 'حالة طوارئ فورية - أولوية قصوى'],
                        ] as [$value, $dot, $label, $hint]): ?>
                            <label class="edsm-row cursor-pointer" style="justify-content: flex-start;">
                                <input type="radio" name="priority" value="<?= $value ?>" <?= $value === 'normal' ? 'checked' : '' ?>>
                                <span><?= $dot ?></span>
                                <span>
                                    <span class="edsm-row-title block"><?= $label ?></span>
                                    <span class="edsm-row-meta block"><?= $hint ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <!-- Notes -->
                    <label for="waitingNotes" class="edsm-label mt-4">ملاحظات (اختياري)</label>
                    <textarea name="notes" id="waitingNotes" rows="3" class="edsm-field" style="height: auto; padding: 10px 12px;" placeholder="أي ملاحظات حول حالة المريض أو سبب الزيارة..."></textarea>

                    <div class="edsm-booking-summary mt-4">
                        <i class="fas fa-info-circle"></i>
                        <span>يُرتَّب المرضى حسب الأولوية ثم وقت الوصول: الطارئة أولاً، ثم المستعجلة، ثم العادية.</span>
                    </div>

                    <div class="flex flex-wrap gap-3 mt-4">
                        <button type="submit" class="edsm-btn edsm-btn-navy edsm-btn-lg"><i class="fas fa-plus"></i> إضافة للقائمة</button>
                        <a href="?" class="edsm-btn edsm-btn-ghost edsm-btn-lg">إلغاء</a>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <!-- Waiting Lists by Priority -->
        <?php if (empty($waiting_list)): ?>
            <div class="edsm-card edsm-empty fade-in">
                <div class="edsm-empty-icon"><i class="fas fa-clock"></i></div>
                <p>قائمة الانتظار فارغة حالياً</p>
                <a href="?action=add" class="edsm-btn edsm-btn-lg"><i class="fas fa-plus"></i> إضافة أول مريض للانتظار</a>
            </div>
        <?php else: ?>
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-5 items-start fade-in">
                <?php foreach ([
                    ['emergency', '🔴 حالات طارئة', 'الأولوية القصوى - معالجة فورية', 'لا توجد حالات طارئة', $emergency_patients],
                    ['urgent', '🟡 حالات مستعجلة', 'تحتاج اهتمام سريع', 'لا توجد حالات مستعجلة', $urgent_patients],
                    ['normal', '🟢 حالات عادية', 'مواعيد روتينية', 'لا توجد حالات عادية', $normal_patients],
                ] as [$priority, $title, $hint, $empty, $group]): ?>
                    <section class="edsm-card" style="padding: 0;">
                        <div class="edsm-card-head" style="margin: 0; padding: 14px 18px; border-bottom: 1px solid #EEF2F7;">
                            <div>
                                <h4 class="edsm-card-title" style="font-size: 16px;"><?= $title ?></h4>
                                <div class="edsm-row-meta"><?= $hint ?></div>
                            </div>
                            <span class="edsm-chip edsm-num"><?= count($group) ?></span>
                        </div>
                        <?php if (empty($group)): ?>
                            <div class="edsm-empty">
                                <div class="edsm-empty-icon"><i class="fas fa-check-circle"></i></div>
                                <p><?= $empty ?></p>
                            </div>
                        <?php else: ?>
                            <div class="py-1 overflow-y-auto" style="max-height: 34rem;">
                                <?php $position = 0; foreach ($group as $patient): ?>
                                    <?= renderPatientCard($patient, ++$position, $priority) ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </section>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <script src="../assets/js/patient-search.js?v=<?= filemtime(__DIR__ . '/../assets/js/patient-search.js') ?>"></script>
    <script>
        // تحديث تلقائي كل دقيقتين
        setInterval(function() {
            if (!document.querySelector('form')) { // لا تحديث إذا كان النموذج مفتوح
                location.reload();
            }
        }, 120000);
        
        // صوت تنبيه للحالات الطارئة
        const emergencyCount = <?= $emergency_count ?>;
        if (emergencyCount > 0 && !sessionStorage.getItem('emergencyAlerted')) {
            // تشغيل صوت تنبيه
            const audio = new Audio('data:audio/wav;base64,UklGRnoGAABXQVZFZm10IBAAAAABAAEAQB8AAEAfAAABAAgAZGF0YQoGAACBhYqFbF1fdJivrJBhNjVgodDbq2EcBj+a2/LDciUFLIHO8tiJNwgZaLvt559NEAxQp+PwtmMcBjiR1/LMeSwFJHfH8N2QQAoUXrTp66hVFApGn+DyvmwhCC6Y2v');
            audio.play().catch(() => {});
            
            sessionStorage.setItem('emergencyAlerted', 'true');
            setTimeout(() => sessionStorage.removeItem('emergencyAlerted'), 300000); // إعادة التنبيه بعد 5 دقائق
        }
        
        // Form validation
        const form = document.querySelector('form[method="POST"]');
        form?.addEventListener('submit', function(e) {
            const patientId = this.querySelector('select[name="patient_id"]').value;
            const priority = this.querySelector('input[name="priority"]:checked')?.value;
            
            if (!patientId) {
                e.preventDefault();
                alert('يرجى اختيار مريض');
                return;
            }
            
            if (!priority) {
                e.preventDefault();
                alert('يرجى اختيار الأولوية');
                return;
            }
        });
        
        // بحث عن المريض بالاسم أو الهاتف (نموذج الإضافة فقط)
        const waitingPatient = document.getElementById('waitingPatientSelect');
        if (waitingPatient) {
            const patientSearch = PatientSearch.attach(waitingPatient, {
                inputId: 'waitingPatientSearch',
                inputClass: 'edsm-field edsm-field-search'
            });
            // على الشاشات الكبيرة فقط: على الجوال تفتح القائمة ولوحة المفاتيح فوق النموذج
            if (!waitingPatient.value && window.matchMedia('(min-width: 1024px)').matches) patientSearch.input.focus();
        }
    </script>
</body>
</html>