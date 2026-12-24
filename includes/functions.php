<?php
// المستخدم المسجل ما زال مفعّلاً؟ المعطَّل أو المحذوف تنتهي جلسته، وتغيير الدور يسري فورًا
function sessionUserActive() {
    if (!isset($_SESSION['user_id'])) return false;
    $user = getDB()->selectOne("SELECT role FROM users WHERE id = ? AND is_active = 1", [$_SESSION['user_id']]);
    if (!$user) {
        $_SESSION = [];
        return false;
    }
    $_SESSION['user_role'] = $user['role'];
    return true;
}

// دالة للتحقق من تسجيل الدخول
// $requiredRole: دور واحد ('nurse') أو عدة أدوار (['nurse', 'doctor'])
function checkLogin($requiredRole = null) {
    if (!sessionUserActive()) {
        header('Location: ../index.php');
        exit;
    }

    if ($requiredRole && !in_array($_SESSION['user_role'] ?? '', (array)$requiredRole, true)) {
        header('Location: ../index.php');
        exit;
    }
}

// دالة لتسجيل الأنشطة
function logActivity($userId, $action, $tableName = null, $recordId = null, $description = null) {
    $db = getDB();
    $query = "INSERT INTO activity_log (user_id, action, table_name, record_id, description, ip_address) 
              VALUES (?, ?, ?, ?, ?, ?)";
    
    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    return $db->execute($query, [$userId, $action, $tableName, $recordId, $description, $ipAddress]);
}

// توحيد تاريخ إكمال مرحلة العلاج إلى Y-m-d
// يقبل Y-m-d وكذلك الصيغة المحلية القديمة مثل "٤‏/١‏/٢٠٢٦" (يوم/شهر/سنة بأرقام عربية)
function normalizeStageDate($value) {
    if (!is_string($value) || trim($value) === '') {
        return null;
    }

    // أرقام عربية وفارسية -> لاتينية، وحذف علامات الاتجاه
    $value = strtr($value, [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ]);
    $value = trim(preg_replace('/[\x{200E}\x{200F}\x{061C}\x{202A}-\x{202E}\s]+/u', '', $value));

    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $value, $m)) {
        [$year, $month, $day] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } elseif (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})$#', $value, $m)) {
        [$day, $month, $year] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } else {
        return null;
    }

    return checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
}

// دالة لتنسيق التاريخ
function formatDate($date, $format = 'Y-m-d') {
    if (!$date) return '';
    
    $dateObj = new DateTime($date);
    
    switch ($format) {
        case 'arabic':
            $months = [
                1 => 'يناير', 2 => 'فبراير', 3 => 'مارس', 4 => 'أبريل',
                5 => 'مايو', 6 => 'يونيو', 7 => 'يوليو', 8 => 'أغسطس',
                9 => 'سبتمبر', 10 => 'أكتوبر', 11 => 'نوفمبر', 12 => 'ديسمبر'
            ];
            
            $day = $dateObj->format('d');
            $month = $months[(int)$dateObj->format('m')];
            $year = $dateObj->format('Y');
            
            return "$day $month $year";
            
        case 'short':
            return $dateObj->format('d/m/Y');
            
        default:
            return $dateObj->format($format);
    }
}

// دالة لتنسيق الوقت
function formatTime($time) {
    if (!$time) return '';
    
    $timeObj = new DateTime($time);
    return $timeObj->format('H:i');
}

// دالة لحساب العمر
function calculateAge($birthDate) {
    if (!$birthDate) return '';
    
    $birth = new DateTime($birthDate);
    $today = new DateTime();
    
    return $today->diff($birth)->y;
}

// دالة لتنظيف البيانات
function sanitizeInput($data) {
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data);
    return $data;
}

// الأرقام العربية (٠-٩) ← لاتينية
function latinDigits($value) {
    return strtr((string)$value, array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], array_map('strval', range(0, 9))));
}

// رقم هاتف محلي (09xxxxxxxx أو أرضي) أو أجنبي مع رمز الدولة (+49... أو 0049...)، أو null إن لم يكن صالحاً.
// يُخزَّن أرقاماً متصلة ليجده البحث، وتُحوَّل 00 الدولية إلى +. نفس قواعد PatientForm.normalizePhone في assets/js/patient-form.js
function normalizePhone($value) {
    $phone = preg_replace('/[\s\-().\/\p{Cf}]+/u', '', latinDigits($value));
    $phone = preg_replace('/^00/', '+', (string)$phone);
    return preg_match('/^(\+[1-9][0-9]{6,14}|09[0-9]{8}|(?!09)[0-9]{6,15})$/', $phone) ? $phone : null;
}

const PHONE_ERROR = "رقم الهاتف غير صالح: 10 أرقام تبدأ بـ 09، أو رقم أجنبي مع رمز الدولة مثل \u{200E}+4915123456789";

// توحيد هاتف المريض وهاتف الطوارئ في بيانات النموذج؛ تعيد رسالة الخطأ أو نصاً فارغاً
function normalizePatientPhones(array &$data) {
    $phone = normalizePhone($data['phone'] ?? '');
    if ($phone === null) {
        return PHONE_ERROR;
    }
    $emergency = trim((string)($data['emergency_contact'] ?? ''));
    if ($emergency !== '' && ($emergency = normalizePhone($emergency)) === null) {
        return 'رقم هاتف الطوارئ غير صالح';
    }
    $data['phone'] = $phone;
    $data['emergency_contact'] = $emergency;
    return '';
}

// دالة للتحقق من صحة البريد الإلكتروني
function validateEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

// دالة لإنشاء كلمة مرور آمنة
function generateSecurePassword($length = 12) {
    $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!@#$%^&*';
    return substr(str_shuffle($chars), 0, $length);
}

// دالة لتشفير كلمة المرور
function hashPassword($password) {
    return password_hash($password, PASSWORD_DEFAULT);
}

// دالة للحصول على إحصائيات العيادة
function getClinicStats() {
    $db = getDB();
    
    $stats = [];
    
    // عدد المرضى اليوم
    $query = "SELECT COUNT(*) as count FROM appointments WHERE appointment_date = CURDATE()";
    $result = $db->selectOne($query);
    $stats['today_patients'] = $result['count'] ?? 0;
    
    // المواعيد المنجزة اليوم
    $query = "SELECT COUNT(*) as count FROM appointments 
              WHERE appointment_date = CURDATE() AND status = 'completed'";
    $result = $db->selectOne($query);
    $stats['completed_appointments'] = $result['count'] ?? 0;
    
    // المرضى في الانتظار
    $query = "SELECT COUNT(*) as count FROM waiting_list WHERE status = 'waiting'";
    $result = $db->selectOne($query);
    $stats['waiting_patients'] = $result['count'] ?? 0;
    
    // إجمالي المرضى - بدون فلترة status
    $query = "SELECT COUNT(*) as count FROM patients";
    $result = $db->selectOne($query);
    $stats['total_patients'] = $result['count'] ?? 0;
    
    return $stats;
}

// دالة للحصول على الأنشطة الأخيرة
function getRecentActivities($limit = 5) {
    $db = getDB();
    
    $query = "SELECT al.*, u.full_name as user_name 
              FROM activity_log al 
              JOIN users u ON al.user_id = u.id 
              ORDER BY al.created_at DESC 
              LIMIT ?";
    
    return $db->select($query, [$limit]);
}

// دالة للحصول على المواعيد القادمة
function getUpcomingAppointments($limit = 5) {
    $db = getDB();
    
    $query = "SELECT a.*, p.name as patient_name 
              FROM appointments a 
              JOIN patients p ON a.patient_id = p.id 
              WHERE a.appointment_date >= CURDATE() 
              AND a.status IN ('scheduled', 'confirmed') 
              ORDER BY a.appointment_date, a.appointment_time 
              LIMIT ?";
    
    return $db->select($query, [$limit]);
}

// دالة للبحث عن المرضى - بدون فلترة status
function searchPatients($searchTerm, $limit = 50) {
    $db = getDB();
    
    $searchTerm = "%$searchTerm%";
    
    $query = "SELECT * FROM patients 
              WHERE (name LIKE ? OR phone LIKE ?) 
              ORDER BY name 
              LIMIT ?";
    
    return $db->select($query, [$searchTerm, $searchTerm, $limit]);
}

// دالة لإضافة مريض جديد - بدون حقل status
function addPatient($data) {
    $db = getDB();
    
    $query = "INSERT INTO patients (name, phone, age, gender, address, email, emergency_contact, 
              medical_history, allergies, blood_type, registration_date, created_by) 
              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?)";
    
    $params = [
        $data['name'],
        $data['phone'],
        $data['age'],
        $data['gender'],
        $data['address'] ?? null,
        $data['email'] ?? null,
        $data['emergency_contact'] ?? null,
        $data['medical_history'] ?? null,
        $data['allergies'] ?? null,
        $data['blood_type'] ?? null,
        $_SESSION['user_id']
    ];
    
    if ($db->execute($query, $params)) {
        $patientId = $db->lastInsertId();
        logActivity($_SESSION['user_id'], 'create', 'patients', $patientId, "تم إضافة مريض جديد: {$data['name']}");
        return $patientId;
    }
    
    return false;
}

// دالة لإضافة موعد جديد
function addAppointment($data) {
    $db = getDB();
    
    $query = "INSERT INTO appointments (patient_id, appointment_date, appointment_time, 
              treatment_type, status, notes, estimated_duration, created_by) 
              VALUES (?, ?, ?, ?, 'scheduled', ?, ?, ?)";
    
    $params = [
        $data['patient_id'],
        $data['appointment_date'],
        $data['appointment_time'],
        $data['treatment_type'],
        $data['notes'] ?? null,
        $data['estimated_duration'] ?? 30,
        $_SESSION['user_id']
    ];
    
    if ($db->execute($query, $params)) {
        $appointmentId = $db->lastInsertId();
        
        // إضافة المريض لقائمة الانتظار إذا كان الموعد لليوم
        if ($data['appointment_date'] == date('Y-m-d')) {
            addToWaitingList($data['patient_id'], $appointmentId);
        }
        
        logActivity($_SESSION['user_id'], 'create', 'appointments', $appointmentId, "تم حجز موعد جديد");
        return $appointmentId;
    }
    
    return false;
}

// دالة لإضافة مريض لقائمة الانتظار
function addToWaitingList($patientId, $appointmentId = null, $priority = 'normal') {
    $db = getDB();
    
    // التحقق من وجود المريض في قائمة الانتظار
    $existingQuery = "SELECT id FROM waiting_list 
                      WHERE patient_id = ? AND status = 'waiting'";
    $existing = $db->selectOne($existingQuery, [$patientId]);
    
    if (!$existing) {
        $query = "INSERT INTO waiting_list (patient_id, appointment_id, priority, arrival_time) 
                  VALUES (?, ?, ?, NOW())";
        
        return $db->execute($query, [$patientId, $appointmentId, $priority]);
    }
    
    return false;
}

// دالة لإضافة علاج جديد
function addTreatment($data) {
    $db = getDB();
    
    $query = "INSERT INTO treatments (patient_id, appointment_id, treatment_date, treatment_type,
              symptoms, diagnosis, treatment_details, medications, cost, next_appointment_date, 
              notes, doctor_id) 
              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    
    // Handle appointment_id properly - convert empty string to null
    $appointment_id = !empty($data['appointment_id']) ? $data['appointment_id'] : null;
    
    $params = [
        $data['patient_id'],
        $appointment_id,
        $data['treatment_date'],
        $data['treatment_type'],
        $data['symptoms'] ?? null,
        $data['diagnosis'],
        $data['treatment_details'],
        $data['medications'] ?? null,
        $data['cost'] ?? null,
        $data['next_appointment_date'] ?? null,
        $data['notes'] ?? null,
        $_SESSION['user_id']
    ];
    
    if ($db->execute($query, $params)) {
        $treatmentId = $db->lastInsertId();
        updatePatientPaymentStatuses($data['patient_id']);
        
        // تحديث تاريخ آخر زيارة للمريض
        $updatePatientQuery = "UPDATE patients SET last_visit_date = ? WHERE id = ?";
        $db->execute($updatePatientQuery, [$data['treatment_date'], $data['patient_id']]);
        
        // إذا كان هناك موعد مرتبط، تحديث حالته
        if ($data['appointment_id']) {
            $updateAppointmentQuery = "UPDATE appointments SET status = 'completed' WHERE id = ?";
            $db->execute($updateAppointmentQuery, [$data['appointment_id']]);
        }
        
        logActivity($_SESSION['user_id'], 'create', 'treatments', $treatmentId, "تم إضافة علاج جديد");
        return $treatmentId;
    }
    
    return false;
}

// حذف علاج نهائياً (مع مراحله) وإلغاء متابعاته المعلّقة، ويعيد معرّف المريض
// يحذفه الطبيب المعالج فقط، ولا يُحذف علاج له دفعات لأن قاعدة البيانات تحذفها معه (payments ON DELETE CASCADE)
function deleteTreatment($treatmentId) {
    $pdo = getDB()->getConnection();
    $pdo->beginTransaction();
    try {
        // القفل يمنع تسجيل دفعة على العلاج أثناء حذفه
        $stmt = $pdo->prepare("SELECT patient_id, doctor_id, treatment_type, treatment_date, cost FROM treatments WHERE id = ? FOR UPDATE");
        $stmt->execute([$treatmentId]);
        $treatment = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$treatment) {
            throw new InvalidArgumentException('العلاج غير موجود');
        }
        if ((int)$treatment['doctor_id'] !== (int)$_SESSION['user_id']) {
            throw new InvalidArgumentException('لا يحذف العلاج إلا الطبيب المعالج');
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) AS count, SUM(amount) AS total FROM payments WHERE treatment_id = ?");
        $stmt->execute([$treatmentId]);
        $payments = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($payments['count'] > 0) {
            throw new InvalidArgumentException('لا يمكن حذف العلاج لأن عليه دفعات بمجموع ' . formatSyrianCurrency($payments['total'])
                . ' ل.س. عدّل الدفعة وانقلها إلى علاج آخر للمريض أولاً');
        }

        $pdo->prepare("UPDATE follow_ups SET status = 'cancelled' WHERE treatment_id = ? AND status IN ('pending', 'rescheduled')")->execute([$treatmentId]);
        $pdo->prepare("DELETE FROM treatments WHERE id = ?")->execute([$treatmentId]);

        updatePatientPaymentStatuses($treatment['patient_id']);
        logActivity($_SESSION['user_id'], 'delete', 'treatments', $treatmentId,
                   "تم حذف علاج {$treatment['treatment_type']} بتاريخ {$treatment['treatment_date']} وتكلفته " . (float)$treatment['cost'] . " ليرة سورية (المريض رقم {$treatment['patient_id']})");
        $pdo->commit();
        return (int)$treatment['patient_id'];
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// دالة للحصول على تاريخ علاجات المريض
function getPatientTreatments($patientId) {
    $db = getDB();

    $query = "SELECT t.*, u.full_name as doctor_name,
                     0 as total_paid
              FROM treatments t
              LEFT JOIN users u ON t.doctor_id = u.id
              WHERE t.patient_id = ?
              ORDER BY t.treatment_date DESC";

    $treatments = $db->select($query, [$patientId]) ?: [];
    $paid = treatmentPaidAmounts($patientId);
    foreach ($treatments as &$t) {
        $t['total_paid'] = $paid[$t['id']];
    }
    return $treatments;
}

// دالة للحصول على معلومات المريض مع آخر علاج
function getPatientDetails($patientId) {
    $db = getDB();
    
    $query = "SELECT p.*, 
              (SELECT treatment_date FROM treatments 
               WHERE patient_id = p.id 
               ORDER BY treatment_date DESC LIMIT 1) as last_treatment_date
              FROM patients p 
              WHERE p.id = ?";
    
    return $db->selectOne($query, [$patientId]);
}

// دالة للحصول على مواعيد اليوم
function getTodayAppointments() {
    $db = getDB();
    
    $query = "SELECT a.*, p.name as patient_name, p.phone as patient_phone
              FROM appointments a 
              JOIN patients p ON a.patient_id = p.id 
              WHERE a.appointment_date = CURDATE() 
              ORDER BY a.appointment_time";
    
    return $db->select($query);
}

// دالة للحصول على قائمة الانتظار
function getWaitingList() {
    $db = getDB();
    
    $query = "SELECT w.*, p.name as patient_name, p.phone as patient_phone, p.age as patient_age, p.gender as patient_gender,
              a.treatment_type, a.appointment_time
              FROM waiting_list w
              JOIN patients p ON w.patient_id = p.id
              LEFT JOIN appointments a ON w.appointment_id = a.id
              WHERE w.status = 'waiting'
              ORDER BY CASE w.priority 
                         WHEN 'emergency' THEN 1 
                         WHEN 'urgent' THEN 2 
                         WHEN 'normal' THEN 3 
                         ELSE 4 
                       END, w.arrival_time";
    
    return $db->select($query);
}

// دالة لتحديث حالة المريض في قائمة الانتظار
function updateWaitingListStatus($waitingId, $status) {
    $db = getDB();
    
    $query = "UPDATE waiting_list SET status = ? WHERE id = ?";
    return $db->execute($query, [$status, $waitingId]);
}

// دالة لتحديث حالة الموعد
function updateAppointmentStatus($appointmentId, $status) {
    $db = getDB();
    
    $query = "UPDATE appointments SET status = ? WHERE id = ?";
    return $db->execute($query, [$status, $appointmentId]);
}

// دالة لحذف المريض من قائمة الانتظار
function removeFromWaitingList($patientId) {
    $db = getDB();
    
    $query = "UPDATE waiting_list SET status = 'completed' 
              WHERE patient_id = ? AND status = 'waiting'";
    return $db->execute($query, [$patientId]);
}

// دالة للتحقق من تضارب المواعيد
function checkAppointmentConflict($date, $time, $duration = 30, $excludeId = null) {
    $db = getDB();
    
    $endTime = date('H:i:s', strtotime($time) + ($duration * 60));
    
    $query = "SELECT COUNT(*) as count FROM appointments 
              WHERE appointment_date = ? 
              AND status IN ('scheduled', 'confirmed')
              AND appointment_time < ?
              AND ADDTIME(appointment_time, SEC_TO_TIME(COALESCE(estimated_duration, 30) * 60)) > ?";
    
    $params = [$date, $endTime, $time];
    
    if ($excludeId) {
        $query .= " AND id != ?";
        $params[] = $excludeId;
    }
    
    $result = $db->selectOne($query, $params);
    return $result['count'] > 0;
}

// دالة للحصول على المرضى مع البحث والترقيم - بدون فلترة status
function getPatientsList($search = '', $page = 1, $perPage = 20) {
    $db = getDB();
    
    $offset = ($page - 1) * $perPage;
    $searchTerm = "%$search%";
    
    $whereClause = "";
    $params = [];
    
    if ($search) {
        $whereClause = "WHERE (p.name LIKE ? OR p.phone LIKE ?)";
        $params = [$searchTerm, $searchTerm];
    }
    
    $query = "SELECT p.*, 
              (SELECT COUNT(*) FROM treatments t WHERE t.patient_id = p.id) as treatment_count
              FROM patients p 
              $whereClause 
              ORDER BY p.name 
              LIMIT ? OFFSET ?";
    
    $params[] = $perPage;
    $params[] = $offset;
    
    $patients = $db->select($query, $params);
    
    // الحصول على العدد الكلي للمرضى
    $countQuery = "SELECT COUNT(*) as total FROM patients p $whereClause";
    $countParams = $search ? [$searchTerm, $searchTerm] : [];
    $totalResult = $db->selectOne($countQuery, $countParams);
    $total = $totalResult['total'];
    
    return [
        'patients' => $patients,
        'total' => $total,
        'pages' => ceil($total / $perPage),
        'current_page' => $page
    ];
}

// المدفوع من تكلفة كل علاج لمريض أو عدة مرضى: [معرّف العلاج => المبلغ]
// تُخصم الدفعة من المستحق على علاجها أولاً، ثم يُخصم ما زاد عن تكلفته (والدفعات القديمة غير المرتبطة بعلاج)
// من المستحق على بقية علاجات المريض (الأقدم أولاً). وما يبقى بعد ذلك رصيد زائد للمريض.
// بذلك يساوي مجموع المتبقي على العلاجات دائماً الرصيد المستحق على المريض.
function treatmentPaidAmounts($patientIds) {
    $patientIds = array_unique(array_map('intval', (array)$patientIds));
    if (!$patientIds) {
        return [];
    }
    $pdo = getDB()->getConnection();
    $in = implode(',', $patientIds);

    $credit = $pdo->query("
        SELECT patient_id, SUM(amount) FROM payments WHERE patient_id IN ($in) GROUP BY patient_id
    ")->fetchAll(PDO::FETCH_KEY_PAIR);
    $treatments = $pdo->query("
        SELECT t.id, t.patient_id, COALESCE(t.cost, 0) AS cost,
               (SELECT COALESCE(SUM(pay.amount), 0) FROM payments pay WHERE pay.treatment_id = t.id) AS linked
        FROM treatments t
        WHERE t.patient_id IN ($in)
        ORDER BY t.treatment_date, t.id
    ")->fetchAll(PDO::FETCH_ASSOC);

    $paid = [];
    foreach ($treatments as $t) {
        $paid[$t['id']] = min((float)$t['cost'], (float)$t['linked']);
        $credit[$t['patient_id']] = ($credit[$t['patient_id']] ?? 0) - $paid[$t['id']];
    }
    foreach ($treatments as $t) {
        $extra = min($t['cost'] - $paid[$t['id']], max(0, round($credit[$t['patient_id']], 2)));
        $paid[$t['id']] = round($paid[$t['id']] + $extra, 2);
        $credit[$t['patient_id']] -= $extra;
    }
    return $paid;
}

// مجموع المدفوع من تكلفة علاجات محددة (كل صف يحوي id و patient_id)
function sumTreatmentsPaid(array $treatments) {
    $paid = treatmentPaidAmounts(array_column($treatments, 'patient_id'));
    return array_sum(array_intersect_key($paid, array_column($treatments, 'id', 'id')));
}

// تحديث حالة الدفع لكل علاجات المريض: أي دفعة أو تغيير تكلفة قد يغيّر المستحق على علاجاته الأخرى
function updatePatientPaymentStatuses($patientId) {
    $pdo = getDB()->getConnection();
    $paid = treatmentPaidAmounts($patientId);

    $stmt = $pdo->prepare("
        SELECT t.id, t.cost, t.payment_status,
               EXISTS (SELECT 1 FROM payments pay WHERE pay.treatment_id = t.id) AS has_payment
        FROM treatments t
        WHERE t.patient_id = ?
    ");
    $stmt->execute([$patientId]);
    $update = $pdo->prepare("UPDATE treatments SET payment_status = ? WHERE id = ?");

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
        if ($t['cost'] === null) {
            // علاج بلا تكلفة محددة ولا دفعات يبقى غير مدفوع
            $status = $t['has_payment'] ? 'paid' : 'unpaid';
        } elseif ($paid[$t['id']] >= (float)$t['cost']) {
            $status = 'paid';
        } else {
            $status = $paid[$t['id']] > 0 ? 'partial' : 'unpaid';
        }
        if ($status !== $t['payment_status']) {
            $update->execute([$status, $t['id']]);
        }
    }
}

// طرق الدفع كما في العمود payments.payment_method
const PAYMENT_METHODS = ['cash' => 'نقداً', 'card' => 'بطاقة ائتمانية', 'bank_transfer' => 'تحويل بنكي', 'insurance' => 'تأمين'];

// من يحق له تعديل الدفعة: الطبيب، أو من سجّلها (نفس قاعدة api/payments.php)
function canEditPayment($payment) {
    return ($_SESSION['user_role'] ?? '') === 'doctor'
        || (int)$payment['created_by'] === (int)($_SESSION['user_id'] ?? 0);
}

// دالة لإضافة دفعة جديدة (يجب أن ترتبط بعلاج)
function addPayment($data) {
    if (empty($data['treatment_id'])) {
        throw new InvalidArgumentException('يرجى اختيار العلاج الذي تخصه الدفعة');
    }
    $db = getDB();
    $pdo = $db->getConnection();

    $query = "INSERT INTO payments (patient_id, treatment_id, amount, payment_method,
              receipt_number, notes, created_by)
              VALUES (?, ?, ?, ?, ?, ?, ?)";

    $params = [
        $data['patient_id'],
        $data['treatment_id'],
        $data['amount'],
        $data['payment_method'],
        $data['receipt_number'] ?? '',
        $data['notes'] ?? '',
        $_SESSION['user_id']
    ];

    $stmt = $pdo->prepare($query);
    if ($stmt->execute($params)) {
        $paymentId = $pdo->lastInsertId();

        updatePatientPaymentStatuses($data['patient_id']);

        logActivity($_SESSION['user_id'], 'create', 'payments', $paymentId,
                   "تم إضافة دفعة بمبلغ {$data['amount']} ليرة سورية");
        return $paymentId;
    }

    return false;
}

// دالة للحصول على رصيد المريض
function getPatientBalance($patientId) {
    $db = getDB();
    
    $query = "SELECT 
                (SELECT COALESCE(SUM(t.cost), 0) FROM treatments t WHERE t.patient_id = p.id) as total_cost,
                (SELECT COALESCE(SUM(pay.amount), 0) FROM payments pay WHERE pay.patient_id = p.id) as total_paid
              FROM patients p
              WHERE p.id = ?";
    
    $balance = $db->selectOne($query, [$patientId]);
    if ($balance) {
        $balance['remaining_balance'] = $balance['total_cost'] - $balance['total_paid'];
    }
    return $balance;
}

// شرط SQL لبحث نصي: كل كلمة من نص البحث يجب أن تظهر في أحد الأعمدة، بأي ترتيب.
// يطابق "احمد" مع "أحمد" و"فاطمه" مع "فاطمة" ويتجاهل التشكيل، مثل normalize() في assets/js/patient-search.js
// $columns تعابير SQL ثابتة من الكود (ليست من المستخدم)، وتُضاف قيم البحث إلى $params
function searchCondition($search, array $columns, array &$params) {
    $letters = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', "\u{0640}" => ''];
    for ($mark = 0x064B; $mark <= 0x0652; $mark++) {
        $letters[mb_chr($mark, 'UTF-8')] = '';
    }
    $digits = array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], array_map('strval', range(0, 9)));

    $normalized = array_map(function ($column) use ($letters) {
        foreach ($letters as $from => $to) {
            $column = "REPLACE($column, '$from', '$to')";
        }
        return $column;
    }, $columns);

    $conditions = [];
    $words = preg_split('/\s+/u', strtr((string)$search, $letters + $digits), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    foreach ($words as $word) {
        $conditions[] = '(' . implode(' LIKE ? OR ', $normalized) . ' LIKE ?)';
        array_push($params, ...array_fill(0, count($columns), '%' . addcslashes($word, '\\%_') . '%'));
    }
    return $conditions ? '(' . implode(' AND ', $conditions) . ')' : '1 = 1';
}

// قيمة خانة مبلغ (data-money) كما أرسلها النموذج، بدون فواصل الآلاف وبأرقام لاتينية: "1,500,000" ← "1500000"
function parseMoney($value) {
    return strtr(trim((string)$value), [
        ',' => '', '٬' => '', '،' => '', ' ' => '', '٫' => '.',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ]);
}

// حذف مبالغ العلاجات من ردود api لغير الطبيب والمدير
function hideTreatmentMoney(array $treatments) {
    if (in_array($_SESSION['user_role'] ?? '', ['doctor', 'admin'], true)) {
        return $treatments;
    }
    $money = array_flip(['cost', 'total_paid', 'payment_status', 'agreed_cost_note']);
    return array_map(fn($t) => array_diff_key($t, $money), $treatments);
}

// دالة لتنسيق العملة السورية
function formatSyrianCurrency($amount) {
    // تنسيق الليرة السورية بدون خانات عشرية
    return number_format($amount, 0);
}

// دالة لتنسيق العملة السورية مع النص
function formatSyrianCurrencyWithText($amount) {
    return number_format($amount, 0) . ' ليرة سورية';
}

// صورة رمزية للمريض حسب الجنس (ملف المريض ونموذج الإضافة)
// $clipId يجب أن يكون فريداً إذا عُرضت أكثر من صورة في الصفحة نفسها
function patientAvatarSvg($gender, $clipId = 'pfAvatarClip') {
    $hair = $gender === 'female'
        ? '<path d="M24 54c0-20 10-35 24-35s24 15 24 35v30H24z" fill="#3A2A22"/>'
        : '';
    $front = $gender === 'female'
        ? '<path d="M32 46c1-13 8-20 16-20 10 0 17 8 17 19-8-1-15-4-19-10-3 6-8 9-14 11z" fill="#3A2A22"/>'
        : '<path d="M32 45c-1-12 6-20 16-20s17 7 16 19c-3-5-8-8-16-8s-13 4-16 9z" fill="#2F2A26"/>';
    return '<svg viewBox="0 0 96 96" aria-hidden="true"><defs><clipPath id="' . $clipId . '"><circle cx="48" cy="48" r="48"/></clipPath></defs>'
         . '<g clip-path="url(#' . $clipId . ')"><rect width="96" height="96" fill="#D9EAFB"/>' . $hair
         . '<path d="M12 96c3-15 17-23 36-23s33 8 36 23z" fill="#3E86CF"/>'
         . '<rect x="42" y="58" width="12" height="14" rx="4" fill="#EDBB9A"/>'
         . '<ellipse cx="48" cy="46" rx="15" ry="17.5" fill="#F6D2B8"/>' . $front . '</g></svg>';
}
  
?>