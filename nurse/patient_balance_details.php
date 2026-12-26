<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

// الأرصدة والدفعات للطبيب فقط (غير متاحة لحساب السكرتيرة)
checkLogin('doctor');

// Set page variables for header
$pageTitle = 'تفاصيل الرصيد';
$pageIcon = 'fas fa-wallet';
$pageSubtitle = '';
$currentPage = 'patient_balance';

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

// التحقق من وجود معرف المريض
$patient_id = $_GET['id'] ?? 0;
if (!$patient_id) {
    header('Location: patient_balance.php');
    exit;
}

// جلب بيانات المريض
try {
    $stmt = $pdo->prepare("SELECT * FROM patients WHERE id = ? AND status = 'active'");
    $stmt->execute([$patient_id]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$patient) {
        header('Location: patient_balance.php');
        exit;
    }
    // Update page subtitle with patient name
    $pageSubtitle = htmlspecialchars($patient['name']);
} catch (PDOException $e) {
    $error_message = "خطأ في قاعدة البيانات: " . $e->getMessage();
    $patient = null;
}

// جلب تفاصيل العلاجات والدفعات
try {
    // جلب العلاجات مع المدفوع من تكلفة كل علاج
    $stmt = $pdo->prepare("
        SELECT t.*, COALESCE(tt.name_ar, t.treatment_type) AS type_name
        FROM treatments t
        LEFT JOIN treatment_types tt ON tt.code = t.treatment_type
        WHERE t.patient_id = ? AND t.cost IS NOT NULL AND t.cost > 0
        ORDER BY t.treatment_date DESC
    ");
    $stmt->execute([$patient_id]);
    $treatments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $paid_amounts = treatmentPaidAmounts($patient_id);
    foreach ($treatments as &$t) {
        $t['total_paid'] = $paid_amounts[$t['id']];
        $t['remaining_amount'] = $t['cost'] - $t['total_paid'];
    }
    unset($t);
    
    // جلب جميع الدفعات للمريض
    $stmt = $pdo->prepare("
        SELECT pay.*, COALESCE(tt.name_ar, t.treatment_type) AS type_name, t.treatment_date, u.full_name as created_by_name
        FROM payments pay
        LEFT JOIN treatments t ON pay.treatment_id = t.id
        LEFT JOIN treatment_types tt ON tt.code = t.treatment_type
        LEFT JOIN users u ON pay.created_by = u.id
        WHERE pay.patient_id = ?
        ORDER BY pay.payment_date DESC
    ");
    $stmt->execute([$patient_id]);
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // حساب الإحصائيات
    $total_cost = array_sum(array_column($treatments, 'cost'));
    $total_paid = array_sum(array_column($payments, 'amount'));
    $total_remaining = $total_cost - $total_paid;
    
} catch (PDOException $e) {
    $error_message = "خطأ في قاعدة البيانات: " . $e->getMessage();
    $treatments = [];
    $payments = [];
    $total_cost = $total_paid = $total_remaining = 0;
}
?>
<?php
$file_number = $patient ? str_pad($patient['id'], 6, '0', STR_PAD_LEFT) : '';
$money = fn($v) => number_format((float)$v, 2);
$due_class = $total_remaining > 0 ? 'is-due' : 'is-paid';
$paid_percent = $total_cost > 0 ? max(0, min(100, $total_paid / $total_cost * 100)) : 0;

if ($patient) {
    $pageTitleHtml = 'تفاصيل الرصيد: ' . htmlspecialchars($patient['name']) . ' <span class="edsm-title-meta">(رقم الملف: <span class="edsm-num">' . $file_number . '</span>)</span>';
    $pageSubtitle = 'تكاليف العلاجات والدفعات المسجلة';
    $pageHeadActions = '<button type="button" onclick="window.print()" class="pp-print no-print" title="طباعة التقرير أو حفظه PDF (Ctrl+P)">'
        . '<span class="pp-print-icon"><i class="fas fa-print"></i></span>'
        . '<span><strong>طباعة التقرير</strong><small>ورق A4 أو حفظ PDF</small></span></button>';
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تفاصيل الرصيد - عيادة الأسنان</title>
    <link href="../assets/vendor/tailwind-2.2.19.min.css" rel="stylesheet">
    <link href="../assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/patient-profile.css?v=<?= filemtime(__DIR__ . '/../assets/css/patient-profile.css') ?>" rel="stylesheet">
    <link href="../assets/css/patient-account-print.css?v=<?= filemtime(__DIR__ . '/../assets/css/patient-account-print.css') ?>" rel="stylesheet">
</head>
<body class="bg-gray-50 pp-body">

<?php include 'includes/role_header.php'; ?>

    <div class="pp-page max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        <?php if (isset($error_message)): ?>
            <div class="no-print bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded-lg mb-5">
                <i class="fas fa-exclamation-triangle ml-1"></i> <?= htmlspecialchars($error_message) ?>
            </div>
        <?php endif; ?>
        <?php if (isset($_GET['updated']) || isset($_GET['deleted'])): ?>
            <div class="no-print bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded-lg mb-5">
                <i class="fas fa-check-circle ml-1"></i> <?= isset($_GET['deleted']) ? 'تم حذف الدفعة' : 'تم حفظ التعديلات بنجاح' ?>
            </div>
        <?php endif; ?>

        <?php if (!$patient): ?>
            <div class="edsm-card edsm-empty">
                <div class="edsm-empty-icon"><i class="fas fa-user-times"></i></div>
                <p>لم يتم العثور على المريض المطلوب.</p>
                <a href="patient_balance.php" class="edsm-btn edsm-btn-lg">العودة لقائمة رصيد المرضى</a>
            </div>
        <?php else: ?>

        <?php $ppTitle = 'تقرير رصيد المريض'; include 'includes/print_letterhead.php'; ?>

        <div class="edsm-profile-grid pp-flow">
            <div class="edsm-profile-side">
                <section class="edsm-card edsm-pinfo pf-info">
                    <div class="edsm-pinfo-avatar"><?= patientAvatarSvg($patient['gender']) ?></div>
                    <h2 class="edsm-pinfo-name"><?= htmlspecialchars($patient['name']) ?></h2>
                    <dl class="edsm-pinfo-list">
                        <div><dt>رقم الملف:</dt><dd class="edsm-num"><?= $file_number ?></dd></div>
                        <div><dt>العمر:</dt><dd><?= $patient['age'] !== null && $patient['age'] !== '' ? (int)$patient['age'] . ' سنة' : '—' ?></dd></div>
                        <div><dt>الجنس:</dt><dd><?= $patient['gender'] === 'male' ? 'ذكر' : 'أنثى' ?></dd></div>
                        <div><dt>عدد الدفعات:</dt><dd class="edsm-num"><?= count($payments) ?></dd></div>
                    </dl>
                    <ul class="edsm-pinfo-contact">
                        <li><i class="fas fa-phone-alt"></i><a href="tel:<?= htmlspecialchars($patient['phone']) ?>" class="edsm-num" dir="ltr"><?= htmlspecialchars($patient['phone']) ?></a></li>
                    </ul>
                </section>

                <div class="edsm-card pf-actions no-print">
                    <a href="patient_balance.php?action=add_payment&amp;patient_id=<?= $patient['id'] ?>" class="edsm-btn edsm-btn-navy edsm-btn-lg w-full"><i class="fas fa-plus"></i> إضافة دفعة</a>
                    <div class="grid grid-cols-2 gap-3 mt-3">
                        <a href="patient_details.php?id=<?= $patient['id'] ?>" class="edsm-btn edsm-btn-ghost edsm-btn-lg"><i class="fas fa-user"></i> بيانات المريض</a>
                        <a href="../doctor/patient_profile.php?id=<?= $patient['id'] ?>" class="edsm-btn edsm-btn-ghost edsm-btn-lg"><i class="fas fa-file-medical"></i> الملف الطبي</a>
                    </div>
                </div>
            </div>

            <div class="edsm-profile-main">
                <section class="edsm-card pf-medical">
                    <h3 class="edsm-card-title" style="margin-bottom: 14px;"><i class="fas fa-wallet"></i> ملخص الرصيد (ليرة سورية)</h3>
                    <div class="edsm-money-grid">
                        <div class="edsm-money"><span>إجمالي التكلفة</span><strong class="edsm-num"><?= $money($total_cost) ?></strong></div>
                        <div class="edsm-money is-paid"><span>المبلغ المدفوع</span><strong class="edsm-num"><?= $money($total_paid) ?></strong></div>
                        <div class="edsm-money <?= $due_class ?>"><span><?= $total_remaining < 0 ? 'رصيد زائد للمريض' : 'الرصيد المتبقي' ?></span><strong class="edsm-num" dir="ltr"><?= $money($total_remaining) ?></strong></div>
                    </div>
                    <?php if ($total_cost > 0): ?>
                        <div class="pp-bar"><div><i style="width: <?= $paid_percent ?>%"></i></div><b class="edsm-num"><?= floor($paid_percent) ?>% مسدد</b></div>
                    <?php endif; ?>
                    <?php if ($total_remaining > 0): ?>
                        <div class="pp-alert is-red">
                            <i class="fas fa-exclamation-triangle"></i>
                            <span>مبلغ مستحق قدره <strong class="edsm-num"><?= $money($total_remaining) ?></strong> ليرة سورية.</span>
                            <a href="tel:<?= htmlspecialchars($patient['phone']) ?>" class="no-print"><i class="fas fa-phone-alt"></i> اتصال للتذكير</a>
                        </div>
                    <?php elseif ($total_remaining < 0): ?>
                        <div class="pp-alert">
                            <i class="fas fa-info-circle"></i>
                            <span>دفع المريض مبلغاً زائداً قدره <strong class="edsm-num"><?= $money(abs($total_remaining)) ?></strong> ليرة سورية، يمكن استخدامه لعلاجات لاحقة أو إرجاعه.</span>
                        </div>
                    <?php elseif ($total_cost > 0): ?>
                        <div class="pp-alert is-green"><i class="fas fa-check-circle"></i><span>جميع المبالغ مسددة بالكامل.</span></div>
                    <?php endif; ?>
                </section>

                <section class="edsm-card pf-record">
                    <h3 class="edsm-card-title" style="margin-bottom: 12px;"><i class="fas fa-tooth"></i> تكاليف العلاجات</h3>
                    <?php if (empty($treatments)): ?>
                        <div class="edsm-empty"><div class="edsm-empty-icon"><i class="fas fa-file-medical"></i></div><p>لا توجد علاجات لها تكلفة</p></div>
                    <?php else: ?>
                        <div class="pp-items">
                            <?php foreach ($treatments as $treatment): ?>
                                <?php $percent = max(0, min(100, $treatment['total_paid'] / $treatment['cost'] * 100)); ?>
                                <article class="pp-item">
                                    <header>
                                        <strong><?= htmlspecialchars($treatment['type_name']) ?></strong>
                                        <span class="edsm-num"><?= date('d/m/Y', strtotime($treatment['treatment_date'])) ?></span>
                                    </header>
                                    <dl>
                                        <div><dt>التكلفة</dt><dd class="edsm-num"><?= $money($treatment['cost']) ?></dd></div>
                                        <div class="is-paid"><dt>المدفوع</dt><dd class="edsm-num"><?= $money($treatment['total_paid']) ?></dd></div>
                                        <div class="<?= $treatment['remaining_amount'] > 0 ? 'is-due' : 'is-paid' ?>"><dt>المتبقي</dt><dd class="edsm-num" dir="ltr"><?= $money($treatment['remaining_amount']) ?></dd></div>
                                    </dl>
                                    <div class="pp-bar"><div><i style="width: <?= $percent ?>%"></i></div><b class="edsm-num"><?= floor($percent) ?>%</b></div>
                                    <?php if ($treatment['diagnosis']): ?>
                                        <p><strong>التشخيص:</strong> <?= htmlspecialchars($treatment['diagnosis']) ?></p>
                                    <?php endif; ?>
                                    <?php if ((string)($treatment['agreed_cost_note'] ?? '') !== ''): ?>
                                        <p class="is-note"><i class="fas fa-handshake"></i> <strong>الكلفة المتفق عليها (إعادة التأهيل):</strong> <?= nl2br(htmlspecialchars($treatment['agreed_cost_note'])) ?></p>
                                    <?php endif; ?>
                                    <footer class="no-print">
                                        <?php if ($treatment['remaining_amount'] > 0): ?>
                                            <a href="patient_balance.php?action=add_payment&amp;patient_id=<?= $patient['id'] ?>&amp;treatment_id=<?= $treatment['id'] ?>" class="edsm-btn"><i class="fas fa-plus"></i> دفع لهذا العلاج</a>
                                        <?php endif; ?>
                                        <a href="../doctor/treatments.php?action=edit&amp;id=<?= $treatment['id'] ?>&amp;back=balance" class="edsm-btn edsm-btn-ghost"><i class="fas fa-pen"></i> تعديل العلاج والسعر</a>
                                    </footer>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="edsm-card pf-record">
                    <h3 class="edsm-card-title" style="margin-bottom: 12px;"><i class="fas fa-history"></i> سجل الدفعات</h3>
                    <?php if (empty($payments)): ?>
                        <div class="edsm-empty"><div class="edsm-empty-icon"><i class="fas fa-money-bill"></i></div><p>لا توجد دفعات مسجلة</p></div>
                    <?php else: ?>
                        <div class="edsm-table-wrap">
                            <table class="edsm-table">
                                <thead><tr><th>التاريخ</th><th>المبلغ</th><th>الطريقة</th><th>العلاج</th><th>الإيصال</th><th class="text-center no-print">تعديل</th></tr></thead>
                                <tbody>
                                    <?php foreach ($payments as $payment): ?>
                                        <tr>
                                            <td class="edsm-num whitespace-nowrap"><?= date('d/m/Y H:i', strtotime($payment['payment_date'])) ?></td>
                                            <td class="edsm-num whitespace-nowrap font-bold text-green-700"><?= $money($payment['amount']) ?></td>
                                            <td class="whitespace-nowrap"><?= htmlspecialchars(PAYMENT_METHODS[$payment['payment_method']] ?? $payment['payment_method']) ?></td>
                                            <td><?= $payment['type_name'] ? htmlspecialchars($payment['type_name']) . ' <span class="text-xs text-gray-500 edsm-num">' . date('d/m/Y', strtotime($payment['treatment_date'])) . '</span>' : '<span class="text-gray-500">دفعة عامة</span>' ?></td>
                                            <td class="edsm-num"><?= $payment['receipt_number'] ? htmlspecialchars($payment['receipt_number']) : '—' ?></td>
                                            <td class="text-center no-print">
                                                <?php if (canEditPayment($payment)): ?>
                                                    <a href="patient_balance.php?action=edit_payment&amp;payment_id=<?= $payment['id'] ?>" class="edsm-icon-action is-blue" title="تعديل الدفعة" aria-label="تعديل الدفعة"><i class="far fa-pen-to-square"></i></a>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php if ($payment['notes']): ?>
                                            <tr class="edsm-note-line"><td colspan="6"><div class="edsm-row-note"><i class="far fa-sticky-note"></i><?= htmlspecialchars($payment['notes']) ?></div></td></tr>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        </div>

        <div class="pp-signature"><div>توقيع المحاسب</div><div>ختم العيادة</div></div>

        <?php endif; ?>
    </div>
</body>
</html>
