<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/treatment_helpers.php';
require_once '../includes/followup_helpers.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin('doctor');

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

// معالجة الإجراءات
$action = $_GET['action'] ?? '';
$success_message = '';
$error_message = '';
$doctor_id = $_SESSION['user_id'];

// الإضافة والإكمال في صفحة العلاج الجديد (الروابط القديمة تُحوَّل إليها)
if ($action === 'add') {
    $pid = (int)($_GET['patient_id'] ?? 0);
    header('Location: treatment_new.php' . ($pid ? '?patient_id=' . $pid : ''));
    exit;
}
if ($action === 'complete') {
    header('Location: treatment_new.php?complete_id=' . (int)($_GET['id'] ?? 0));
    exit;
}

// رسائل العودة من صفحة العلاج الجديد / تعديل العلاج
if (!$_POST && isset($_GET['new_treatment'])) {
    // عند تسجيل دفعة مع العلاج تحمل الرسالة المبلغ والمتبقي (treatment_new.php)
    $success_message = $_SESSION['new_treatment_message'] ?? 'تم حفظ العلاج بنجاح';
    unset($_SESSION['new_treatment_message']);
} elseif (!$_POST && isset($_GET['updated'])) {
    $success_message = 'تم تحديث العلاج بنجاح';
}

// جلب أنواع العلاجات من قاعدة البيانات
$treatment_types_map = [];
try {
    $stmt = $pdo->prepare("SELECT code, name_ar FROM treatment_types WHERE is_active = 1 ORDER BY display_order, name_ar");
    $stmt->execute();
    $types = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($types as $type) {
        $treatment_types_map[$type['code']] = $type['name_ar'];
    }
} catch (PDOException $e) {
    // إذا لم تكن الجدولة موجودة، استخدم القائمة الافتراضية
    $treatment_types_map = [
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
}

// إيقاف علاج (المريض لم يعد) أو استئنافه
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['stop_treatment', 'resume_treatment'], true)) {
    $treatment_id = (int)($_POST['treatment_id'] ?? 0);
    $stop = $_POST['action'] === 'stop_treatment';
    $patient_id = 0;
    try {
        $patient_id = setTreatmentStopped($treatment_id, $stop, !empty($_POST['write_off']));
        $message = $stop ? 'أُوقف العلاج ولم يعد ضمن العلاجات غير المكتملة' : 'استُؤنف العلاج';
        $_SESSION['patient_profile_success'] = $_SESSION['treatments_success'] = $message;
    } catch (InvalidArgumentException | PDOException $e) {
        $_SESSION['patient_profile_error'] = $_SESSION['treatments_error'] = $e->getMessage();
    }
    $back = $_POST['back'] ?? '';
    if ($back === 'patient' && $patient_id) {
        unset($_SESSION['treatments_success'], $_SESSION['treatments_error']);
        header('Location: patient_profile.php?id=' . $patient_id . '#treatments');
    } else {
        unset($_SESSION['patient_profile_success'], $_SESSION['patient_profile_error']);
        header('Location: ' . ($back === 'details' ? 'treatment_details.php?id=' . $treatment_id : 'treatments.php'));
    }
    exit;
}
if (isset($_SESSION['treatments_success']) || isset($_SESSION['treatments_error'])) {
    $success_message = $_SESSION['treatments_success'] ?? '';
    $error_message = $_SESSION['treatments_error'] ?? '';
    unset($_SESSION['treatments_success'], $_SESSION['treatments_error']);
}

// خانة التكلفة تعرض فواصل الآلاف وترسلها مع القيمة
if (is_string($_POST['cost'] ?? null)) {
    $_POST['cost'] = parseMoney($_POST['cost']);
}

// جلب بيانات العلاج للتعديل
$treatment_to_edit = null;
$edit_back_url = 'treatments.php';
if ($action === 'edit') {
    try {
        $stmt = $pdo->prepare("
            SELECT t.*, p.name as patient_name, p.phone, u.full_name as doctor_name
            FROM treatments t
            JOIN patients p ON t.patient_id = p.id
            LEFT JOIN users u ON t.doctor_id = u.id
            WHERE t.id = ?
        ");
        $stmt->execute([(int)($_GET['id'] ?? 0)]);
        $treatment_to_edit = $stmt->fetch(PDO::FETCH_ASSOC);
        $edit_doctors = $pdo->query("SELECT id, full_name FROM users WHERE role = 'doctor' AND is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException $e) {
        $treatment_to_edit = null;
    }
    if (!$treatment_to_edit) {
        header('Location: treatments.php');
        exit;
    }

    // الطبيب المعالج الحالي يبقى ضمن الخيارات حتى لو عُطّل حسابه
    $edit_doctors += [(int)$treatment_to_edit['doctor_id'] => $treatment_to_edit['doctor_name']];

    $saved_teeth = json_decode((string)$treatment_to_edit['teeth_numbers'], true);
    $saved_teeth = is_array($saved_teeth) ? array_map('strval', array_filter($saved_teeth, 'is_scalar')) : [];
    $treatment_to_edit['teeth'] = implode('، ', $saved_teeth);

    // موعد المتابعة هو موعد المتابعة المعلّقة نفسها (قد تكون أُجّلت من صفحة المتابعات)
    if ($edit_followup = treatmentFollowUp($pdo, $treatment_to_edit['id'])) {
        $treatment_to_edit['next_appointment_date'] = $edit_followup['follow_up_date'];
    }
    $edit_today = $pdo->query("SELECT CURDATE()")->fetchColumn();
    // ملاحظات الإكمال تُعدَّل للعلاج المنتهي فقط
    $edit_completed = $treatment_to_edit['status'] === 'completed' || $treatment_to_edit['completed_at'] !== null;

    // الصفحة التي جاء منها الطبيب (back) يعود إليها بعد الحفظ أو الإلغاء
    $edit_patient_id = (int)$treatment_to_edit['patient_id'];
    $edit_back_url = [
        'patient'  => 'patient_profile.php?id=' . $edit_patient_id . '#treatments',
        'accounts' => 'patient_profile.php?id=' . $edit_patient_id . '#accounts',
        'details'  => 'treatment_details.php?id=' . (int)$treatment_to_edit['id'],
        'balance'  => '../nurse/patient_balance_details.php?id=' . $edit_patient_id,
        'complete' => 'treatment_new.php?complete_id=' . (int)$treatment_to_edit['id'],
    ][$_GET['back'] ?? ''] ?? 'treatments.php';
}

// تحديث علاج
if ($_POST && $action === 'edit') {
    $edit = [];
    foreach (['treatment_date', 'treatment_type', 'doctor_id', 'teeth', 'symptoms', 'diagnosis', 'treatment_details', 'medications', 'cost', 'agreed_cost_note', 'next_appointment_date', 'notes'] as $field) {
        $edit[$field] = trim((string)($_POST[$field] ?? ''));
    }
    // مخطط الأسنان يرسل selected_teeth؛ إن لم يتغير التحديد تبقى الأرقام المحفوظة كلها (ومنها القديمة التي لا يعرضها)
    if (is_string($_POST['selected_teeth'] ?? null)) {
        $chosen = json_decode($_POST['selected_teeth'], true);
        $chosen = is_array($chosen) ? array_map('strval', array_filter($chosen, 'is_scalar')) : [];
        $on_chart = array_filter($saved_teeth, fn($n) => ctype_digit($n) && toothInfo($n)['valid']);
        $unchanged = !array_diff($chosen, $on_chart) && !array_diff($on_chart, $chosen);
        $edit['teeth'] = implode('، ', $unchanged ? $saved_teeth : $chosen);
    }
    // المراحل تُكتب فقط إذا غيّرها الطبيب
    $stages_json = $treatment_to_edit['treatment_stages'];
    if (is_string($_POST['treatment_stages'] ?? null)) {
        $posted_stages = cleanStages($_POST['treatment_stages']);
        if ($posted_stages !== cleanStages($stages_json ?? '[]')) {
            $stages_json = json_encode($posted_stages, JSON_UNESCAPED_UNICODE);
        }
    }
    $edit['completion_notes'] = $edit_completed ? trim((string)($_POST['completion_notes'] ?? $treatment_to_edit['completion_notes'])) : $treatment_to_edit['completion_notes'];
    $followup_changed = $edit['next_appointment_date'] !== (string)$treatment_to_edit['next_appointment_date'];

    // أرقام FDI صحيحة؛ وتُقبل الأرقام المحفوظة سابقاً مع العلاج كما هي
    $teeth = array_values(array_unique(preg_split('/[\s,،]+/u', latinDigits($edit['teeth']), -1, PREG_SPLIT_NO_EMPTY)));
    $wrong_teeth = array_filter($teeth, fn($n) => !in_array($n, $saved_teeth, true) && !(ctype_digit($n) && toothInfo($n)['valid']));
    sort($teeth, SORT_NUMERIC);

    $is_date = fn($value) => ($d = DateTime::createFromFormat('!Y-m-d', $value)) && $d->format('Y-m-d') === $value;

    if (!$is_date($edit['treatment_date']) || $edit['treatment_date'] > $edit_today) {
        $error_message = 'تاريخ العلاج غير صحيح (لا يكون في المستقبل)';
    } elseif ($edit['treatment_type'] === '') {
        $error_message = 'يرجى اختيار نوع العلاج';
    } elseif (!isset($edit_doctors[(int)$edit['doctor_id']])) {
        $error_message = 'يرجى اختيار الطبيب المعالج';
    } elseif ($wrong_teeth) {
        $error_message = 'أرقام أسنان غير صحيحة: ' . htmlspecialchars(implode('، ', $wrong_teeth));
    } elseif (!$teeth && $saved_teeth) {
        $error_message = 'يرجى إدخال رقم سن واحد على الأقل';
    } elseif ($edit['cost'] !== '' && (!is_numeric($edit['cost']) || (float)$edit['cost'] < 0)) {
        $error_message = 'تكلفة العلاج غير صحيحة';
    } elseif ((float)$edit['cost'] >= 100000000) { // treatments.cost = DECIMAL(10,2)
        $error_message = 'تكلفة العلاج أكبر من الحد المسموح (99,999,999)';
    } elseif ($edit['next_appointment_date'] !== '' && !$is_date($edit['next_appointment_date'])) {
        $error_message = 'موعد المتابعة غير صحيح';
    } elseif ($followup_changed && $edit['next_appointment_date'] !== '' && $edit['next_appointment_date'] < $edit_today) {
        $error_message = 'موعد المتابعة الجديد لا يكون قبل اليوم';
    } else {
        try {
            // الحقول الاختيارية الفارغة تُحفظ NULL (قاعدة البيانات ترفض النص الفارغ في التاريخ والتكلفة)
            $new_cost = $edit['cost'] !== '' ? round((float)$edit['cost'], 2) : null;
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("
                UPDATE treatments SET
                    treatment_date = ?, treatment_type = ?, doctor_id = ?, teeth_numbers = ?, symptoms = ?, diagnosis = ?, treatment_details = ?,
                    medications = ?, cost = ?, agreed_cost_note = ?, next_appointment_date = ?, notes = ?, completion_notes = ?, treatment_stages = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([
                $edit['treatment_date'],
                $edit['treatment_type'],
                (int)$edit['doctor_id'],
                $teeth ? json_encode($teeth) : $treatment_to_edit['teeth_numbers'],
                $edit['symptoms'],
                $edit['diagnosis'],
                $edit['treatment_details'],
                $edit['medications'],
                $new_cost,
                mb_substr($edit['agreed_cost_note'], 0, 500) ?: null,
                $edit['next_appointment_date'] ?: null,
                $edit['notes'],
                $edit['completion_notes'],
                $stages_json,
                $treatment_to_edit['id']
            ]);

            if ($followup_changed) {
                moveTreatmentFollowUp($pdo, $treatment_to_edit, $edit['next_appointment_date'] ?: null, (int)$edit['doctor_id']);
            }

            // حالة الدفع تتبع التكلفة الجديدة
            updatePatientPaymentStatuses($edit_patient_id);
            $pdo->commit();

            $log = 'تم تعديل علاج المريض ' . $treatment_to_edit['patient_name'];
            if ((float)$treatment_to_edit['cost'] !== (float)$new_cost) {
                $log .= ' - التكلفة من ' . number_format((float)$treatment_to_edit['cost'], 2) . ' إلى ' . number_format((float)$new_cost, 2) . ' ليرة سورية';
            }
            if ((int)$treatment_to_edit['doctor_id'] !== (int)$edit['doctor_id']) {
                $log .= ' - الطبيب المعالج من ' . doctorLabel($treatment_to_edit['doctor_name']) . ' إلى ' . doctorLabel($edit_doctors[(int)$edit['doctor_id']]);
            }
            logActivity($doctor_id, 'update', 'treatments', $treatment_to_edit['id'], $log);

            if (str_starts_with($edit_back_url, 'patient_profile.php')) {
                $_SESSION['patient_profile_success'] = 'تم تحديث العلاج بنجاح';
                header('Location: ' . $edit_back_url);
            } else {
                header('Location: ' . $edit_back_url . (str_contains($edit_back_url, '?') ? '&' : '?') . 'updated=1');
            }
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error_message = "خطأ في تحديث العلاج: " . htmlspecialchars($e->getMessage());
        }
    }

    // عند الخطأ يبقى النموذج بالقيم التي أدخلها الطبيب
    $treatment_to_edit = array_merge($treatment_to_edit, $edit, ['treatment_stages' => $stages_json]);
}

// التعديل يظهر بصفحة العلاج نفسها المستخدمة للإنشاء
if ($action === 'edit') {
    require __DIR__ . '/treatment_new.php';
    exit;
}


// البحث والفلترة
$search = trim($_GET['search'] ?? '');
$filter = $_GET['filter'] ?? '';
$page = max(1, intval($_GET['page'] ?? 1));
$per_page = 15;
$offset = ($page - 1) * $per_page;

// بناء الاستعلام
// العلاجات مشتركة بين الأطباء: تُعرض علاجات الجميع، مع خيار "علاجاتي فقط" (يُحفظ في الجلسة)
if (isset($_GET['mine'])) {
    $_SESSION['treatments_mine_only'] = $_GET['mine'] === '1';
}
$mine_only = $_SESSION['treatments_mine_only'] ?? false;

$where_conditions = ["1 = 1"];
$params = [];
if ($mine_only) {
    $where_conditions[] = "t.doctor_id = ?";
    $params[] = $doctor_id;
}

if ($search) {
    $where_conditions[] = searchCondition($search, [
        'p.name', 'p.phone', 't.diagnosis', 't.treatment_type',
        '(SELECT tt.name_ar FROM treatment_types tt WHERE tt.code = t.treatment_type LIMIT 1)', // الاسم العربي للنوع
    ], $params);
}

if ($filter === 'recent') {
    $where_conditions[] = "DATE(t.treatment_date) >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)";
} elseif ($filter === 'unpaid') {
    $where_conditions[] = "t.payment_status = 'unpaid' AND t.cost > 0";
} elseif ($filter === 'followup') {
    $where_conditions[] = "t.next_appointment_date IS NOT NULL AND t.next_appointment_date >= CURDATE()";
} elseif ($filter === 'today') {
    $where_conditions[] = "DATE(t.treatment_date) = CURDATE()";
} elseif ($filter === 'completed') {
    $where_conditions[] = "(t.status = 'completed' OR t.completed_at IS NOT NULL)
                          AND (t.treatment_stages IS NULL OR t.treatment_stages = '' OR t.treatment_stages = '[]' OR
                               JSON_EXTRACT(t.treatment_stages, '$[*].completed') IS NULL OR
                               JSON_CONTAINS(JSON_EXTRACT(t.treatment_stages, '$[*].completed'), 'false') = 0)";
} elseif ($filter === 'cancelled') {
    $where_conditions[] = "t.status = 'cancelled'";
} elseif ($filter === 'in_progress') {
    $where_conditions[] = "COALESCE(t.status, '') != 'cancelled' AND NOT ((t.status = 'completed' OR t.completed_at IS NOT NULL)
                              AND (t.treatment_stages IS NULL OR t.treatment_stages = '' OR t.treatment_stages = '[]' OR
                                   JSON_EXTRACT(t.treatment_stages, '$[*].completed') IS NULL OR
                                   JSON_CONTAINS(JSON_EXTRACT(t.treatment_stages, '$[*].completed'), 'false') = 0))";
}

$where_clause = implode(' AND ', $where_conditions);

// جلب العلاجات
try {
    $count_stmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM treatments t 
        JOIN patients p ON t.patient_id = p.id 
        WHERE $where_clause
    ");
    $count_stmt->execute($params);
    $total_treatments = $count_stmt->fetchColumn();
    
    $stmt = $pdo->prepare("
        SELECT t.*, p.name as patient_name, p.phone, p.age, p.gender,
               p.medical_history, p.allergies,
               a.appointment_time,
               u.full_name as doctor_name,
               CASE
                   WHEN t.status = 'cancelled' THEN 'cancelled'
                   WHEN (t.status = 'completed' OR t.completed_at IS NOT NULL)
                        AND (t.treatment_stages IS NULL OR t.treatment_stages = '' OR t.treatment_stages = '[]' OR
                             JSON_EXTRACT(t.treatment_stages, '$[*].completed') IS NULL OR
                             JSON_CONTAINS(JSON_EXTRACT(t.treatment_stages, '$[*].completed'), 'false') = 0)
                   THEN 'completed'
                   ELSE 'in_progress'
               END as treatment_status
        FROM treatments t
        JOIN patients p ON t.patient_id = p.id
        LEFT JOIN appointments a ON t.appointment_id = a.id
        LEFT JOIN users u ON t.doctor_id = u.id
        WHERE $where_clause
        ORDER BY t.treatment_date DESC, t.created_at DESC
        LIMIT $per_page OFFSET $offset
    ");
    $stmt->execute($params);
    $treatments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $paid_amounts = treatmentPaidAmounts(array_column($treatments, 'patient_id'));
    foreach ($treatments as &$t) {
        $t['total_paid'] = $paid_amounts[$t['id']];
    }
    unset($t);
    
    $total_pages = ceil($total_treatments / $per_page);
    
} catch (PDOException $e) {
    $error_message = "خطأ في قاعدة البيانات: " . $e->getMessage();
    $treatments = [];
    $total_treatments = 0;
    $total_pages = 0;
}

// إحصائيات العلاجات (بنفس نطاق القائمة: الكل أو علاجاتي فقط)
$scope_sql = $mine_only ? 'doctor_id = ? AND ' : '';
$scope_params = $mine_only ? [$doctor_id] : [];
try {
    // العلاجات هذا الأسبوع
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM treatments 
        WHERE {$scope_sql}treatment_date >= DATE_SUB(CURDATE(), INTERVAL 7 DAY)
    ");
    $stmt->execute($scope_params);
    $this_week_count = $stmt->fetchColumn();
    
    // العلاجات غير المدفوعة
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM treatments 
        WHERE {$scope_sql}payment_status = 'unpaid' AND cost > 0
    ");
    $stmt->execute($scope_params);
    $unpaid_count = $stmt->fetchColumn();
    
    // المواعيد المجدولة للمتابعة
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM treatments
        WHERE {$scope_sql}next_appointment_date IS NOT NULL
        AND next_appointment_date >= CURDATE()
    ");
    $stmt->execute($scope_params);
    $followup_count = $stmt->fetchColumn();

    // العلاجات المكتملة (متوافق مع الجداول القديمة)
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM treatments
            WHERE {$scope_sql}status = 'completed'
        ");
        $stmt->execute($scope_params);
        $completed_count = $stmt->fetchColumn();
    } catch (PDOException $e) {
        // إذا لم يتم إضافة عمود الحالة بعد
        $completed_count = 0;
    }
    
} catch (PDOException $e) {
    $this_week_count = $unpaid_count = $followup_count = $completed_count = 0;
}

// قيم تُمرَّر إلى رابط العلاج الجديد
$preselected_appointment = (int)($_GET['appointment_id'] ?? 0) ?: null;
$preselected_patient = (int)($_GET['patient_id'] ?? 0) ?: null;

// Header configuration
$pageTitle = 'إدارة العلاجات';
$pageIcon = 'fas fa-file-medical';
$pageSubtitle = 'إجمالي العلاجات: ' . number_format($total_treatments);
$currentPage = 'treatments';
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $pageTitle ?> - عيادة الأسنان</title>
    <link href="../assets/vendor/tailwind-2.2.19.min.css" rel="stylesheet">
    <link href="../assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
    <style>
        body { font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
        .fade-in { animation: fadeIn 0.5s ease-in; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
        /* ---------- الموبايل ---------- */
        @media screen and (max-width: 767px) {
            body .tl-wrap { padding: 14px 12px 20px; }

            /* الإحصاءات: اثنتان في السطر */
            body .tl-wrap .tl-stats.tl-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 14px; }
            body .tl-wrap .tl-stats > div { padding: 12px; min-width: 0; display: flex; flex-direction: column; justify-content: space-between; }
            body .tl-stats p.text-3xl { font-size: 1.5rem; line-height: 1.35; }
            body .tl-stats .rounded-full { display: none; }
            body .tl-stats .mt-4 { margin-top: 6px; }
            body .tl-stats a { display: inline-block; padding: 4px 0; font-size: 12.5px; }

            /* البحث والتصفية */
            body .tl-wrap .tl-toolbar { padding: 12px; margin-bottom: 14px; }
            body .tl-toolbar form { min-width: 0 !important; }
            body .tl-toolbar input[name="search"] { height: 46px; font-size: 16px; }
            body .tl-wrap .tl-filters.tl-filters { flex-wrap: nowrap; overflow-x: auto; gap: 8px; scrollbar-width: none; margin-inline: -12px; padding-inline: 12px; }
            .tl-filters::-webkit-scrollbar { display: none; }
            body .tl-filters a { flex: 0 0 auto; padding: 9px 16px; white-space: nowrap; }
            body .tl-wrap .tl-buttons.tl-buttons { flex-wrap: wrap; gap: 8px; }
            body .tl-buttons > [data-live-region="scope"] { flex: 1 0 100%; }
            body .tl-buttons > [data-live-region="scope"] a { flex: 1; justify-content: center; min-height: 44px; }
            body .tl-buttons > a { flex: 1; justify-content: center; min-height: 46px; font-weight: 700; }
            body .tl-buttons > button { width: 52px; min-height: 46px; }

            /* رأس القائمة */
            body .tl-listhead { padding: 12px 14px; }
            body .tl-listhead > div { flex-wrap: wrap; gap: 4px; }
            body .tl-listhead h3 { font-size: 1.05rem; }

            /* الترقيم */
            body .tl-pages nav { flex-wrap: wrap; justify-content: center; row-gap: 8px; }
        }
    </style>
    <link href="../assets/css/treatments-list.css?v=<?= filemtime(__DIR__ . '/../assets/css/treatments-list.css') ?>" rel="stylesheet">
</head>
<body class="bg-gray-50">
    <?php include 'includes/doctor_header.php'; ?>

    <div class="tl-wrap max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
        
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

        <!-- Statistics Cards -->
        <div class="tl-stats grid grid-cols-1 md:grid-cols-4 gap-6 mb-8 fade-in">
            <div class="bg-white rounded-lg shadow-lg p-6 border-r-4 border-green-500">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-600">علاجات هذا الأسبوع</p>
                        <p class="text-3xl font-bold text-green-600"><?= $this_week_count ?></p>
                        <p class="text-xs text-gray-500 mt-1">مكتملة</p>
                    </div>
                    <div class="bg-green-100 p-3 rounded-full">
                        <i class="fas fa-tooth text-green-600 text-xl"></i>
                    </div>
                </div>
                <div class="mt-4">
                    <a href="?filter=recent" class="text-green-600 hover:text-green-800 text-sm font-medium">
                        عرض العلاجات الحديثة <i class="fas fa-arrow-left mr-1"></i>
                    </a>
                </div>
            </div>

            <div class="bg-white rounded-lg shadow-lg p-6 border-r-4 border-red-500">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-600">علاجات غير مدفوعة</p>
                        <p class="text-3xl font-bold text-red-600"><?= $unpaid_count ?></p>
                        <p class="text-xs text-gray-500 mt-1">تحتاج متابعة</p>
                    </div>
                    <div class="bg-red-100 p-3 rounded-full">
                        <i class="fas fa-exclamation-triangle text-red-600 text-xl"></i>
                    </div>
                </div>
                <div class="mt-4">
                    <a href="?filter=unpaid" class="text-red-600 hover:text-red-800 text-sm font-medium">
                        عرض المستحقات <i class="fas fa-arrow-left mr-1"></i>
                    </a>
                </div>
            </div>

            <div class="bg-white rounded-lg shadow-lg p-6 border-r-4 border-yellow-500">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-600">مواعيد متابعة</p>
                        <p class="text-3xl font-bold text-yellow-600"><?= $followup_count ?></p>
                        <p class="text-xs text-gray-500 mt-1">مجدولة</p>
                    </div>
                    <div class="bg-yellow-100 p-3 rounded-full">
                        <i class="fas fa-calendar-check text-yellow-600 text-xl"></i>
                    </div>
                </div>
                <div class="mt-4">
                    <a href="?filter=followup" class="text-yellow-600 hover:text-yellow-800 text-sm font-medium">
                        عرض المتابعات <i class="fas fa-arrow-left mr-1"></i>
                    </a>
                </div>
            </div>

            <div class="bg-white rounded-lg shadow-lg p-6 border-r-4 border-green-500">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-600">علاجات مكتملة</p>
                        <p class="text-3xl font-bold text-green-600"><?= $completed_count ?></p>
                        <p class="text-xs text-gray-500 mt-1">إجمالي</p>
                    </div>
                    <div class="bg-green-100 p-3 rounded-full">
                        <i class="fas fa-check-circle text-green-600 text-xl"></i>
                    </div>
                </div>
                <div class="mt-4">
                    <a href="?filter=completed" class="text-green-600 hover:text-green-800 text-sm font-medium">
                        عرض المكتملة <i class="fas fa-arrow-left mr-1"></i>
                    </a>
                </div>
            </div>
        </div>

        <!-- Search and Controls -->
        <div class="tl-toolbar bg-white rounded-lg shadow-lg p-6 mb-8 fade-in">
            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                <div class="flex-1 flex flex-col sm:flex-row gap-4">
                    <!-- Search Form -->
                    <form method="GET" class="flex-1" style="min-width: 260px;">
                        <div class="relative">
                            <input type="text" 
                                   name="search" data-live-search
                                   value="<?= htmlspecialchars($search) ?>"
                                   placeholder="البحث بالمريض أو التشخيص أو نوع العلاج..." 
                                   class="w-full pr-10 pl-4 py-2 border rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-transparent">
                            <button type="submit" title="بحث" aria-label="بحث" class="absolute inset-y-0 right-0 px-3 flex items-center text-gray-400 hover:text-blue-600 transition">
                                <i class="fas fa-search"></i>
                            </button>
                            <?php if ($filter): ?>
                                <input type="hidden" name="filter" value="<?= htmlspecialchars($filter) ?>">
                            <?php endif; ?>
                        </div>
                    </form>
                    
                    <!-- Filter Buttons -->
                    <div class="tl-filters flex flex-wrap gap-2" data-live-region="filters">
                        <a href="?" class="<?= !$filter ? 'bg-blue-500 text-white' : 'bg-gray-200 text-gray-700' ?> px-4 py-2 rounded-lg text-sm transition">
                            الكل
                        </a>
                        <a href="?filter=today<?= $search ? '&search=' . urlencode($search) : '' ?>" 
                           class="<?= $filter === 'today' ? 'bg-green-500 text-white' : 'bg-gray-200 text-gray-700' ?> px-4 py-2 rounded-lg text-sm transition">
                            اليوم
                        </a>
                        <a href="?filter=recent<?= $search ? '&search=' . urlencode($search) : '' ?>" 
                           class="<?= $filter === 'recent' ? 'bg-purple-500 text-white' : 'bg-gray-200 text-gray-700' ?> px-4 py-2 rounded-lg text-sm transition">
                            حديثة
                        </a>
                        <a href="?filter=unpaid<?= $search ? '&search=' . urlencode($search) : '' ?>" 
                           class="<?= $filter === 'unpaid' ? 'bg-red-500 text-white' : 'bg-gray-200 text-gray-700' ?> px-4 py-2 rounded-lg text-sm transition">
                            غير مدفوعة
                        </a>
                        <a href="?filter=followup<?= $search ? '&search=' . urlencode($search) : '' ?>"
                           class="<?= $filter === 'followup' ? 'bg-yellow-500 text-white' : 'bg-gray-200 text-gray-700' ?> px-4 py-2 rounded-lg text-sm transition">
                            متابعة
                        </a>
                        <a href="?filter=completed<?= $search ? '&search=' . urlencode($search) : '' ?>"
                           class="<?= $filter === 'completed' ? 'bg-green-500 text-white' : 'bg-gray-200 text-gray-700' ?> px-4 py-2 rounded-lg text-sm transition">
                            مكتملة
                        </a>
                        <a href="?filter=in_progress<?= $search ? '&search=' . urlencode($search) : '' ?>"
                           class="<?= $filter === 'in_progress' ? 'bg-yellow-500 text-white' : 'bg-gray-200 text-gray-700' ?> px-4 py-2 rounded-lg text-sm transition">
                            جارية
                        </a>
                        <a href="?filter=cancelled<?= $search ? '&search=' . urlencode($search) : '' ?>"
                           class="<?= $filter === 'cancelled' ? 'bg-gray-600 text-white' : 'bg-gray-200 text-gray-700' ?> px-4 py-2 rounded-lg text-sm transition">
                            موقوفة
                        </a>
                    </div>
                </div>
                
<!-- Action Buttons - محدث -->
<div class="tl-buttons flex gap-4">
    <?php $scope_query = ($filter ? '&filter=' . urlencode($filter) : '') . ($search ? '&search=' . urlencode($search) : ''); ?>
    <div class="flex rounded-lg border border-gray-300 overflow-hidden text-sm" title="العلاجات مشتركة بين الأطباء" data-live-region="scope">
        <a href="?mine=0<?= $scope_query ?>"
           class="<?= !$mine_only ? 'bg-blue-500 text-white' : 'bg-white text-gray-700 hover:bg-gray-50' ?> px-4 py-2 flex items-center transition">
            <i class="fas fa-users ml-1"></i>
            كل الأطباء
        </a>
        <a href="?mine=1<?= $scope_query ?>"
           class="<?= $mine_only ? 'bg-blue-500 text-white' : 'bg-white text-gray-700 hover:bg-gray-50' ?> px-4 py-2 flex items-center transition border-r border-gray-300">
            <i class="fas fa-user-md ml-1"></i>
            علاجاتي فقط
        </a>
    </div>
    <a href="treatment_new.php<?= $preselected_appointment ? '?appointment_id=' . $preselected_appointment : '' ?><?= $preselected_patient ? ($preselected_appointment ? '&' : '?') . 'patient_id=' . $preselected_patient : '' ?>" 
       class="bg-blue-500 hover:bg-blue-600 text-white px-6 py-2 rounded-lg transition flex items-center">
        <i class="fas fa-plus ml-2"></i>
        إضافة علاج جديد
    </a>
    <button onclick="window.print()" class="bg-gray-500 hover:bg-gray-600 text-white px-4 py-2 rounded-lg transition">
        <i class="fas fa-print"></i>
    </button>
</div>
            </div>
        </div>


        <!-- Treatments List -->
        <div class="bg-white rounded-lg shadow-lg overflow-hidden fade-in" data-live-region="list">
            <div class="tl-listhead px-6 py-4 border-b border-gray-200">
                <div class="flex justify-between items-center">
                    <h3 class="text-xl font-bold text-gray-800">
                        <i class="fas fa-list ml-2"></i>
                        قائمة العلاجات
                    </h3>
                    <span class="text-sm text-gray-600">
                        عرض <?= count($treatments) ?> من أصل <?= number_format($total_treatments) ?> علاج
                    </span>
                </div>
            </div>
            
            <div class="divide-y divide-gray-200">
                <?php if (empty($treatments)): ?>
                    <div class="text-center py-16">
    <i class="fas fa-file-medical text-6xl text-gray-300 mb-4"></i>
    <h3 class="text-lg font-medium text-gray-900 mb-2">لا توجد علاجات</h3>
    <p class="text-gray-600 mb-6">
        <?php if ($search || $filter): ?>
            لم يتم العثور على علاجات تطابق معايير البحث.
        <?php else: ?>
            لم يتم تسجيل أي علاجات بعد.
        <?php endif; ?>
    </p>
    <a href="treatment_new.php" class="bg-blue-500 hover:bg-blue-600 text-white px-6 py-2 rounded-lg transition">
        <i class="fas fa-plus ml-1"></i>
        إضافة أول علاج
    </a>
</div>
                <?php else: ?>
                    <?php foreach ($treatments as $treatment): ?>
                        <?php
                        $remaining_balance = $treatment['cost'] - $treatment['total_paid'];
                        $payment_status_class = '';
                        if ($treatment['cost'] > 0) {
                            if ($treatment['total_paid'] >= $treatment['cost']) {
                                $payment_status_class = 'status-paid';
                            } elseif ($treatment['total_paid'] > 0) {
                                $payment_status_class = 'status-partial';
                            } else {
                                $payment_status_class = 'status-unpaid';
                            }
                        }
                        ?>
                        <?php
                        $is_completed = ($treatment['treatment_status'] === 'completed');
                        $type_name = $treatment_types_map[$treatment['treatment_type']] ?? $treatment['treatment_type'];
                        $money = fn($v) => number_format((float)$v, fmod((float)$v, 1) ? 2 : 0);
                        $paid_percent = $treatment['cost'] > 0 ? max(0, min(100, $treatment['total_paid'] / $treatment['cost'] * 100)) : 0;
                        $stages = json_decode((string)$treatment['treatment_stages'], true);
                        $stages = is_array($stages) ? $stages : [];
                        $stages_done = count(array_filter($stages, fn($stage) => !empty($stage['completed'])));
                        $stages_percent = $stages ? round($stages_done / count($stages) * 100) : 0;
                        $follow_up = $treatment['next_appointment_date'] && strtotime($treatment['next_appointment_date']) <= strtotime('+7 days')
                            ? strtotime($treatment['next_appointment_date']) : null;
                        ?>
                        <article class="treatment-card <?= $payment_status_class ?>">
                            <header class="tc-head">
                                <span class="tc-avatar"><i class="fas fa-tooth"></i></span>
                                <div class="tc-who">
                                    <h4 data-hl><?= htmlspecialchars($treatment['patient_name']) ?></h4>
                                    <ul class="tc-meta">
                                        <li><i class="far fa-calendar-alt"></i> <span class="edsm-num"><?= date('d/m/Y', strtotime($treatment['treatment_date'])) ?></span></li>
                                        <?php if ($treatment['appointment_time']): ?>
                                            <li><i class="far fa-clock"></i> <span class="edsm-num"><?= date('H:i', strtotime($treatment['appointment_time'])) ?></span></li>
                                        <?php endif; ?>
                                        <?php if ($treatment['patient_name'] !== WALKIN_NAME): ?>
                                            <li><i class="far fa-user"></i> <?= $treatment['age'] ?> سنة - <?= $treatment['gender'] === 'male' ? 'ذكر' : 'أنثى' ?></li>
                                        <?php endif; ?>
                                        <?php if (!empty($treatment['doctor_name'])): ?>
                                            <li class="<?= $treatment['doctor_id'] == $doctor_id ? 'is-mine' : '' ?>"><i class="fas fa-user-md"></i> <?= htmlspecialchars($treatment['doctor_name']) ?></li>
                                        <?php endif; ?>
                                    </ul>
                                </div>
                                <div class="tc-badges">
                                    <?php if ($is_completed): ?>
                                        <span class="tc-badge is-green"><i class="fas fa-check-circle"></i> مكتمل</span>
                                    <?php elseif ($treatment['treatment_status'] === 'cancelled'): ?>
                                        <span class="tc-badge is-red"><i class="fas fa-ban"></i> موقوف</span>
                                    <?php else: ?>
                                        <span class="tc-badge is-amber"><i class="fas fa-clock"></i> جاري</span>
                                    <?php endif; ?>
                                    <?php if ($payment_status_class === 'status-paid'): ?>
                                        <span class="tc-badge is-green"><i class="fas fa-wallet"></i> مدفوع</span>
                                    <?php elseif ($payment_status_class === 'status-partial'): ?>
                                        <span class="tc-badge is-amber"><i class="fas fa-wallet"></i> مدفوع جزئياً</span>
                                    <?php elseif ($payment_status_class === 'status-unpaid'): ?>
                                        <span class="tc-badge is-red"><i class="fas fa-wallet"></i> غير مدفوع</span>
                                    <?php endif; ?>
                                </div>
                            </header>

                            <div class="tc-body">
                            <dl class="tc-info">
                                <div>
                                    <dt><i class="fas fa-stethoscope"></i> نوع العلاج</dt>
                                    <dd data-hl><?= htmlspecialchars($type_name) ?></dd>
                                </div>
                                <div>
                                    <dt><i class="fas fa-search"></i> التشخيص</dt>
                                    <?php if (trim((string)$treatment['diagnosis']) !== ''): ?>
                                        <dd data-hl><?= htmlspecialchars(mb_strimwidth((string)$treatment['diagnosis'], 0, 80, '...', 'UTF-8')) ?></dd>
                                    <?php else: ?>
                                        <dd class="is-empty">لم يُسجَّل</dd>
                                    <?php endif; ?>
                                </div>
                            </dl>

                            <?php if ($treatment['cost'] > 0 || $stages): ?>
                                <div class="tc-summary">
                                    <?php if ($treatment['cost'] > 0): ?>
                                        <div class="tc-money">
                                            <div><span>التكلفة</span><strong><b class="edsm-num"><?= $money($treatment['cost']) ?></b> ل.س</strong></div>
                                            <div class="is-paid"><span>المدفوع</span><strong><b class="edsm-num"><?= $money($treatment['total_paid']) ?></b> ل.س</strong></div>
                                            <div class="<?= $remaining_balance > 0 ? 'is-due' : 'is-paid' ?>"><span>المتبقي</span><strong><b class="edsm-num"><?= $money($remaining_balance) ?></b> ل.س</strong></div>
                                        </div>
                                        <div class="tc-bar is-money">
                                            <span>السداد</span>
                                            <div role="progressbar" aria-valuenow="<?= round($paid_percent) ?>" aria-valuemin="0" aria-valuemax="100"><i style="width: <?= $paid_percent ?>%"></i></div>
                                            <b class="edsm-num"><?= floor($paid_percent) ?>%</b>
                                        </div>
                                    <?php endif; ?>
                                    <?php if ($stages): ?>
                                        <div class="tc-bar">
                                            <span>المراحل <small class="edsm-num"><?= $stages_done ?>/<?= count($stages) ?></small></span>
                                            <div role="progressbar" aria-valuenow="<?= $stages_percent ?>" aria-valuemin="0" aria-valuemax="100"><i style="width: <?= $stages_percent ?>%"></i></div>
                                            <b class="edsm-num"><?= $stages_percent ?>%</b>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            </div>

                            <?php if ((string)($treatment['agreed_cost_note'] ?? '') !== ''): ?>
                                <div class="tc-note">
                                    <i class="fas fa-handshake"></i>
                                    <div><strong>الكلفة المتفق عليها (إعادة التأهيل):</strong> <?= nl2br(htmlspecialchars($treatment['agreed_cost_note'])) ?></div>
                                </div>
                            <?php endif; ?>

                            <?php if ($treatment['medical_history'] || $treatment['allergies']): ?>
                                <div class="tc-note is-red">
                                    <i class="fas fa-exclamation-triangle"></i>
                                    <div>
                                        <?php if ($treatment['medical_history']): ?>
                                            <div><strong>التاريخ المرضي:</strong> <?= htmlspecialchars(mb_strimwidth((string)$treatment['medical_history'], 0, 100, '...', 'UTF-8')) ?></div>
                                        <?php endif; ?>
                                        <?php if ($treatment['allergies']): ?>
                                            <div><strong>الحساسية:</strong> <?= htmlspecialchars($treatment['allergies']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <?php if ($follow_up): ?>
                                <div class="tc-note is-amber">
                                    <i class="fas fa-calendar-check"></i>
                                    <div>
                                        <strong>موعد المتابعة:</strong> <span class="edsm-num"><?= date('d/m/Y', $follow_up) ?></span>
                                        <?php if ($follow_up < strtotime('today')): ?>
                                            <strong class="tc-late">(متأخر)</strong>
                                        <?php elseif ($follow_up <= strtotime('+3 days')): ?>
                                            <strong>(قريب)</strong>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endif; ?>

                            <?php if ($is_completed && !empty($treatment['completion_notes'])): ?>
                                <div class="tc-note is-green">
                                    <i class="fas fa-clipboard-check"></i>
                                    <div><strong>ملاحظات الإكمال:</strong> <?= htmlspecialchars($treatment['completion_notes']) ?></div>
                                </div>
                            <?php endif; ?>

                            <footer class="tc-foot">
                                <?php if ($is_completed): ?>
                                    <p class="tc-done"><i class="fas fa-check"></i> اكتمل في <span class="edsm-num"><?= !empty($treatment['completed_at']) ? date('d/m/Y H:i', strtotime($treatment['completed_at'])) : 'تاريخ غير محدد' ?></span></p>
                                <?php endif; ?>
                                <div class="tl-actions">
                                    <a href="treatment_details.php?id=<?= $treatment['id'] ?>" class="tc-btn is-primary"><i class="fas fa-eye"></i> عرض التفاصيل</a>
                                    <?php if (!$is_completed && $treatment['treatment_status'] !== 'cancelled'): ?>
                                        <a href="treatment_new.php?complete_id=<?= $treatment['id'] ?>" class="tc-btn is-green"><i class="fas fa-check-circle"></i> إكمال العلاج</a>
                                    <?php endif; ?>
                                    <?php if ($treatment['cost'] > 0 && $remaining_balance > 0): ?>
                                        <a href="../nurse/patient_balance.php?action=add_payment&amp;patient_id=<?= $treatment['patient_id'] ?>&amp;treatment_id=<?= $treatment['id'] ?>" class="tc-btn is-amber"><i class="fas fa-money-bill-wave"></i> دفعة</a>
                                    <?php endif; ?>
                                    <a href="treatments.php?action=edit&amp;id=<?= $treatment['id'] ?>" class="tc-btn"><i class="fas fa-pen"></i> تعديل</a>
                                    <a href="patient_profile.php?id=<?= $treatment['patient_id'] ?>" class="tc-btn"><i class="fas fa-user"></i> الملف الشخصي</a>
                                    <a href="treatment_new.php?patient_id=<?= $treatment['patient_id'] ?>" class="tc-btn"><i class="fas fa-plus"></i> علاج جديد</a>
                                    <?= stopTreatmentButton($treatment, 'tc-btn', '<i class="fas fa-ban"></i> إيقاف', 'list') ?>
                                    <?= deleteTreatmentButton($treatment, $type_name, 'tc-btn is-red', '<i class="fas fa-trash-alt"></i> حذف') ?>
                                </div>
                            </footer>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Pagination -->
        <div class="tl-pages" data-live-region="pages">
        <?php if ($total_pages > 1): ?>
            <div class="mt-8 flex justify-center fade-in">
                <nav class="flex items-center space-x-2 space-x-reverse">
                    <?php if ($page > 1): ?>
                        <a href="?page=<?= $page - 1 ?><?= $search ? '&search=' . urlencode($search) : '' ?><?= $filter ? '&filter=' . $filter : '' ?>" 
                           class="bg-white border border-gray-300 text-gray-500 hover:bg-gray-50 px-3 py-2 rounded-lg transition">
                            <i class="fas fa-chevron-right"></i>
                        </a>
                    <?php endif; ?>
                    
                    <?php for ($i = max(1, $page - 2); $i <= min($total_pages, $page + 2); $i++): ?>
                        <?php if ($i == $page): ?>
                            <span class="bg-blue-500 text-white px-4 py-2 rounded-lg font-medium">
                                <?= $i ?>
                            </span>
                        <?php else: ?>
                            <a href="?page=<?= $i ?><?= $search ? '&search=' . urlencode($search) : '' ?><?= $filter ? '&filter=' . $filter : '' ?>" 
                               class="bg-white border border-gray-300 text-gray-700 hover:bg-gray-50 px-4 py-2 rounded-lg transition">
                                <?= $i ?>
                            </a>
                        <?php endif; ?>
                    <?php endfor; ?>
                    
                    <?php if ($page < $total_pages): ?>
                        <a href="?page=<?= $page + 1 ?><?= $search ? '&search=' . urlencode($search) : '' ?><?= $filter ? '&filter=' . $filter : '' ?>" 
                           class="bg-white border border-gray-300 text-gray-500 hover:bg-gray-50 px-3 py-2 rounded-lg transition">
                            <i class="fas fa-chevron-left"></i>
                        </a>
                    <?php endif; ?>
                </nav>
            </div>
        <?php endif; ?>
        </div>
    </div>

    <script src="../assets/js/patient-search.js?v=<?= filemtime(__DIR__ . '/../assets/js/patient-search.js') ?>"></script>
    <script src="../assets/js/live-search.js?v=<?= filemtime(__DIR__ . '/../assets/js/live-search.js') ?>"></script>
    <script src="../assets/js/money-input.js?v=<?= filemtime(__DIR__ . '/../assets/js/money-input.js') ?>"></script>
</body>
</html>