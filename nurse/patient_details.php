<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin(['nurse', 'doctor']);

// Set page variables for header
$pageTitle = 'تفاصيل المريض';
$pageIcon = 'fas fa-user';
$pageSubtitle = '';
$currentPage = 'patients';

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

// التحقق من وجود معرف المريض
$patient_id = $_GET['id'] ?? 0;
if (!$patient_id) {
    header('Location: patients.php');
    exit;
}

$action = $_GET['action'] ?? '';
$success_message = '';
$error_message = '';

// تحديث بيانات المريض (النموذج يُرسل إلى الصفحة نفسها ?action=edit)
$is_update = ($_POST['action'] ?? '') === 'update';
if ($is_update) {
    $error_message = normalizePatientPhones($_POST);
}
if ($is_update && !$error_message) {
    try {
        $stmt = $pdo->prepare("
            UPDATE patients SET 
                name = ?, phone = ?, age = ?, gender = ?, address = ?, 
                email = ?, emergency_contact = ?, medical_history = ?, 
                allergies = ?, blood_type = ?, updated_at = NOW()
            WHERE id = ?
        ");
        
        $result = $stmt->execute([
            $_POST['name'],
            $_POST['phone'],
            $_POST['age'],
            $_POST['gender'],
            $_POST['address'] ?? '',
            $_POST['email'] ?? '',
            $_POST['emergency_contact'] ?? '',
            $_POST['medical_history'] ?? '',
            $_POST['allergies'] ?? '',
            $_POST['blood_type'] ?? '',
            $patient_id
        ]);
        
        if ($result) {
            $success_message = "تم تحديث بيانات المريض بنجاح";
            $action = ''; // إخفاء النموذج
        }
    } catch (PDOException $e) {
        $error_message = "خطأ في تحديث البيانات: " . $e->getMessage();
    }
}

// جلب بيانات المريض
try {
    $stmt = $pdo->prepare("SELECT * FROM patients WHERE id = ?");
    $stmt->execute([$patient_id]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$patient) {
        header('Location: patients.php');
        exit;
    }
    // عند الخطأ يبقى نموذج التعديل بالقيم المُدخلة
    $form = $is_update && $error_message ? array_merge($patient, array_intersect_key($_POST, $patient)) : $patient;

    // Update page subtitle with patient name
    $pageSubtitle = htmlspecialchars($patient['name']);
} catch (PDOException $e) {
    $error_message = "خطأ في قاعدة البيانات: " . $e->getMessage();
    $patient = null;
}

// جلب تاريخ المواعيد
try {
    $stmt = $pdo->prepare("
        SELECT *, 
               CASE 
                   WHEN appointment_date = CURDATE() THEN 'اليوم'
                   WHEN appointment_date = DATE_ADD(CURDATE(), INTERVAL 1 DAY) THEN 'غداً'
                   WHEN appointment_date = DATE_SUB(CURDATE(), INTERVAL 1 DAY) THEN 'أمس'
                   ELSE DATE_FORMAT(appointment_date, '%d/%m/%Y')
               END as formatted_date
        FROM appointments 
        WHERE patient_id = ? 
        ORDER BY appointment_date DESC, appointment_time DESC
        LIMIT 20
    ");
    $stmt->execute([$patient_id]);
    $appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // إحصائيات المواعيد
    $stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total_appointments,
            COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed_appointments,
            COUNT(CASE WHEN status = 'cancelled' THEN 1 END) as cancelled_appointments,
            MAX(appointment_date) as last_visit,
            MIN(appointment_date) as first_visit
        FROM appointments 
        WHERE patient_id = ?
    ");
    $stmt->execute([$patient_id]);
    $appointment_stats = $stmt->fetch(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    $appointments = [];
    $appointment_stats = [
        'total_appointments' => 0,
        'completed_appointments' => 0,
        'cancelled_appointments' => 0,
        'last_visit' => null,
        'first_visit' => null
    ];
}

// جلب معلومات قائمة الانتظار الحالية
try {
    $stmt = $pdo->prepare("
        SELECT * FROM waiting_list 
        WHERE patient_id = ? AND status = 'waiting'
        ORDER BY arrival_time DESC
        LIMIT 1
    ");
    $stmt->execute([$patient_id]);
    $current_waiting = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $current_waiting = null;
}

// حساب العمر بالتفصيل
function calculateDetailedAge($birth_date) {
    if (!$birth_date) return '';
    
    $birth = new DateTime($birth_date);
    $today = new DateTime();
    $diff = $today->diff($birth);
    
    return $diff->y . ' سنة و ' . $diff->m . ' شهر';
}

// حساب مدة التسجيل
function getRegistrationDuration($registration_date) {
    $registration = new DateTime($registration_date);
    $today = new DateTime();
    $diff = $today->diff($registration);
    
    if ($diff->y > 0) {
        return $diff->y . ' سنة';
    } elseif ($diff->m > 0) {
        return $diff->m . ' شهر';
    } else {
        return $diff->d . ' يوم';
    }
}
?>
<?php
$file_number = $patient ? str_pad($patient['id'], 6, '0', STR_PAD_LEFT) : '';
$status_map = [
    'scheduled' => ['مجدول', 'scheduled'],
    'confirmed' => ['مؤكد', 'confirmed'],
    'completed' => ['مكتمل', 'completed'],
    'cancelled' => ['ملغي', 'cancelled'],
    'no_show'   => ['لم يحضر', 'noshow'],
];
$priorities = ['emergency' => 'طارئ', 'urgent' => 'مستعجل', 'normal' => 'عادي'];
$last_visit = !empty($appointment_stats['last_visit']) ? date('d/m/Y', strtotime($appointment_stats['last_visit'])) : null;

if ($patient) {
    $pageTitleHtml = 'ملف المريض: ' . htmlspecialchars($patient['name']) . ' <span class="edsm-title-meta">(رقم الملف: <span class="edsm-num">' . $file_number . '</span>)</span>';
    $pageSubtitle = 'مسجل منذ ' . getRegistrationDuration($patient['registration_date']) . ' (' . date('d/m/Y', strtotime($patient['registration_date'])) . ')';
    $pageHeadActions = '<button type="button" onclick="window.print()" class="pp-print no-print" title="طباعة الملف أو حفظه PDF (Ctrl+P)">'
        . '<span class="pp-print-icon"><i class="fas fa-print"></i></span>'
        . '<span><strong>طباعة الملف</strong><small>ورق A4 أو حفظ PDF</small></span></button>';
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تفاصيل المريض - عيادة الأسنان</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/tailwindcss/2.2.19/tailwind.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/patient-profile.css?v=<?= filemtime(__DIR__ . '/../assets/css/patient-profile.css') ?>" rel="stylesheet">
    <link href="../assets/css/patient-account-print.css?v=<?= filemtime(__DIR__ . '/../assets/css/patient-account-print.css') ?>" rel="stylesheet">
</head>
<body class="bg-gray-50 pp-body">

<?php include 'includes/role_header.php'; ?>

    <div class="pp-page max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        <?php if ($success_message): ?>
            <div class="no-print bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded-lg mb-5">
                <i class="fas fa-check-circle ml-1"></i> <?= htmlspecialchars($success_message) ?>
            </div>
        <?php endif; ?>
        <?php if ($error_message): ?>
            <div class="no-print bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded-lg mb-5">
                <i class="fas fa-exclamation-triangle ml-1"></i> <?= htmlspecialchars($error_message) ?>
            </div>
        <?php endif; ?>

        <?php if (!$patient): ?>
            <div class="edsm-card edsm-empty">
                <div class="edsm-empty-icon"><i class="fas fa-user-times"></i></div>
                <p>لم يتم العثور على المريض المطلوب.</p>
                <a href="patients.php" class="edsm-btn edsm-btn-lg">العودة لقائمة المرضى</a>
            </div>
        <?php else: ?>

        <?php $ppTitle = 'ملف المريض'; include 'includes/print_letterhead.php'; ?>

        <div class="edsm-profile-grid pp-flow">
            <div class="edsm-profile-side">
                <section class="edsm-card edsm-pinfo pf-info">
                    <div class="edsm-pinfo-avatar"><?= patientAvatarSvg($patient['gender']) ?></div>
                    <h2 class="edsm-pinfo-name"><?= htmlspecialchars($patient['name']) ?></h2>
                    <?php if ($patient['status'] !== 'active'): ?>
                        <span class="edsm-tag edsm-tag-danger">ملف غير نشط</span>
                    <?php endif; ?>

                    <dl class="edsm-pinfo-list">
                        <div><dt>رقم الملف:</dt><dd class="edsm-num"><?= $file_number ?></dd></div>
                        <div><dt>العمر:</dt><dd><?= $patient['age'] !== null && $patient['age'] !== '' ? (int)$patient['age'] . ' سنة' : '—' ?></dd></div>
                        <div><dt>الجنس:</dt><dd><?= $patient['gender'] === 'male' ? 'ذكر' : 'أنثى' ?></dd></div>
                        <div><dt>فصيلة الدم:</dt><dd class="edsm-num"><?= $patient['blood_type'] ? htmlspecialchars($patient['blood_type']) : '—' ?></dd></div>
                    </dl>

                    <ul class="edsm-pinfo-contact">
                        <li><i class="fas fa-phone-alt"></i><a href="tel:<?= htmlspecialchars($patient['phone']) ?>" class="edsm-num" dir="ltr"><?= htmlspecialchars($patient['phone']) ?></a></li>
                        <?php if ($patient['email']): ?>
                            <li><i class="fas fa-envelope"></i><a href="mailto:<?= htmlspecialchars($patient['email']) ?>" class="break-all"><?= htmlspecialchars($patient['email']) ?></a></li>
                        <?php endif; ?>
                        <?php if ($patient['address']): ?>
                            <li><i class="fas fa-map-marker-alt"></i><span><?= htmlspecialchars($patient['address']) ?></span></li>
                        <?php endif; ?>
                        <?php if ($patient['emergency_contact']): ?>
                            <li class="is-alert"><i class="fas fa-phone-volume"></i><span>طوارئ: <a href="tel:<?= htmlspecialchars($patient['emergency_contact']) ?>" class="edsm-num" dir="ltr"><?= htmlspecialchars($patient['emergency_contact']) ?></a></span></li>
                        <?php endif; ?>
                    </ul>
                </section>

                <div class="edsm-card pf-actions no-print">
                    <div class="grid grid-cols-2 gap-3">
                        <a href="appointments.php?action=add&amp;patient_id=<?= $patient['id'] ?>" class="edsm-btn edsm-btn-navy edsm-btn-lg"><i class="fas fa-calendar-plus"></i> حجز موعد</a>
                        <a href="?action=edit&amp;id=<?= $patient['id'] ?>" class="edsm-btn edsm-btn-sky edsm-btn-lg"><i class="fas fa-user-edit"></i> تعديل البيانات</a>
                    </div>
                    <?php if ($current_waiting): ?>
                        <div class="pp-waiting">
                            <i class="fas fa-hourglass-half"></i>
                            <div>
                                <strong>في قائمة الانتظار</strong>
                                <span>الأولوية: <?= htmlspecialchars($priorities[$current_waiting['priority']] ?? $current_waiting['priority']) ?> · الوصول <span class="edsm-num"><?= date('H:i', strtotime($current_waiting['arrival_time'])) ?></span></span>
                            </div>
                        </div>
                    <?php else: ?>
                        <a href="waiting_list.php?action=add&amp;patient_id=<?= $patient['id'] ?>" class="edsm-btn edsm-btn-pink edsm-btn-lg w-full mt-3"><i class="fas fa-clock"></i> إضافة للانتظار</a>
                    <?php endif; ?>
                </div>

                <section class="edsm-card pf-next">
                    <h3 class="edsm-card-title" style="margin-bottom: 14px;"><i class="fas fa-stream"></i> الخط الزمني</h3>
                    <ol class="pp-timeline">
                        <li><strong>تسجيل المريض</strong><span class="edsm-num"><?= date('d/m/Y', strtotime($patient['registration_date'])) ?></span></li>
                        <?php if ($appointment_stats['first_visit'] && $appointment_stats['first_visit'] !== $appointment_stats['last_visit']): ?>
                            <li><strong>أول موعد</strong><span class="edsm-num"><?= date('d/m/Y', strtotime($appointment_stats['first_visit'])) ?></span></li>
                        <?php endif; ?>
                        <?php if ($last_visit): ?>
                            <li><strong>أحدث موعد</strong><span class="edsm-num"><?= $last_visit ?></span></li>
                        <?php endif; ?>
                        <?php if ($patient['updated_at'] && $patient['updated_at'] !== $patient['created_at']): ?>
                            <li><strong>آخر تحديث للبيانات</strong><span class="edsm-num"><?= date('d/m/Y H:i', strtotime($patient['updated_at'])) ?></span></li>
                        <?php endif; ?>
                    </ol>
                </section>
            </div>

            <div class="edsm-profile-main">
                <?php if ($action === 'edit'): ?>
                    <section class="edsm-card pf-edit no-print">
                        <div class="edsm-card-head">
                            <h3 class="edsm-card-title"><i class="fas fa-user-edit"></i> تعديل بيانات المريض</h3>
                            <a href="?id=<?= $patient['id'] ?>" class="edsm-link text-sm"><i class="fas fa-times"></i> إغلاق</a>
                        </div>
                        <form method="POST">
                            <input type="hidden" name="action" value="update">
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <label><span class="edsm-label">الاسم الكامل *</span>
                                    <input type="text" name="name" value="<?= htmlspecialchars($form['name']) ?>" required class="edsm-field w-full"></label>
                                <label><span class="edsm-label">رقم الهاتف *</span>
                                    <input type="tel" name="phone" value="<?= htmlspecialchars($form['phone']) ?>" required maxlength="25" inputmode="tel" class="edsm-field edsm-ltr w-full">
                                    <span class="edsm-hint block">محلي 09xxxxxxxx، أو أجنبي مع رمز الدولة مثل <span class="edsm-phone">+49 151 23456789</span></span></label>
                                <label><span class="edsm-label">العمر *</span>
                                    <input type="number" name="age" value="<?= htmlspecialchars((string)$form['age']) ?>" required min="1" max="150" class="edsm-field w-full"></label>
                                <label><span class="edsm-label">الجنس *</span>
                                    <select name="gender" required class="edsm-field w-full">
                                        <option value="male" <?= $form['gender'] === 'male' ? 'selected' : '' ?>>ذكر</option>
                                        <option value="female" <?= $form['gender'] === 'female' ? 'selected' : '' ?>>أنثى</option>
                                    </select></label>
                                <label><span class="edsm-label">البريد الإلكتروني</span>
                                    <input type="email" name="email" value="<?= htmlspecialchars($form['email'] ?? '') ?>" class="edsm-field w-full"></label>
                                <label><span class="edsm-label">هاتف الطوارئ</span>
                                    <input type="tel" name="emergency_contact" value="<?= htmlspecialchars($form['emergency_contact'] ?? '') ?>" maxlength="25" inputmode="tel" class="edsm-field edsm-ltr w-full"></label>
                                <label><span class="edsm-label">فصيلة الدم</span>
                                    <select name="blood_type" class="edsm-field w-full">
                                        <option value="">غير محدد</option>
                                        <?php foreach (['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] as $blood): ?>
                                            <option value="<?= $blood ?>" <?= $form['blood_type'] === $blood ? 'selected' : '' ?>><?= $blood ?></option>
                                        <?php endforeach; ?>
                                    </select></label>
                                <label class="md:col-span-2"><span class="edsm-label">العنوان</span>
                                    <textarea name="address" rows="2" class="edsm-field pp-textarea w-full"><?= htmlspecialchars($form['address'] ?? '') ?></textarea></label>
                                <label class="md:col-span-2"><span class="edsm-label">التاريخ المرضي</span>
                                    <textarea name="medical_history" rows="3" class="edsm-field pp-textarea w-full" placeholder="الأمراض المزمنة، الأدوية، العمليات السابقة..."><?= htmlspecialchars($form['medical_history'] ?? '') ?></textarea></label>
                                <label class="md:col-span-2"><span class="edsm-label">الحساسية</span>
                                    <textarea name="allergies" rows="2" class="edsm-field pp-textarea w-full" placeholder="أي حساسية من أدوية أو مواد معينة..."><?= htmlspecialchars($form['allergies'] ?? '') ?></textarea></label>
                            </div>
                            <div class="flex flex-wrap gap-3 mt-5">
                                <button type="submit" class="edsm-btn edsm-btn-navy edsm-btn-lg"><i class="fas fa-save"></i> حفظ التغييرات</button>
                                <a href="?id=<?= $patient['id'] ?>" class="edsm-btn edsm-btn-ghost edsm-btn-lg">إلغاء</a>
                            </div>
                        </form>
                    </section>
                <?php endif; ?>

                <div class="pp-stats pf-stats no-print">
                    <div><i class="fas fa-check-circle is-green"></i><span>المواعيد المكتملة</span><strong class="edsm-num"><?= (int)$appointment_stats['completed_appointments'] ?></strong></div>
                    <div><i class="fas fa-times-circle is-red"></i><span>المواعيد الملغاة</span><strong class="edsm-num"><?= (int)$appointment_stats['cancelled_appointments'] ?></strong></div>
                    <div><i class="fas fa-history"></i><span>أحدث موعد</span><strong class="edsm-num"><?= $last_visit ?? '—' ?></strong></div>
                </div>

                <section class="edsm-card pf-medical">
                    <h3 class="edsm-card-title" style="margin-bottom: 14px;"><i class="fas fa-file-medical"></i> التاريخ الطبي والحساسية</h3>
                    <dl class="edsm-med-list">
                        <div class="<?= $patient['allergies'] ? 'is-alert' : '' ?>">
                            <dt>الحساسية:</dt>
                            <dd><?= $patient['allergies'] ? nl2br(htmlspecialchars($patient['allergies'])) : 'لا توجد' ?></dd>
                        </div>
                        <div class="<?= $patient['medical_history'] ? 'is-alert' : '' ?>">
                            <dt>الأمراض المزمنة والتاريخ المرضي:</dt>
                            <dd><?= $patient['medical_history'] ? nl2br(htmlspecialchars($patient['medical_history'])) : 'لا يوجد' ?></dd>
                        </div>
                    </dl>
                </section>

                <section class="edsm-card pf-record">
                    <div class="edsm-card-head" style="margin-bottom: 12px;">
                        <h3 class="edsm-card-title"><i class="far fa-calendar-alt"></i> سجل المواعيد</h3>
                        <a href="appointments.php?action=add&amp;patient_id=<?= $patient['id'] ?>" class="edsm-link text-sm no-print"><i class="fas fa-plus text-xs"></i> موعد جديد</a>
                    </div>
                    <?php if (empty($appointments)): ?>
                        <div class="edsm-empty">
                            <div class="edsm-empty-icon"><i class="far fa-calendar"></i></div>
                            <p>لم يحجز هذا المريض أي مواعيد بعد</p>
                        </div>
                    <?php else: ?>
                        <div class="edsm-table-wrap">
                            <table class="edsm-table">
                                <thead><tr><th>التاريخ</th><th>الوقت</th><th>الإجراء</th><th>المدة</th><th>الحالة</th><th>ملاحظات</th></tr></thead>
                                <tbody>
                                    <?php foreach ($appointments as $appointment): ?>
                                        <?php [$status_label, $status_class] = $status_map[$appointment['status']] ?? [$appointment['status'], 'scheduled']; ?>
                                        <tr>
                                            <td class="edsm-num whitespace-nowrap"><?= htmlspecialchars($appointment['formatted_date']) ?></td>
                                            <td class="edsm-num font-bold"><?= date('H:i', strtotime($appointment['appointment_time'])) ?></td>
                                            <td class="font-bold text-gray-800"><?= htmlspecialchars($appointment['treatment_type']) ?></td>
                                            <td class="whitespace-nowrap"><?= (int)$appointment['estimated_duration'] ?> دقيقة</td>
                                            <td><span class="edsm-status edsm-status-<?= $status_class ?>"><?= htmlspecialchars($status_label) ?></span></td>
                                            <td class="text-sm text-gray-600"><?= $appointment['notes'] ? htmlspecialchars($appointment['notes']) : '—' ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if (count($appointments) >= 20): ?>
                            <p class="text-sm text-gray-500 text-center mt-3">تُعرض آخر 20 موعداً فقط</p>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
            </div>
        </div>

        <?php endif; ?>
    </div>

    <script src="../assets/js/patient-form.js?v=<?= filemtime(__DIR__ . '/../assets/js/patient-form.js') ?>"></script>
    <script>
        // Form validation
        const form = document.querySelector('form[method="POST"]');
        form?.addEventListener('submit', function(e) {
            const name = this.querySelector('input[name="name"]')?.value.trim();
            const phone = this.querySelector('input[name="phone"]')?.value.trim();
            const age = this.querySelector('input[name="age"]')?.value;
            const gender = this.querySelector('select[name="gender"]')?.value;
            
            if (!name || !phone || !age || !gender) {
                e.preventDefault();
                alert('يرجى ملء جميع الحقول المطلوبة');
                return;
            }
            
            if (!PatientForm.normalizePhone(phone)) {
                e.preventDefault();
                alert(PatientForm.PHONE_ERROR);
                return;
            }

            const emergency = this.querySelector('input[name="emergency_contact"]')?.value.trim();
            if (emergency && !PatientForm.normalizePhone(emergency)) {
                e.preventDefault();
                alert('رقم هاتف الطوارئ غير صالح');
                return;
            }
            
            if (age < 1 || age > 150) {
                e.preventDefault();
                alert('العمر يجب أن يكون بين 1 و 150 سنة');
                return;
            }
        });
        
        // Age validation
        const ageInput = document.querySelector('input[name="age"]');
        ageInput?.addEventListener('input', function() {
            if (this.value < 1) this.value = 1;
            if (this.value > 150) this.value = 150;
        });
        
        // Auto-focus on first input if edit form is open
        if (document.querySelector('input[name="name"]')) {
            document.querySelector('input[name="name"]').focus();
        }
        
        // Smooth scrolling for internal links
        document.querySelectorAll('a[href^="#"]').forEach(anchor => {
            anchor.addEventListener('click', function (e) {
                e.preventDefault();
                const target = document.querySelector(this.getAttribute('href'));
                if (target) {
                    target.scrollIntoView({ behavior: 'smooth' });
                }
            });
        });
    </script>
</body>
</html>
