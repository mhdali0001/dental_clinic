<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin('doctor');

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

$patient_id = (int)($_GET['id'] ?? 0);
if (!$patient_id) {
    header('Location: patients.php');
    exit;
}

$blood_types = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
$errors = [];
$error_message = '';

if (empty($_SESSION['patient_edit_token'])) {
    $_SESSION['patient_edit_token'] = bin2hex(random_bytes(32));
}

// جلب بيانات المريض
try {
    $stmt = $pdo->prepare("SELECT * FROM patients WHERE id = ? AND status != 'deleted'");
    $stmt->execute([$patient_id]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $patient = false;
    $error_message = "خطأ في جلب بيانات المريض: " . $e->getMessage();
}

if (!$patient && !$error_message) {
    header('Location: patients.php');
    exit;
}

// القيم المعروضة في النموذج (تُستبدل بالقيم المرسلة عند وجود أخطاء)
$form = $patient ?: [];

// حساب تاريخ عيد الميلاد القادم
function nextBirthdayDate($date_of_birth) {
    $birth = new DateTime($date_of_birth);
    $today = new DateTime('today');
    $year = (int)$today->format('Y');
    $month = (int)$birth->format('m');
    $day = (int)$birth->format('d');
    // مواليد 29 فبراير في السنوات غير الكبيسة
    if ($month === 2 && $day === 29 && !checkdate(2, 29, $year)) {
        $day = 28;
    }
    $next = new DateTime(sprintf('%04d-%02d-%02d', $year, $month, $day));
    if ($next < $today) {
        $next->modify('+1 year');
    }
    return $next->format('Y-m-d');
}

// حفظ التعديلات
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $patient) {
    if (!hash_equals($_SESSION['patient_edit_token'], $_POST['token'] ?? '')) {
        $errors['general'] = 'انتهت صلاحية النموذج، يرجى إعادة المحاولة.';
    }

    $form = array_merge($patient, [
        'name'              => trim($_POST['name'] ?? ''),
        'phone'             => trim($_POST['phone'] ?? ''),
        'gender'            => $_POST['gender'] ?? '',
        'date_of_birth'     => trim($_POST['date_of_birth'] ?? ''),
        'age'               => trim($_POST['age'] ?? ''),
        'status'            => $_POST['status'] ?? $patient['status'],
        'email'             => trim($_POST['email'] ?? ''),
        'emergency_contact' => trim($_POST['emergency_contact'] ?? ''),
        'address'           => trim($_POST['address'] ?? ''),
        'blood_type'        => $_POST['blood_type'] ?? '',
        'medical_history'   => trim($_POST['medical_history'] ?? ''),
        'allergies'         => trim($_POST['allergies'] ?? ''),
    ]);

    if ($form['name'] === '') {
        $errors['name'] = 'الاسم مطلوب';
    } elseif (mb_strlen($form['name']) > 100) {
        $errors['name'] = 'الاسم طويل جداً (100 حرف كحد أقصى)';
    }

    if ($form['phone'] === '') {
        $errors['phone'] = 'رقم الهاتف مطلوب';
    } elseif (($phone = normalizePhone($form['phone'])) === null) {
        $errors['phone'] = PHONE_ERROR;
    } else {
        $form['phone'] = $phone;
    }

    if (!in_array($form['gender'], ['male', 'female'], true)) {
        $errors['gender'] = 'يرجى اختيار الجنس';
    }

    if (!in_array($form['status'], ['active', 'inactive'], true)) {
        $errors['status'] = 'حالة غير صالحة';
    }

    $date_of_birth = null;
    if ($form['date_of_birth'] !== '') {
        $dob = DateTime::createFromFormat('!Y-m-d', $form['date_of_birth']);
        if (!$dob || $dob->format('Y-m-d') !== $form['date_of_birth']) {
            $errors['date_of_birth'] = 'تاريخ الميلاد غير صالح';
        } elseif ($dob > new DateTime('today')) {
            $errors['date_of_birth'] = 'تاريخ الميلاد لا يمكن أن يكون في المستقبل';
        } else {
            $date_of_birth = $dob->format('Y-m-d');
        }
    }

    // العمر يُحسب من تاريخ الميلاد إن وُجد، وإلا يُؤخذ كما أُدخل
    $age = null;
    if ($date_of_birth) {
        $age = (new DateTime($date_of_birth))->diff(new DateTime('today'))->y;
        $form['age'] = $age;
    } elseif ($form['age'] !== '') {
        if (!ctype_digit((string)$form['age']) || (int)$form['age'] > 150) {
            $errors['age'] = 'العمر يجب أن يكون رقماً بين 0 و 150';
        } else {
            $age = (int)$form['age'];
        }
    }

    if ($form['email'] !== '' && !filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $errors['email'] = 'البريد الإلكتروني غير صالح';
    } elseif (mb_strlen($form['email']) > 100) {
        $errors['email'] = 'البريد الإلكتروني طويل جداً';
    }

    if ($form['emergency_contact'] !== '') {
        $emergency = normalizePhone($form['emergency_contact']);
        if ($emergency === null) {
            $errors['emergency_contact'] = 'رقم هاتف الطوارئ غير صالح';
        } else {
            $form['emergency_contact'] = $emergency;
        }
    }

    if ($form['blood_type'] !== '' && !in_array($form['blood_type'], $blood_types, true)) {
        $errors['blood_type'] = 'فصيلة دم غير صالحة';
    }

    if (!$errors) {
        try {
            $pdo->beginTransaction();

            $dob_changed = $date_of_birth !== ($patient['date_of_birth'] ?: null);
            $next_birthday_followup = $date_of_birth ? nextBirthdayDate($date_of_birth) : null;
            if (!$dob_changed) {
                $next_birthday_followup = $patient['next_birthday_followup'];
            }

            $stmt = $pdo->prepare("
                UPDATE patients SET
                    name = ?, phone = ?, age = ?, gender = ?, date_of_birth = ?, next_birthday_followup = ?,
                    address = ?, email = ?, emergency_contact = ?, medical_history = ?, allergies = ?,
                    blood_type = ?, status = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([
                $form['name'],
                $form['phone'],
                $age,
                $form['gender'],
                $date_of_birth,
                $next_birthday_followup,
                $form['address'] !== '' ? $form['address'] : null,
                $form['email'] !== '' ? $form['email'] : null,
                $form['emergency_contact'] !== '' ? $form['emergency_contact'] : null,
                $form['medical_history'] !== '' ? $form['medical_history'] : null,
                $form['allergies'] !== '' ? $form['allergies'] : null,
                $form['blood_type'] !== '' ? $form['blood_type'] : null,
                $form['status'],
                $patient_id
            ]);

            // مزامنة متابعة عيد الميلاد المعلّقة مع تاريخ الميلاد الجديد
            if ($dob_changed) {
                if ($next_birthday_followup) {
                    $stmt = $pdo->prepare("
                        UPDATE follow_ups SET follow_up_date = ?
                        WHERE patient_id = ? AND follow_up_type = 'birthday' AND status = 'pending'
                    ");
                    $stmt->execute([$next_birthday_followup, $patient_id]);

                    if ($stmt->rowCount() === 0) {
                        $stmt = $pdo->prepare("
                            SELECT COUNT(*) FROM follow_ups
                            WHERE patient_id = ? AND follow_up_type = 'birthday' AND status = 'pending'
                        ");
                        $stmt->execute([$patient_id]);
                        if ((int)$stmt->fetchColumn() === 0) {
                            $stmt = $pdo->prepare("
                                INSERT INTO follow_ups (patient_id, follow_up_type, follow_up_date, follow_up_reason, priority, created_by)
                                VALUES (?, 'birthday', ?, 'متابعة عيد الميلاد السنوية - فحص وقائي', 'normal', ?)
                            ");
                            $stmt->execute([$patient_id, $next_birthday_followup, $_SESSION['user_id']]);
                        }
                    }
                } else {
                    // حُذف تاريخ الميلاد: إلغاء متابعة عيد الميلاد المعلّقة
                    $stmt = $pdo->prepare("
                        UPDATE follow_ups SET status = 'cancelled'
                        WHERE patient_id = ? AND follow_up_type = 'birthday' AND status = 'pending'
                    ");
                    $stmt->execute([$patient_id]);
                }
            }

            $pdo->commit();

            logActivity($_SESSION['user_id'], 'update', 'patients', $patient_id, "تم تعديل بيانات المريض: {$form['name']}");

            $_SESSION['patient_profile_success'] = 'تم حفظ تعديلات بيانات المريض بنجاح';
            header('Location: patient_profile.php?id=' . $patient_id);
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error_message = "خطأ في حفظ التعديلات: " . $e->getMessage();
        }
    }
}

// Header configuration (بهوية EDSM مثل صفحة إضافة مريض)
$pageTitle = 'تعديل بيانات المريض';
$pageIcon = 'fas fa-user-edit';
$pageSubtitle = $patient['name'] ?? '';
$currentPage = 'patients';
if ($patient) {
    $file_number = str_pad($patient['id'], 6, '0', STR_PAD_LEFT);
    $pageTitleHtml = 'تعديل بيانات المريض <span class="edsm-title-meta">(رقم الملف: <span class="edsm-num">' . $file_number . '</span>)</span>';
    $breadcrumbs = [
        ['title' => 'المرضى', 'url' => 'patients.php'],
        ['title' => $patient['name'], 'url' => 'patient_profile.php?id=' . $patient_id],
        ['title' => 'تعديل البيانات'],
    ];
    $pageHeadActions = '<div class="flex justify-end"><a href="patient_profile.php?id=' . $patient_id . '" class="edsm-btn edsm-btn-ghost edsm-btn-lg">'
                     . '<i class="fas fa-arrow-right"></i> العودة لملف المريض</a></div>';
}

$history_terms = ['سكري', 'ارتفاع ضغط الدم', 'أمراض القلب', 'ربو', 'مميّعات الدم', 'حمل'];
$allergy_terms = ['البنسلين', 'الأسبرين', 'المخدّر الموضعي', 'اللاتكس', 'اليود'];

function fieldValue($form, $key) {
    return htmlspecialchars((string)($form[$key] ?? ''));
}

// رسالة الخطأ تحت الحقل (موجودة دائماً ليستخدمها التحقق في المتصفح)
function fieldError($errors, $key) {
    $message = $errors[$key] ?? '';
    return '<p class="edsm-field-error" id="' . $key . 'Error"' . ($message === '' ? ' hidden' : '') . '>' . htmlspecialchars($message) . '</p>';
}

function invalidClass($errors, $key) {
    return empty($errors[$key]) ? '' : ' is-invalid';
}
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $pageTitle ?> - عيادة الأسنان</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/tailwindcss/2.2.19/tailwind.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
</head>
<body class="bg-gray-50">
    <?php include 'includes/doctor_header.php'; ?>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        <?php if (!$patient): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded-lg">
                <i class="fas fa-exclamation-triangle ml-1"></i> <?= htmlspecialchars($error_message) ?>
            </div>
        <?php else: ?>

        <?php if ($error_message || $errors): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded-lg mb-5 fade-in">
                <i class="fas fa-exclamation-triangle ml-1"></i>
                <?= htmlspecialchars($error_message ?: ($errors['general'] ?? 'يرجى تصحيح الحقول المشار إليها أدناه')) ?>
            </div>
        <?php endif; ?>

        <form method="POST" id="patientEditForm" novalidate data-original-dob="<?= htmlspecialchars((string)($patient['date_of_birth'] ?? '')) ?>">
            <input type="hidden" name="token" value="<?= htmlspecialchars($_SESSION['patient_edit_token']) ?>">

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 items-start">
                <!-- النموذج -->
                <div class="edsm-card is-flush lg:col-span-2 fade-in">
                    <section class="edsm-form-sec">
                        <div class="edsm-form-sec-head">
                            <span class="edsm-avatar-soft"><i class="fas fa-id-card"></i></span>
                            <div>
                                <h3>المعلومات الأساسية</h3>
                                <p>الحقول المعلّمة بـ <span class="edsm-req">*</span> مطلوبة</p>
                            </div>
                        </div>

                        <div class="edsm-form-grid">
                            <div class="is-wide">
                                <label for="name" class="edsm-label">الاسم الكامل <span class="edsm-req">*</span></label>
                                <input type="text" name="name" id="name" required maxlength="100" autocomplete="off"
                                       class="edsm-field<?= invalidClass($errors, 'name') ?>" value="<?= fieldValue($form, 'name') ?>">
                                <?= fieldError($errors, 'name') ?>
                            </div>

                            <div>
                                <label for="phone" class="edsm-label">رقم الهاتف <span class="edsm-req">*</span></label>
                                <input type="tel" name="phone" id="phone" required maxlength="25" inputmode="tel" autocomplete="off"
                                       class="edsm-field edsm-ltr edsm-num<?= invalidClass($errors, 'phone') ?>" value="<?= fieldValue($form, 'phone') ?>" placeholder="09xxxxxxxx">
                                <?= fieldError($errors, 'phone') ?>
                                <p class="edsm-hint">محلي 09xxxxxxxx، أو أجنبي مع رمز الدولة مثل <span class="edsm-phone">+49 151 23456789</span></p>
                            </div>

                            <div>
                                <span class="edsm-label" id="genderLabel">الجنس <span class="edsm-req">*</span></span>
                                <div class="edsm-seg<?= invalidClass($errors, 'gender') ?>" id="gender" role="radiogroup" aria-labelledby="genderLabel">
                                    <label>
                                        <input type="radio" name="gender" value="male" required <?= ($form['gender'] ?? '') === 'male' ? 'checked' : '' ?>>
                                        <span><i class="fas fa-mars"></i> ذكر</span>
                                    </label>
                                    <label>
                                        <input type="radio" name="gender" value="female" <?= ($form['gender'] ?? '') === 'female' ? 'checked' : '' ?>>
                                        <span><i class="fas fa-venus"></i> أنثى</span>
                                    </label>
                                </div>
                                <?= fieldError($errors, 'gender') ?>
                            </div>

                            <div>
                                <label for="date_of_birth" class="edsm-label">تاريخ الميلاد</label>
                                <input type="date" name="date_of_birth" id="date_of_birth" max="<?= date('Y-m-d') ?>"
                                       class="edsm-field edsm-num<?= invalidClass($errors, 'date_of_birth') ?>" value="<?= fieldValue($form, 'date_of_birth') ?>">
                                <?= fieldError($errors, 'date_of_birth') ?>
                            </div>

                            <div>
                                <label for="age" class="edsm-label">العمر</label>
                                <input type="number" name="age" id="age" min="0" max="150" inputmode="numeric"
                                       class="edsm-field edsm-num<?= invalidClass($errors, 'age') ?>" value="<?= fieldValue($form, 'age') ?>" placeholder="بالسنوات">
                                <?= fieldError($errors, 'age') ?>
                                <p class="edsm-hint">يُحسب تلقائياً من تاريخ الميلاد عند إدخاله</p>
                            </div>
                        </div>
                    </section>

                    <section class="edsm-form-sec">
                        <div class="edsm-form-sec-head">
                            <span class="edsm-avatar-soft is-teal"><i class="fas fa-address-book"></i></span>
                            <div>
                                <h3>معلومات التواصل</h3>
                                <p>للوصول إلى المريض أو أحد أقاربه عند الحاجة</p>
                            </div>
                        </div>

                        <div class="edsm-form-grid">
                            <div>
                                <label for="emergency_contact" class="edsm-label">هاتف الطوارئ</label>
                                <input type="tel" name="emergency_contact" id="emergency_contact" maxlength="25" inputmode="tel" autocomplete="off"
                                       class="edsm-field edsm-ltr edsm-num<?= invalidClass($errors, 'emergency_contact') ?>" value="<?= fieldValue($form, 'emergency_contact') ?>" placeholder="رقم هاتف أحد الأقارب">
                                <?= fieldError($errors, 'emergency_contact') ?>
                            </div>

                            <div>
                                <label for="email" class="edsm-label">البريد الإلكتروني</label>
                                <input type="email" name="email" id="email" maxlength="100" autocomplete="off"
                                       class="edsm-field edsm-ltr<?= invalidClass($errors, 'email') ?>" value="<?= fieldValue($form, 'email') ?>" placeholder="example@email.com">
                                <?= fieldError($errors, 'email') ?>
                            </div>

                            <div class="is-wide">
                                <label for="address" class="edsm-label">العنوان</label>
                                <input type="text" name="address" id="address" class="edsm-field"
                                       value="<?= fieldValue($form, 'address') ?>" placeholder="المدينة، الحي، الشارع...">
                            </div>
                        </div>
                    </section>

                    <section class="edsm-form-sec" id="medical">
                        <div class="edsm-form-sec-head">
                            <span class="edsm-avatar-soft is-red"><i class="fas fa-notes-medical"></i></span>
                            <div>
                                <h3>المعلومات الطبية</h3>
                                <p>تظهر للطبيب في ملف المريض قبل بدء أي علاج</p>
                            </div>
                        </div>

                        <span class="edsm-label" id="bloodTypeLabel">فصيلة الدم</span>
                        <div class="edsm-seg is-wrap<?= invalidClass($errors, 'blood_type') ?>" id="blood_type" role="radiogroup" aria-labelledby="bloodTypeLabel">
                            <label>
                                <input type="radio" name="blood_type" value="" <?= ($form['blood_type'] ?? '') === '' ? 'checked' : '' ?>>
                                <span>غير محدد</span>
                            </label>
                            <?php foreach ($blood_types as $type): ?>
                                <label>
                                    <input type="radio" name="blood_type" value="<?= $type ?>" <?= ($form['blood_type'] ?? '') === $type ? 'checked' : '' ?>>
                                    <span class="edsm-num" dir="ltr"><?= $type ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <?= fieldError($errors, 'blood_type') ?>

                        <label for="medical_history" class="edsm-label mt-5">التاريخ المرضي <span class="font-normal text-gray-500">(أمراض مزمنة - الأدوية - عمليات جراحية سابقة)</span></label>
                        <div class="edsm-quick-dates mb-2" data-chips-for="medical_history">
                            <span>إضافة سريعة:</span>
                            <?php foreach ($history_terms as $term): ?>
                                <button type="button" data-term="<?= $term ?>"><?= $term ?></button>
                            <?php endforeach; ?>
                        </div>
                        <textarea name="medical_history" id="medical_history" rows="4" class="edsm-field"
                                  placeholder="اكتب أي أمراض مزمنة أو أدوية أو عمليات سابقة... اتركه فارغاً إن لم يوجد"><?= fieldValue($form, 'medical_history') ?></textarea>

                        <label for="allergies" class="edsm-label is-alert mt-5"><i class="fas fa-exclamation-triangle"></i> الحساسية</label>
                        <div class="edsm-quick-dates mb-2" data-chips-for="allergies">
                            <span>إضافة سريعة:</span>
                            <?php foreach ($allergy_terms as $term): ?>
                                <button type="button" data-term="<?= $term ?>"><?= $term ?></button>
                            <?php endforeach; ?>
                        </div>
                        <textarea name="allergies" id="allergies" rows="2" class="edsm-field"
                                  placeholder="حساسية من أدوية أو مواد (مثل البنسلين، اللاتكس...)"><?= fieldValue($form, 'allergies') ?></textarea>
                    </section>

                    <div class="edsm-form-foot">
                        <button type="submit" id="saveButton" class="edsm-btn edsm-btn-navy edsm-btn-lg">
                            <i class="fas fa-save"></i> حفظ التعديلات
                        </button>
                        <a href="patient_profile.php?id=<?= $patient_id ?>" class="edsm-btn edsm-btn-sky edsm-btn-lg">إلغاء</a>
                    </div>
                </div>

                <!-- الشريط الجانبي: معاينة الملف + بيانات الملف (على الجوال: بيانات الملف أولاً) -->
                <aside class="edsm-side-sticky space-y-6 order-first lg:order-none">
                    <section class="edsm-card edsm-pinfo edsm-pf-preview hidden lg:block fade-in" aria-label="معاينة ملف المريض">
                        <span class="edsm-chip edsm-pf-preview-tag"><i class="far fa-eye"></i> معاينة الملف</span>
                        <div class="edsm-pinfo-avatar edsm-pf-avatar">
                            <span data-avatar="" class="edsm-pf-avatar-empty"><i class="fas fa-user"></i></span>
                            <span data-avatar="male" hidden><?= patientAvatarSvg('male', 'pfAvatarMale') ?></span>
                            <span data-avatar="female" hidden><?= patientAvatarSvg('female', 'pfAvatarFemale') ?></span>
                        </div>
                        <h2 class="edsm-pinfo-name" data-preview="name" data-empty="اسم المريض"><?= fieldValue($form, 'name') ?></h2>
                        <span class="edsm-tag edsm-tag-danger" data-preview="status" data-preview-row hidden></span>

                        <dl class="edsm-pinfo-list">
                            <div><dt>العمر:</dt><dd data-preview="age" data-empty="—">—</dd></div>
                            <div><dt>تاريخ الولادة:</dt><dd data-preview="date_of_birth" data-empty="—" class="edsm-num">—</dd></div>
                            <div><dt>الجنس:</dt><dd data-preview="gender" data-empty="—">—</dd></div>
                            <div><dt>فصيلة الدم:</dt><dd data-preview="blood_type" data-empty="—" class="edsm-num" dir="ltr">—</dd></div>
                        </dl>

                        <ul class="edsm-pinfo-contact">
                            <li><i class="fas fa-phone-alt"></i><span data-preview="phone" data-empty="—" class="edsm-num" dir="ltr">—</span></li>
                            <li data-preview-row hidden><i class="fas fa-envelope"></i><span data-preview="email" class="edsm-num"></span></li>
                            <li data-preview-row hidden><i class="fas fa-map-marker-alt"></i><span data-preview="address"></span></li>
                            <li class="is-alert" data-preview-row hidden><i class="fas fa-phone-volume"></i><span>طوارئ: <span data-preview="emergency_contact" class="edsm-num" dir="ltr"></span></span></li>
                            <li class="is-alert" data-preview-row hidden><i class="fas fa-exclamation-triangle"></i><span>حساسية: <span data-preview="allergies"></span></span></li>
                            <li data-preview-row hidden><i class="fas fa-notes-medical"></i><span data-preview="medical_history"></span></li>
                        </ul>

                        <div class="edsm-booking-summary mt-4" id="pvBirthday">
                            <i class="fas fa-birthday-cake"></i>
                            <span>أدخل تاريخ الميلاد لإنشاء متابعة سنوية للفحص الوقائي</span>
                        </div>
                    </section>

                    <section class="edsm-card fade-in">
                        <h3 class="edsm-card-title" style="font-size: 17px; margin-bottom: 8px;"><i class="fas fa-folder-open"></i> بيانات الملف</h3>
                        <div class="edsm-summary">
                            <div class="edsm-summary-row"><span>رقم الملف:</span><strong class="edsm-num"><?= $file_number ?></strong></div>
                            <div class="edsm-summary-row"><span>تاريخ التسجيل:</span><strong class="edsm-num"><?= date('d/m/Y', strtotime($patient['registration_date'])) ?></strong></div>
                            <div class="edsm-summary-row"><span>آخر تحديث:</span><strong class="edsm-num" dir="ltr"><?= $patient['updated_at'] ? date('d/m/Y H:i', strtotime($patient['updated_at'])) : '—' ?></strong></div>
                        </div>

                        <span class="edsm-label mt-4" id="statusLabel">حالة الملف</span>
                        <div class="edsm-seg<?= invalidClass($errors, 'status') ?>" id="status" role="radiogroup" aria-labelledby="statusLabel">
                            <label>
                                <input type="radio" name="status" value="active" <?= ($form['status'] ?? '') === 'active' ? 'checked' : '' ?>>
                                <span><i class="fas fa-check-circle"></i> نشط</span>
                            </label>
                            <label class="is-off">
                                <input type="radio" name="status" value="inactive" <?= ($form['status'] ?? '') === 'inactive' ? 'checked' : '' ?>>
                                <span><i class="fas fa-archive"></i> غير نشط</span>
                            </label>
                        </div>
                        <?= fieldError($errors, 'status') ?>
                        <p class="edsm-hint">الملف غير النشط يُخفى من قائمة المرضى ومن اختيار المريض عند الحجز.</p>
                    </section>
                </aside>
            </div>
        </form>

        <?php endif; ?>
    </div>

    <?php if ($patient): ?>
    <script src="../assets/js/patient-form.js?v=<?= filemtime(__DIR__ . '/../assets/js/patient-form.js') ?>"></script>
    <script>
        (function () {
            const form = document.getElementById('patientEditForm');
            const nameInput = document.getElementById('name');
            const phoneInput = document.getElementById('phone');
            const dobInput = document.getElementById('date_of_birth');
            const ageInput = document.getElementById('age');
            const emailInput = document.getElementById('email');
            const emergencyInput = document.getElementById('emergency_contact');
            const originalDob = form.dataset.originalDob;
            const { parseDate, formatDate, ageFromBirthDate, nextBirthday } = PatientForm;

            // العمر يُحسب من تاريخ الميلاد (كما يفعل الخادم عند الحفظ)
            function syncAgeWithDob() {
                if (dobInput.value) {
                    const age = ageFromBirthDate(parseDate(dobInput.value));
                    ageInput.value = age >= 0 ? age : '';
                    ageInput.readOnly = true;
                } else {
                    ageInput.readOnly = false;
                }
            }

            // ما سيحدث لمتابعة عيد الميلاد عند الحفظ (نفس منطق الخادم)
            function updateBirthday() {
                const box = document.getElementById('pvBirthday');
                const text = box.querySelector('span');
                box.classList.remove('is-ready', 'is-warning');
                if (!dobInput.value) {
                    if (originalDob) {
                        box.classList.add('is-warning');
                        text.textContent = 'حذف تاريخ الميلاد سيلغي متابعة عيد الميلاد المعلّقة عند الحفظ';
                    } else {
                        text.textContent = 'أدخل تاريخ الميلاد لإنشاء متابعة سنوية للفحص الوقائي';
                    }
                    return;
                }
                const next = formatDate(nextBirthday(parseDate(dobInput.value), true));
                box.classList.add('is-ready');
                if (dobInput.value === originalDob) {
                    text.textContent = 'عيد الميلاد القادم: ' + next;
                } else {
                    text.textContent = (originalDob ? 'ستُحدَّث متابعة عيد الميلاد إلى ' : 'ستُنشأ متابعة عيد الميلاد السنوية في ') + next;
                }
            }

            dobInput.addEventListener('change', syncAgeWithDob);
            syncAgeWithDob();

            const pf = PatientForm.init(form, {
                formatters: { status: v => (v === 'inactive' ? 'ملف غير نشط' : '') },
                onUpdate: updateBirthday,
            });

            // تنبيه عند مغادرة الصفحة مع وجود تعديلات غير محفوظة
            let isDirty = false;
            form.addEventListener('input', () => { isDirty = true; });
            form.addEventListener('change', () => { isDirty = true; });
            window.addEventListener('beforeunload', e => {
                if (isDirty) {
                    e.preventDefault();
                    e.returnValue = '';
                }
            });

            form.addEventListener('submit', e => {
                const invalid = [];
                const phone = phoneInput.value.trim();
                const emergency = emergencyInput.value.trim();

                if (!nameInput.value.trim()) {
                    pf.setError(nameInput, 'الاسم مطلوب');
                    invalid.push(nameInput);
                }
                if (!phone) {
                    pf.setError(phoneInput, 'رقم الهاتف مطلوب');
                    invalid.push(phoneInput);
                } else if (!PatientForm.normalizePhone(phone)) {
                    pf.setError(phoneInput, PatientForm.PHONE_ERROR);
                    invalid.push(phoneInput);
                }
                if (!pf.value('gender')) {
                    const group = document.getElementById('gender');
                    pf.setError(group, 'يرجى اختيار الجنس');
                    invalid.push(group.querySelector('input'));
                }
                if (dobInput.value && parseDate(dobInput.value) > new Date()) {
                    pf.setError(dobInput, 'تاريخ الميلاد لا يمكن أن يكون في المستقبل');
                    invalid.push(dobInput);
                }
                if (emailInput.value.trim() && emailInput.validity.typeMismatch) {
                    pf.setError(emailInput, 'البريد الإلكتروني غير صالح');
                    invalid.push(emailInput);
                }
                if (emergency && !PatientForm.normalizePhone(emergency)) {
                    pf.setError(emergencyInput, 'رقم هاتف الطوارئ غير صالح');
                    invalid.push(emergencyInput);
                }

                if (invalid.length) {
                    e.preventDefault();
                    invalid[0].focus();
                    return;
                }

                isDirty = false;
                const saveButton = document.getElementById('saveButton');
                saveButton.disabled = true;
                saveButton.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جارٍ الحفظ...';
            });
        })();
    </script>
    <?php endif; ?>
</body>
</html>
