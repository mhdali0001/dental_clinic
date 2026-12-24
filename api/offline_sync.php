<?php
// استقبال الإدخالات المحفوظة على الجهاز أثناء انقطاع الإنترنت (offline.html + assets/js/pwa.js)
// إدخال واحد في كل طلب: {id, type: patient|appointment|waiting, date: يوم الإدخال, data: {...}}
// رقم الإدخال (id) يُسجَّل في offline_sync، فإعادة إرساله لا تضيفه مرتين.
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply($code, $body) {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

class Rejected extends Exception {}

if (!sessionUserActive()) reply(401, ['ok' => false, 'error' => 'سجّل الدخول لإرسال البيانات']);
// الترويسة الخاصة لا يستطيع موقع آخر إرسالها باسم المستخدم (CSRF)
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_SERVER['HTTP_X_EDSM_OFFLINE'] ?? '') !== '1') {
    reply(400, ['ok' => false, 'error' => 'طلب غير صالح']);
}
if (!in_array($_SESSION['user_role'], ['nurse', 'doctor'], true)) {
    reply(403, ['ok' => false, 'error' => 'هذا الحساب لا يملك صلاحية الإدخال']);
}

$in = json_decode(file_get_contents('php://input'), true);
$id = is_array($in) && is_string($in['id'] ?? null) ? $in['id'] : '';
$type = $in['type'] ?? '';
if (!preg_match('/^[a-z0-9-]{16,36}$/D', $id) || !in_array($type, ['patient', 'appointment', 'waiting'], true) || !is_array($in['data'] ?? null)) {
    reply(400, ['ok' => false, 'error' => 'طلب غير صالح']);
}

// حقل نصي من الإدخال
$field = function ($name, $max = 2000) use ($in) {
    $value = $in['data'][$name] ?? '';
    return is_scalar($value) ? mb_substr(trim((string)$value), 0, $max) : '';
};
$isDate = fn($v) => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
$entered = is_string($in['date'] ?? null) && $isDate($in['date']) && $in['date'] <= date('Y-m-d') ? $in['date'] : date('Y-m-d');

$pdo = getDB()->getConnection();
$user = $_SESSION['user_id'];

// المريض المقصود بالموعد أو الانتظار: يطابق الاسم والهاتف معاً (قد يشترك أفراد العائلة برقم واحد)
$findPatient = function () use ($pdo, $field) {
    $name = $field('name', 100);
    $phone = normalizePhone($field('phone', 25));
    if ($name === '' || $phone === null) throw new Rejected('أدخل اسم المريض ورقم هاتفه');
    $stmt = $pdo->prepare("SELECT id, name FROM patients WHERE phone = ? AND status = 'active' ORDER BY id DESC");
    $stmt->execute([$phone]);
    $same = $stmt->fetchAll();
    foreach ($same as $patient) {
        if (mb_strtolower(trim($patient['name'])) === mb_strtolower($name)) return (int)$patient['id'];
    }
    throw new Rejected($same
        ? 'الرقم مسجل باسم: ' . implode('، ', array_column($same, 'name')) . '. صحّح الاسم أو أضف المريض أولاً'
        : 'لا يوجد مريض بهذا الرقم. أضفه كمريض جديد أولاً');
};

try {
    // خارج المعاملة: إنشاء الجدول يُنهيها
    $pdo->exec("CREATE TABLE IF NOT EXISTS offline_sync (
        client_id VARCHAR(36) NOT NULL PRIMARY KEY,
        user_id INT NOT NULL,
        type VARCHAR(20) NOT NULL,
        record_id INT DEFAULT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO offline_sync (client_id, user_id, type) VALUES (?, ?, ?)")->execute([$id, $user, $type]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) != 1062) throw $e;
        $pdo->rollBack();
        reply(200, ['ok' => true, 'note' => 'أُرسل من قبل']);
    }

    $note = '';
    if ($type === 'patient') {
        $data = ['phone' => $field('phone', 25), 'emergency_contact' => $field('emergency_contact', 25)];
        if ($error = normalizePatientPhones($data)) throw new Rejected($error);
        $name = $field('name', 100);
        $gender = $field('gender');
        $birth = $field('date_of_birth');
        $age = $field('age') === '' ? null : (int)latinDigits($field('age'));
        if ($name === '') throw new Rejected('اسم المريض مطلوب');
        if (!in_array($gender, ['male', 'female'], true)) throw new Rejected('اختر الجنس');
        if ($birth !== '' && (!$isDate($birth) || $birth > date('Y-m-d'))) throw new Rejected('تاريخ الميلاد غير صالح');
        if ($age !== null && ($age < 1 || $age > 150)) throw new Rejected('العمر غير صالح');

        $stmt = $pdo->prepare("SELECT id FROM patients WHERE name = ? AND phone = ? AND status = 'active'");
        $stmt->execute([$name, $data['phone']]);
        if ($record = $stmt->fetchColumn()) {
            $note = 'المريض مسجل من قبل';
        } else {
            $birthday = null;
            if ($birth !== '') {
                $next = new DateTime(date('Y') . substr($birth, 4));
                if ($next < new DateTime('today')) $next->modify('+1 year');
                $birthday = $next->format('Y-m-d');
            }
            $pdo->prepare("INSERT INTO patients (name, phone, age, gender, date_of_birth, address, email, emergency_contact,
                    medical_history, allergies, blood_type, next_birthday_followup, registration_date, status, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, '', ?, ?, '', '', ?, ?, 'active', ?)")
                ->execute([$name, $data['phone'], $age, $gender, $birth ?: null, $field('address'), $data['emergency_contact'],
                    $field('medical_history'), $birthday, $entered, $user]);
            $record = $pdo->lastInsertId();
            if ($birthday) {
                $pdo->prepare("INSERT INTO follow_ups (patient_id, follow_up_type, follow_up_date, follow_up_reason, priority, created_by)
                        VALUES (?, 'birthday', ?, 'متابعة عيد الميلاد السنوية - فحص وقائي', 'normal', ?)")
                    ->execute([$record, $birthday, $user]);
            }
            logActivity($user, 'create', 'patients', $record, "إضافة مريض أُدخل دون اتصال: $name");
        }
    } elseif ($type === 'appointment') {
        $patient = $findPatient();
        $date = $field('appointment_date');
        $time = substr($field('appointment_time'), 0, 5);
        $duration = (int)$field('estimated_duration') ?: 30;
        $treatment = $field('treatment_type', 100);
        if (!$isDate($date) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time)) throw new Rejected('اختر يوم ووقت الموعد');
        if ($date < date('Y-m-d')) throw new Rejected('تاريخ الموعد مضى');
        if ($treatment === '') throw new Rejected('اختر الإجراء');
        if ($duration < 5 || $duration > 480) throw new Rejected('مدة الموعد غير صالحة');
        if (checkAppointmentConflict($date, "$time:00", $duration)) throw new Rejected('يوجد موعد آخر يتعارض مع هذا الوقت');
        $pdo->prepare("INSERT INTO appointments (patient_id, appointment_date, appointment_time, treatment_type,
                estimated_duration, notes, status, created_by) VALUES (?, ?, ?, ?, ?, ?, 'scheduled', ?)")
            ->execute([$patient, $date, "$time:00", $treatment, $duration, $field('notes'), $user]);
        $record = $pdo->lastInsertId();
        logActivity($user, 'create', 'appointments', $record, 'حجز موعد أُدخل دون اتصال');
    } else {
        $patient = $findPatient();
        $priority = $field('priority') ?: 'normal';
        if (!in_array($priority, ['normal', 'urgent', 'emergency'], true)) throw new Rejected('الأولوية غير صالحة');
        // قائمة الانتظار خاصة بيومها
        if ($entered !== date('Y-m-d')) throw new Rejected('أُدخل في يوم سابق، احذفه أو أضف المريض من جديد');
        $stmt = $pdo->prepare("SELECT id FROM waiting_list WHERE patient_id = ? AND status = 'waiting'");
        $stmt->execute([$patient]);
        if ($record = $stmt->fetchColumn()) {
            $note = 'المريض في القائمة من قبل';
        } else {
            $pdo->prepare("INSERT INTO waiting_list (patient_id, priority, notes, arrival_time, status) VALUES (?, ?, ?, NOW(), 'waiting')")
                ->execute([$patient, $priority, $field('notes')]);
            $record = $pdo->lastInsertId();
        }
    }

    $pdo->prepare("UPDATE offline_sync SET record_id = ? WHERE client_id = ?")->execute([$record, $id]);
    $pdo->commit();
    reply(200, ['ok' => true, 'note' => $note]);
} catch (Rejected $e) {
    $pdo->rollBack();
    reply(422, ['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('offline_sync: ' . $e->getMessage());
    reply(500, ['ok' => false, 'error' => 'خطأ في الخادم، سيُعاد الإرسال لاحقاً']);
}
