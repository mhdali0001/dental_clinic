<?php
// أدوات مشتركة لعرض العلاجات (ملف المريض، تفاصيل العلاج)

// لون ثابت لكل نوع علاج في المخطط السني
const TREATMENT_COLORS = [
    'examination' => '#64748B', 'cleaning' => '#0891B2', 'filling' => '#2563EB', 'root_canal' => '#DC2626',
    'crown' => '#B45309', 'extraction' => '#374151', 'implant' => '#15803D', 'orthodontics' => '#7C3AED',
    'whitening' => '#CA8A04', 'emergency' => '#EA580C', 'dentures' => '#DB2777',
];

// الأنواع التي يضيفها المدير تأخذ لوناً ثابتاً من رمزها
function treatmentColor($code) {
    static $extra = ['#0F766E', '#9333EA', '#BE123C', '#4D7C0F', '#1D4ED8', '#A21CAF'];
    return TREATMENT_COLORS[$code] ?? $extra[crc32((string)$code) % count($extra)];
}

// [الحالة، المراحل المنجزة، عدد المراحل]؛ "مكتمل" = أُنهي العلاج ولا توجد مرحلة غير منجزة
function treatmentState(array $t) {
    $stages = json_decode((string)($t['treatment_stages'] ?? ''), true);
    $stages = is_array($stages) ? $stages : [];
    $done = count(array_filter($stages, fn($s) => !empty($s['completed'])));
    if (($t['status'] ?? '') === 'cancelled') {
        return ['cancelled', $done, count($stages)];
    }
    $pending = count(array_filter($stages, fn($s) => is_array($s) && array_key_exists('completed', $s) && !$s['completed']));
    $finished = (($t['status'] ?? '') === 'completed' || !empty($t['completed_at'])) && $pending === 0;
    return [$finished ? 'completed' : 'in_progress', $done, count($stages)];
}

// اسم السن وموقعه وفق نظام FDI (دائمة 11-48، لبنية 51-85)
function toothInfo($number) {
    static $permanent = [1 => 'القاطعة المركزية', 2 => 'القاطعة الجانبية', 3 => 'الناب', 4 => 'الضاحك الأول', 5 => 'الضاحك الثاني', 6 => 'الرحى الأولى', 7 => 'الرحى الثانية', 8 => 'الرحى الثالثة (العقل)'];
    static $primary = [1 => 'القاطعة المركزية اللبنية', 2 => 'القاطعة الجانبية اللبنية', 3 => 'الناب اللبني', 4 => 'الرحى اللبنية الأولى', 5 => 'الرحى اللبنية الثانية'];
    static $quadrants = [1 => 'علوي أيمن', 2 => 'علوي أيسر', 3 => 'سفلي أيسر', 4 => 'سفلي أيمن'];
    $n = (int)$number;
    $q = intdiv($n, 10);
    $p = $n % 10;
    $is_primary = $q >= 5;
    $name = ($is_primary ? $primary : $permanent)[$p] ?? null;
    return [
        'number' => (string)$number,
        'name' => $name ?? ('السن ' . $number),
        'quadrant' => $quadrants[$is_primary ? $q - 4 : $q] ?? '',
        'primary' => $is_primary,
        'valid' => $name !== null && isset($quadrants[$is_primary ? $q - 4 : $q]),
    ];
}

// نصوص تُكتب آلياً في ملاحظات المراحل عند إكمال العلاج (treatment_new.php)، وليست ملاحظات من الطبيب
const AUTO_STAGE_NOTES = ['تم إكمال هذه المرحلة', 'لم تُنفَّذ - أُغلقت عند إنهاء العلاج'];

// كل ملاحظات العلاج التي كتبها الطبيب: [العنوان، النص] (ملاحظات العلاج، الإكمال، ثم المراحل)
function treatmentNotes(array $t) {
    $notes = [
        ['ملاحظات العلاج', $t['notes'] ?? ''],
        ['الكلفة المتفق عليها (إعادة التأهيل)', $t['agreed_cost_note'] ?? ''],
        ['ملاحظات الإكمال', $t['completion_notes'] ?? ''],
    ];
    $stages = json_decode((string)($t['treatment_stages'] ?? ''), true);
    foreach (is_array($stages) ? $stages : [] as $stage) {
        $text = is_array($stage) ? trim((string)($stage['notes'] ?? '')) : '';
        if (!in_array($text, AUTO_STAGE_NOTES, true)) {
            $notes[] = ['مرحلة ' . trim((string)($stage['title_ar'] ?? $stage['title'] ?? '')), $text];
        }
    }
    return array_values(array_filter($notes, fn($note) => trim((string)$note[1]) !== ''));
}

// زر حذف العلاج، يظهر للطبيب المعالج فقط؛ ينفّذه patient_profile.php ثم يعرض ملف المريض
function deleteTreatmentButton(array $t, $type_name, $class, $label) {
    if ((int)$t['doctor_id'] !== (int)$_SESSION['user_id']) {
        return '';
    }
    $confirm = "حذف علاج «{$type_name}» بتاريخ " . date('d/m/Y', strtotime($t['treatment_date'])) . " نهائياً؟\n"
             . 'تُحذف معه مراحله وتفاصيله وتُلغى متابعاته المعلّقة، ولا يمكن التراجع.';
    return '<form method="POST" action="patient_profile.php?id=' . (int)$t['patient_id'] . '" class="no-print"'
         . ' data-confirm="' . htmlspecialchars($confirm) . '" onsubmit="return confirm(this.dataset.confirm)">'
         . '<input type="hidden" name="action" value="delete_treatment">'
         . '<input type="hidden" name="treatment_id" value="' . (int)$t['id'] . '">'
         . '<button type="submit" class="' . $class . '" title="حذف العلاج">' . $label . '</button></form>';
}

// «إيقاف العلاج» لمريض لم يعد: يخرج من العلاجات غير المكتملة دون حذف سجله، ويمكن استئنافه
function stopTreatmentButton(array $t, $class, $label, $back) {
    if (($t['status'] ?? '') === 'completed') {
        return '';
    }
    $action = 'treatments.php';
    $hidden = '<input type="hidden" name="treatment_id" value="' . (int)$t['id'] . '">'
            . '<input type="hidden" name="back" value="' . htmlspecialchars($back) . '">';
    if (($t['status'] ?? '') === 'cancelled') {
        return '<form method="POST" action="' . $action . '" class="no-print" onsubmit="return confirm(\'استئناف هذا العلاج؟\')">'
             . '<input type="hidden" name="action" value="resume_treatment">' . $hidden
             . '<button type="submit" class="' . $class . '" title="استئناف العلاج"><i class="fas fa-rotate-left"></i> استئناف</button></form>';
    }
    // نافذة <dialog> تظهر فوق الصفحة، فلا تقصّها البطاقات ولا الجداول
    return '<span class="stop-box no-print"><button type="button" class="' . $class . '" title="إيقاف العلاج" onclick="this.nextElementSibling.showModal()">' . $label . '</button>'
         . '<dialog class="stop-dialog" aria-label="إيقاف العلاج"><form method="POST" action="' . $action . '">'
         . '<input type="hidden" name="action" value="stop_treatment">' . $hidden
         . '<strong>إيقاف العلاج</strong>'
         . '<p>المريض لم يعد لإكمال العلاج؟ يبقى في سجله بحالة «موقوف»، ويمكن استئنافه.</p>'
         . '<label><input type="checkbox" name="write_off" value="1"> إسقاط المبلغ المتبقي (تصبح التكلفة = المدفوع)</label>'
         . '<div><button type="submit" class="stop-ok">تأكيد الإيقاف</button>'
         . '<button type="button" class="stop-no" onclick="this.closest(\'dialog\').close()">تراجع</button></div></form></dialog></span>';
}

// ينفّذ الإيقاف أو الاستئناف ويعيد رقم المريض
function setTreatmentStopped($treatment_id, $stop, $write_off = false) {
    $pdo = getDB()->getConnection();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT patient_id, status, cost FROM treatments WHERE id = ? FOR UPDATE");
        $stmt->execute([$treatment_id]);
        $t = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$t || $t['status'] === 'completed' || ($t['status'] === 'cancelled') === $stop) {
            throw new InvalidArgumentException('لا يمكن تغيير حالة هذا العلاج');
        }
        $note = $stop ? 'أُوقف العلاج في ' . date('d/m/Y') : 'استُؤنف العلاج في ' . date('d/m/Y');
        if ($stop && $write_off && $t['cost'] !== null) {
            $paid = treatmentPaidAmounts($t['patient_id'])[$treatment_id];
            if ($paid < (float)$t['cost']) {
                $note .= ' وأُسقط المتبقي (التكلفة السابقة ' . formatSyrianCurrency($t['cost']) . ' ل.س)';
                $pdo->prepare("UPDATE treatments SET cost = ? WHERE id = ?")->execute([$paid, $treatment_id]);
            }
        }
        $pdo->prepare("UPDATE treatments SET status = ?, completed_at = NULL, completion_notes = TRIM(CONCAT_WS('\n', NULLIF(completion_notes, ''), ?)), updated_at = NOW() WHERE id = ?")
            ->execute([$stop ? 'cancelled' : 'in_progress', $note, $treatment_id]);
        if ($stop) {
            $pdo->prepare("UPDATE follow_ups SET status = 'cancelled' WHERE treatment_id = ? AND status IN ('pending', 'rescheduled')")->execute([$treatment_id]);
        }
        updatePatientPaymentStatuses($t['patient_id']);
        logActivity($_SESSION['user_id'], 'update', 'treatments', $treatment_id, $note);
        $pdo->commit();
        return (int)$t['patient_id'];
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// الملف الذي تُسجَّل عليه خدمات من لا ملف له (doctor/walkin.php). غير نشط فلا يظهر في قوائم المرضى
const WALKIN_NAME = 'زيارة عابرة (بدون ملف)';
const WALKIN_PHONE = '000000';

function walkinPatientId(PDO $pdo) {
    $stmt = $pdo->prepare("SELECT id FROM patients WHERE name = ? AND phone = ? LIMIT 1");
    $stmt->execute([WALKIN_NAME, WALKIN_PHONE]);
    if ($id = $stmt->fetchColumn()) {
        return (int)$id;
    }
    $pdo->prepare("INSERT INTO patients (name, phone, gender, registration_date, status, created_by) VALUES (?, ?, 'male', CURDATE(), 'inactive', ?)")
        ->execute([WALKIN_NAME, WALKIN_PHONE, $_SESSION['user_id']]);
    return (int)$pdo->lastInsertId();
}

// توحيد بيانات المراحل قبل الحفظ؛ تُحفظ المفاتيح بالصيغتين (title و title_ar ...) لتقرأها كل الصفحات
function cleanStages($value) {
    $stages = is_string($value) ? json_decode($value, true) : $value;
    $clean = [];
    foreach (is_array($stages) ? array_values($stages) : [] as $s) {
        if (!is_array($s)) {
            continue;
        }
        $title = trim((string)($s['title_ar'] ?? $s['title'] ?? ''));
        $title = $title !== '' ? $title : 'المرحلة ' . (count($clean) + 1);
        $description = trim((string)($s['description_ar'] ?? $s['description'] ?? ''));
        $duration = trim((string)($s['duration_ar'] ?? $s['duration'] ?? ''));
        $completed = !empty($s['completed']);
        $stage = [
            'index' => count($clean),
            'title' => $title, 'title_ar' => $title,
            'description' => $description, 'description_ar' => $description,
            'duration' => $duration, 'duration_ar' => $duration,
            'completed' => $completed,
            'completedDate' => $completed ? normalizeStageDate($s['completedDate'] ?? null) : null,
            'notes' => mb_substr(trim((string)($s['notes'] ?? '')), 0, 1000),
        ];
        if (!empty($s['option_id'])) {
            $stage['option_id'] = (int)$s['option_id'];
        }
        if (!empty($s['skipped'])) {
            $stage['skipped'] = true;
        }
        $clean[] = $stage;
    }
    return $clean;
}
