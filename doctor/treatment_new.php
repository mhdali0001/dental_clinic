<?php
// صفحة العلاج: جديد، إكمال (?complete_id=)، وتعديل (يضمّها treatments.php?action=edit بعد معالجة الحفظ)
$edit_mode = isset($treatment_to_edit);
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/followup_helpers.php';
require_once '../includes/treatment_helpers.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin('doctor');

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

$doctor_id = $_SESSION['user_id'];
$success_message = '';
$error_message = $edit_mode ? $error_message : ''; // خطأ حفظ التعديل
// تاريخ اليوم من MySQL كما في باقي الصفحات (توقيت PHP قد يختلف عنه)
$today = $pdo->query("SELECT CURDATE()")->fetchColumn();

// حقول النص الحرّة في نموذج العلاج
const TEXT_FIELDS = ['symptoms', 'diagnosis', 'treatment_details', 'medications', 'notes', 'agreed_cost_note'];

// أرقام الأسنان وفق نظام FDI: دائمة 11-48، لبنية 51-85
function validToothNumber($n) {
    $n = (int)$n;
    $q = intdiv($n, 10);
    $p = $n % 10;
    return ($q >= 1 && $q <= 4 && $p >= 1 && $p <= 8) || ($q >= 5 && $q <= 8 && $p >= 1 && $p <= 5);
}

function parseTeeth($value) {
    $list = is_string($value) ? json_decode($value, true) : $value;
    $teeth = [];
    foreach (is_array($list) ? $list : [] as $n) {
        if (is_numeric($n) && validToothNumber($n)) {
            $teeth[] = (int)$n;
        }
    }
    $teeth = array_unique($teeth);
    sort($teeth, SORT_NUMERIC);
    return array_map('strval', $teeth);
}

function validDate($value) {
    $date = DateTime::createFromFormat('!Y-m-d', (string)$value);
    return $date && $date->format('Y-m-d') === $value;
}

// إغلاق المراحل عند إكمال العلاج؛ ما لم يُنفَّذ منها يُعلَّم كذلك
function closeStages(array $stages, $today) {
    foreach ($stages as &$stage) {
        if (!$stage['completed']) {
            $stage['skipped'] = true;
            if ($stage['notes'] === '') {
                $stage['notes'] = 'لم تُنفَّذ - أُغلقت عند إنهاء العلاج';
            }
        }
        $stage['completed'] = true;
        $stage['completedDate'] = $stage['completedDate'] ?? $today;
        if ($stage['notes'] === '') {
            $stage['notes'] = 'تم إكمال هذه المرحلة';
        }
    }
    unset($stage);
    return $stages;
}

function postedCost() {
    $cost = parseMoney($_POST['cost'] ?? ''); // الخانة ترسل فواصل الآلاف مع القيمة
    return $cost !== '' ? max(0, round((float)$cost, 2)) : null;
}

// الدفعة الاختيارية المرسلة مع علاج جديد أو عند إكمال علاج: كاملة (= المستحق) أو جزئية
function postedPayment() {
    return [
        'mode' => in_array($_POST['payment_mode'] ?? '', ['full', 'partial'], true) ? $_POST['payment_mode'] : '',
        'amount' => parseMoney($_POST['payment_amount'] ?? ''),
        'method' => (string)($_POST['payment_method'] ?? ''),
        'receipt' => (string)($_POST['receipt_number'] ?? ''),
        'notes' => (string)($_POST['payment_notes'] ?? ''),
    ];
}

// ما ينقص التكلفة والدفعة قبل الحفظ؛ $due = المستحق على العلاج قبل هذه الدفعة
function paymentMissing($payment, $amount, $cost, $due) {
    $missing = [];
    // أكبر قيمة يقبلها العمودان treatments.cost و payments.amount (قد يبلغها السعر × عدد الأسنان أو الفكوك)
    if ($cost > 99999999.99) {
        $missing[] = 'تكلفة لا تتجاوز 99,999,999 ل.س';
    }
    if ($payment['mode']) {
        if (!(float)$cost) {
            $missing[] = 'تكلفة العلاج (لازمة لتسجيل الدفعة)';
        } elseif ($due <= 0) {
            $missing[] = 'اختيار «بدون دفعة» (العلاج مدفوع بالكامل)';
        } elseif ($amount <= 0) {
            $missing[] = 'مبلغ الدفعة';
        } elseif ($amount > $due) {
            $missing[] = $due < $cost ? 'مبلغ دفعة لا يتجاوز المتبقي على العلاج (' . formatSyrianCurrency($due) . ' ل.س)'
                                      : 'مبلغ دفعة لا يتجاوز تكلفة العلاج';
        }
        if (!isset(PAYMENT_METHODS[$payment['method']])) {
            $missing[] = 'طريقة الدفع';
        }
    }
    return $missing;
}

// تسجيل دفعة العلاج؛ يعيد تتمة رسالة النجاح
function recordTreatmentPayment($patient_id, $treatment_id, $payment, $amount, $cost) {
    addPayment([
        'patient_id' => $patient_id,
        'treatment_id' => $treatment_id,
        'amount' => $amount,
        'payment_method' => $payment['method'],
        'receipt_number' => mb_substr(trim($payment['receipt']), 0, 50),
        'notes' => trim($payment['notes']),
    ]);
    $left = round($cost - treatmentPaidAmounts($patient_id)[$treatment_id], 2);
    return ' وتسجيل دفعة بمبلغ ' . formatSyrianCurrency($amount) . ' ل.س ('
        . ($left > 0 ? 'المتبقي ' . formatSyrianCurrency($left) . ' ل.س' : 'مدفوع بالكامل') . ')';
}

// عدة أنواع علاج من شاشة واحدة (لبية ووتد وتاج): يُحفظ كل نوع علاجاً مستقلاً بخياراته ومراحله وحصته من التكلفة.
// حصة النوع = سعر خياراته؛ ما زاد على الأسعار يُقسَّم على الأنواع التي لا سعر لها، والخصم يوزَّع بنسبة الأسعار
function splitTreatmentParts($pdo, array $types, array $option_ids, array $teeth, array $stages, $cost, $details) {
    $options = [];
    if ($option_ids) {
        $in = implode(',', array_map('intval', $option_ids));
        $options = $pdo->query("SELECT * FROM treatment_options WHERE id IN ($in) ORDER BY display_order, name_ar")->fetchAll(PDO::FETCH_ASSOC);
    }
    $jaws = count(array_unique(array_map(fn($n) => in_array(intdiv((int)$n, 10), [1, 2, 5, 6], true) ? 'up' : 'low', $teeth)));
    $parts = $all_names = [];
    foreach ($types as $type) {
        $mine = array_filter($options, fn($o) => $o['treatment_type_code'] === $type);
        $ids = array_map('intval', array_column($mine, 'id'));
        $weight = 0;
        foreach ($mine as $o) {
            $unit = $o['price_unit'] ?? 'tooth';
            $weight += (float)$o['price'] * ($unit === 'mouth' ? 1 : max(1, $unit === 'jaw' ? $jaws : count($teeth)));
        }
        $names = array_column($mine, 'name_ar');
        $all_names = array_merge($all_names, $names);
        $parts[] = [
            'type' => $type, 'weight' => $weight, 'cost' => null, 'details' => implode('، ', $names),
            // مرحلة بلا خيار تبقى مع النوع الأول
            'stages' => array_values(array_filter($stages, fn($s) => in_array($s['option_id'] ?? 0, $ids, true) || (!$parts && empty($s['option_id'])))),
        ];
    }
    // تفاصيل كتبها الطبيب بنفسه تُحفظ مع كل علاج
    if ($details !== implode('، ', $all_names)) {
        foreach ($parts as &$part) {
            $part['details'] = $details;
        }
        unset($part);
    }
    if ($cost !== null) {
        $priced = array_sum(array_column($parts, 'weight'));
        $unpriced = count(array_filter($parts, fn($p) => !$p['weight']));
        $left = $cost;
        foreach ($parts as $i => &$part) {
            if ($unpriced && $cost >= $priced) {
                $share = $part['weight'] ?: ($cost - $priced) / $unpriced;
            } else {
                $share = $priced > 0 ? $cost * $part['weight'] / $priced : 0;
            }
            $part['cost'] = $i === count($parts) - 1 ? round($left, 2) : min(round($share), $left);
            $left = round($left - $part['cost'], 2);
        }
        unset($part);
    }
    return $parts;
}

// متابعة العلاج: بالتاريخ المحدد، أو بعد المدة المختارة من تاريخ العلاج
function createTreatmentFollowUp($pdo, $treatment_id, $patient_id, $treatment_date, $period, $date, $priority, $notes, $doctor_id) {
    if (!$date && $period) {
        $d = new DateTime($treatment_date);
        $d->modify("+{$period} months");
        $date = $d->format('Y-m-d');
    }
    if (!$date) {
        return;
    }
    $stmt = $pdo->prepare("
        INSERT INTO follow_ups (patient_id, treatment_id, follow_up_type, follow_up_date, follow_up_reason, priority, notes, created_by)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        $patient_id, $treatment_id, $period ? 'treatment' : 'manual', $date,
        $period ? "متابعة علاج بعد {$period} أشهر" : 'موعد متابعة محدد',
        $priority, $notes, $doctor_id,
    ]);
}

function logTreatmentActivity($pdo, $doctor_id, $action, $treatment_id, $description) {
    try {
        $stmt = $pdo->prepare("INSERT INTO activity_log (user_id, action, table_name, record_id, description) VALUES (?, ?, 'treatments', ?, ?)");
        $stmt->execute([$doctor_id, $action, $treatment_id, $description]);
    } catch (PDOException $e) {
        // سجل النشاط اختياري
    }
}

$post_action = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($_POST['action'] ?? '') : '';

// ---------- حفظ تقدم علاج قائم (بدون إكمال) ----------
// العلاجات مشتركة بين الأطباء: أي طبيب يتابع علاج زميله (يُسجَّل المنفِّذ في activity_log)
if ($post_action === 'save_progress') {
    $treatment_id = (int)($_POST['treatment_id'] ?? 0);
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM treatments WHERE id = ?");
        $stmt->execute([$treatment_id]);
        if (!$stmt->fetchColumn()) {
            $error_message = 'خطأ في حفظ تقدم العلاج: العلاج غير موجود';
        } else {
            $stmt = $pdo->prepare("UPDATE treatments SET treatment_stages = ?, treatment_details = ?, completion_notes = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([
                json_encode(cleanStages($_POST['treatment_stages'] ?? '[]'), JSON_UNESCAPED_UNICODE),
                $_POST['treatment_details'] ?? '',
                trim($_POST['completion_notes'] ?? ''),
                $treatment_id,
            ]);
            $success_message = 'تم حفظ تقدم العلاج بنجاح';
            logTreatmentActivity($pdo, $doctor_id, 'save_progress', $treatment_id, 'تم حفظ تقدم العلاج');
        }
    } catch (PDOException $e) {
        $error_message = 'خطأ في حفظ تقدم العلاج: ' . htmlspecialchars($e->getMessage());
    }
    if (!empty($_POST['ajax'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $error_message === '', 'message' => $error_message ?: $success_message], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// ---------- إكمال علاج قائم ----------
if ($post_action === 'complete_treatment') {
    $treatment_id = (int)($_POST['treatment_id'] ?? 0);
    $stages = cleanStages($_POST['treatment_stages'] ?? '[]');
    // الطبيب أكّد إنهاء العلاج رغم وجود مراحل لم تُنفَّذ
    $force_complete = !empty($_POST['force_complete']);
    $pending = array_filter($stages, fn($s) => !$s['completed']);

    if ($pending && !$force_complete) {
        $error_message = 'لا يمكن إكمال العلاج حتى يتم إكمال جميع مراحل العلاج التالية:<br>• '
                       . implode('<br>• ', array_map(fn($s) => htmlspecialchars($s['title']), $pending));
    } else {
        try {
            // ضمن معاملة واحدة: لا يكتمل العلاج دون دفعته ولا العكس
            $pdo->beginTransaction();
            // قفل العلاج: إرسال النموذج مرتين لا يسجل الدفعة مرتين
            $stmt = $pdo->prepare("SELECT patient_id, status, cost FROM treatments WHERE id = ? FOR UPDATE");
            $stmt->execute([$treatment_id]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$current) {
                $pdo->rollBack();
                header('Location: treatments.php'); // العلاج غير موجود
                exit;
            }
            $completed_patient_id = (int)$current['patient_id'];
            if ($current['status'] === 'completed') {
                $pdo->rollBack();
                $_SESSION['patient_profile_error'] = 'هذا العلاج مكتمل من قبل، ولم يُسجَّل أي تغيير جديد';
                header('Location: patient_profile.php?id=' . $completed_patient_id . '#treatments');
                exit;
            }

            // التكلفة تُدخل هنا فقط لعلاج لم تُسجَّل له تكلفة
            $cost = (float)$current['cost'] ? (float)$current['cost'] : (postedCost() ?? $current['cost']);
            if ($cost <= 99999999.99) {
                $stmt = $pdo->prepare("
                    UPDATE treatments
                    SET status = 'completed', completed_at = NOW(), completion_notes = ?, treatment_stages = ?,
                        treatment_details = ?, cost = ?, updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([
                    trim($_POST['completion_notes'] ?? ''),
                    json_encode(closeStages($stages, $today), JSON_UNESCAPED_UNICODE),
                    $_POST['treatment_details'] ?? '',
                    $cost,
                    $treatment_id,
                ]);
            }

            $payment = postedPayment();
            $due = round($cost - (treatmentPaidAmounts($completed_patient_id)[$treatment_id] ?? 0), 2);
            $payment_amount = $payment['mode'] === 'full' ? $due : round((float)$payment['amount'], 2);
            if ($missing = paymentMissing($payment, $payment_amount, $cost, $due)) {
                throw new InvalidArgumentException('أكمل قبل إنهاء العلاج: ' . implode('، ', $missing));
            }
            $payment_message = '';
            if ($payment['mode']) {
                $payment_message = recordTreatmentPayment($completed_patient_id, $treatment_id, $payment, $payment_amount, $cost);
            } else {
                updatePatientPaymentStatuses($completed_patient_id); // قد تكون التكلفة أُدخلت الآن
            }
            logTreatmentActivity($pdo, $doctor_id, 'complete_treatment', $treatment_id, 'تم إكمال العلاج للمريض');
            $pdo->commit();

            if (($_POST['after_complete'] ?? '') === 'new_treatment') {
                // "إنهاء وبدء علاج جديد": الانتقال مباشرة لعلاج جديد لنفس المريض
                $_SESSION['treatment_completed_message'] = 'تم إنهاء العلاج السابق' . ($payment_message ?: ' بنجاح');
                header('Location: treatment_new.php?patient_id=' . $completed_patient_id . '&completed=1');
            } else {
                $_SESSION['patient_profile_success'] = 'تم إكمال العلاج' . ($payment_message ?: ' بنجاح');
                header('Location: patient_profile.php?id=' . $completed_patient_id . '#treatments');
            }
            exit;
        } catch (InvalidArgumentException | PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error_message = ($e instanceof PDOException ? 'خطأ في إكمال العلاج: ' : '') . htmlspecialchars($e->getMessage());
        }
    }
}

if (isset($_GET['completed']) && !$post_action) {
    $success_message = ($_SESSION['treatment_completed_message'] ?? 'تم إنهاء العلاج السابق بنجاح') . '، يمكنك الآن تسجيل العلاج الجديد';
    unset($_SESSION['treatment_completed_message']);
} elseif (isset($_GET['updated']) && !$post_action) {
    $success_message = 'تم تحديث العلاج بنجاح'; // العودة من صفحة تعديل العلاج
}

// ---------- حفظ علاج جديد ----------
$form_post = false; // إعادة تعبئة النموذج بالقيم المرسلة عند الخطأ
if ($post_action === 'save_treatment') {
    // إعادة إرسال النموذج نفسه (الرجوع أو التحديث) لا تسجل العلاج ودفعته مرتين
    $submission = empty($_POST['form_token']) ? '' : md5(serialize($_POST));
    if ($submission && isset($_SESSION['saved_treatments'][$submission])) {
        header('Location: treatments.php?new_treatment=1');
        exit;
    }
    $patient_id = (int)($_POST['patient_id'] ?? 0);
    $treatment_type = trim((string)($_POST['treatment_type'] ?? ''));
    $treatment_date = (string)($_POST['treatment_date'] ?? '');
    $teeth = parseTeeth($_POST['selected_teeth'] ?? '[]');
    $stages = cleanStages($_POST['treatment_stages'] ?? '[]');
    $extra_types = json_decode((string)($_POST['treatment_types'] ?? ''), true);
    $types_chosen = array_values(array_unique(array_merge([$treatment_type],
        array_filter(is_array($extra_types) ? $extra_types : [], 'is_string'))));
    $appointment_id = (int)($_POST['appointment_id'] ?? 0) ?: null;
    $cost = postedCost();
    $period = in_array((int)($_POST['follow_up_period'] ?? 0), [3, 6, 9], true) ? (int)$_POST['follow_up_period'] : 0;
    $followup_date = validDate($_POST['next_appointment_date'] ?? '') ? $_POST['next_appointment_date'] : null;
    $priority = array_key_exists($_POST['follow_up_priority'] ?? '', FOLLOWUP_PRIORITY_LABELS) ? $_POST['follow_up_priority'] : 'normal';
    $payment = postedPayment();
    $payment_amount = $payment['mode'] === 'full' ? (float)$cost : round((float)$payment['amount'], 2);
    // "حفظ وإكمال العلاج": أُنجز العلاج بكل مراحله في الجلسة نفسها
    $complete_now = !empty($_POST['complete_now']);

    $missing = [];
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM patients WHERE id = ? AND status != 'deleted'");
        $stmt->execute([$patient_id]);
        if (!$stmt->fetchColumn()) {
            $missing[] = 'المريض';
        }
        if (!$teeth) {
            $missing[] = 'الأسنان';
        }
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM treatment_types WHERE code = ?");
        foreach ($types_chosen as $code) {
            $stmt->execute([$code]);
            if (!$stmt->fetchColumn()) {
                $missing[] = 'نوع العلاج';
                break;
            }
        }
        if (!validDate($treatment_date) || $treatment_date > $today) {
            $missing[] = 'تاريخ العلاج (لا يكون في المستقبل)';
        }
        if ($followup_date && $followup_date < $today) {
            $missing[] = 'موعد متابعة لاحق لليوم';
        }
        $missing = array_merge($missing, paymentMissing($payment, $payment_amount, $cost, $cost));
        // الموعد يجب أن يخص المريض نفسه
        if ($appointment_id) {
            $stmt = $pdo->prepare("SELECT patient_id FROM appointments WHERE id = ?");
            $stmt->execute([$appointment_id]);
            if ((int)$stmt->fetchColumn() !== $patient_id) {
                $appointment_id = null;
            }
        }
    } catch (PDOException $e) {
        $missing[] = 'البيانات (' . $e->getMessage() . ')'; // تُهرَّب مع الرسالة
    }

    if ($missing) {
        $error_message = 'أكمل قبل الحفظ: ' . htmlspecialchars(implode('، ', $missing));
        $form_post = true;
    } else {
        try {
            $pdo->beginTransaction();
            $details = trim($_POST['treatment_details'] ?? '');
            $option_ids = json_decode((string)($_POST['option_ids'] ?? ''), true);
            $parts = count($types_chosen) > 1
                ? splitTreatmentParts($pdo, $types_chosen, is_array($option_ids) ? $option_ids : [], $teeth, $stages, $cost, $details)
                : [['type' => $treatment_type, 'cost' => $cost, 'details' => $details, 'stages' => $stages]];

            $stmt = $pdo->prepare("
                INSERT INTO treatments (patient_id, appointment_id, treatment_date, treatment_type,
                                        symptoms, diagnosis, treatment_details, medications, cost, agreed_cost_note,
                                        next_appointment_date, notes, doctor_id, teeth_numbers, treatment_stages,
                                        status, completed_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(?, NOW(), NULL))
            ");
            foreach ($parts as $i => &$part) {
                // الموعد والملاحظات والكلفة المتفق عليها والمتابعة تُسجَّل مرة واحدة مع العلاج الأول
                $first = $i === 0;
                $stmt->execute([
                    $patient_id, $first ? $appointment_id : null, $treatment_date, $part['type'],
                    trim($_POST['symptoms'] ?? ''), trim($_POST['diagnosis'] ?? ''), $part['details'],
                    trim($_POST['medications'] ?? ''), $part['cost'],
                    $first ? (mb_substr(trim($_POST['agreed_cost_note'] ?? ''), 0, 500) ?: null) : null,
                    $first ? $followup_date : null, $first ? trim($_POST['notes'] ?? '') : '', $doctor_id,
                    json_encode($teeth), json_encode($complete_now ? closeStages($part['stages'], $today) : $part['stages'], JSON_UNESCAPED_UNICODE),
                    $complete_now ? 'completed' : 'in_progress', (int)$complete_now,
                ]);
                $part['id'] = $pdo->lastInsertId();
            }
            unset($part);
            $treatment_id = $parts[0]['id'];
            // الأسنان محفوظة في teeth_numbers (FDI)؛ جدول tooth_treatments يقبل ترقيم 1-32 فقط ولا تقرؤه أي صفحة

            // ربط العلاج بموعد يغلق الموعد
            if ($appointment_id) {
                $stmt = $pdo->prepare("UPDATE appointments SET status = 'completed', doctor_entry_time = NOW() WHERE id = ?");
                $stmt->execute([$appointment_id]);
            }

            $stmt = $pdo->prepare("UPDATE patients SET last_visit_date = ? WHERE id = ?");
            $stmt->execute([$treatment_date, $patient_id]);

            createTreatmentFollowUp($pdo, $treatment_id, $patient_id, $treatment_date, $period, $followup_date,
                                    $priority, trim($_POST['follow_up_notes'] ?? ''), $doctor_id);

            // ضمن نفس المعاملة: لا يُحفظ العلاج دون دفعته ولا العكس (وتُحدَّث حالة دفع العلاج)
            $payment_message = '';
            if ($payment['mode'] && count($parts) === 1) {
                $payment_message = recordTreatmentPayment($patient_id, $treatment_id, $payment, $payment_amount, $cost);
            } elseif ($payment['mode']) {
                // الدفعة تسدّد العلاجات بالترتيب
                $remaining = $payment_amount;
                foreach ($parts as $part) {
                    $share = round(min($remaining, (float)$part['cost']), 2);
                    if ($share > 0) {
                        recordTreatmentPayment($patient_id, $part['id'], $payment, $share, $part['cost']);
                        $remaining = round($remaining - $share, 2);
                    }
                }
                $payment_message = ' وتسجيل دفعة بمبلغ ' . formatSyrianCurrency($payment_amount) . ' ل.س ('
                    . ($cost > $payment_amount ? 'المتبقي ' . formatSyrianCurrency($cost - $payment_amount) . ' ل.س' : 'مدفوع بالكامل') . ')';
            } else {
                // قد يكون للمريض رصيد زائد يُخصم من المستحق على العلاج الجديد
                updatePatientPaymentStatuses($patient_id);
            }

            if ($complete_now) {
                foreach ($parts as $part) {
                    logTreatmentActivity($pdo, $doctor_id, 'complete_treatment', $part['id'], 'تم حفظ العلاج وإكماله للمريض');
                }
            }
            $pdo->commit();
            if ($submission) {
                $_SESSION['saved_treatments'][$submission] = true;
            }
            if ($complete_now) {
                $_SESSION['patient_profile_success'] = 'تم حفظ العلاج وإكماله' . ($payment_message ?: ' بنجاح');
                header('Location: patient_profile.php?id=' . $patient_id . '#treatments');
                exit;
            }
            if ($payment_message) {
                $_SESSION['new_treatment_message'] = 'تم حفظ العلاج' . $payment_message;
            }
            header('Location: treatments.php?new_treatment=1');
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error_message = 'خطأ في حفظ العلاج: ' . htmlspecialchars($e->getMessage());
            $form_post = true;
        }
    }
}

// ---------- بيانات الصفحة ----------
$view_mode = isset($_GET['complete_id']);
$view_treatment = null;
if ($view_mode) {
    try {
        $stmt = $pdo->prepare("
            SELECT t.*, COALESCE(tt.name_ar, t.treatment_type) AS type_name
            FROM treatments t
            LEFT JOIN treatment_types tt ON tt.code = t.treatment_type
            WHERE t.id = ?
        ");
        $stmt->execute([(int)$_GET['complete_id']]);
        $view_treatment = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$view_treatment) {
            $error_message = 'العلاج غير موجود';
        }
    } catch (PDOException $e) {
        $error_message = 'خطأ في جلب بيانات العلاج: ' . htmlspecialchars($e->getMessage());
    }
    $view_mode = (bool)$view_treatment;
}

try {
    // المرضى (مع مريض العلاج المفتوح حتى لو لم يعد نشطاً)
    $stmt = $pdo->prepare("
        SELECT id, name, phone, age, date_of_birth, medical_history, allergies
        FROM patients
        WHERE status = 'active' OR id = ?
        ORDER BY name
    ");
    $stmt->execute([$view_treatment['patient_id'] ?? $treatment_to_edit['patient_id'] ?? 0]);
    $patients = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
        if ($p['date_of_birth']) {
            $p['age'] = (new DateTime($p['date_of_birth']))->diff(new DateTime($today))->y;
        }
        $patients[] = [
            'id' => (int)$p['id'], 'name' => $p['name'], 'phone' => (string)$p['phone'],
            'age' => $p['age'] !== null ? (int)$p['age'] : null,
            'history' => (string)$p['medical_history'], 'allergies' => (string)$p['allergies'],
        ];
    }

    // مواعيد اليوم التي لم يُسجَّل لها علاج، مجمّعة حسب المريض
    $stmt = $pdo->query("
        SELECT a.id, a.patient_id, a.appointment_time, a.treatment_type
        FROM appointments a
        WHERE a.appointment_date = CURDATE() AND a.status IN ('scheduled', 'confirmed')
          AND NOT EXISTS (SELECT 1 FROM treatments t WHERE t.appointment_id = a.id)
        ORDER BY a.appointment_time
    ");
    $appointments = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
        $appointments[$a['patient_id']][] = ['id' => (int)$a['id'], 'label' => 'اليوم ' . substr($a['appointment_time'], 0, 5) . ' — ' . $a['treatment_type']];
    }

    // أنواع العلاج وخياراتها ومراحل كل خيار
    $stage_rows = $pdo->query("
        SELECT treatment_option_id, title_ar, description_ar, duration_ar
        FROM treatment_stages WHERE is_active = 1
        ORDER BY treatment_option_id, stage_order
    ")->fetchAll(PDO::FETCH_ASSOC);
    $stages_by_option = [];
    foreach ($stage_rows as $s) {
        $stages_by_option[$s['treatment_option_id']][] = ['title' => $s['title_ar'], 'desc' => (string)$s['description_ar'], 'duration' => (string)$s['duration_ar']];
    }
    $option_rows = $pdo->query("
        SELECT * FROM treatment_options WHERE is_active = 1
        ORDER BY treatment_type_code, display_order, name_ar
    ")->fetchAll(PDO::FETCH_ASSOC);
    $options_by_type = [];
    foreach ($option_rows as $o) {
        $options_by_type[$o['treatment_type_code']][] = [
            'id' => (int)$o['id'], 'name' => $o['name_ar'], 'desc' => (string)$o['description_ar'],
            'price' => (float)$o['price'], 'unit' => $o['price_unit'] ?? 'tooth', 'stages' => $stages_by_option[$o['id']] ?? [],
        ];
    }
    $types = [];
    foreach ($pdo->query("SELECT code, name_ar, description_ar, icon_class FROM treatment_types WHERE is_active = 1 ORDER BY display_order, name_ar") as $t) {
        $types[] = [
            'code' => $t['code'], 'color' => treatmentColor($t['code']), 'name' => $t['name_ar'], 'desc' => (string)$t['description_ar'],
            'icon' => $t['icon_class'] ?: 'fas fa-tooth', 'options' => $options_by_type[$t['code']] ?? [],
        ];
    }
} catch (PDOException $e) {
    $error_message = $error_message ?: 'خطأ في تحميل البيانات: ' . htmlspecialchars($e->getMessage());
    $patients = $types = [];
    $appointments = [];
}

// الحالة الأولى للنموذج
$initial = ['patientId' => null, 'appointmentId' => null, 'teeth' => [], 'dentition' => null, 'type' => null, 'options' => null,
            'stages' => [], 'date' => $today, 'cost' => null, 'discount' => 0, 'fields' => [], 'followup' => null, 'payment' => null,
            'paid' => 0, 'costOpen' => false];
if ($view_mode) {
    // إكمال علاج محفوظ
    $saved_options = [];
    foreach ($options_by_type[$view_treatment['treatment_type']] ?? [] as $o) {
        if ($view_treatment['treatment_details'] !== null && mb_strpos($view_treatment['treatment_details'], $o['name']) !== false) {
            $saved_options[] = $o['id'];
        }
    }
    $initial = array_merge($initial, [
        'patientId' => (int)$view_treatment['patient_id'],
        'teeth' => parseTeeth($view_treatment['teeth_numbers'] ?? '[]'),
        'type' => $view_treatment['treatment_type'],
        'typeName' => $view_treatment['type_name'],
        'options' => $saved_options,
        'stages' => cleanStages($view_treatment['treatment_stages'] ?? '[]'),
        'date' => $view_treatment['treatment_date'],
        'cost' => $view_treatment['cost'],
        'fields' => [
            'symptoms' => (string)$view_treatment['symptoms'], 'diagnosis' => (string)$view_treatment['diagnosis'],
            'treatment_details' => (string)$view_treatment['treatment_details'], 'medications' => (string)$view_treatment['medications'],
            'notes' => (string)$view_treatment['notes'], 'completion_notes' => (string)$view_treatment['completion_notes'],
        ],
    ]);
    // المدفوع قبل الآن؛ وعلاج بلا تكلفة مسجلة تُدخل تكلفته هنا وتُحسب له دفعاته المرتبطة به
    $initial['costOpen'] = !(float)$view_treatment['cost'];
    if ($initial['costOpen']) {
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE treatment_id = ?");
        $stmt->execute([$view_treatment['id']]);
        $initial['paid'] = (float)$stmt->fetchColumn();
    } else {
        $initial['paid'] = treatmentPaidAmounts($view_treatment['patient_id'])[$view_treatment['id']] ?? 0;
    }
    if ($post_action === 'complete_treatment') {
        // تعذّر الإكمال: تبقى المراحل والدفعة كما أدخلها الطبيب
        $initial['stages'] = $stages;
        $initial['payment'] = postedPayment();
        $initial['fields']['treatment_details'] = (string)($_POST['treatment_details'] ?? '');
        $initial['fields']['completion_notes'] = (string)($_POST['completion_notes'] ?? '');
        if ($initial['costOpen']) {
            $initial['cost'] = postedCost() ?? $initial['cost'];
        }
    }
} elseif ($edit_mode) {
    // تعديل علاج محفوظ (بالقيم المُدخلة إن تعذّر الحفظ)
    $saved_stages = cleanStages($treatment_to_edit['treatment_stages'] ?? '[]');
    $option_ids = json_decode($_POST['option_ids'] ?? '', true);
    if (!is_array($option_ids)) {
        $option_ids = array_column($saved_stages, 'option_id');
        foreach ($options_by_type[$treatment_to_edit['treatment_type']] ?? [] as $o) {
            if (mb_strpos((string)$treatment_to_edit['treatment_details'], $o['name']) !== false) {
                $option_ids[] = $o['id'];
            }
        }
    }
    $type_names = array_column($types, 'name', 'code');
    $initial = array_merge($initial, [
        'patientId' => (int)$treatment_to_edit['patient_id'],
        'teeth' => parseTeeth(preg_split('/[\s,،]+/u', latinDigits($treatment_to_edit['teeth']), -1, PREG_SPLIT_NO_EMPTY)),
        'type' => $treatment_to_edit['treatment_type'],
        'typeName' => $type_names[$treatment_to_edit['treatment_type']] ?? $treatment_to_edit['treatment_type'],
        'options' => array_values(array_unique(array_map('intval', $option_ids))),
        'stages' => $saved_stages,
        'date' => $treatment_to_edit['treatment_date'],
        'cost' => is_numeric($treatment_to_edit['cost']) ? $treatment_to_edit['cost'] : null,
        'fields' => array_map('strval', array_intersect_key($treatment_to_edit, array_flip([...TEXT_FIELDS, 'completion_notes']))),
        'followup' => ['period' => '', 'date' => (string)$treatment_to_edit['next_appointment_date']],
        'paid' => treatmentPaidAmounts($treatment_to_edit['patient_id'])[$treatment_to_edit['id']] ?? 0,
    ]);
} elseif ($form_post) {
    // إعادة تعبئة النموذج بعد خطأ في الحفظ
    $option_ids = json_decode($_POST['option_ids'] ?? '[]', true);
    $initial = array_merge($initial, [
        'patientId' => (int)($_POST['patient_id'] ?? 0) ?: null,
        'appointmentId' => (int)($_POST['appointment_id'] ?? 0) ?: null,
        'teeth' => parseTeeth($_POST['selected_teeth'] ?? '[]'),
        'dentition' => in_array($_POST['dentition_type'] ?? '', ['perm', 'mixed', 'prim'], true) ? $_POST['dentition_type'] : null,
        'type' => $_POST['treatment_type'] ?? null,
        'types' => json_decode((string)($_POST['treatment_types'] ?? ''), true) ?: [],
        'options' => is_array($option_ids) ? array_map('intval', $option_ids) : [],
        'stages' => cleanStages($_POST['treatment_stages'] ?? '[]'),
        'date' => $_POST['treatment_date'] ?? $today,
        'cost' => postedCost(),
        'discount' => (float)($_POST['discount'] ?? 0),
        'fields' => array_combine(TEXT_FIELDS, array_map(fn($k) => is_string($_POST[$k] ?? null) ? $_POST[$k] : '', TEXT_FIELDS)),
        'followup' => [
            'period' => (string)($_POST['follow_up_period'] ?? ''), 'date' => (string)($_POST['next_appointment_date'] ?? ''),
            'priority' => (string)($_POST['follow_up_priority'] ?? 'normal'), 'notes' => (string)($_POST['follow_up_notes'] ?? ''),
        ],
        'payment' => $payment,
    ]);
} else {
    // روابط جاهزة: ?patient_id= أو ?appointment_id= (من المواعيد أو ملف المريض)
    $initial['patientId'] = (int)($_GET['patient_id'] ?? 0) ?: null;
    if ($pre_appointment = (int)($_GET['appointment_id'] ?? 0)) {
        foreach ($appointments as $pid => $list) {
            if (in_array($pre_appointment, array_column($list, 'id'), true)) {
                $initial['patientId'] = (int)$pid;
                $initial['appointmentId'] = $pre_appointment;
            }
        }
    }
}

$page_data = [
    'mode' => $view_mode ? 'complete' : ($edit_mode ? 'edit' : 'new'),
    'today' => $today,
    'patients' => $patients,
    'appointments' => $appointments,
    'types' => $types,
    'initial' => $initial,
];

// Header configuration
if ($view_mode) {
    $patient_name = '';
    foreach ($patients as $p) {
        if ($p['id'] === (int)$view_treatment['patient_id']) {
            $patient_name = $p['name'];
        }
    }
    $pageTitle = 'إكمال العلاج';
    $pageIcon = 'fas fa-check-circle';
    $pageSubtitle = 'المريض: ' . $patient_name . ' · ' . $view_treatment['type_name'] . ' — تابع المراحل ثم أنهِ العلاج';
} elseif ($edit_mode) {
    $pageTitle = 'تعديل العلاج';
    $pageIcon = 'fas fa-edit';
    $pageSubtitle = 'المريض: ' . $treatment_to_edit['patient_name'] . ' — عدّل ما تريد ثم احفظ التعديلات';
} else {
    $pageTitle = 'علاج جديد';
    $pageIcon = 'fas fa-tooth';
    $pageSubtitle = 'اختر المريض والأسنان ونوع العلاج، ثم تابع المراحل أثناء الجلسة.';
}
$currentPage = 'treatments';
$css_version = @filemtime(__DIR__ . '/../assets/css/treatment-form.css') ?: 1;
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $pageTitle ?> - عيادة الأسنان</title>
    <link href="../assets/vendor/tailwind-2.2.19.min.css" rel="stylesheet">
    <link href="../assets/vendor/fontawesome/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/treatment-form.css?v=<?= $css_version ?>" rel="stylesheet">
</head>
<body class="bg-gray-50">
    <?php include 'includes/doctor_header.php'; ?>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        <?php if ($success_message): ?>
            <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded-lg mb-5">
                <i class="fas fa-check-circle ml-1"></i> <?= htmlspecialchars($success_message) ?>
            </div>
        <?php endif; ?>
        <?php if ($error_message): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded-lg mb-5">
                <i class="fas fa-exclamation-triangle ml-1"></i> <?= $error_message /* مُهرَّب عند إنشائه */ ?>
            </div>
        <?php endif; ?>

        <form method="POST" id="treatmentForm" class="tx" novalidate>
            <input type="hidden" name="action" id="txAction" value="<?= $view_mode ? 'complete_treatment' : ($edit_mode ? 'edit' : 'save_treatment') ?>">
            <?php if ($view_mode): ?>
                <input type="hidden" name="treatment_id" value="<?= (int)$view_treatment['id'] ?>">
                <input type="hidden" name="force_complete" id="forceComplete" value="">
            <?php elseif (!$edit_mode): ?>
                <input type="hidden" name="complete_now" id="completeNow" value="">
                <input type="hidden" name="form_token" value="<?= bin2hex(random_bytes(16)) ?>">
            <?php endif; ?>
            <input type="hidden" name="selected_teeth" id="selectedTeeth" value="[]">
            <input type="hidden" name="treatment_stages" id="stagesJson" value="[]">
            <input type="hidden" name="treatment_type" id="treatmentType" value="">
            <input type="hidden" name="treatment_types" id="treatmentTypes" value="">
            <input type="hidden" name="option_ids" id="optionIds" value="[]">

            <!-- ============ المريض والموعد ============ -->
            <section class="card">
                <h2 class="card-title"><i class="fas fa-user"></i><?= $edit_mode ? 'المريض والطبيب' : 'المريض والموعد' ?></h2>
                <div class="patient-row">
                    <div>
                        <label class="lbl" for="patientSearch">المريض <span class="req">*</span></label>
                        <div id="patientPick" class="search">
                            <select name="patient_id" id="patientSelect" class="field">
                                <option value="">اختر المريض...</option>
                                <?php foreach ($patients as $p): ?>
                                    <option value="<?= $p['id'] ?>" data-name="<?= htmlspecialchars($p['name']) ?>" data-phone="<?= htmlspecialchars($p['phone']) ?>" data-age="<?= $p['age'] ?? '' ?>"><?= htmlspecialchars($p['name']) ?> - <?= htmlspecialchars($p['phone']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="patient-chip" id="patientChip" hidden></div>
                        <div class="medical" id="medicalAlert" hidden></div>
                    </div>
                    <?php if ($edit_mode): ?>
                    <div>
                        <label class="lbl" for="editDoctor">الطبيب المعالج <span class="req">*</span></label>
                        <select class="select" id="editDoctor" name="doctor_id">
                            <?php foreach ($edit_doctors as $id => $name): ?>
                                <option value="<?= $id ?>"<?= (int)$treatment_to_edit['doctor_id'] === $id ? ' selected' : '' ?>><?= htmlspecialchars(doctorLabel($name)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div<?= $view_mode || $edit_mode ? ' hidden' : '' ?>>
                        <label class="lbl" for="appointment">الموعد <span class="optional">(اختياري)</span></label>
                        <select class="select" id="appointment" name="appointment_id" disabled>
                            <option value="">اختر المريض أولاً</option>
                        </select>
                        <div class="hint">ربط العلاج بموعد اليوم يغلق الموعد تلقائياً عند الحفظ.</div>
                    </div>
                </div>

                <div class="dent">
                    <label class="lbl">نوع الإطباق</label>
                    <div class="pills" role="radiogroup">
                        <label class="pill"><input type="radio" name="dentition_type" value="perm" checked><span>أسنان دائمة<small>بالغون</small></span></label>
                        <label class="pill"><input type="radio" name="dentition_type" value="mixed"><span>مختلطة<small>6–12 سنة</small></span></label>
                        <label class="pill"><input type="radio" name="dentition_type" value="prim"><span>أسنان لبنية<small>أطفال</small></span></label>
                    </div>
                    <div class="auto-note" id="autoNote"></div>
                </div>
            </section>

            <!-- ============ مخطط الأسنان ============ -->
            <div class="dc" id="dentalChart">
                <div class="dc-head">
                    <div>
                        <h2><?= $view_mode ? 'الأسنان المعالجة في هذا العلاج' : 'اختيار الأسنان المراد علاجها' ?></h2>
                        <p>الترقيم وفق نظام FDI، والمخطط من منظور الطبيب المقابل للمريض.</p>
                    </div>
                </div>
                <div class="dc-body">
                    <div class="chart">
                        <svg id="dcSvg" viewBox="0 0 760 700" role="group" aria-label="مخطط الأسنان"></svg>
                        <div class="legend">
                            <span><i class="sw"></i>سن دائم</span>
                            <span><i class="sw m"></i>سن لبني</span>
                            <span><i class="sw s"></i>محدد للعلاج</span>
                        </div>
                        <div class="quads" id="dcQuads" dir="ltr"></div>
                    </div>
                    <aside class="panel">
                        <h3>الأسنان المحددة <span id="dcCount">0</span></h3>
                        <div class="actions">
                            <button type="button" class="btn primary" data-act="all">تحديد الكل</button>
                            <button type="button" class="btn ghost" data-act="clear">مسح التحديد</button>
                            <button type="button" class="btn" data-act="upper">الفك العلوي</button>
                            <button type="button" class="btn" data-act="lower">الفك السفلي</button>
                        </div>
                        <ul class="list" id="dcList"></ul>
                    </aside>
                </div>
                <?php if ($edit_mode && ($legacy_teeth = array_filter($saved_teeth, fn($t) => !validToothNumber($t)))): ?>
                    <div class="hint" style="padding: 0 16px 14px;">أرقام محفوظة بترقيم قديم لا تظهر على المخطط: <?= htmlspecialchars(implode('، ', $legacy_teeth)) ?> — تبقى كما هي ما لم تغيّر التحديد.</div>
                <?php endif; ?>
            </div>

            <!-- ============ نوع العلاج / التفاصيل / المراحل ============ -->
            <div class="work">
                <section class="card">
                    <h2 class="card-title"><i class="fas fa-stethoscope"></i>نوع العلاج</h2>
                    <?php if (!$view_mode && !$edit_mode): ?>
                        <p class="hint" style="margin: -6px 0 10px;">يمكن اختيار أكثر من علاج لنفس السن (مثل: علاج جذور + تاج)، ويُحفظ كل منها علاجاً مستقلاً.</p>
                    <?php endif; ?>
                    <div class="types" id="types"></div>
                </section>

                <div class="col">
                    <section class="card">
                        <h2 class="card-title"><i class="fas fa-list-check"></i><span id="optsTitle">خيارات العلاج</span><span class="aside" id="optsAside"></span></h2>
                        <div class="opts" id="opts"><p class="empty">اختر نوع العلاج لعرض خياراته.</p></div>
                    </section>

                    <section class="card cost">
                        <h2 class="card-title"><i class="fas fa-receipt"></i>ملخص التكلفة</h2>
                        <ul class="cost-lines" id="costLines"></ul>
                        <div class="cost-row"<?= $view_mode ? ' hidden' : '' ?>>
                            <label for="discount">الخصم (%)</label>
                            <input class="field" type="number" id="discount" name="discount" min="0" max="100" value="0" inputmode="numeric">
                        </div>
                        <div class="total">
                            <span>التكلفة الإجمالية</span>
                            <span class="total-box"><input class="field" type="text" id="costInput" name="cost" data-money dir="ltr" inputmode="decimal" autocomplete="off" placeholder="0" aria-label="التكلفة الإجمالية"> ل.س</span>
                        </div>
                        <div class="total-foot">
                            <span class="hint" id="costHint"></span>
                            <button type="button" class="link" id="costAuto" hidden></button>
                            <?php if ($view_mode): ?>
                                <a class="link" id="editTreatment" href="treatments.php?action=edit&amp;id=<?= (int)$view_treatment['id'] ?>&amp;back=complete"><i class="far fa-pen-to-square"></i> تعديل العلاج والتكلفة</a>
                            <?php endif; ?>
                        </div>
                        <?php if (!$view_mode): ?>
                        <details class="more" id="agreedBox">
                            <summary><i class="fas fa-plus"></i>الكلفة المتفق عليها (إعادة التأهيل)</summary>
                            <div class="inner">
                                <div>
                                    <label class="lbl" for="agreedNote">ملاحظة الكلفة المتفق عليها</label>
                                    <textarea class="field" id="agreedNote" name="agreed_cost_note" maxlength="500" placeholder="مثال: الاتفاق على 15,000,000 ل.س لكامل الحالة، تُدفع على 3 دفعات"></textarea>
                                    <div class="hint">ملاحظة للاطلاع، لا تغيّر التكلفة الإجمالية ولا رصيد المريض.</div>
                                </div>
                            </div>
                        </details>
                        <?php elseif ((string)($view_treatment['agreed_cost_note'] ?? '') !== ''): ?>
                        <div class="agreed"><b><i class="fas fa-handshake"></i> الكلفة المتفق عليها (إعادة التأهيل)</b><p><?= nl2br(htmlspecialchars($view_treatment['agreed_cost_note'])) ?></p></div>
                        <?php endif; ?>
                    </section>

                    <section class="card">
                        <h2 class="card-title"><i class="fas fa-hand-holding-dollar"></i><?= $edit_mode ? 'الدفعات' : 'الدفعة' ?><span class="pay-state" id="payState" hidden></span></h2>
                        <div class="seg3" id="payModes" role="radiogroup" aria-label="تسجيل دفعة مع العلاج">
                            <label class="pill"><input type="radio" name="payment_mode" value="" checked><span>بدون دفعة<small>تُسجَّل لاحقاً</small></span></label>
                            <label class="pill"><input type="radio" name="payment_mode" value="partial"><span>دفعة جزئية<small>تحديد المبلغ</small></span></label>
                            <label class="pill"><input type="radio" name="payment_mode" value="full"><span>دفع كامل<small><?= $view_mode ? 'كل المتبقي' : 'كل التكلفة' ?></small></span></label>
                        </div>
                        <div class="pay-body" id="payBody" hidden>
                            <div id="payAmountBox">
                                <label class="lbl" for="payAmount">المبلغ المدفوع الآن <span class="req">*</span></label>
                                <div class="pay-amount">
                                    <span class="total-box"><input class="field" type="text" id="payAmount" name="payment_amount" data-money dir="ltr" inputmode="decimal" autocomplete="off" placeholder="0" aria-describedby="payHint"> ل.س</span>
                                    <span class="pay-quick" role="group" aria-label="نسبة من <?= $view_mode ? 'المتبقي' : 'التكلفة' ?>">
                                        <button type="button" class="btn sm" data-pct="25">25%</button>
                                        <button type="button" class="btn sm" data-pct="50">50%</button>
                                        <button type="button" class="btn sm" data-pct="75">75%</button>
                                    </span>
                                </div>
                            </div>
                            <div class="hint" id="payHint" aria-live="polite"></div>

                            <div class="pay-sum" id="paySum">
                                <div class="pay-bar" aria-hidden="true"><i id="payBar"></i></div>
                                <div class="pay-figs" id="payFigs">
                                    <span>التكلفة<b id="payCost"></b></span>
                                    <span id="payBeforeBox" hidden>المدفوع سابقاً<b id="payBefore"></b></span>
                                    <span class="now">المدفوع الآن<b id="payNow"></b></span>
                                    <span class="left">المتبقي<b id="payLeft"></b></span>
                                </div>
                            </div>

                            <div>
                                <span class="lbl">طريقة الدفع</span>
                                <div class="pay-methods" role="radiogroup" aria-label="طريقة الدفع">
                                    <?php foreach (PAYMENT_METHODS as $value => $label): ?>
                                        <label class="pill"><input type="radio" name="payment_method" value="<?= $value ?>"<?= $value === 'cash' ? ' checked' : '' ?>><span><i class="fas <?= ['cash' => 'fa-money-bill-wave', 'card' => 'fa-credit-card', 'bank_transfer' => 'fa-building-columns', 'insurance' => 'fa-user-shield'][$value] ?>"></i><?= $label ?></span></label>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <div class="grid2">
                                <div>
                                    <label class="lbl" for="payReceipt">رقم الإيصال <span class="optional">(اختياري)</span></label>
                                    <input class="field" type="text" id="payReceipt" name="receipt_number" maxlength="50" autocomplete="off">
                                </div>
                                <div>
                                    <label class="lbl" for="payNotes">ملاحظات الدفعة <span class="optional">(اختياري)</span></label>
                                    <input class="field" type="text" id="payNotes" name="payment_notes" maxlength="500">
                                </div>
                            </div>
                            <div class="hint"><i class="fas fa-circle-info"></i> تُسجَّل الدفعة بتاريخ اليوم وترتبط بهذا العلاج في حساب المريض.</div>
                        </div>
                        <?php if ($edit_mode): ?>
                        <div class="total-foot">
                            <a class="link" target="_blank" href="patient_profile.php?id=<?= (int)$treatment_to_edit['patient_id'] ?>#accounts"><i class="fas fa-file-invoice-dollar"></i> حساب المريض وتعديل الدفعات</a>
                            <a class="link" target="_blank" href="../nurse/patient_balance.php?action=add_payment&amp;patient_id=<?= (int)$treatment_to_edit['patient_id'] ?>&amp;treatment_id=<?= (int)$treatment_to_edit['id'] ?>"><i class="fas fa-plus"></i> تسجيل دفعة</a>
                        </div>
                        <?php endif; ?>
                    </section>

                    <section class="card">
                        <h2 class="card-title"><i class="fas fa-file-medical"></i>معلومات العلاج الأساسية</h2>
                        <div class="grid2">
                            <div>
                                <label class="lbl" for="tDate">تاريخ العلاج <span class="req">*</span></label>
                                <input class="field" type="date" id="tDate" name="treatment_date" max="<?= $today ?>">
                            </div>
                            <div>
                                <span class="lbl">المدة المتوقعة</span>
                                <div class="readout" id="durationOut">—</div>
                                <div class="hint">محسوبة من مجموع مدد المراحل.</div>
                            </div>
                        </div>
                        <details class="more" id="moreDetails">
                            <summary><i class="fas fa-plus"></i>الأعراض والتشخيص والأدوية</summary>
                            <div class="inner">
                                <div><label class="lbl" for="symptoms">الأعراض</label><textarea class="field" id="symptoms" name="symptoms" placeholder="مثال: ألم عند المضغ منذ أسبوع"></textarea></div>
                                <div><label class="lbl" for="diagnosis">التشخيص</label><textarea class="field" id="diagnosis" name="diagnosis"></textarea></div>
                                <div><label class="lbl" for="details">تفاصيل العلاج</label><textarea class="field" id="details" name="treatment_details"></textarea></div>
                                <div><label class="lbl" for="meds">الأدوية الموصوفة</label><textarea class="field" id="meds" name="medications" placeholder="اسم الدواء، الجرعة، المدة"></textarea></div>
                                <div><label class="lbl" for="notes">ملاحظات إضافية</label><textarea class="field" id="notes" name="notes" placeholder="تعليمات للمريض أو ملاحظات أخرى"></textarea></div>
                            </div>
                        </details>
                    </section>

                    <?php if (!$view_mode): ?>
                    <section class="card">
                        <h2 class="card-title"><i class="fas fa-calendar-check"></i>المتابعة</h2>
                        <label class="lbl">متابعة تلقائية بعد</label>
                        <div class="seg2" role="radiogroup">
                            <label class="pill"><input type="radio" name="follow_up_period" value="" checked><span>بدون</span></label>
                            <label class="pill"><input type="radio" name="follow_up_period" value="3"><span>3 أشهر</span></label>
                            <label class="pill"><input type="radio" name="follow_up_period" value="6"><span>6 أشهر</span></label>
                            <label class="pill"><input type="radio" name="follow_up_period" value="9"><span>9 أشهر</span></label>
                        </div>
                        <div class="grid2" style="margin-top: 14px;">
                            <div>
                                <label class="lbl" for="fDate">موعد المتابعة</label>
                                <input class="field" type="date" id="fDate" name="next_appointment_date"<?php if (!$edit_mode || (string)$treatment_to_edit['next_appointment_date'] === '' || $treatment_to_edit['next_appointment_date'] >= $today): ?> min="<?= $today ?>"<?php endif; ?>>
                                <div class="hint" id="fHint">اختر مدة أعلاه أو حدد تاريخاً بنفسك.</div>
                            </div>
                            <?php if (!$edit_mode): ?>
                            <div>
                                <label class="lbl" for="fPriority">أولوية المتابعة</label>
                                <select class="select" id="fPriority" name="follow_up_priority">
                                    <?php foreach (FOLLOWUP_PRIORITY_LABELS as $value => $label): ?>
                                        <option value="<?= $value ?>"><?= $label ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php if (!$edit_mode): ?>
                        <label class="lbl" for="fNotes" style="margin-top: 14px;">ملاحظات المتابعة <span class="optional">(اختياري)</span></label>
                        <input class="field" type="text" id="fNotes" name="follow_up_notes" maxlength="500" placeholder="مثال: فحص التئام الجرح">
                        <?php endif; ?>
                    </section>
                    <?php endif; ?>
                </div>

                <section class="card stages-card">
                    <h2 class="card-title"><i class="fas fa-route"></i>مراحل العلاج<button type="button" class="btn sm stages-all" id="stagesAll" hidden></button></h2>
                    <div class="progress" aria-hidden="true"><i id="progBar"></i></div>
                    <div class="prog-meta"><span id="progText"></span><span id="progTime"></span></div>
                    <ol class="stages" id="stages"></ol>
                    <?php if ($view_mode || ($edit_mode && $edit_completed)): ?>
                        <label class="lbl" for="completionNotes" style="margin-top: 14px;">ملاحظات إنهاء العلاج <span class="optional">(اختياري)</span></label>
                        <textarea class="field" id="completionNotes" name="completion_notes" placeholder="تُحفظ مع العلاج عند إكماله"></textarea>
                    <?php endif; ?>
                </section>
            </div>

            <!-- ============ شريط الحفظ ============ -->
            <div class="savebar">
                <div class="savebar-in">
                    <div class="sum" id="saveSum" aria-live="polite"></div>
                    <a href="<?= htmlspecialchars($edit_mode ? $edit_back_url : 'treatments.php') ?>" class="btn">إلغاء</a>
                    <?php if ($edit_mode): ?>
                        <button type="submit" class="btn primary"><i class="fas fa-floppy-disk"></i> حفظ التعديلات</button>
                    <?php elseif ($view_mode): ?>
                        <button type="button" class="btn" id="saveProgressBtn"><i class="fas fa-save"></i> حفظ التقدم</button>
                        <button type="submit" class="btn indigo" name="after_complete" value="new_treatment"><i class="fas fa-forward"></i> إنهاء وبدء علاج جديد</button>
                        <button type="submit" class="btn primary" id="completeBtn"><i class="fas fa-check"></i> <span id="completeLabel">إكمال العلاج</span></button>
                    <?php else: ?>
                        <button type="submit" class="btn primary" id="saveBtn"><i class="fas fa-floppy-disk"></i> <span id="saveLabel">حفظ العلاج</span></button>
                        <button type="submit" class="btn indigo" id="saveCompleteBtn"><i class="fas fa-check-double"></i> حفظ وإكمال العلاج</button>
                    <?php endif; ?>
                </div>
            </div>
        </form>
    </div>

    <script src="../assets/js/patient-search.js?v=<?= filemtime(__DIR__ . '/../assets/js/patient-search.js') ?>"></script>
    <script src="../assets/js/money-input.js?v=<?= filemtime(__DIR__ . '/../assets/js/money-input.js') ?>"></script>
    <script src="../assets/js/dental-chart.js?v=<?= @filemtime(__DIR__ . '/../assets/js/dental-chart.js') ?: 1 ?>"></script>
    <script src="../assets/js/treatment-mobile.js?v=<?= filemtime(__DIR__ . '/../assets/js/treatment-mobile.js') ?>" defer></script>
    <script>
    /* ================= صفحة العلاج (design/new-treatment.html) ================= */
    (function () {
        const DATA = <?= json_encode($page_data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const RO = DATA.mode === 'complete'; // إكمال علاج محفوظ: البيانات للعرض والمراحل قابلة للتقدم
        const EDIT = DATA.mode === 'edit'; // تعديل علاج محفوظ: كل البيانات قابلة للتغيير
        const MULTI = DATA.mode === 'new'; // علاج جديد: يمكن اختيار أكثر من نوع
        const init = DATA.initial;
        let saved = null; // نوع العلاج المحفوظ وخياراته ومراحله (للعودة إليها عند التعديل)
        const COST_OPEN = init.costOpen; // علاج محفوظ بلا تكلفة: تُدخل عند إكماله
        const $ = s => document.querySelector(s);
        const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        const money = n => Math.round(n).toLocaleString('en-US') + ' ل.س';
        const pad = n => String(n).padStart(2, '0');
        const iso = d => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
        const DENT_NAMES = { perm: 'أسنان دائمة', mixed: 'مختلطة', prim: 'أسنان لبنية' };

        let type = null; // النوع الأول
        let chosenTypes = []; // كل الأنواع المختارة
        let stages = [];
        let costManual = false;
        let detailsDirty = false;

        /* ---------- المريض والموعد ---------- */
        const patientSelect = $('#patientSelect');
        const search = PatientSearch.attach(patientSelect, { inputId: 'patientSearch', placeholder: 'ابحث بالاسم أو رقم الهاتف', inputClass: 'field' });
        const patientById = id => DATA.patients.find(p => String(p.id) === String(id));

        function showPatient(autoDentition) {
            const p = patientById(patientSelect.value);
            const chip = $('#patientChip'), alert = $('#medicalAlert');
            $('#patientPick').hidden = !!p;
            chip.hidden = !p;
            if (p) {
                const meta = [p.phone && '\u200E' + p.phone, p.age !== null ? `العمر ${p.age} سنة` : ''].filter(Boolean).join('، ');
                chip.innerHTML = `<div class="av">${esc(p.name.trim()[0] || '؟')}</div>
                    <div class="t"><a href="patient_profile.php?id=${p.id}" target="_blank" rel="noopener">${esc(p.name)}</a><small>${esc(meta)}</small></div>
                    ${RO || EDIT ? '' : '<button type="button" class="x" aria-label="تغيير المريض"><i class="fas fa-xmark"></i></button>'}`;
                chip.querySelector('.x')?.addEventListener('click', () => {
                    patientSelect.value = '';
                    patientSelect.dispatchEvent(new Event('change'));
                    search.input.focus();
                });
            }
            const alerts = p ? [p.allergies && `<b>الحساسية:</b> ${esc(p.allergies)}`, p.history && `<b>التاريخ المرضي:</b> ${esc(p.history)}`].filter(Boolean) : [];
            alert.hidden = !alerts.length;
            alert.innerHTML = alerts.length ? '<i class="fas fa-triangle-exclamation"></i> تنبيه طبي — ' + alerts.join(' · ') : '';
            fillAppointments(p ? p.id : null);
            if (p && autoDentition && p.age !== null) {
                // اقتراح نوع الإطباق حسب العمر
                const d = p.age < 6 ? 'prim' : p.age <= 12 ? 'mixed' : 'perm';
                setDentition(d);
                const note = $('#autoNote');
                note.textContent = `اختير «${DENT_NAMES[d]}» تلقائياً حسب عمر المريض، ويمكنك تغييره.`;
                note.classList.add('show');
            }
            summary();
        }
        patientSelect.addEventListener('change', () => showPatient(true));

        function fillAppointments(id) {
            const sel = $('#appointment'), list = id ? (DATA.appointments[id] || []) : null;
            sel.disabled = !id || RO;
            sel.innerHTML = !id ? '<option value="">اختر المريض أولاً</option>'
                : `<option value="">${list.length ? 'بدون ربط بموعد' : 'لا توجد مواعيد اليوم لهذا المريض'}</option>` +
                  list.map(a => `<option value="${a.id}">${esc(a.label)}</option>`).join('');
        }

        /* ---------- نوع الإطباق ---------- */
        function setDentition(d) {
            const radio = document.querySelector(`input[name="dentition_type"][value="${d}"]`);
            if (radio) radio.checked = true;
            window.DentalChart.dentition(d);
        }
        document.querySelectorAll('input[name="dentition_type"]').forEach(r => r.addEventListener('change', () => {
            window.DentalChart.dentition(r.value);
            $('#autoNote').classList.remove('show');
        }));
        document.getElementById('dentalChart').addEventListener('teeth-change', e => {
            $('#selectedTeeth').value = JSON.stringify(e.detail.teeth.map(String));
            calc();
        });

        /* ---------- نوع العلاج وخياراته ---------- */
        $('#types').innerHTML = DATA.types.map(t => `<button type="button" class="type" data-t="${esc(t.code)}" aria-pressed="false">
                <span class="ti"><i class="${esc(t.icon)}"></i></span><span><b>${esc(t.name)}</b><small>${esc(t.desc)}</small></span></button>`).join('');
        $('#types').addEventListener('click', e => { const b = e.target.closest('.type'); if (!b || RO) return;
            if (EDIT && b.dataset.t === $('#treatmentType').value) return;
            if (EDIT && saved && b.dataset.t === saved.type) {
                pickType(saved.type, saved.options);
                stages = saved.stages.map(s => ({ ...s }));
                renderStages();
            } else if (MULTI) {
                toggleType(b.dataset.t);
            } else {
                pickType(b.dataset.t);
            }
        });

        // إضافة نوع أو إزالته مع إبقاء خيارات الأنواع الأخرى كما هي
        function toggleType(code) {
            const codes = chosenTypes.map(t => t.code), adding = !codes.includes(code);
            const checked = selectedOptions().map(o => o.id);
            const first = adding && DATA.types.find(t => t.code === code).options[0];
            pickType(adding ? [...codes, code] : codes.filter(c => c !== code), first ? [...checked, first.id] : checked, true);
        }

        function pickType(codes, optionIds, fromUser = !optionIds) {
            codes = [].concat(codes || []);
            const code = codes[0];
            chosenTypes = codes.map(c => DATA.types.find(t => t.code === c)).filter(Boolean);
            type = chosenTypes[0] || null;
            $('#treatmentType').value = code || '';
            $('#treatmentTypes').value = JSON.stringify(codes);
            document.querySelectorAll('.type').forEach(b => b.setAttribute('aria-pressed', codes.includes(b.dataset.t)));
            if (!type && MULTI && !code) {
                $('#optsTitle').textContent = 'خيارات العلاج';
                $('#optsAside').textContent = '';
                $('#opts').innerHTML = '<p class="empty">اختر نوع العلاج لعرض خياراته.</p>';
                onOptionsChange(fromUser);
                return;
            }
            if (!type) {
                // نوع محفوظ لم يعد ضمن الأنواع النشطة
                $('#optsTitle').textContent = 'خيارات العلاج';
                $('#opts').innerHTML = `<p class="empty">${esc(init.typeName || code || '')}</p>`;
                $('#optsAside').textContent = '';
                calc();
                return;
            }
            const many = chosenTypes.length > 1;
            $('#optsTitle').textContent = many ? 'خيارات العلاج' : `خيارات ${type.name}`;
            $('#optsAside').textContent = RO ? '' : 'يمكن اختيار أكثر من خيار';
            window.DentalChart.color(type.color);
            const chosen = optionIds || (type.options[0] ? [type.options[0].id] : []);
            const optionHtml = o => `<label class="opt${RO ? ' is-readonly' : ''}">
                    <input type="checkbox" value="${o.id}" ${chosen.includes(o.id) ? 'checked' : ''} ${RO ? 'disabled' : ''}>
                    <span class="t">${esc(o.name)}${o.desc ? `<small>${esc(o.desc)}</small>` : ''}</span>
                    <span class="p">${o.price > 0 ? money(o.price) : '—'}<small>${o.price <= 0 ? 'حسب الحالة' : o.unit === 'jaw' ? 'للفك الواحد' : o.unit === 'mouth' ? 'للفم كاملاً' : 'للسن الواحد'}</small></span></label>`;
            $('#opts').innerHTML = chosenTypes.map(t => (many ? `<h3 class="opts-type"><i class="${esc(t.icon)}"></i> ${esc(t.name)}</h3>` : '')
                + (t.options.map(optionHtml).join('') || '<p class="empty">لا توجد خيارات مسجلة لهذا النوع.</p>')).join('');
            if (RO && !chosen.length) $('#opts').innerHTML = '<p class="empty">لم تُحدَّد خيارات لهذا العلاج.</p>';
            onOptionsChange(fromUser);
        }
        $('#opts').addEventListener('change', () => onOptionsChange(true));

        const selectedOptions = () => [...document.querySelectorAll('#opts input:checked')].map(i => chosenTypes.flatMap(t => t.options).find(o => o.id === +i.value)).filter(Boolean);
        const typeNames = () => chosenTypes.map(t => t.name).join(' + ');

        function onOptionsChange(fromUser) {
            const opts = selectedOptions();
            $('#optionIds').value = JSON.stringify(opts.map(o => o.id));
            // تفاصيل العلاج = أسماء الخيارات المختارة ما لم يعدّلها الطبيب
            if (!RO && !detailsDirty) $('#details').value = opts.map(o => o.name).join('، ');
            if (!RO && fromUser) buildStages();
            if (!RO && fromUser) wholeMouth(opts.some(o => o.unit === 'mouth'));
            calc();
        }
        $('#details').addEventListener('input', () => { detailsDirty = true; });

        // علاج للفم كاملاً (كالتقليح) يحدد كل الأسنان ليظهر في المخطط، وإلغاؤه يعيد التحديد السابق
        let beforeMouth = null;
        function wholeMouth(on) {
            if (on && !beforeMouth) {
                beforeMouth = window.DentalChart.get();
                window.DentalChart.all();
            } else if (!on && beforeMouth) {
                window.DentalChart.set(beforeMouth);
                beforeMouth = null;
            }
        }

        /* ---------- التكلفة ---------- */
        const costInput = $('#costInput');
        const costNow = () => MoneyInput.value(costInput) || 0;
        // سعر الخيار للسن أو للفك (مثل الجهاز الأكريلي): يُضرب بعدد الأسنان المحددة أو بعدد الفكوك التي تقع فيها (قبل التحديد يُعرض سعر وحدة واحدة)
        const isUpper = n => [1, 2, 5, 6].includes(Math.floor(n / 10)); // أرباع الفك العلوي في ترقيم FDI
        const selectedJaws = () => [...new Set(window.DentalChart.get().map(n => isUpper(n) ? 'العلوي' : 'السفلي'))];
        const unitCount = o => o.unit === 'mouth' ? 1 : Math.max(1, (o.unit === 'jaw' ? selectedJaws() : window.DentalChart.get()).length);
        function autoCost() {
            const sub = selectedOptions().reduce((a, o) => a + o.price * unitCount(o), 0);
            const disc = Math.min(100, Math.max(0, +$('#discount').value || 0));
            return { sub, disc, total: sub * (1 - disc / 100) };
        }
        function calc() {
            const lines = $('#costLines'), n = window.DentalChart.get().length;
            const { sub, disc, total } = autoCost();
            if (!type && !RO) {
                lines.innerHTML = '<li class="muted">اختر نوع العلاج لعرض التكلفة.</li>';
            } else {
                const opts = selectedOptions();
                // علاج محفوظ: يُعرض الضرب فقط إذا كانت تكلفته محسوبة به (العلاجات الأقدم بسعر سن واحد)
                const byUnits = !RO || COST_OPEN || Math.round(sub) === Math.round(costNow());
                const times = o => byUnits ? unitCount(o) : 1;
                const unitNote = o => {
                    const jaw = o.unit === 'jaw' && byUnits, jaws = selectedJaws();
                    if (o.price <= 0) return '';
                    if (o.unit === 'mouth') return '<small>للفم كاملاً</small>';
                    if (times(o) > 1) return `<small>${money(o.price)} × ${times(o)}${jaw ? ' (الفكان العلوي والسفلي)' : ''}</small>`;
                    return jaw && jaws.length ? `<small>الفك ${jaws[0]}</small>` : '';
                };
                lines.innerHTML = `<li class="muted"><span>عدد الأسنان المحددة</span><span>${n}</span></li>` +
                    (opts.map(o => `<li><span>${esc(o.name)}${unitNote(o)}</span><span>${o.price > 0 ? money(o.price * times(o)) : '—'}</span></li>`).join('') || (RO ? '' : '<li class="muted">لم يُختر أي خيار بعد.</li>')) +
                    (disc && sub && !RO ? `<li class="muted"><span>الخصم ${disc}%</span><span>− ${money(sub * disc / 100)}</span></li>` : '');
                if (!costManual && !RO) costInput.value = total > 0 ? MoneyInput.format(Math.round(total)) : '';
            }
            const autoBtn = $('#costAuto');
            autoBtn.hidden = total <= 0 || (RO ? !COST_OPEN || costNow() === Math.round(total) : !costManual);
            autoBtn.textContent = `احتساب تلقائي (${money(total)})`;
            $('#costHint').textContent = RO ? (COST_OPEN ? 'لم تُسجَّل تكلفة لهذا العلاج، يمكنك إدخالها هنا.' : '') : (type && selectedOptions().length && sub === 0 ? 'لا يوجد سعر محدد لهذه الخيارات، أدخل التكلفة الإجمالية.' : (costManual && costInput.value !== '' ? 'تكلفة معدّلة يدوياً.' : ''));
            renderPayment();
            summary();
        }
        $('#discount').addEventListener('input', calc);
        costInput.addEventListener('input', () => { costManual = costInput.value !== ''; calc(); });
        $('#costAuto').addEventListener('click', () => { costManual = RO; costInput.value = MoneyInput.format(Math.round(autoCost().total)); calc(); });

        /* ---------- الدفعة مع علاج جديد أو عند إكمال علاج محفوظ ---------- */
        const payAmountInput = $('#payAmount');
        const cents = n => Math.round(n * 100) / 100;
        const payDue = () => Math.max(0, cents(costNow() - init.paid)); // المستحق قبل هذه الدفعة
        const payMode = () => document.querySelector('input[name="payment_mode"]:checked')?.value || '';
        const payNow = () => ({ full: payDue(), partial: MoneyInput.value(payAmountInput) })[payMode()] || 0;
        // عند الإكمال يبقى الحساب ظاهراً ليرى الطبيب المتبقي قبل أن يختار
        if (RO || EDIT) $('#payModes').before($('#paySum'));
        if (EDIT) {
            // ملخص الدفعات فقط: تسجيلها وتعديلها من حساب المريض
            $('#payFigs .now').hidden = true;
            $('#payBeforeBox').firstChild.textContent = 'المدفوع';
        }
        function payIssue() {
            const cost = costNow(), due = payDue();
            if (!payMode()) return '';
            if (cost <= 0) return 'أدخل تكلفة العلاج أولاً لتسجيل الدفعة';
            if (payNow() <= 0) return 'أدخل مبلغ الدفعة';
            return payNow() > due ? `مبلغ الدفعة أكبر من ${due < cost ? 'المتبقي على العلاج' : 'تكلفة العلاج'} (${money(due)})` : '';
        }
        function renderPayment() {
            const cost = costNow(), due = payDue(), before = cents(cost - due);
            const settled = cost > 0 && due <= 0; // مدفوع بالكامل من قبل: لا دفعة تُسجَّل
            if (settled) document.querySelector('input[name="payment_mode"][value=""]').checked = true;
            const mode = payMode(), issue = payIssue(), paid = issue ? 0 : payNow(), left = cents(due - paid);
            const untouched = mode === 'partial' && cost > 0 && payAmountInput.value === ''; // لم يُكتب المبلغ بعد: ليس خطأً
            $('#payModes').hidden = settled || EDIT;
            $('#payBody').hidden = !mode;
            $('#payAmountBox').hidden = mode !== 'partial';
            $('#paySum').hidden = cost <= 0 || (!RO && !!issue);
            $('#payCost').textContent = money(cost);
            $('#payBefore').textContent = money(EDIT ? init.paid : before);
            $('#payBeforeBox').hidden = !EDIT && before <= 0;
            $('#payFigs').classList.toggle('has-before', !EDIT && before > 0);
            $('#payNow').textContent = money(paid);
            $('#payLeft').textContent = money(left);
            $('#paySum').classList.toggle('is-full', left <= 0);
            $('#payBar').style.width = (cost > 0 ? (before + paid) / cost * 100 : 0) + '%';
            const hint = $('#payHint');
            hint.textContent = untouched ? 'اكتب المبلغ أو اختر نسبة من التكلفة.' : issue;
            hint.hidden = !hint.textContent;
            hint.classList.toggle('err', !!issue && !untouched);
            payAmountInput.classList.toggle('invalid', !!issue && !untouched);
            document.querySelectorAll('.pay-quick button').forEach(b => {
                b.disabled = cost <= 0;
                b.classList.toggle('on', paid > 0 && paid === Math.round(due * b.dataset.pct / 100));
            });
            const state = $('#payState'), key = left <= 0 ? 'full' : before + paid > 0 ? 'part' : 'none';
            state.hidden = cost <= 0;
            state.className = 'pay-state is-' + key;
            state.textContent = { none: 'غير مدفوع', part: 'مدفوع جزئياً', full: 'مدفوع بالكامل' }[key];
            if (RO) $('#completeLabel').textContent = mode ? 'إكمال مع الدفعة' : 'إكمال العلاج';
            else if (!EDIT) $('#saveLabel').textContent = mode ? 'حفظ العلاج والدفعة' : 'حفظ العلاج';
        }
        document.querySelectorAll('input[name="payment_mode"]').forEach(r => r.addEventListener('change', () => {
            calc();
            if (payMode() === 'partial') payAmountInput.focus();
        }));
        payAmountInput.addEventListener('input', calc);
        document.querySelectorAll('.pay-quick button').forEach(b => b.addEventListener('click', () => {
            payAmountInput.value = MoneyInput.format(Math.round(payDue() * b.dataset.pct / 100));
            calc();
        }));

        /* ---------- المراحل ---------- */
        // دقائق تقريبية من نص المدة ("15 دقيقة"، "ساعة"، "1-2 ساعة")؛ المدد بالأيام والأشهر لا تُجمع
        function minutesOf(text) {
            const t = String(text || '').replace(/[٠-٩]/g, d => d.charCodeAt(0) - 0x0660);
            if (/يوم|أيام|أسبوع|أسابيع|شهر|أشهر|جلس/.test(t)) return null;
            const n = parseFloat((t.match(/\d+(\.\d+)?/) || [])[0]);
            if (/ساعت(ان|ين)/.test(t)) return 120;
            if (/ساع/.test(t)) return (n || 1) * 60;
            return n || null;
        }
        const allStagesDone = () => stages.length > 0 && stages.every(s => s.completed);
        function setStage(s, done, bulk = false) {
            s.completed = done;
            s.completedDate = done ? DATA.today : null;
            s.bulk = bulk; // أُكملت مع غيرها دفعة واحدة: يُتراجع عنها معاً
            if (!done) s.skipped = false;
        }
        const completeAllStages = () => stages.filter(s => !s.completed).forEach(s => setStage(s, true, true));
        $('#stagesAll').addEventListener('click', () => {
            if (allStagesDone()) {
                const bulk = stages.filter(s => s.bulk);
                (bulk.length ? bulk : stages.slice(-1)).forEach(s => setStage(s, false));
            } else {
                completeAllStages();
            }
            renderStages();
        });
        function buildStages() {
            const prev = new Map(stages.map(s => [s.key, s]));
            // مراحل قديمة غير مرتبطة بخيار تبقى مع نوع العلاج المحفوظ
            const loose = EDIT && type?.code === init.type ? stages.filter(s => !s.option_id) : [];
            stages = loose.concat(selectedOptions().flatMap(o => o.stages.map((st, i) => {
                const key = o.id + ':' + i, old = prev.get(key);
                return { key, option_id: o.id, optName: o.name, title: st.title, description: st.desc, duration: st.duration,
                         completed: old ? old.completed : false, completedDate: old ? old.completedDate : null, notes: old ? old.notes : '', skipped: !!old?.skipped, bulk: !!old?.bulk };
            })));
            renderStages();
        }
        function renderStages() {
            const ol = $('#stages');
            const current = stages.findIndex(s => !s.completed);
            const multi = new Set(stages.map(s => s.option_id)).size > 1;
            if (!stages.length) {
                const opts = selectedOptions();
                ol.innerHTML = `<li class="stages-empty">${RO ? 'لا توجد مراحل مسجلة لهذا العلاج، يمكنك إكماله مباشرة.'
                    : !type || !opts.length ? 'تظهر مراحل العلاج بعد اختيار نوعه وخياراته.'
                    : 'لا توجد مراحل محددة للخيارات المختارة. يمكنك حفظ العلاج بدونها. تُضاف المراحل من حساب الإدارة.'}</li>`;
            } else {
                ol.innerHTML = stages.map((s, i) => {
                    const st = s.completed ? 'done' : i === current ? 'current' : '';
                    const badge = s.completed ? (s.skipped ? 'لم تُنفَّذ' : 'مكتملة') : i === current ? 'جارية' : 'بالانتظار';
                    return `<li class="stage ${st}">
                        <div class="stage-top"><span class="no">${s.completed ? '<i class="fas fa-check"></i>' : i + 1}</span>
                          <div style="flex:1"><h4>${esc(s.title)}</h4>${s.description ? `<p>${esc(s.description)}</p>` : ''}${multi && s.optName ? `<span class="opt-tag">${esc(s.optName)}</span>` : ''}</div></div>
                        <div class="meta"><span>${s.duration ? `<i class="far fa-clock"></i> ${esc(s.duration)}` : ''}${s.completed && s.completedDate ? ` · <span class="edsm-num">${esc(s.completedDate)}</span>` : ''}</span><span class="badge">${badge}</span></div>
                        <div class="done-note ${s.notes ? 'has' : ''}">${esc(s.notes)}</div>
                        <div class="work-area">
                          <textarea class="field" data-note="${i}" placeholder="ملاحظات هذه المرحلة (اختياري)">${esc(s.notes)}</textarea>
                          <div class="btn-row">
                            ${i > 0 && stages[i - 1].completed ? `<button type="button" class="btn sm" data-back="${i}">رجوع</button>` : ''}
                            <button type="button" class="btn primary sm" data-done="${i}"><i class="fas fa-check"></i> إكمال المرحلة</button>
                          </div>
                        </div></li>`;
                }).join('');
            }
            const done = stages.filter(s => s.completed).length, total = stages.length;
            $('#progBar').style.width = total ? (done / total * 100) + '%' : 0;
            $('#progText').textContent = total ? (done === total ? 'اكتملت جميع المراحل' : `${done} من ${total} مراحل`) : '';
            const remaining = stages.filter(s => !s.completed).map(s => minutesOf(s.duration)).filter(Boolean).reduce((a, m) => a + m, 0);
            $('#progTime').textContent = remaining ? `المتبقي ≈ ${remaining} دقيقة` : '';
            const all = stages.map(s => minutesOf(s.duration)).filter(Boolean).reduce((a, m) => a + m, 0);
            $('#durationOut').textContent = all ? `≈ ${all} دقيقة` : '—';
            $('#stagesAll').hidden = !total;
            $('#stagesAll').innerHTML = allStagesDone() ? '<i class="fas fa-rotate-left"></i> تراجع' : '<i class="fas fa-check-double"></i> إكمال الكل';
            // علاج جديد اكتملت كل مراحله يُحفظ مكتملاً
            if (!RO && !EDIT) $('#saveBtn').hidden = allStagesDone();
            syncStages();
            summary();
        }
        function syncStages() {
            $('#stagesJson').value = JSON.stringify(stages.map(s => ({
                title_ar: s.title, description_ar: s.description, duration_ar: s.duration, option_id: s.option_id || null,
                completed: s.completed, completedDate: s.completedDate, notes: s.notes, skipped: s.skipped || undefined
            })));
        }
        $('#stages').addEventListener('input', e => {
            const i = e.target.dataset.note;
            if (i !== undefined) { stages[i].notes = e.target.value; syncStages(); }
        });
        $('#stages').addEventListener('click', e => {
            const d = e.target.closest('[data-done]'), b = e.target.closest('[data-back]');
            if (d) {
                setStage(stages[+d.dataset.done], true);
                renderStages();
            }
            if (b) {
                setStage(stages[+b.dataset.back - 1], false);
                renderStages();
            }
        });

        /* ---------- التاريخ والمتابعة ---------- */
        const fDate = $('#fDate');
        function applyPeriod() {
            const r = document.querySelector('input[name="follow_up_period"]:checked');
            if (!r || !fDate) return;
            const m = +r.value;
            if (!m) { $('#fHint').textContent = fDate.value ? 'موعد متابعة محدد يدوياً.' : 'اختر مدة أعلاه أو حدد تاريخاً بنفسك.'; return; }
            const d = $('#tDate').value ? new Date($('#tDate').value + 'T00:00') : new Date();
            d.setMonth(d.getMonth() + m);
            fDate.value = iso(d);
            $('#fHint').textContent = `بعد ${m} أشهر من تاريخ العلاج، ويمكنك تعديله.`;
        }
        document.querySelectorAll('input[name="follow_up_period"]').forEach(r => r.addEventListener('change', () => {
            if (!+r.value && fDate) fDate.value = '';
            applyPeriod();
        }));
        $('#tDate').addEventListener('change', applyPeriod);
        fDate?.addEventListener('change', () => { $('#fHint').textContent = fDate.value ? 'موعد متابعة محدد.' : 'اختر مدة أعلاه أو حدد تاريخاً بنفسك.'; });

        /* ---------- الملخص والحفظ ---------- */
        function summary() {
            const p = patientById(patientSelect.value);
            $('#saveSum').innerHTML = `<span>المريض: <b>${p ? esc(p.name) : '—'}</b></span>
                <span>العلاج: <b>${type ? esc(typeNames()) : esc(init.typeName || '—')}</b></span>
                <span>الأسنان: <b>${window.DentalChart.get().length}</b></span>
                <span>الإجمالي: <b>${costInput.value !== '' ? money(costNow()) : '—'}</b></span>` +
                (payMode() && !payIssue() ? `<span>المدفوع الآن: <b>${money(payNow())}</b></span>` : '');
        }
        function showError(text) {
            $('#saveSum').innerHTML = `<span class="err"><i class="fas fa-circle-exclamation"></i> ${text}</span>`;
        }

        // منع الحفظ المزدوج (نقرتان متتاليتان تعنيان علاجاً ودفعة مكررين)
        let saving = false;
        function setSaving(on) {
            saving = on;
            // بعد الإرسال: تعطيل الزر المضغوط قبله يُسقط قيمته من النموذج
            setTimeout(() => document.querySelectorAll('.savebar button').forEach(b => { b.disabled = on; }));
        }
        window.addEventListener('pageshow', e => { if (e.persisted) setSaving(false); });

        $('#treatmentForm').addEventListener('submit', e => {
            syncStages();
            if (EDIT) {
                const missing = [];
                if (!window.DentalChart.get().length && init.teeth.length) missing.push('الأسنان');
                if (!$('#treatmentType').value) missing.push('نوع العلاج');
                if (!$('#tDate').value) missing.push('تاريخ العلاج');
                if (missing.length || saving) {
                    e.preventDefault();
                    if (!saving) showError('أكمل قبل الحفظ: ' + missing.join('، '));
                    return;
                }
                setSaving(true);
                return;
            }
            if (!RO) {
                const missing = [];
                if (!patientSelect.value) missing.push('المريض');
                if (!window.DentalChart.get().length) missing.push('الأسنان');
                if (!type) missing.push('نوع العلاج');
                if (!$('#tDate').value) missing.push('تاريخ العلاج');
                const issue = payIssue();
                if (missing.length || issue || saving) {
                    e.preventDefault();
                    if (saving) return;
                    showError(missing.length ? 'أكمل قبل الحفظ: ' + missing.join('، ') : issue);
                    if (!missing.length) (costNow() > 0 ? payAmountInput : costInput).focus();
                    return;
                }
                const completing = allStagesDone() || e.submitter?.id === 'saveCompleteBtn';
                if (completing && !allStagesDone() && stages.length) {
                    if (!confirm('سيُحفظ العلاج مكتملاً، وتُسجَّل هذه المراحل مكتملة بتاريخ اليوم:\n' +
                                 stages.filter(s => !s.completed).map(s => '• ' + s.title).join('\n') + '\n\nهل تريد المتابعة؟')) {
                        e.preventDefault();
                        return;
                    }
                    completeAllStages();
                    renderStages();
                }
                $('#completeNow').value = completing ? '1' : '';
                setSaving(true);
                return;
            }
            const issue = payIssue();
            if (issue || saving) {
                e.preventDefault();
                if (saving) return;
                showError(issue);
                (costNow() > 0 ? payAmountInput : costInput).focus();
                return;
            }
            // إنهاء العلاج: المراحل غير المنفَّذة تحتاج تأكيد الطبيب
            const pending = stages.filter(s => !s.completed);
            if (pending.length && !confirm('لم تكتمل المراحل التالية:\n' + pending.map(s => '• ' + s.title).join('\n') +
                                            '\n\nهل تريد إنهاء العلاج على أي حال؟\nستُسجَّل هذه المراحل على أنها "لم تُنفَّذ".')) {
                e.preventDefault();
                return;
            }
            $('#forceComplete').value = pending.length ? '1' : '';
            setSaving(true);
        });
        // Enter في حقل المبلغ كان سيضغط أول زر في الشريط ويُنهي العلاج
        if (RO) $('#treatmentForm').addEventListener('keydown', e => {
            if (e.key === 'Enter' && e.target.matches('input')) e.preventDefault();
        });

        // ما يحفظه زر "حفظ التقدم": المراحل وتفاصيل العلاج
        const progressState = () => { syncStages(); return $('#stagesJson').value + $('#details').value; };
        let savedProgress = null;

        async function saveProgress() {
            const btn = $('#saveProgressBtn'), state = progressState();
            const fd = new FormData($('#treatmentForm'));
            let saved = false;
            fd.set('action', 'save_progress');
            fd.set('ajax', '1');
            btn.disabled = true;
            try {
                const res = await (await fetch(location.href, { method: 'POST', body: fd })).json();
                saved = res.ok;
                if (saved) savedProgress = state;
                $('#saveSum').innerHTML = res.ok ? `<span style="color: var(--accent); font-weight: 700;"><i class="fas fa-check-circle"></i> ${esc(res.message)}</span>` +
                    (payMode() || (COST_OPEN && costInput.value !== '') ? '<span>التكلفة والدفعة تُسجَّلان عند إكمال العلاج فقط.</span>' : '') : '';
                if (!res.ok) showError(esc(res.message));
            } catch (err) {
                showError('تعذّر حفظ التقدم، تحقق من الاتصال وحاول مجدداً');
            }
            btn.disabled = false;
            setTimeout(summary, 4000);
            return saved;
        }
        $('#saveProgressBtn')?.addEventListener('click', saveProgress);
        // الانتقال إلى تعديل العلاج يحفظ أولاً ما أُنجز من المراحل ولم يُحفظ بعد
        $('#editTreatment')?.addEventListener('click', async e => {
            if (e.ctrlKey || e.metaKey || e.shiftKey || progressState() === savedProgress) return;
            e.preventDefault();
            if (await saveProgress()) location.href = e.target.closest('a').href;
        });

        /* ---------- الحالة الأولى ---------- */
        $('#tDate').value = init.date || DATA.today;
        Object.entries(init.fields || {}).forEach(([name, value]) => {
            const el = document.querySelector(`[name="${name}"]`);
            if (el) el.value = value;
        });
        // عند التعديل تبقى التفاصيل تتبع الخيارات ما لم تكن مكتوبة يدوياً
        const optionNames = (DATA.types.find(t => t.code === init.type)?.options || []).filter(o => (init.options || []).includes(o.id)).map(o => o.name).join('، ');
        detailsDirty = EDIT ? (init.fields.treatment_details || '') !== optionNames : !!(init.fields && init.fields.treatment_details);
        if (['symptoms', 'diagnosis', 'medications', 'notes'].some(k => (init.fields || {})[k])) $('#moreDetails').open = true;
        if ((init.fields || {}).agreed_cost_note) $('#agreedBox').open = true;

        if (init.patientId && patientById(init.patientId)) {
            patientSelect.value = String(init.patientId);
            search.sync();
            showPatient(!RO && !EDIT && !init.dentition && !init.teeth.length);
            if (init.appointmentId) $('#appointment').value = String(init.appointmentId);
        } else {
            showPatient(false);
        }

        // نوع الإطباق: المُرسل، أو المستنتج من الأسنان المحفوظة
        let dent = init.dentition;
        if (!dent && init.teeth.length) {
            const nums = init.teeth.map(Number), prim = nums.filter(n => n >= 51).length;
            dent = !prim ? 'perm' : prim === nums.length ? 'prim' : 'mixed';
        }
        if (dent) setDentition(dent);
        if (RO) window.DentalChart.readonly(true);
        window.DentalChart.set(init.teeth);

        if (init.cost !== null && init.cost !== '') { costInput.value = MoneyInput.format(Math.round(+init.cost * 100) / 100); costManual = true; }
        $('#discount').value = init.discount || 0;
        if (init.type) pickType(init.types?.length ? init.types : init.type, init.options || []);
        if (init.stages && init.stages.length) {
            const seen = {}; // ترتيب المرحلة ضمن خيارها، كما في buildStages
            stages = init.stages.map(s => ({ key: (s.option_id || 'saved') + ':' + (seen[s.option_id] = (seen[s.option_id] ?? -1) + 1), option_id: s.option_id || null,
                optName: (type?.options.find(o => o.id === s.option_id) || {}).name || '',
                title: s.title_ar || s.title, description: s.description_ar || s.description || '', duration: s.duration_ar || s.duration || '',
                completed: !!s.completed, completedDate: s.completedDate || null, notes: s.notes || '', skipped: !!s.skipped }));
        }
        renderStages();
        if (EDIT) saved = { type: init.type, options: init.options, stages: stages.map(s => ({ ...s })) };

        if (init.followup && fDate) {
            const r = document.querySelector(`input[name="follow_up_period"][value="${init.followup.period}"]`);
            if (r) r.checked = true;
            fDate.value = init.followup.date || '';
            if ($('#fPriority')) {
                $('#fPriority').value = init.followup.priority || 'normal';
                $('#fNotes').value = init.followup.notes || '';
            }
        }
        if (init.payment) {
            const mode = document.querySelector(`input[name="payment_mode"][value="${init.payment.mode}"]`);
            const method = [...document.querySelectorAll('input[name="payment_method"]')].find(r => r.value === init.payment.method);
            if (mode) mode.checked = true;
            if (method) method.checked = true;
            payAmountInput.value = MoneyInput.format(init.payment.amount);
            $('#payReceipt').value = init.payment.receipt;
            $('#payNotes').value = init.payment.notes;
        }

        if (RO) {
            // البيانات الأساسية للعرض فقط؛ تُحفظ المراحل وتفاصيل العلاج وملاحظات الإنهاء
            document.querySelectorAll('.type, input[name="dentition_type"], #discount, #tDate, #symptoms, #diagnosis, #meds, #notes' + (COST_OPEN ? '' : ', #costInput'))
                .forEach(el => { el.disabled = true; });
        } else if (EDIT) {
            // لا تتغير تكلفة محفوظة (أو فارغة) إلا إذا كانت محسوبة تلقائياً
            costManual = !(costNow() > 0 && costNow() === Math.round(autoCost().total));
        } else if (costManual && costNow() === Math.round(autoCost().total)) {
            costManual = false; // نموذج أُعيد بعد خطأ وتكلفته محسوبة تلقائياً: تبقى تتبع عدد الأسنان
        }
        calc();
        if (!<?= $error_message ? 'true' : 'false' ?>) savedProgress = progressState();
    })();
    </script>
</body>
</html>
