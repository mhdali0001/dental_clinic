<?php
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

// التحقق من تسجيل الدخول ونوع المستخدم
checkLogin('nurse');

// Set page variables for header
$pageTitle = 'إدارة المتابعات';
$pageIcon = 'fas fa-calendar-check';
$pageSubtitle = 'متابعة حالات المرضى والمواعيد';
$currentPage = 'follow_ups';

// الحصول على اتصال قاعدة البيانات
$db = getDB();
$pdo = $db->getConnection();

$success_message = '';
$error_message = '';

// معالجة تحديث حالة المتابعة
if ($_POST && isset($_POST['action'])) {
    try {
        switch ($_POST['action']) {
            case 'complete_followup':
                $stmt = $pdo->prepare("
                    UPDATE follow_ups
                    SET status = 'completed', completed_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$_POST['followup_id']]);
                $success_message = "تم إكمال المتابعة بنجاح";
                break;

            case 'reschedule_followup':
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $_POST['new_date'] ?? '') || $_POST['new_date'] < date('Y-m-d')) {
                    $error_message = "يرجى اختيار تاريخ صحيح ليس في الماضي";
                    break;
                }
                // تبقى معلّقة لتظهر في القائمة والتنبيهات (كما في صفحة الطبيب)
                $stmt = $pdo->prepare("
                    UPDATE follow_ups
                    SET follow_up_date = ?, status = 'pending'
                    WHERE id = ?
                ");
                $stmt->execute([$_POST['new_date'], $_POST['followup_id']]);
                $success_message = "تم إعادة جدولة المتابعة بنجاح";
                break;

            case 'cancel_followup':
                $stmt = $pdo->prepare("
                    UPDATE follow_ups
                    SET status = 'cancelled'
                    WHERE id = ?
                ");
                $stmt->execute([$_POST['followup_id']]);
                $success_message = "تم إلغاء المتابعة بنجاح";
                break;

            case 'add_manual_followup':
                $stmt = $pdo->prepare("
                    INSERT INTO follow_ups (patient_id, follow_up_type, follow_up_date, follow_up_reason, priority, notes, created_by)
                    VALUES (?, 'manual', ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $_POST['patient_id'],
                    $_POST['follow_up_date'],
                    $_POST['reason'],
                    $_POST['priority'],
                    $_POST['notes'],
                    $_SESSION['user_id']
                ]);
                // إعادة توجيه حتى لا يكرر تحديث الصفحة الإضافة
                $_SESSION['nurse_followup_success'] = "تم إضافة المتابعة بنجاح";
                header('Location: follow_ups.php');
                exit;
        }
    } catch (PDOException $e) {
        $error_message = "خطأ في قاعدة البيانات: " . $e->getMessage();
    }
}

if (isset($_SESSION['nurse_followup_success'])) {
    $success_message = $_SESSION['nurse_followup_success'];
    unset($_SESSION['nurse_followup_success']);
}

// فلترة النتائج
$filter_status = $_GET['status'] ?? 'pending';
$filter_type = $_GET['type'] ?? 'all';
$filter_date = $_GET['date'] ?? '';

// بناء استعلام البحث
$where_conditions = [$filter_status === 'pending' ? "f.status IN (?, 'rescheduled')" : "f.status = ?"];
$params = [$filter_status];

if ($filter_type !== 'all') {
    $where_conditions[] = "f.follow_up_type = ?";
    $params[] = $filter_type;
}

if ($filter_date) {
    $where_conditions[] = "f.follow_up_date = ?";
    $params[] = $filter_date;
}

$where_clause = implode(' AND ', $where_conditions);

// جلب المتابعات (nurse can see all follow-ups)
try {
    $stmt = $pdo->prepare("
        SELECT f.*, p.name as patient_name, p.phone, p.age, p.gender,
               t.treatment_type, t.treatment_date
        FROM follow_ups f
        JOIN patients p ON f.patient_id = p.id
        LEFT JOIN treatments t ON f.treatment_id = t.id
        WHERE $where_clause
        ORDER BY f.follow_up_date ASC, f.priority DESC, f.created_at DESC
    ");
    $stmt->execute($params);
    $followups = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $followups = [];
    $error_message = "خطأ في جلب البيانات: " . $e->getMessage();
}

// إحصائيات المتابعة
try {
    $stats = [];

    $stmt = $pdo->query("SELECT COUNT(*) FROM follow_ups WHERE status IN ('pending', 'rescheduled')");
    $stats['pending'] = $stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM follow_ups WHERE follow_up_date = CURDATE() AND status IN ('pending', 'rescheduled')");
    $stats['today'] = $stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM follow_ups WHERE follow_up_date < CURDATE() AND status IN ('pending', 'rescheduled')");
    $stats['overdue'] = $stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM follow_ups WHERE status = 'completed'");
    $stats['completed'] = $stmt->fetchColumn();
} catch (PDOException $e) {
    $stats = ['pending' => 0, 'today' => 0, 'overdue' => 0, 'completed' => 0];
}

// جلب قائمة المرضى للإضافة اليدوية
try {
    $patients_stmt = $pdo->query("SELECT id, name, phone FROM patients WHERE status = 'active' ORDER BY name");
    $patients = $patients_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $patients = [];
}
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة المتابعات - عيادة الأسنان</title>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/tailwindcss/2.2.19/tailwind.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link href="../assets/css/record-list.css?v=<?= filemtime(__DIR__ . '/../assets/css/record-list.css') ?>" rel="stylesheet">
</head>
<body class="bg-gray-50">

<?php include 'includes/nurse_header.php'; ?>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">

        <!-- Success/Error Messages -->
        <?php if ($success_message): ?>
            <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-6 fade-in">
                <i class="fas fa-check-circle ml-2"></i>
                <?= htmlspecialchars($success_message) ?>
            </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-6 fade-in">
                <i class="fas fa-exclamation-triangle ml-2"></i>
                <?= htmlspecialchars($error_message) ?>
            </div>
        <?php endif; ?>

        <!-- Statistics Cards -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-5 mb-6 fade-in">
            <?php foreach ([
                ['amber', 'fas fa-clock', 'متابعات معلقة', $stats['pending']],
                ['blue', 'fas fa-calendar-day', 'متابعات اليوم', $stats['today']],
                ['red', 'fas fa-exclamation-triangle', 'متابعات متأخرة', $stats['overdue']],
                ['green', 'fas fa-check-circle', 'متابعات مكتملة', $stats['completed']],
            ] as [$tone, $icon, $label, $value]): ?>
                <div class="edsm-card edsm-stat edsm-tone-<?= $tone ?>">
                    <div>
                        <div class="edsm-stat-label"><?= $label ?></div>
                        <div class="edsm-stat-value"><?= (int)$value ?></div>
                    </div>
                    <div class="edsm-stat-icon"><i class="<?= $icon ?>"></i></div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- Filter and Search Tools -->
        <div class="edsm-card mb-6 fade-in">
            <div class="edsm-card-head">
                <h3 class="edsm-card-title"><i class="fas fa-sliders-h"></i> تصفية المتابعات</h3>
                <button type="button" onclick="showAddFollowupModal()" class="edsm-btn edsm-btn-teal edsm-btn-lg"><i class="fas fa-plus"></i> إضافة متابعة</button>
            </div>

            <form method="GET" class="grid grid-cols-1 md:grid-cols-4 gap-4 items-end">
                <div>
                    <label for="filterStatus" class="edsm-label">الحالة</label>
                    <select name="status" id="filterStatus" class="edsm-field">
                        <option value="pending" <?= $filter_status === 'pending' ? 'selected' : '' ?>>معلقة</option>
                        <option value="completed" <?= $filter_status === 'completed' ? 'selected' : '' ?>>مكتملة</option>
                        <option value="cancelled" <?= $filter_status === 'cancelled' ? 'selected' : '' ?>>ملغاة</option>
                        <option value="rescheduled" <?= $filter_status === 'rescheduled' ? 'selected' : '' ?>>معاد جدولتها</option>
                    </select>
                </div>
                <div>
                    <label for="filterType" class="edsm-label">النوع</label>
                    <select name="type" id="filterType" class="edsm-field">
                        <option value="all" <?= $filter_type === 'all' ? 'selected' : '' ?>>جميع الأنواع</option>
                        <option value="birthday" <?= $filter_type === 'birthday' ? 'selected' : '' ?>>عيد ميلاد</option>
                        <option value="treatment" <?= $filter_type === 'treatment' ? 'selected' : '' ?>>متابعة علاج</option>
                        <option value="manual" <?= $filter_type === 'manual' ? 'selected' : '' ?>>متابعة يدوية</option>
                    </select>
                </div>
                <div>
                    <label for="filterDate" class="edsm-label">التاريخ</label>
                    <input type="date" name="date" id="filterDate" value="<?= htmlspecialchars($filter_date) ?>" class="edsm-field edsm-num">
                </div>
                <button type="submit" class="edsm-btn edsm-btn-navy edsm-btn-lg justify-center"><i class="fas fa-search"></i> تصفية</button>
            </form>
        </div>

        <!-- Follow-ups List -->
        <section class="edsm-card fade-in" style="padding: 0;">
            <div class="edsm-card-head" style="margin: 0; padding: 16px 20px; border-bottom: 1px solid #EEF2F7;">
                <h3 class="edsm-card-title"><i class="fas fa-list"></i> قائمة المتابعات</h3>
                <span class="edsm-chip"><span class="edsm-num"><?= count($followups) ?></span> متابعة</span>
            </div>

            <?php if (empty($followups)): ?>
                <div class="edsm-empty">
                    <div class="edsm-empty-icon"><i class="fas fa-calendar-times"></i></div>
                    <p>لا توجد متابعات مطابقة للتصفية المحددة</p>
                    <button type="button" onclick="showAddFollowupModal()" class="edsm-btn edsm-btn-lg"><i class="fas fa-plus"></i> إضافة متابعة</button>
                </div>
            <?php else: ?>
                <div class="py-1">
                    <?php foreach ($followups as $followup): ?>
                        <?php
                        $is_open = in_array($followup['status'], ['pending', 'rescheduled'], true);
                        $is_overdue = $is_open && $followup['follow_up_date'] < date('Y-m-d');
                        // [فئة البطاقة، نص الشارة]
                        [$state, $state_text] = [
                            'pending' => ['is-wait', 'معلقة'],
                            'rescheduled' => ['is-credit', 'معاد جدولتها'],
                            'completed' => ['is-clear', 'مكتملة'],
                            'cancelled' => ['', 'ملغاة'],
                        ][$followup['status']] ?? ['', $followup['status']];
                        if ($is_overdue) [$state, $state_text] = ['is-due', 'متأخر'];
                        $type_text = ['birthday' => 'عيد ميلاد', 'treatment' => 'متابعة علاج', 'manual' => 'متابعة يدوية'][$followup['follow_up_type']] ?? $followup['follow_up_type'];
                        $priority_text = ['urgent' => 'عاجل', 'high' => 'عالي', 'normal' => 'عادي', 'low' => 'منخفض'][$followup['priority']] ?? $followup['priority'];
                        ?>
                        <article class="record-card <?= $state ?>">
                            <div class="bc-main">
                                <div class="bc-who">
                                    <span class="bc-avatar" aria-hidden="true"><?= htmlspecialchars(mb_substr(trim($followup['patient_name']), 0, 1)) ?></span>
                                    <div>
                                        <div class="bc-name">
                                            <h4><?= htmlspecialchars($followup['patient_name']) ?></h4>
                                            <span class="bc-badge"><?= htmlspecialchars($state_text) ?></span>
                                        </div>
                                        <ul class="bc-meta">
                                            <?php if ($followup['phone']): ?>
                                                <li><i class="fas fa-phone"></i> <a href="tel:<?= htmlspecialchars($followup['phone']) ?>" dir="ltr"><?= htmlspecialchars($followup['phone']) ?></a></li>
                                            <?php endif; ?>
                                            <?php if ($followup['completed_at'] && !$is_open): ?>
                                                <li><i class="fas fa-check"></i> <span class="edsm-num"><?= date('d/m/Y H:i', strtotime($followup['completed_at'])) ?></span></li>
                                            <?php endif; ?>
                                        </ul>
                                    </div>
                                </div>

                                <div class="bc-summary">
                                    <dl class="bc-money is-text">
                                        <div><dt>تاريخ المتابعة</dt><dd><b class="edsm-num"><?= date('d/m/Y', strtotime($followup['follow_up_date'])) ?></b></dd></div>
                                        <div><dt>النوع</dt><dd><?= htmlspecialchars($type_text) ?></dd></div>
                                        <div><dt>الأولوية</dt><dd><?= htmlspecialchars($priority_text) ?></dd></div>
                                    </dl>
                                </div>
                            </div>

                            <?php if ($followup['follow_up_reason']): ?>
                                <div class="bc-note"><i class="fas fa-comment"></i><span><strong>السبب:</strong> <?= htmlspecialchars($followup['follow_up_reason']) ?></span></div>
                            <?php endif; ?>
                            <?php if ($followup['notes']): ?>
                                <div class="bc-note is-amber"><i class="fas fa-sticky-note"></i><span><strong>ملاحظات:</strong> <?= htmlspecialchars($followup['notes']) ?></span></div>
                            <?php endif; ?>

                            <footer class="bc-foot">
                                <div class="bc-actions">
                                    <?php if ($is_open): ?>
                                        <button type="button" onclick="completeFollowup(<?= $followup['id'] ?>)" class="bc-btn is-green"><i class="fas fa-check"></i> إكمال</button>
                                        <button type="button" onclick="showRescheduleModal(<?= $followup['id'] ?>, '<?= $followup['follow_up_date'] ?>')" class="bc-btn"><i class="fas fa-calendar-alt"></i> إعادة جدولة</button>
                                    <?php endif; ?>
                                    <a href="patient_details.php?id=<?= $followup['patient_id'] ?>" class="bc-btn"><i class="fas fa-user"></i> ملف المريض</a>
                                    <?php if ($is_open): ?>
                                        <button type="button" onclick="cancelFollowup(<?= $followup['id'] ?>)" class="bc-btn is-red"><i class="fas fa-times"></i> إلغاء</button>
                                    <?php endif; ?>
                                </div>
                            </footer>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <!-- Modal لإضافة متابعة جديدة -->
    <div id="addFollowupModal" class="fixed inset-0 bg-gray-600 bg-opacity-50 hidden z-50 overflow-y-auto">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="edsm-card max-w-md w-full">
                <div class="edsm-card-head">
                    <h3 class="edsm-card-title"><i class="fas fa-calendar-plus"></i> إضافة متابعة جديدة</h3>
                </div>
                <form method="POST">
                    <input type="hidden" name="action" value="add_manual_followup">

                    <label for="followupPatientSearch" class="edsm-label">المريض *</label>
                    <select name="patient_id" id="followupPatient" required>
                        <option value="">اختر المريض...</option>
                        <?php foreach ($patients as $patient): ?>
                            <option value="<?= $patient['id'] ?>" data-name="<?= htmlspecialchars($patient['name']) ?>"
                                    data-phone="<?= htmlspecialchars($patient['phone'] ?? '') ?>"><?= htmlspecialchars($patient['name']) ?></option>
                        <?php endforeach; ?>
                    </select>

                    <label for="newDate" class="edsm-label mt-4">تاريخ المتابعة *</label>
                    <input type="date" name="follow_up_date" id="newDate" required min="<?= date('Y-m-d') ?>" class="edsm-field edsm-num">

                    <label for="newReason" class="edsm-label mt-4">سبب المتابعة *</label>
                    <input type="text" name="reason" id="newReason" required class="edsm-field" placeholder="سبب المتابعة...">

                    <label for="newPriority" class="edsm-label mt-4">الأولوية</label>
                    <select name="priority" id="newPriority" class="edsm-field">
                        <option value="normal">عادية</option>
                        <option value="high">عالية</option>
                        <option value="urgent">عاجلة</option>
                        <option value="low">منخفضة</option>
                    </select>

                    <label for="newNotes" class="edsm-label mt-4">ملاحظات</label>
                    <textarea name="notes" id="newNotes" rows="3" class="edsm-field" style="height: auto; padding: 10px 12px;" placeholder="ملاحظات إضافية..."></textarea>

                    <div class="grid grid-cols-2 gap-3 mt-4">
                        <button type="submit" class="edsm-btn edsm-btn-navy edsm-btn-lg justify-center">إضافة المتابعة</button>
                        <button type="button" onclick="hideAddFollowupModal()" class="edsm-btn edsm-btn-ghost edsm-btn-lg justify-center">إلغاء</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Modal لإعادة الجدولة -->
    <div id="rescheduleModal" class="fixed inset-0 bg-gray-600 bg-opacity-50 hidden z-50">
        <div class="flex items-center justify-center min-h-screen p-4">
            <div class="edsm-card max-w-md w-full">
                <div class="edsm-card-head">
                    <h3 class="edsm-card-title"><i class="fas fa-calendar-alt"></i> إعادة جدولة المتابعة</h3>
                </div>
                <form method="POST">
                    <input type="hidden" name="action" value="reschedule_followup">
                    <input type="hidden" name="followup_id" id="rescheduleFollowupId">

                    <label for="rescheduleNewDate" class="edsm-label">التاريخ الجديد *</label>
                    <input type="date" name="new_date" id="rescheduleNewDate" required min="<?= date('Y-m-d') ?>" class="edsm-field edsm-num">

                    <div class="grid grid-cols-2 gap-3 mt-4">
                        <button type="submit" class="edsm-btn edsm-btn-navy edsm-btn-lg justify-center">إعادة الجدولة</button>
                        <button type="button" onclick="hideRescheduleModal()" class="edsm-btn edsm-btn-ghost edsm-btn-lg justify-center">إلغاء</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script src="../assets/js/patient-search.js?v=<?= filemtime(__DIR__ . '/../assets/js/patient-search.js') ?>"></script>
    <script>
        const followupPatient = document.getElementById('followupPatient');
        const followupSearch = PatientSearch.attach(followupPatient, {
            inputId: 'followupPatientSearch',
            inputClass: 'edsm-field edsm-field-search'
        });

        // Modal functions
        function showAddFollowupModal() {
            document.getElementById('addFollowupModal').classList.remove('hidden');
            followupSearch.input.focus();
        }

        function hideAddFollowupModal() {
            document.getElementById('addFollowupModal').classList.add('hidden');
            followupPatient.value = '';
            followupSearch.sync();
        }

        function showRescheduleModal(followupId, currentDate) {
            document.getElementById('rescheduleFollowupId').value = followupId;
            document.getElementById('rescheduleNewDate').value = currentDate;
            document.getElementById('rescheduleModal').classList.remove('hidden');
        }

        function hideRescheduleModal() {
            document.getElementById('rescheduleModal').classList.add('hidden');
        }

        function completeFollowup(followupId) {
            if (confirm('هل أنت متأكد من إكمال هذه المتابعة؟')) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.innerHTML = `
                    <input type="hidden" name="action" value="complete_followup">
                    <input type="hidden" name="followup_id" value="${followupId}">
                `;
                document.body.appendChild(form);
                form.submit();
            }
        }

        function cancelFollowup(followupId) {
            if (confirm('هل أنت متأكد من إلغاء هذه المتابعة؟')) {
                const form = document.createElement('form');
                form.method = 'POST';
                form.innerHTML = `
                    <input type="hidden" name="action" value="cancel_followup">
                    <input type="hidden" name="followup_id" value="${followupId}">
                `;
                document.body.appendChild(form);
                form.submit();
            }
        }

        // Close modals when clicking outside
        window.onclick = function(event) {
            const addModal = document.getElementById('addFollowupModal');
            const rescheduleModal = document.getElementById('rescheduleModal');

            if (event.target === addModal) {
                hideAddFollowupModal();
            }
            if (event.target === rescheduleModal) {
                hideRescheduleModal();
            }
        }
    </script>
</body>
</html>