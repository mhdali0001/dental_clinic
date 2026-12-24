<?php
// أدوات عرض المتابعات المشتركة بين صفحة المتابعات (doctor/follow_ups.php) وملف المريض

// أنواع المتابعة في النموذج؛ يُحفظ النص نفسه في follow_up_reason
const FOLLOWUP_KINDS = [
    'checkup'    => 'متابعة فحص دوري',
    'ortho'      => 'متابعة تقويم',
    'root'       => 'متابعة علاج عصب',
    'implant'    => 'متابعة زراعة',
    'filling'    => 'متابعة حشو',
    'extraction' => 'متابعة خلع',
    'cleaning'   => 'متابعة تنظيف',
    'prosthesis' => 'متابعة تركيبات',
    'whitening'  => 'متابعة تبييض',
];

const FOLLOWUP_STATUS_LABELS = ['active' => 'نشطة', 'overdue' => 'متأخرة', 'completed' => 'مكتملة', 'cancelled' => 'ملغاة'];
const FOLLOWUP_PRIORITY_LABELS = ['normal' => 'عادية', 'high' => 'عالية', 'urgent' => 'عاجلة', 'low' => 'منخفضة'];

// اسم الطبيب بصيغة "د. الاسم" (تُحذف "د." إن كانت ضمن الاسم المخزَّن)
function doctorLabel($name, $role = 'doctor') {
    $name = trim((string)$name);
    if ($name === '') {
        return '—';
    }
    return $role === 'doctor' ? 'د. ' . preg_replace('/^د\.\s*/u', '', $name) : $name;
}

// [مفتاح التصفية، النص المعروض] لنوع المتابعة
// الصف يحتاج: follow_up_reason, treatment_id, treatment_type (الاسم العربي), follow_up_type
function followupKind(array $row) {
    $reason = trim((string)($row['follow_up_reason'] ?? ''));
    $slug = array_search($reason, FOLLOWUP_KINDS, true);
    if ($slug !== false) {
        return [$slug, $reason];
    }
    if (!empty($row['treatment_id'])) {
        return ['treatment', !empty($row['treatment_type']) ? 'متابعة ' . $row['treatment_type'] : 'متابعة بعد علاج'];
    }
    if (($row['follow_up_type'] ?? '') === 'birthday') {
        return ['birthday', 'متابعة عيد الميلاد'];
    }
    return ['other', $reason !== '' ? $reason : 'متابعة عامة'];
}

// المتابعة المعلّقة المرتبطة بالعلاج (الأقرب موعداً)، أو null
function treatmentFollowUp($pdo, $treatment_id) {
    $stmt = $pdo->prepare("
        SELECT * FROM follow_ups
        WHERE treatment_id = ? AND status IN ('pending', 'rescheduled')
        ORDER BY follow_up_date, id LIMIT 1
    ");
    $stmt->execute([$treatment_id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

// تغيير موعد متابعة العلاج من نموذج تعديله: ينقل المتابعة المعلّقة، أو ينشئ واحدة، أو يلغيها إذا حُذف الموعد
function moveTreatmentFollowUp($pdo, array $treatment, $date, $doctor_id) {
    $current = treatmentFollowUp($pdo, $treatment['id']);
    if ($current && $date) {
        // المعاد جدولتها تعود "معلّقة" لتظهر في تنبيهات لوحة التحكم (مثل doctor/follow_ups.php)
        $pdo->prepare("UPDATE follow_ups SET follow_up_date = ?, status = 'pending' WHERE id = ?")->execute([$date, $current['id']]);
    } elseif ($current) {
        $pdo->prepare("UPDATE follow_ups SET status = 'cancelled' WHERE id = ?")->execute([$current['id']]);
    } elseif ($date) {
        $pdo->prepare("
            INSERT INTO follow_ups (patient_id, treatment_id, follow_up_type, follow_up_date, follow_up_reason, created_by)
            VALUES (?, ?, 'manual', ?, 'موعد متابعة محدد', ?)
        ")->execute([$treatment['patient_id'], $treatment['id'], $date, $doctor_id]);
    }
}

// active | overdue | completed | cancelled
function followupState(array $row, $today) {
    if (in_array($row['status'], ['pending', 'rescheduled'], true)) {
        return $row['follow_up_date'] < $today ? 'overdue' : 'active';
    }
    return $row['status'];
}
