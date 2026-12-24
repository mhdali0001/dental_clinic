<?php
// أدوات مشتركة لعرض العلاجات (ملف المريض، تفاصيل العلاج)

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
