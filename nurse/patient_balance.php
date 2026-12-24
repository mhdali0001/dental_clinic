<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

// الأرصدة والدفعات للطبيب فقط (غير متاحة لحساب السكرتيرة)
checkLogin('doctor');

// Set page variables for header
$pageTitle = 'أرصدة المرضى';
$pageIcon = 'fas fa-wallet';
$pageSubtitle = 'إدارة الدفعات والحسابات';
$currentPage = 'patient_balance';

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

// معالجة الإجراءات
$action = $_GET['action'] ?? '';
$error_message = '';

$payment_methods = PAYMENT_METHODS;

// خانة المبلغ تعرض فواصل الآلاف وترسلها مع القيمة
if (is_string($_POST['amount'] ?? null)) {
    $_POST['amount'] = parseMoney($_POST['amount']);
}

// التحقق من الدفعة المرسلة؛ يعيد معرّف العلاج (كل دفعة يجب أن ترتبط بعلاج للمريض نفسه)
function validatePaymentInput($pdo, $patient_id, $payment_methods) {
    if (!is_numeric($_POST['amount'] ?? '') || (float)$_POST['amount'] <= 0) {
        throw new InvalidArgumentException('المبلغ يجب أن يكون أكبر من صفر');
    }
    if ((float)$_POST['amount'] >= 100000000) { // payments.amount = DECIMAL(10,2)
        throw new InvalidArgumentException('المبلغ أكبر من الحد المسموح للدفعة الواحدة (99,999,999)');
    }
    if (!isset($payment_methods[$_POST['payment_method'] ?? ''])) {
        throw new InvalidArgumentException('يرجى اختيار طريقة الدفع');
    }

    $treatment_id = (int)($_POST['treatment_id'] ?? 0);
    if (!$treatment_id) {
        throw new InvalidArgumentException('يرجى اختيار العلاج الذي تخصه الدفعة');
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM treatments WHERE id = ? AND patient_id = ?");
    $stmt->execute([$treatment_id, $patient_id]);
    if (!$stmt->fetchColumn()) {
        throw new InvalidArgumentException('العلاج المختار لا يخص هذا المريض');
    }
    return $treatment_id;
}

// تاريخ الدفعة (Y-m-d) كما أُرسل من النموذج: يوم صحيح لا يكون في المستقبل
$today = $pdo->query("SELECT CURDATE()")->fetchColumn();
function validatePaymentDate($value, $today) {
    $date = is_string($value) ? DateTime::createFromFormat('!Y-m-d', $value) : false;
    if (!$date || $date->format('Y-m-d') !== $value || $value < '2000-01-01') {
        throw new InvalidArgumentException('تاريخ الدفعة غير صحيح');
    }
    if ($value > $today) {
        throw new InvalidArgumentException('تاريخ الدفعة لا يكون في المستقبل');
    }
    return $value;
}

// صفحة المريض بعد إضافة دفعة أو إلغائها: تبويب الحسابات في ملف المريض
function patientAccountUrl($patient_id) {
    return '../doctor/patient_profile.php?id=' . (int)$patient_id . '#accounts';
}

// ---------- تعديل دفعة مسجلة ----------
$payment_to_edit = null;
if ($action === 'edit_payment') {
    $stmt = $pdo->prepare("
        SELECT pay.*, p.name AS patient_name
        FROM payments pay
        JOIN patients p ON pay.patient_id = p.id
        WHERE pay.id = ?
    ");
    $stmt->execute([(int)($_GET['payment_id'] ?? 0)]);
    $payment_to_edit = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if (!$payment_to_edit) {
        $error_message = 'الدفعة غير موجودة';
        $action = '';
    } elseif (!canEditPayment($payment_to_edit)) {
        $error_message = 'غير مسموح لك بتعديل هذه الدفعة: يعدّلها الطبيب أو من سجّلها';
        $payment_to_edit = null;
        $action = '';
    }
}

if ($payment_to_edit) {
    $edit_patient_id = (int)$payment_to_edit['patient_id'];
    // الصفحة التي جاء منها المستخدم (back) يعود إليها بعد الحفظ أو الإلغاء
    $payment_back_url = 'patient_balance_details.php?id=' . $edit_patient_id;
    if (($_GET['back'] ?? '') === 'accounts') {
        $payment_back_url = '../doctor/patient_profile.php?id=' . $edit_patient_id . '#accounts';
    } elseif (($_GET['back'] ?? '') === 'details' && $payment_to_edit['treatment_id']) {
        $payment_back_url = '../doctor/treatment_details.php?id=' . (int)$payment_to_edit['treatment_id'];
    } elseif (($_GET['back'] ?? '') === 'day') {
        $payment_back_url = 'patient_balance.php?day=' . substr($payment_to_edit['payment_date'], 0, 10);
    }

    $edit_payment_date = substr((string)$payment_to_edit['payment_date'], 0, 10);

    if ($_POST) {
        $old_payment_date = $edit_payment_date;
        $edit_payment_date = trim($_POST['payment_date'] ?? '');
        try {
            $new_treatment_id = validatePaymentInput($pdo, $edit_patient_id, $payment_methods);

            validatePaymentDate($edit_payment_date, $today);
            // يتغيّر اليوم فقط ويبقى وقت الدفعة كما سُجّل
            $new_payment_date = $edit_payment_date === $old_payment_date
                ? $payment_to_edit['payment_date']
                : $edit_payment_date . ' ' . (substr((string)$payment_to_edit['payment_date'], 11) ?: '00:00:00');

            $stmt = $pdo->prepare("
                UPDATE payments
                SET treatment_id = ?, amount = ?, payment_method = ?, payment_date = LEAST(?, NOW()), receipt_number = ?, notes = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $new_treatment_id,
                $_POST['amount'],
                $_POST['payment_method'],
                $new_payment_date,
                trim($_POST['receipt_number'] ?? ''),
                trim($_POST['notes'] ?? ''),
                $payment_to_edit['id'],
            ]);

            updatePatientPaymentStatuses($edit_patient_id);

            $log = 'تم تعديل دفعة للمريض ' . $payment_to_edit['patient_name'];
            if ((float)$payment_to_edit['amount'] !== (float)$_POST['amount']) {
                $log .= ' - المبلغ من ' . number_format((float)$payment_to_edit['amount'], 2) . ' إلى ' . number_format((float)$_POST['amount'], 2) . ' ليرة سورية';
            }
            if ($edit_payment_date !== $old_payment_date) {
                $log .= ' - التاريخ من ' . $old_payment_date . ' إلى ' . $edit_payment_date;
            }
            logActivity($_SESSION['user_id'], 'update', 'payments', $payment_to_edit['id'], $log);

            if (str_contains($payment_back_url, 'patient_profile.php')) {
                $_SESSION['patient_profile_success'] = 'تم تعديل الدفعة بنجاح';
                header('Location: ' . $payment_back_url);
            } else {
                header('Location: ' . $payment_back_url . '&updated=1');
            }
            exit;
        } catch (InvalidArgumentException $e) {
            $error_message = $e->getMessage();
        } catch (PDOException $e) {
            $error_message = "خطأ في تعديل الدفعة: " . $e->getMessage();
        }
        // عند الخطأ يبقى النموذج بالقيم المدخلة
        foreach (['treatment_id', 'amount', 'payment_method', 'receipt_number', 'notes'] as $field) {
            $payment_to_edit[$field] = $_POST[$field] ?? '';
        }
    }

    $stmt = $pdo->prepare("
        SELECT t.id, t.treatment_date, t.cost, COALESCE(tt.name_ar, t.treatment_type) AS type_name
        FROM treatments t
        LEFT JOIN treatment_types tt ON tt.code = t.treatment_type
        WHERE t.patient_id = ?
        ORDER BY t.treatment_date DESC
    ");
    $stmt->execute([$edit_patient_id]);
    $edit_treatments = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// إضافة دفعة جديدة
if ($_POST && $action === 'add_payment') {
    try {
        $payment_patient_id = (int)($_POST['patient_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM patients WHERE id = ? AND status = 'active'");
        $stmt->execute([$payment_patient_id]);
        if (!$stmt->fetchColumn()) {
            throw new InvalidArgumentException('يرجى اختيار المريض');
        }
        $payment_treatment_id = validatePaymentInput($pdo, $payment_patient_id, $payment_methods);
        $payment_date = validatePaymentDate($_POST['payment_date'] ?? $today, $today);

        // الإرسال المكرر للنموذج نفسه خلال ثوانٍ لا يسجل الدفعة مرتين
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM payments
            WHERE patient_id = ? AND treatment_id = ? AND amount = ? AND payment_method = ? AND created_by = ?
              AND COALESCE(receipt_number, '') = ? AND COALESCE(notes, '') = ?
              AND payment_date BETWEEN TIMESTAMP(?, CURTIME()) - INTERVAL 10 SECOND AND TIMESTAMP(?, CURTIME())
        ");
        $stmt->execute([$payment_patient_id, $payment_treatment_id, $_POST['amount'], $_POST['payment_method'], $_SESSION['user_id'],
            $_POST['receipt_number'] ?? '', $_POST['notes'] ?? '', $payment_date, $payment_date]);
        if ($stmt->fetchColumn()) {
            header('Location: ' . patientAccountUrl($payment_patient_id));
            exit;
        }

        $stmt = $pdo->prepare("
            INSERT INTO payments (patient_id, treatment_id, amount, payment_method, payment_date, receipt_number, notes, created_by)
            VALUES (?, ?, ?, ?, TIMESTAMP(?, CURTIME()), ?, ?, ?)
        ");

        $result = $stmt->execute([
            $payment_patient_id,
            $payment_treatment_id,
            $_POST['amount'],
            $_POST['payment_method'],
            $payment_date,
            $_POST['receipt_number'] ?? '',
            $_POST['notes'] ?? '',
            $_SESSION['user_id']
        ]);
        
        if ($result) {
            updatePatientPaymentStatuses($payment_patient_id);
            
            $_SESSION['patient_profile_success'] = 'تم إضافة الدفعة بنجاح'
                . ($payment_date !== $today ? ' بتاريخ ' . date('d/m/Y', strtotime($payment_date)) : '');
            header('Location: ' . patientAccountUrl($payment_patient_id));
            exit;
        }
    } catch (InvalidArgumentException $e) {
        $error_message = $e->getMessage();
    } catch (PDOException $e) {
        $error_message = "خطأ في إضافة الدفعة: " . $e->getMessage();
    }
}

// البحث والفلترة
$search = trim($_GET['search'] ?? '');
$filter = $_GET['filter'] ?? '';
$page = max(1, intval($_GET['page'] ?? 1));
$per_page = 20;
$offset = ($page - 1) * $per_page;

// بناء الاستعلام
$where_conditions = ["p.status = 'active'"];
$params = [];

if ($search) {
    $where_conditions[] = searchCondition($search, ['p.name', 'p.phone'], $params);
}

// إجمالي المدفوع لكل مريض (بما فيه الدفعات العامة) — الاستعلامان أدناه لا يربطان جدول الدفعات في شرط WHERE
$patient_paid_sql = "COALESCE((SELECT SUM(pf.amount) FROM payments pf WHERE pf.patient_id = p.id), 0)";

if ($filter === 'unpaid') {
    $where_conditions[] = "COALESCE(balance.total_cost, 0) > $patient_paid_sql";
} elseif ($filter === 'paid') {
    $where_conditions[] = "balance.total_cost > 0 AND balance.total_cost <= $patient_paid_sql";
} elseif ($filter === 'no_treatments') {
    $where_conditions[] = "(balance.total_cost IS NULL OR balance.total_cost = 0)";
}

$where_clause = implode(' AND ', $where_conditions);

// جلب بيانات رصيد المرضى
try {
    $count_stmt = $pdo->prepare("
        SELECT COUNT(*) 
        FROM patients p 
        LEFT JOIN (
            SELECT patient_id,
                   SUM(cost) as total_cost,
                   COUNT(*) as treatment_count
            FROM treatments 
            WHERE cost IS NOT NULL 
            GROUP BY patient_id
        ) balance ON p.id = balance.patient_id
        WHERE $where_clause
    ");
    $count_stmt->execute($params);
    $total_patients = $count_stmt->fetchColumn();
    
    $stmt = $pdo->prepare("
        SELECT p.id, p.name, p.phone, p.age, p.gender,
               COALESCE(balance.total_cost, 0) as total_cost,
               COALESCE(balance.treatment_count, 0) as treatment_count,
               COALESCE(payments.total_paid, 0) as total_paid,
               (COALESCE(balance.total_cost, 0) - COALESCE(payments.total_paid, 0)) as remaining_balance,
               payments.last_payment_date
        FROM patients p 
        LEFT JOIN (
            SELECT patient_id,
                   SUM(cost) as total_cost,
                   COUNT(*) as treatment_count
            FROM treatments 
            WHERE cost IS NOT NULL 
            GROUP BY patient_id
        ) balance ON p.id = balance.patient_id
        LEFT JOIN (
            SELECT patient_id,
                   SUM(amount) as total_paid,
                   MAX(payment_date) as last_payment_date
            FROM payments 
            GROUP BY patient_id
        ) payments ON p.id = payments.patient_id
        WHERE $where_clause
        ORDER BY remaining_balance DESC, p.name 
        LIMIT $per_page OFFSET $offset
    ");
    $stmt->execute($params);
    $patients_balance = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $total_pages = ceil($total_patients / $per_page);
    
} catch (PDOException $e) {
    $error_message = "خطأ في قاعدة البيانات: " . $e->getMessage();
    $patients_balance = [];
    $total_patients = 0;
    $total_pages = 0;
}

// ---------- دفعات يوم محدد (اليوم افتراضياً) ----------
// تظهر في الواجهة الرئيسية فقط، لا أثناء البحث أو الفلترة أو تعبئة نموذج دفعة
$show_day = $action === '' && $search === '' && $filter === '' && $page === 1;
if ($show_day) {
    // تاريخ اليوم من MySQL كما في باقي الصفحات (توقيت PHP قد يختلف عنه)
    $today = $pdo->query("SELECT CURDATE()")->fetchColumn();
    $day = is_string($_GET['day'] ?? null) ? $_GET['day'] : $today;
    $day_date = DateTime::createFromFormat('!Y-m-d', $day);
    if (!$day_date || $day_date->format('Y-m-d') !== $day || $day > $today) {
        $day = $today;
        $day_date = new DateTime($today);
    }
    $day_names = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
    $day_label = $day_names[(int)$day_date->format('w')] . ' ' . $day_date->format('d/m/Y');

    $day_payments = [];
    try {
        $stmt = $pdo->prepare("
            SELECT pay.id, pay.patient_id, pay.amount, pay.payment_method, pay.payment_date, pay.receipt_number, pay.notes,
                   p.name AS patient_name, COALESCE(tt.name_ar, t.treatment_type) AS type_name, u.full_name AS created_by_name
            FROM payments pay
            JOIN patients p ON p.id = pay.patient_id
            LEFT JOIN treatments t ON t.id = pay.treatment_id
            LEFT JOIN treatment_types tt ON tt.code = t.treatment_type
            LEFT JOIN users u ON u.id = pay.created_by
            WHERE pay.payment_date >= ? AND pay.payment_date < DATE_ADD(?, INTERVAL 1 DAY)
            ORDER BY pay.payment_date DESC, pay.id DESC
        ");
        $stmt->execute([$day, $day]);
        $day_payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $error_message = "خطأ في جلب دفعات اليوم: " . $e->getMessage();
    }

    $day_by_method = [];
    foreach ($day_payments as $pay) {
        $day_by_method[$pay['payment_method']] = ($day_by_method[$pay['payment_method']] ?? 0) + $pay['amount'];
    }
}

// إحصائيات الرصيد
try {
    $stmt = $pdo->query("
        SELECT 
            -- إيرادات اليوم = الدفعات المستلمة اليوم (كما في لوحة تحكم الإدارة)
            (SELECT COALESCE(SUM(amount), 0) FROM payments
             WHERE payment_date >= CURDATE() AND payment_date < CURDATE() + INTERVAL 1 DAY) as today_revenue,
            SUM(COALESCE(payments.total_paid, 0)) as total_collected,
            -- الرصيد الزائد لمريض لا يُنقص المستحق على غيره
            SUM(GREATEST(COALESCE(balance.total_cost, 0) - COALESCE(payments.total_paid, 0), 0)) as total_outstanding,
            COUNT(DISTINCT CASE WHEN balance.total_cost > COALESCE(payments.total_paid, 0) THEN p.id END) as patients_with_balance
        FROM patients p 
        LEFT JOIN (
            SELECT patient_id, SUM(cost) as total_cost
            FROM treatments WHERE cost IS NOT NULL GROUP BY patient_id
        ) balance ON p.id = balance.patient_id
        LEFT JOIN (
            SELECT patient_id, SUM(amount) as total_paid
            FROM payments GROUP BY patient_id
        ) payments ON p.id = payments.patient_id
        WHERE p.status = 'active'
    ");
    $balance_stats = $stmt->fetch(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    $balance_stats = [
        'today_revenue' => 0,
        'total_collected' => 0,
        'total_outstanding' => 0,
        'patients_with_balance' => 0
    ];
}

// تم نقل الدالة إلى ملف functions.php
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>أرصدة المرضى - عيادة الأسنان</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/tailwindcss/2.2.19/tailwind.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        /* الشريط العلوي ثابت: يبقى الحقل الناقص ظاهراً تحته عند محاولة الحفظ */
        html { scroll-padding-top: 8rem; }
        .fade-in { animation: fadeIn 0.5s ease-in; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
        .balance-card { transition: all 0.3s ease; }
        .balance-card:hover { transform: translateY(-2px); box-shadow: 0 8px 25px rgba(0,0,0,0.1); }
        .positive-balance { border-right: 4px solid #ef4444; }
        .zero-balance { border-right: 4px solid #22c55e; }
        .negative-balance { border-right: 4px solid #3b82f6; }
    </style>
</head>
<body class="bg-gray-50">

<?php include 'includes/role_header.php'; ?>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
        
        <!-- Error Message -->
        <?php if ($error_message): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-6 fade-in">
                <i class="fas fa-exclamation-triangle ml-1"></i>
                <?= $error_message ?>
            </div>
        <?php endif; ?>

        <!-- Statistics Cards -->
        <div class="grid grid-cols-1 md:grid-cols-4 gap-6 mb-8 fade-in">
            <div class="bg-white rounded-lg shadow-lg p-6 border-r-4 border-blue-500">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-600">إيرادات اليوم</p>
                        <p class="text-3xl font-bold text-blue-600"><?= number_format($balance_stats['today_revenue'], 2) ?></p>
                        <p class="text-xs text-gray-500 mt-1">ليرة سورية</p>
                    </div>
                    <div class="bg-blue-100 p-3 rounded-full">
                        <i class="fas fa-chart-line text-blue-600 text-xl"></i>
                    </div>
                </div>
            </div>

            <div class="bg-white rounded-lg shadow-lg p-6 border-r-4 border-green-500">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-600">المبلغ المُحصل</p>
                        <p class="text-3xl font-bold text-green-600"><?= number_format($balance_stats['total_collected'], 2) ?></p>
                        <p class="text-xs text-gray-500 mt-1">ليرة سورية</p>
                    </div>
                    <div class="bg-green-100 p-3 rounded-full">
                        <i class="fas fa-money-bill-wave text-green-600 text-xl"></i>
                    </div>
                </div>
            </div>

            <div class="bg-white rounded-lg shadow-lg p-6 border-r-4 border-red-500">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-600">المبلغ المستحق</p>
                        <p class="text-3xl font-bold text-red-600"><?= number_format($balance_stats['total_outstanding'], 2) ?></p>
                        <p class="text-xs text-gray-500 mt-1">ليرة سورية</p>
                    </div>
                    <div class="bg-red-100 p-3 rounded-full">
                        <i class="fas fa-exclamation-triangle text-red-600 text-xl"></i>
                    </div>
                </div>
            </div>

            <div class="bg-white rounded-lg shadow-lg p-6 border-r-4 border-yellow-500">
                <div class="flex items-center justify-between">
                    <div>
                        <p class="text-sm font-medium text-gray-600">مرضى لديهم رصيد</p>
                        <p class="text-3xl font-bold text-yellow-600"><?= $balance_stats['patients_with_balance'] ?></p>
                        <p class="text-xs text-gray-500 mt-1">مريض</p>
                    </div>
                    <div class="bg-yellow-100 p-3 rounded-full">
                        <i class="fas fa-users text-yellow-600 text-xl"></i>
                    </div>
                </div>
            </div>
        </div>

        <!-- دفعات اليوم -->
        <?php if ($show_day): ?>
            <?php if (isset($_GET['updated'])): ?>
                <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-6 fade-in">
                    <i class="fas fa-check-circle ml-1"></i>
                    تم تعديل الدفعة بنجاح
                </div>
            <?php endif; ?>
            <section class="edsm-card mb-8 fade-in" id="dayPayments">
                <div class="edsm-card-head flex-wrap">
                    <div>
                        <h3 class="edsm-card-title" style="margin-bottom: 0;"><i class="fas fa-cash-register"></i> <?= $day === $today ? 'دفعات اليوم' : 'دفعات يوم ' . $day_label ?></h3>
                        <?php if ($day === $today): ?><p class="text-sm text-gray-500 mt-1"><?= $day_label ?></p><?php endif; ?>
                    </div>
                    <form method="GET" class="flex flex-wrap items-center gap-2">
                        <?php if ($day !== $today): ?><a href="?" class="edsm-btn">اليوم</a><?php endif; ?>
                        <a href="?day=<?= (clone $day_date)->modify('-1 day')->format('Y-m-d') ?>" class="edsm-btn edsm-btn-ghost" title="اليوم السابق" aria-label="اليوم السابق"><i class="fas fa-chevron-right"></i></a>
                        <input type="date" name="day" value="<?= $day ?>" min="2000-01-01" max="<?= $today ?>" aria-label="عرض دفعات يوم"
                               onchange="if (this.value && this.validity.valid) this.form.submit()"
                               class="border border-gray-300 rounded-lg px-3 py-2 text-sm focus:ring-2 focus:ring-green-500 focus:border-transparent">
                        <?php if ($day !== $today): ?>
                            <a href="?day=<?= (clone $day_date)->modify('+1 day')->format('Y-m-d') ?>" class="edsm-btn edsm-btn-ghost" title="اليوم التالي" aria-label="اليوم التالي"><i class="fas fa-chevron-left"></i></a>
                        <?php endif; ?>
                    </form>
                </div>

                <?php if (!$day_payments): ?>
                    <p class="text-gray-500 py-4 text-center">لا توجد دفعات مسجلة في هذا اليوم</p>
                <?php else: ?>
                    <div class="edsm-money-grid">
                        <div class="edsm-money is-paid"><span>المجموع</span><strong class="edsm-num"><?= formatSyrianCurrency(array_sum($day_by_method)) ?> ل.س</strong></div>
                        <div class="edsm-money"><span>عدد الدفعات</span><strong class="edsm-num"><?= count($day_payments) ?></strong></div>
                        <?php foreach (array_intersect_key($payment_methods, $day_by_method) as $method => $label): ?>
                            <div class="edsm-money"><span><?= $label ?></span><strong class="edsm-num"><?= formatSyrianCurrency($day_by_method[$method]) ?> ل.س</strong></div>
                        <?php endforeach; ?>
                    </div>
                    <div class="edsm-table-wrap mt-4">
                        <table class="edsm-table">
                            <thead><tr><th>الوقت</th><th>المريض</th><th>المبلغ</th><th>طريقة الدفع</th><th>العلاج</th><th>الإيصال</th><th>بواسطة</th><th class="text-center">تعديل</th></tr></thead>
                            <tbody>
                                <?php foreach ($day_payments as $pay): ?>
                                    <tr>
                                        <td class="edsm-num whitespace-nowrap"><?= date('H:i', strtotime($pay['payment_date'])) ?></td>
                                        <td><a href="../doctor/patient_profile.php?id=<?= $pay['patient_id'] ?>#accounts" class="edsm-link"><?= htmlspecialchars($pay['patient_name']) ?></a></td>
                                        <td class="edsm-num whitespace-nowrap font-bold text-green-700"><?= formatSyrianCurrency($pay['amount']) ?> ل.س</td>
                                        <td class="whitespace-nowrap"><?= $payment_methods[$pay['payment_method']] ?? htmlspecialchars($pay['payment_method']) ?></td>
                                        <td>
                                            <?= $pay['type_name'] ? htmlspecialchars($pay['type_name']) : '<span class="text-gray-500">دفعة عامة</span>' ?>
                                            <?php if ($pay['notes']): ?><div class="text-xs text-gray-500 mt-1"><?= htmlspecialchars($pay['notes']) ?></div><?php endif; ?>
                                        </td>
                                        <td class="edsm-num"><?= $pay['receipt_number'] ? htmlspecialchars($pay['receipt_number']) : '—' ?></td>
                                        <td><?= $pay['created_by_name'] ? htmlspecialchars($pay['created_by_name']) : '—' ?></td>
                                        <td class="text-center"><a href="?action=edit_payment&amp;payment_id=<?= $pay['id'] ?>&amp;back=day" class="edsm-icon-action is-blue" title="تعديل الدفعة"><i class="far fa-pen-to-square"></i></a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <!-- Search and Controls -->
        <div class="bg-white rounded-lg shadow-lg p-6 mb-8 fade-in">
            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                <div class="flex-1 flex flex-col sm:flex-row gap-4">
                    <!-- Search Form -->
                    <form method="GET" class="flex-1" style="min-width: 260px;">
                        <div class="relative">
                            <input type="text" 
                                   name="search" data-live-search
                                   value="<?= htmlspecialchars($search) ?>"
                                   placeholder="البحث بالاسم أو رقم الهاتف..." 
                                   class="w-full pr-10 pl-4 py-2 border rounded-lg focus:ring-2 focus:ring-green-500 focus:border-transparent">
                            <button type="submit" title="بحث" aria-label="بحث" class="absolute inset-y-0 right-0 px-3 flex items-center text-gray-400 hover:text-green-600 transition">
                                <i class="fas fa-search"></i>
                            </button>
                            <?php if ($filter): ?>
                                <input type="hidden" name="filter" value="<?= htmlspecialchars($filter) ?>">
                            <?php endif; ?>
                        </div>
                    </form>
                    
                    <!-- Filter Buttons -->
                    <div class="flex flex-wrap gap-2" data-live-region="filters">
                        <a href="?" class="<?= !$filter ? 'bg-green-500 text-white' : 'bg-gray-200 text-gray-700' ?> px-4 py-2 rounded-lg text-sm transition">
                            الكل
                        </a>
                        <a href="?filter=unpaid<?= $search ? '&search=' . urlencode($search) : '' ?>" 
                           class="<?= $filter === 'unpaid' ? 'bg-red-500 text-white' : 'bg-gray-200 text-gray-700' ?> px-4 py-2 rounded-lg text-sm transition">
                            عليهم مبالغ
                        </a>
                        <a href="?filter=paid<?= $search ? '&search=' . urlencode($search) : '' ?>" 
                           class="<?= $filter === 'paid' ? 'bg-green-500 text-white' : 'bg-gray-200 text-gray-700' ?> px-4 py-2 rounded-lg text-sm transition">
                            مسددين
                        </a>
                        <a href="?filter=no_treatments<?= $search ? '&search=' . urlencode($search) : '' ?>" 
                           class="<?= $filter === 'no_treatments' ? 'bg-blue-500 text-white' : 'bg-gray-200 text-gray-700' ?> px-4 py-2 rounded-lg text-sm transition">
                            بدون علاجات
                        </a>
                    </div>
                </div>
                
                <!-- Action Buttons -->
                <div class="flex gap-4">
                    <a href="?action=add_payment" class="bg-green-500 hover:bg-green-600 text-white px-6 py-2 rounded-lg transition flex items-center">
                        <i class="fas fa-plus ml-2"></i>
                        إضافة دفعة
                    </a>
                    <button onclick="window.print()" class="bg-gray-500 hover:bg-gray-600 text-white px-4 py-2 rounded-lg transition">
                        <i class="fas fa-print"></i>
                    </button>
                </div>
            </div>
        </div>

        <!-- Edit Payment Form -->
        <?php if ($payment_to_edit): ?>
            <?php $field_class = 'w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-green-500 focus:border-transparent'; ?>
            <div class="bg-white rounded-lg shadow-lg p-8 mb-8 fade-in" id="editPayment" style="scroll-margin-top: 84px;">
                <h3 class="text-2xl font-bold text-gray-800 mb-1">
                    <i class="fas fa-edit text-green-600 ml-2"></i>
                    تعديل الدفعة - <?= htmlspecialchars($payment_to_edit['patient_name']) ?>
                </h3>
                <p class="text-sm text-gray-500 mb-6">تاريخ الدفعة: <?= date('d/m/Y H:i', strtotime($payment_to_edit['payment_date'])) ?></p>

                <form method="POST" class="space-y-6">
                    <input type="hidden" name="patient_id" value="<?= $edit_patient_id ?>">

                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <div class="md:col-span-2">
                            <label for="editTreatment" class="block text-gray-700 font-semibold mb-2">العلاج *</label>
                            <select name="treatment_id" id="editTreatment" required class="<?= $field_class ?>">
                                <?php if (!$payment_to_edit['treatment_id']): ?>
                                    <option value=""><?= $edit_treatments ? 'اختر العلاج...' : 'لا يوجد علاج مسجل لهذا المريض' ?></option>
                                <?php endif; ?>
                                <?php foreach ($edit_treatments as $t): ?>
                                    <option value="<?= $t['id'] ?>" <?= (int)$payment_to_edit['treatment_id'] === (int)$t['id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($t['type_name']) ?> - <?= date('d/m/Y', strtotime($t['treatment_date'])) ?>
                                        (<?= $t['cost'] > 0 ? 'التكلفة: ' . number_format($t['cost'], 2) . ' ليرة سورية' : 'التكلفة غير محددة' ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="editAmount" class="block text-gray-700 font-semibold mb-2">المبلغ *</label>
                            <input type="text" inputmode="decimal" name="amount" id="editAmount" data-money required autocomplete="off"
                                   dir="ltr" style="text-align: right;"
                                   value="<?= htmlspecialchars($payment_to_edit['amount']) ?>" class="<?= $field_class ?>">
                        </div>
                        <div>
                            <label for="editMethod" class="block text-gray-700 font-semibold mb-2">طريقة الدفع *</label>
                            <select name="payment_method" id="editMethod" required class="<?= $field_class ?>">
                                <?php foreach ($payment_methods as $value => $label): ?>
                                    <option value="<?= $value ?>" <?= $payment_to_edit['payment_method'] === $value ? 'selected' : '' ?>><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="editDate" class="block text-gray-700 font-semibold mb-2">تاريخ الدفعة *</label>
                            <input type="date" name="payment_date" id="editDate" required max="<?= $today ?>"
                                   value="<?= htmlspecialchars($edit_payment_date) ?>" class="<?= $field_class ?>">
                        </div>
                        <div>
                            <label for="editReceipt" class="block text-gray-700 font-semibold mb-2">رقم الإيصال</label>
                            <input type="text" name="receipt_number" id="editReceipt" maxlength="50"
                                   value="<?= htmlspecialchars($payment_to_edit['receipt_number'] ?? '') ?>" class="<?= $field_class ?>">
                        </div>
                        <div class="md:col-span-2">
                            <label for="editNotes" class="block text-gray-700 font-semibold mb-2">ملاحظات</label>
                            <textarea name="notes" id="editNotes" rows="3" class="<?= $field_class ?>"><?= htmlspecialchars($payment_to_edit['notes'] ?? '') ?></textarea>
                        </div>
                    </div>

                    <div class="flex space-x-4 space-x-reverse pt-4">
                        <button type="submit"
                                class="flex-1 bg-green-500 hover:bg-green-600 text-white font-semibold py-3 px-4 rounded-lg transition duration-200 flex items-center justify-center">
                            <i class="fas fa-save ml-2"></i>
                            حفظ التعديلات
                        </button>
                        <a href="<?= htmlspecialchars($payment_back_url) ?>"
                           class="flex-1 bg-gray-300 hover:bg-gray-400 text-gray-700 font-semibold py-3 px-4 rounded-lg transition duration-200 text-center">
                            إلغاء
                        </a>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <!-- Add Payment Form -->
        <?php if ($action === 'add_payment'): ?>
            <?php
            // الإلغاء يعيد إلى صفحة المريض، أو إلى قائمة الأرصدة إذا فُتح النموذج بدون مريض محدد
            $add_cancel_url = (int)($_GET['patient_id'] ?? 0) ? patientAccountUrl($_GET['patient_id']) : '?';
            ?>
            <div class="bg-white rounded-lg shadow-lg p-8 mb-8 fade-in" id="addPayment" style="scroll-margin-top: 84px;">
                <div class="flex justify-between items-center mb-6">
                    <h3 class="text-2xl font-bold text-gray-800">
                        <i class="fas fa-money-bill text-green-600 ml-2"></i>
                        إضافة دفعة جديدة
                    </h3>
                    <a href="<?= htmlspecialchars($add_cancel_url) ?>" class="text-gray-400 hover:text-gray-600">
                        <i class="fas fa-times text-2xl"></i>
                    </a>
                </div>
                
                <form method="POST" class="space-y-6">
                    <input type="hidden" name="action" value="add_payment">
                    
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <!-- Patient Selection -->
                        <div class="md:col-span-2">
                            <label for="paymentPatientSearch" class="block text-gray-700 font-semibold mb-2">المريض *</label>
                            <select name="patient_id" id="paymentPatientSelect" required
                                    class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-green-500 focus:border-transparent"
                                    onchange="loadPatientTreatments(this.value)">
                                <option value="">اختر مريض...</option>
                                <?php
                                try {
                                    $patients_stmt = $pdo->query("SELECT id, name, phone FROM patients WHERE status = 'active' ORDER BY name");
                                    $patients_list = $patients_stmt->fetchAll(PDO::FETCH_ASSOC);
                                    $selected_patient_id = $_GET['patient_id'] ?? '';
                                    foreach ($patients_list as $patient): ?>
                                        <option value="<?= $patient['id'] ?>"
                                                data-name="<?= htmlspecialchars($patient['name']) ?>"
                                                data-phone="<?= htmlspecialchars($patient['phone'] ?? '') ?>"
                                                <?= $selected_patient_id == $patient['id'] ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($patient['name']) ?> - <?= $patient['phone'] ?>
                                        </option>
                                    <?php endforeach;
                                } catch (PDOException $e) {
                                    echo '<option value="">خطأ في تحميل المرضى</option>';
                                }
                                ?>
                            </select>
                        </div>
                        
                        <!-- Treatment Selection -->
                        <div class="md:col-span-2">
                            <label for="treatmentSelect" class="block text-gray-700 font-semibold mb-2">العلاج *</label>
                            <select name="treatment_id" id="treatmentSelect" required
                                    class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-green-500 focus:border-transparent">
                                <option value="">اختر المريض أولاً</option>
                            </select>
                            <div id="noTreatments" hidden>
                                <div class="mt-3 bg-yellow-50 border border-yellow-300 text-yellow-800 rounded-lg p-4 flex flex-wrap items-center justify-between gap-3">
                                    <span><i class="fas fa-exclamation-triangle ml-1"></i> لا يوجد علاج مسجل لهذا المريض، وكل دفعة يجب أن ترتبط بعلاج. سجّل العلاج أولاً ثم أضف الدفعة.</span>
                                    <a href="../doctor/treatment_new.php" id="newTreatmentLink" class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded-lg text-sm transition">
                                        <i class="fas fa-plus ml-1"></i> تسجيل علاج
                                    </a>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Amount -->
                        <div>
                            <label for="addAmount" class="block text-gray-700 font-semibold mb-2">المبلغ *</label>
                            <input type="text" inputmode="decimal" name="amount" id="addAmount" data-money required autocomplete="off"
                                   dir="ltr" style="text-align: right;"
                                   class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-green-500 focus:border-transparent"
                                   placeholder="0">
                        </div>
                        
                        <!-- Payment Method -->
                        <div>
                            <label class="block text-gray-700 font-semibold mb-2">طريقة الدفع *</label>
                            <select name="payment_method" required 
                                    class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-green-500 focus:border-transparent">
                                <?php foreach ($payment_methods as $value => $label): ?>
                                    <option value="<?= $value ?>" <?= $value === 'cash' ? 'selected' : '' ?>><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <!-- Payment Date -->
                        <div>
                            <label for="addDate" class="block text-gray-700 font-semibold mb-2">تاريخ الدفعة *</label>
                            <input type="date" name="payment_date" id="addDate" required min="2000-01-01" max="<?= $today ?>"
                                   value="<?= htmlspecialchars(is_string($_POST['payment_date'] ?? null) ? $_POST['payment_date'] : $today) ?>"
                                   class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-green-500 focus:border-transparent">
                        </div>
                        
                        <!-- Receipt Number -->
                        <div>
                            <label class="block text-gray-700 font-semibold mb-2">رقم الإيصال</label>
                            <input type="text" name="receipt_number"
                                   class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-green-500 focus:border-transparent"
                                   placeholder="رقم الإيصال (اختياري)">
                        </div>
                    </div>
                    
                    <!-- Notes -->
                    <div>
                        <label class="block text-gray-700 font-semibold mb-2">ملاحظات</label>
                        <textarea name="notes" rows="3"
                                  class="w-full p-3 border border-gray-300 rounded-lg focus:ring-2 focus:ring-green-500 focus:border-transparent"
                                  placeholder="أي ملاحظات إضافية..."></textarea>
                    </div>
                    
                    <!-- Submit Buttons -->
                    <div class="flex space-x-4 space-x-reverse pt-4">
                        <button type="submit" id="addPaymentSubmit"
                                class="flex-1 bg-green-500 hover:bg-green-600 text-white font-semibold py-3 px-4 rounded-lg transition duration-200 flex items-center justify-center">
                            <i class="fas fa-save ml-2"></i>
                            إضافة الدفعة
                        </button>
                        <a href="<?= htmlspecialchars($add_cancel_url) ?>"
                           class="flex-1 bg-gray-300 hover:bg-gray-400 text-gray-700 font-semibold py-3 px-4 rounded-lg transition duration-200 text-center">
                            إلغاء
                        </a>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <!-- Patients Balance List -->
        <div class="bg-white rounded-lg shadow-lg overflow-hidden fade-in" data-live-region="list">
            <div class="px-6 py-4 border-b border-gray-200">
                <div class="flex justify-between items-center">
                    <h3 class="text-xl font-bold text-gray-800">
                        <i class="fas fa-list ml-2"></i>
                        رصيد المرضى
                    </h3>
                    <span class="text-sm text-gray-600">
                        عرض <?= count($patients_balance) ?> من أصل <?= number_format($total_patients) ?> مريض
                    </span>
                </div>
            </div>
            
            <div class="divide-y divide-gray-200">
                <?php if (empty($patients_balance)): ?>
                    <div class="text-center py-16">
                        <i class="fas fa-money-bill-wave text-6xl text-gray-300 mb-4"></i>
                        <h3 class="text-lg font-medium text-gray-900 mb-2">لا توجد بيانات رصيد</h3>
                        <p class="text-gray-600 mb-6">
                            <?php if ($search || $filter): ?>
                                لم يتم العثور على مرضى تطابق معايير البحث.
                            <?php else: ?>
                                لا توجد بيانات رصيد متاحة.
                            <?php endif; ?>
                        </p>
                    </div>
                <?php else: ?>
                    <?php foreach ($patients_balance as $patient): ?>
                        <?php
                        $remaining_balance = $patient['remaining_balance'];
                        $card_class = '';
                        if ($remaining_balance > 0) {
                            $card_class = 'positive-balance';
                        } elseif ($remaining_balance == 0 && $patient['total_cost'] > 0) {
                            $card_class = 'zero-balance';
                        } elseif ($remaining_balance < 0) {
                            $card_class = 'negative-balance';
                        }
                        ?>
                        <div class="balance-card p-6 hover:bg-gray-50 <?= $card_class ?>">
                            <div class="flex items-center justify-between">
                                <div class="flex-1">
                                    <div class="flex items-center mb-2">
                                        <div class="bg-green-100 p-2 rounded-full ml-3">
                                            <i class="fas fa-user text-green-600"></i>
                                        </div>
                                        <div>
                                            <h4 class="text-lg font-semibold text-gray-900" data-hl>
                                                <?= htmlspecialchars($patient['name']) ?>
                                            </h4>
                                            <div class="flex items-center text-sm text-gray-600 mt-1">
                                                <i class="fas fa-phone ml-1"></i>
                                                <a href="tel:<?= $patient['phone'] ?>" class="text-green-600 hover:text-green-800 ml-4" data-hl>
                                                    <?= $patient['phone'] ?>
                                                </a>
                                                <i class="fas fa-birthday-cake ml-1"></i>
                                                <span class="ml-4"><?= $patient['age'] ?> سنة</span>
                                                <i class="fas fa-<?= $patient['gender'] === 'male' ? 'mars' : 'venus' ?> ml-1"></i>
                                                <span><?= $patient['gender'] === 'male' ? 'ذكر' : 'أنثى' ?></span>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mt-4 text-sm">
                                        <div class="text-gray-600">
                                            <i class="fas fa-chart-line text-blue-500 ml-1"></i>
                                            <strong>إجمالي التكلفة:</strong>
                                            <span class="text-blue-600 font-semibold"><?= number_format($patient['total_cost'], 2) ?> ليرة سورية</span>
                                        </div>
                                        <div class="text-gray-600">
                                            <i class="fas fa-money-bill-wave text-green-500 ml-1"></i>
                                            <strong>المبلغ المدفوع:</strong>
                                            <span class="text-green-600 font-semibold"><?= number_format($patient['total_paid'], 2) ?> ليرة سورية</span>
                                        </div>
                                        <div class="text-gray-600">
                                            <i class="fas fa-balance-scale text-purple-500 ml-1"></i>
                                            <strong>الرصيد المتبقي:</strong>
                                            <span class="<?= $remaining_balance > 0 ? 'text-red-600' : ($remaining_balance < 0 ? 'text-blue-600' : 'text-green-600') ?> font-semibold">
                                                <?= number_format($remaining_balance, 2) ?> ليرة سورية
                                                <?php if ($remaining_balance > 0): ?>
                                                    <i class="fas fa-exclamation-triangle text-red-500 mr-1"></i>
                                                <?php elseif ($remaining_balance < 0): ?>
                                                    <i class="fas fa-info-circle text-blue-500 mr-1"></i>
                                                <?php else: ?>
                                                    <i class="fas fa-check-circle text-green-500 mr-1"></i>
                                                <?php endif; ?>
                                            </span>
                                        </div>
                                        <div class="text-gray-600">
                                            <i class="fas fa-file-medical text-orange-500 ml-1"></i>
                                            <strong>عدد العلاجات:</strong>
                                            <?= $patient['treatment_count'] ?>
                                        </div>
                                    </div>
                                    
                                    <?php if ($patient['last_payment_date']): ?>
                                        <div class="mt-4 p-3 bg-blue-50 border-r-4 border-blue-300 rounded">
                                            <p class="text-sm text-blue-800">
                                                <i class="fas fa-calendar ml-1"></i>
                                                <strong>آخر دفعة:</strong>
                                                <?= date('d/m/Y', strtotime($patient['last_payment_date'])) ?>
                                            </p>
                                        </div>
                                    <?php endif; ?>
                                    
                                    <?php if ($remaining_balance > 0): ?>
                                        <div class="mt-4 p-3 bg-red-50 border-r-4 border-red-300 rounded">
                                            <p class="text-sm text-red-800">
                                                <i class="fas fa-exclamation-triangle ml-1"></i>
                                                <strong>تنبيه:</strong>
                                                يوجد مبلغ مستحق قدره <?= number_format($remaining_balance, 2) ?> ليرة سورية
                                            </p>
                                        </div>
                                    <?php elseif ($remaining_balance < 0): ?>
                                        <div class="mt-4 p-3 bg-blue-50 border-r-4 border-blue-300 rounded">
                                            <p class="text-sm text-blue-800">
                                                <i class="fas fa-info-circle ml-1"></i>
                                                <strong>ملاحظة:</strong>
                                                دفع المريض مبلغ إضافي قدره <?= number_format(abs($remaining_balance), 2) ?> ليرة سورية
                                            </p>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="flex flex-col space-y-2 mr-4">
                                    <a href="patient_balance_details.php?id=<?= $patient['id'] ?>" 
                                       class="bg-blue-500 hover:bg-blue-600 text-white px-4 py-2 rounded-lg text-sm transition flex items-center">
                                        <i class="fas fa-eye ml-1"></i>
                                        تفاصيل الرصيد
                                    </a>
                                    
                                    <a href="?action=add_payment&patient_id=<?= $patient['id'] ?>"
                                       class="bg-green-500 hover:bg-green-600 text-white px-4 py-2 rounded-lg text-sm transition flex items-center">
                                        <i class="fas fa-plus ml-1"></i>
                                        إضافة دفعة
                                    </a>
                                    
                                    <a href="patient_details.php?id=<?= $patient['id'] ?>" 
                                       class="bg-purple-500 hover:bg-purple-600 text-white px-4 py-2 rounded-lg text-sm transition flex items-center">
                                        <i class="fas fa-user ml-1"></i>
                                        ملف المريض
                                    </a>
                                    
                                    <?php if ($remaining_balance > 0): ?>
                                        <a href="tel:<?= $patient['phone'] ?>" 
                                           class="bg-orange-500 hover:bg-orange-600 text-white px-4 py-2 rounded-lg text-sm transition flex items-center">
                                            <i class="fas fa-phone ml-1"></i>
                                            تذكير بالدفع
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- Pagination -->
        <div data-live-region="pages">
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
                            <span class="bg-green-500 text-white px-4 py-2 rounded-lg font-medium">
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
    <script>
        // Load patient treatments for payment form
        const preselectedTreatmentId = <?= json_encode((string)($_GET['treatment_id'] ?? '')) ?>;

        async function loadPatientTreatments(patientId) {
            const treatmentSelect = document.getElementById('treatmentSelect');
            
            const noTreatments = document.getElementById('noTreatments');
            const placeholder = text => `<option value="">${text}</option>`;

            const submitBtn = document.getElementById('addPaymentSubmit');
            const allowSubmit = allowed => {
                submitBtn.disabled = !allowed;
                submitBtn.classList.toggle('opacity-50', !allowed);
                submitBtn.classList.toggle('cursor-not-allowed', !allowed);
            };

            noTreatments.hidden = true;
            allowSubmit(true);
            treatmentSelect.innerHTML = placeholder(patientId ? 'جارٍ تحميل العلاجات...' : 'اختر المريض أولاً');
            // يُحدَّث قبل الخروج أيضاً، حتى يُتجاهل ردّ مريض أُلغي اختياره
            loadPatientTreatments.latest = patientId;
            if (!patientId) return;

            try {
                const response = await fetch(`../api/treatments.php?patient_id=${encodeURIComponent(patientId)}`);
                const data = await response.json();
                // تجاهل ردّ قديم إذا غُيّر المريض قبل وصوله
                if (loadPatientTreatments.latest !== patientId) return;
                if (!data.success) throw new Error(data.message);

                const escapeHtml = text => String(text ?? '').replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
                const money = value => Math.round(value).toLocaleString('en-US');
                let options = '';
                const treatmentIds = [];
                const unpaidIds = [];

                (data.treatments || []).forEach(treatment => {
                    const cost = parseFloat(treatment.cost || 0);
                    const paid = parseFloat(treatment.total_paid || 0);
                    const remaining = cost - paid;
                    treatmentIds.push(String(treatment.id));
                    if (remaining > 0) unpaidIds.push(String(treatment.id));

                    const costText = cost > 0
                        ? `التكلفة: ${money(cost)} ليرة سورية، المتبقي: ${money(remaining)} ليرة سورية`
                        : 'التكلفة غير محددة';
                    options += `<option value="${treatment.id}">
                        ${escapeHtml(treatment.treatment_details || treatment.treatment_type)} - ${escapeHtml(treatment.treatment_date)} (${costText})
                    </option>`;
                });

                if (!treatmentIds.length) {
                    treatmentSelect.innerHTML = placeholder('لا يوجد علاج مسجل لهذا المريض');
                    allowSubmit(false);
                    document.getElementById('newTreatmentLink').href = `../doctor/treatment_new.php?patient_id=${encodeURIComponent(patientId)}`;
                    noTreatments.hidden = false;
                    return;
                }
                treatmentSelect.innerHTML = placeholder('اختر العلاج...') + options;

                // العلاج المحدد في الرابط (زر "دفعة" من صفحات الطبيب)، أو العلاج الوحيد غير المسدَّد، أو العلاج الوحيد
                if (treatmentIds.includes(preselectedTreatmentId)) {
                    treatmentSelect.value = preselectedTreatmentId;
                } else if (unpaidIds.length === 1) {
                    treatmentSelect.value = unpaidIds[0];
                } else if (treatmentIds.length === 1) {
                    treatmentSelect.value = treatmentIds[0];
                }

            } catch (error) {
                console.error('Error loading treatments:', error);
                if (loadPatientTreatments.latest !== patientId) return;
                treatmentSelect.innerHTML = placeholder('تعذّر تحميل العلاجات، أعد تحميل الصفحة');
            }
        }
        
        // النموذج يقع أسفل البطاقات: الانتقال إليه مباشرة عند فتحه
        (document.getElementById('addPayment') || document.getElementById('editPayment'))?.scrollIntoView({ block: 'start' });

        // Form validation
        const form = document.querySelector('form[method="POST"]');
        form?.addEventListener('submit', function(e) {
            const patientId = this.querySelector('[name="patient_id"]').value;
            const amount = this.querySelector('input[name="amount"]').value;
            const paymentMethod = this.querySelector('select[name="payment_method"]').value;

            const treatmentId = this.querySelector('select[name="treatment_id"]').value;

            if (!patientId || !treatmentId || !amount || !paymentMethod) {
                e.preventDefault();
                alert('يرجى ملء جميع الحقول المطلوبة');
                return;
            }
            
            if (!(MoneyInput.value(this.querySelector('input[name="amount"]')) > 0)) {
                e.preventDefault();
                alert('المبلغ يجب أن يكون أكبر من صفر');
                return;
            }
        });
        
        // Patient search box over the patient select (payment form only)
        const patientSelect = document.getElementById('paymentPatientSelect');
        if (patientSelect) {
            const patientSearch = PatientSearch.attach(patientSelect, {
                inputId: 'paymentPatientSearch',
                inputClass: 'w-full p-3 pr-10 pl-10 border border-gray-300 rounded-lg focus:ring-2 focus:ring-green-500 focus:border-transparent'
            });

            // Load treatments if a patient is pre-selected, otherwise start typing right away
            if (patientSelect.value) {
                loadPatientTreatments(patientSelect.value);
            } else {
                patientSearch.input.focus();
            }
        }
    </script>
</body>
</html>