<?php
// خدمة ودفعتها لمن لا ملف له (إلصاق جسر، استشارة...): تُسجَّل علاجاً مكتملاً ومسدَّداً على ملف «زيارة عابرة»
// فتدخل في إيرادات العيادة والطبيب كأي دفعة.
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/treatment_helpers.php';

checkLogin('doctor');
$pdo = getDB()->getConnection();

const SERVICES = [ // [النص، نوع العلاج]
    'consultation' => ['استشارة', 'examination'],
    'recement'     => ['إلصاق جسر أو تاج', 'crown'],
    'filling'      => ['حشوة سريعة', 'filling'],
    'emergency'    => ['إسعاف / تسكين ألم', 'emergency'],
    'other'        => ['خدمة أخرى', 'examination'],
];
$doctors = $pdo->query("SELECT id, full_name FROM users WHERE role = 'doctor' AND is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_KEY_PAIR);
$error_message = '';
$field = fn($name, $max = 200) => mb_substr(trim(is_string($_POST[$name] ?? null) ? $_POST[$name] : ''), 0, $max);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $service = SERVICES[$field('service')] ?? null;
    $details = $field('details');
    $amount = round((float)parseMoney($field('amount')), 2);
    $method = $field('payment_method');
    $doctor = (int)$field('doctor_id');
    $token = $field('form_token', 64);

    if ($token !== '' && isset($_SESSION['walkin_tokens'][$token])) {
        header('Location: walkin.php'); // إعادة إرسال النموذج نفسه
        exit;
    }
    if (!$service) {
        $error_message = 'اختر الخدمة';
    } elseif ($field('service') === 'other' && $details === '') {
        $error_message = 'اكتب وصف الخدمة';
    } elseif ($amount <= 0 || $amount > 99999999.99) {
        $error_message = 'أدخل المبلغ';
    } elseif (!isset(PAYMENT_METHODS[$method])) {
        $error_message = 'اختر طريقة الدفع';
    } elseif (!isset($doctors[$doctor])) {
        $error_message = 'اختر الطبيب';
    } else {
        try {
            $patient_id = walkinPatientId($pdo);
            $text = $details !== '' ? "{$service[0]}: $details" : $service[0];
            $who = implode(' - ', array_filter([$field('name', 100), $field('phone', 25)]));
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO treatments (patient_id, treatment_date, treatment_type, diagnosis, treatment_details, cost,
                    notes, doctor_id, teeth_numbers, status, completed_at)
                    VALUES (?, CURDATE(), ?, ?, ?, ?, ?, ?, '[]', 'completed', NOW())")
                ->execute([$patient_id, $service[1], $text, $text, $amount, $who, $doctor]);
            addPayment([
                'patient_id' => $patient_id,
                'treatment_id' => $pdo->lastInsertId(),
                'amount' => $amount,
                'payment_method' => $method,
                'notes' => $who !== '' ? "$text ($who)" : $text,
            ]);
            $pdo->commit();
            if ($token !== '') $_SESSION['walkin_tokens'][$token] = true;
            $_SESSION['walkin_success'] = 'سُجلت دفعة ' . formatSyrianCurrency($amount) . ' ل.س مقابل ' . $service[0];
            header('Location: walkin.php');
            exit;
        } catch (PDOException | InvalidArgumentException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('walkin: ' . $e->getMessage());
            $error_message = 'تعذر حفظ الدفعة، حاول مجدداً';
        }
    }
}

$success_message = $_SESSION['walkin_success'] ?? '';
unset($_SESSION['walkin_success']);

$stmt = $pdo->prepare("SELECT pay.amount, pay.payment_date, pay.notes, u.full_name AS doctor_name, t.id AS treatment_id
    FROM payments pay
    JOIN patients p ON p.id = pay.patient_id
    JOIN treatments t ON t.id = pay.treatment_id
    JOIN users u ON u.id = t.doctor_id
    WHERE p.name = ? AND p.phone = ?
    ORDER BY pay.payment_date DESC, pay.id DESC LIMIT 20");
$stmt->execute([WALKIN_NAME, WALKIN_PHONE]);
$recent = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = 'دفعة بدون ملف مريض';
$pageIcon = 'fas fa-cash-register';
$pageSubtitle = 'استشارة أو خدمة سريعة لمن لا يحتاج ملفاً';
$currentPage = 'walkin';
$old = fn($name) => htmlspecialchars(is_string($_POST[$name] ?? null) ? $_POST[$name] : '');
$chosen_doctor = (int)($_POST['doctor_id'] ?? $_SESSION['user_id']);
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

    <main class="max-w-5xl mx-auto px-4 py-6 grid grid-cols-1 lg:grid-cols-5 gap-6 items-start">
        <form method="POST" class="edsm-card lg:col-span-3" id="walkinForm" style="padding: 20px;">
            <?php if ($success_message): ?>
                <p class="mb-4 p-3 rounded-lg bg-green-100 text-green-800 font-bold" role="status"><i class="fas fa-check-circle"></i> <?= htmlspecialchars($success_message) ?></p>
            <?php endif; ?>
            <?php if ($error_message): ?>
                <p class="mb-4 p-3 rounded-lg bg-red-100 text-red-800 font-bold" role="alert"><?= htmlspecialchars($error_message) ?></p>
            <?php endif; ?>
            <input type="hidden" name="form_token" value="<?= bin2hex(random_bytes(16)) ?>">

            <span class="edsm-label">الخدمة <span class="edsm-req">*</span></span>
            <div class="flex flex-wrap gap-2 mb-4">
                <?php foreach (SERVICES as $key => [$label]): ?>
                    <label class="border rounded-lg px-3 py-2 cursor-pointer bg-white font-bold text-sm">
                        <input type="radio" name="service" value="<?= $key ?>" required <?= ($_POST['service'] ?? '') === $key ? 'checked' : '' ?>> <?= $label ?>
                    </label>
                <?php endforeach; ?>
            </div>

            <label class="edsm-label" for="wDetails">تفاصيل</label>
            <input class="edsm-field mb-4" id="wDetails" name="details" maxlength="200" value="<?= $old('details') ?>" placeholder="مثال: إلصاق جسر ذهبي">

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="edsm-label" for="wAmount">المبلغ (ل.س) <span class="edsm-req">*</span></label>
                    <input class="edsm-field" id="wAmount" name="amount" inputmode="decimal" data-money dir="ltr" required value="<?= $old('amount') ?>">
                </div>
                <div>
                    <label class="edsm-label" for="wMethod">طريقة الدفع</label>
                    <select class="edsm-field" id="wMethod" name="payment_method">
                        <?php foreach (PAYMENT_METHODS as $value => $label): ?>
                            <option value="<?= $value ?>" <?= ($_POST['payment_method'] ?? '') === $value ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="edsm-label" for="wDoctor">الطبيب</label>
                    <select class="edsm-field" id="wDoctor" name="doctor_id">
                        <?php foreach ($doctors as $id => $name): ?>
                            <option value="<?= $id ?>" <?= $chosen_doctor === (int)$id ? 'selected' : '' ?>><?= htmlspecialchars($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="edsm-label" for="wName">اسم الزائر (اختياري)</label>
                    <input class="edsm-field" id="wName" name="name" maxlength="100" value="<?= $old('name') ?>">
                </div>
                <div>
                    <label class="edsm-label" for="wPhone">هاتفه (اختياري)</label>
                    <input class="edsm-field" id="wPhone" name="phone" type="tel" maxlength="25" dir="ltr" value="<?= $old('phone') ?>">
                </div>
            </div>
            <button type="submit" class="edsm-btn edsm-btn-navy edsm-btn-lg mt-5"><i class="fas fa-check"></i> تسجيل الدفعة</button>
        </form>

        <section class="edsm-card lg:col-span-2" style="padding: 20px;">
            <h3 class="edsm-card-title mb-3"><i class="fas fa-clock-rotate-left"></i> آخر الزيارات العابرة</h3>
            <?php if (!$recent): ?>
                <p class="text-gray-500 text-sm">لا توجد دفعات من هذا النوع بعد.</p>
            <?php endif; ?>
            <?php foreach ($recent as $row): ?>
                <a href="treatment_details.php?id=<?= (int)$row['treatment_id'] ?>" class="flex justify-between gap-3 py-2 border-b text-sm">
                    <span><b class="block text-gray-800"><?= htmlspecialchars($row['notes']) ?></b>
                        <small class="text-gray-500"><?= date('d/m/Y H:i', strtotime($row['payment_date'])) ?> · <?= htmlspecialchars($row['doctor_name']) ?></small></span>
                    <b class="edsm-num whitespace-nowrap"><?= number_format($row['amount']) ?></b>
                </a>
            <?php endforeach; ?>
        </section>
    </main>
    <script src="../assets/js/money-input.js"></script>
    <script>
        // منع النقر المزدوج
        document.getElementById('walkinForm').addEventListener('submit', function () {
            var button = this.querySelector('button[type="submit"]');
            setTimeout(function () { button.disabled = true; });
        });
    </script>
</body>
</html>
