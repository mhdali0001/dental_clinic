<?php
// لوحة مهام الأطباء: ثلاثة أعمدة، وكل طبيب يضيف وينقل ويعدّل، والحذف لمن أنشأ المهمة
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';

checkLogin('doctor');
$pdo = getDB()->getConnection();
$me = (int)$_SESSION['user_id'];

const COLUMNS = ['todo' => 'للتنفيذ', 'doing' => 'قيد العمل', 'done' => 'منجزة'];

$doctors = $pdo->query("SELECT id, full_name FROM users WHERE role = 'doctor' AND is_active = 1 ORDER BY full_name")->fetchAll(PDO::FETCH_KEY_PAIR);
$field = fn($name, $max = 200) => mb_substr(trim(is_string($_POST[$name] ?? null) ? $_POST[$name] : ''), 0, $max);

// التصفية تبقى بعد كل عملية
$who = (int)($_GET['doctor'] ?? 0);
$who = isset($doctors[$who]) ? $who : 0;
$self = 'tasks.php' . ($who ? "?doctor=$who" : '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $field('action');
    $id = (int)$field('id');

    if ($action === 'move' && isset(COLUMNS[$field('status')])) {
        $pdo->prepare("UPDATE tasks SET status = ? WHERE id = ?")->execute([$field('status'), $id]);
    } elseif ($action === 'delete') {
        $pdo->prepare("DELETE FROM tasks WHERE id = ? AND created_by = ?")->execute([$id, $me]);
    } elseif ($action === 'save') {
        $title = $field('title');
        $assignee = (int)$field('assignee_id');
        $patient = (int)$field('patient_id');
        $due = $field('due_date', 10);
        $date = DateTime::createFromFormat('!Y-m-d', $due);
        if ($patient) {
            $stmt = $pdo->prepare("SELECT id FROM patients WHERE id = ?");
            $stmt->execute([$patient]);
            $patient = (int)$stmt->fetchColumn();
        }
        if ($title === '') {
            $_SESSION['tasks_error'] = 'اكتب عنوان المهمة';
        } else {
            $values = [
                $title,
                $field('description', 2000) ?: null,
                $field('priority') === 'urgent' ? 'urgent' : 'normal',
                isset($doctors[$assignee]) ? $assignee : null,
                $patient ?: null,
                $date && $date->format('Y-m-d') === $due ? $due : null,
            ];
            if ($id) {
                $pdo->prepare("UPDATE tasks SET title = ?, description = ?, priority = ?, assignee_id = ?, patient_id = ?, due_date = ? WHERE id = ?")
                    ->execute([...$values, $id]);
            } else {
                $pdo->prepare("INSERT INTO tasks (title, description, priority, assignee_id, patient_id, due_date, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)")
                    ->execute([...$values, $me]);
            }
        }
    }
    header("Location: $self");
    exit;
}

$error_message = $_SESSION['tasks_error'] ?? '';
unset($_SESSION['tasks_error']);

// المنجزة تختفي من اللوحة بعد 30 يوماً (تبقى في قاعدة البيانات)
$stmt = $pdo->prepare("
    SELECT t.*, a.full_name AS assignee_name, c.full_name AS creator_name, p.name AS patient_name
    FROM tasks t
    LEFT JOIN users a ON a.id = t.assignee_id
    LEFT JOIN users c ON c.id = t.created_by
    LEFT JOIN patients p ON p.id = t.patient_id
    WHERE (t.status <> 'done' OR t.updated_at >= NOW() - INTERVAL 30 DAY)
    " . ($who ? "AND t.assignee_id = ?" : "") . "
    ORDER BY t.priority = 'urgent' DESC, t.due_date IS NULL, t.due_date, t.id DESC
");
$stmt->execute($who ? [$who] : []);
$board = array_fill_keys(array_keys(COLUMNS), []);
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $task) {
    $board[$task['status']][] = $task;
}
$patients = $pdo->query("SELECT id, name FROM patients WHERE status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);

$e = fn($value) => htmlspecialchars((string)$value);
$today = date('Y-m-d');
$keys = array_keys(COLUMNS);

$pageTitle = 'مهام الأطباء';
$pageIcon = 'fas fa-list-check';
$pageSubtitle = 'وزّعوا المهام وتابعوا إنجازها';
$currentPage = 'tasks';
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>مهام الأطباء - EDSM</title>
    <script src="../assets/vendor/tailwind-play.js"></script>
    <link rel="stylesheet" href="../assets/vendor/fontawesome/css/all.min.css">
    <link rel="stylesheet" href="../assets/css/tasks.css?v=<?= filemtime(__DIR__ . '/../assets/css/tasks.css') ?>">
</head>
<body class="bg-gray-50">
    <?php include 'includes/doctor_header.php'; ?>

    <main class="tk max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">
        <?php if ($error_message): ?>
            <p class="tk-error" role="alert"><?= $e($error_message) ?></p>
        <?php endif; ?>

        <div class="tk-toolbar">
            <nav class="tk-filter" aria-label="تصفية حسب الطبيب">
                <a href="tasks.php" class="<?= !$who ? 'on' : '' ?>">الكل</a>
                <?php if (isset($doctors[$me])): ?>
                    <a href="tasks.php?doctor=<?= $me ?>" class="<?= $who === $me ? 'on' : '' ?>">مهامي</a>
                <?php endif; ?>
                <?php foreach ($doctors as $id => $name): if ($id === $me) continue; ?>
                    <a href="tasks.php?doctor=<?= $id ?>" class="<?= $who === $id ? 'on' : '' ?>"><?= $e($name) ?></a>
                <?php endforeach; ?>
            </nav>
            <button type="button" class="tk-add" data-new><i class="fas fa-plus"></i> مهمة جديدة</button>
        </div>

        <div class="tk-board">
            <?php foreach (COLUMNS as $status => $label): $index = array_search($status, $keys, true); ?>
                <section class="tk-column is-<?= $status ?>" data-status="<?= $status ?>">
                    <h2><?= $label ?> <span><?= count($board[$status]) ?></span></h2>
                    <?php foreach ($board[$status] as $task): $late = $status !== 'done' && $task['due_date'] && $task['due_date'] < $today; ?>
                        <article class="tk-card<?= $task['priority'] === 'urgent' ? ' is-urgent' : '' ?>" draggable="true"
                                 data-task="<?= $e(json_encode(array_intersect_key($task, array_flip(['id', 'title', 'description', 'priority', 'assignee_id', 'patient_id', 'patient_name', 'due_date'])), JSON_UNESCAPED_UNICODE)) ?>">
                            <h3><?= $e($task['title']) ?></h3>
                            <?php if ($task['description']): ?><p><?= nl2br($e($task['description'])) ?></p><?php endif; ?>
                            <ul>
                                <?php if ($task['priority'] === 'urgent'): ?><li class="is-bad"><i class="fas fa-bolt"></i> عاجلة</li><?php endif; ?>
                                <li><i class="fas fa-user-md"></i> <?= $e($task['assignee_name'] ?? 'غير مسندة') ?></li>
                                <?php if ($task['patient_name']): ?>
                                    <li><a href="patient_profile.php?id=<?= (int)$task['patient_id'] ?>"><i class="fas fa-user"></i> <?= $e($task['patient_name']) ?></a></li>
                                <?php endif; ?>
                                <?php if ($task['due_date']): ?>
                                    <li class="<?= $late ? 'is-bad' : '' ?>"><i class="fas fa-calendar"></i> <?= date('d/m/Y', strtotime($task['due_date'])) ?><?= $late ? ' (متأخرة)' : '' ?></li>
                                <?php endif; ?>
                            </ul>
                            <footer>
                                <small>أضافها <?= $e($task['creator_name']) ?></small>
                                <form method="POST" action="<?= $self ?>">
                                    <input type="hidden" name="action" value="move">
                                    <input type="hidden" name="id" value="<?= (int)$task['id'] ?>">
                                    <?php if ($index > 0): ?>
                                        <button name="status" value="<?= $keys[$index - 1] ?>" title="إرجاع إلى «<?= COLUMNS[$keys[$index - 1]] ?>»"><i class="fas fa-arrow-right"></i></button>
                                    <?php endif; ?>
                                    <?php if (isset($keys[$index + 1])): ?>
                                        <button name="status" value="<?= $keys[$index + 1] ?>" title="نقل إلى «<?= COLUMNS[$keys[$index + 1]] ?>»"><i class="fas fa-arrow-left"></i></button>
                                    <?php endif; ?>
                                </form>
                                <button type="button" data-edit title="تعديل"><i class="fas fa-pen"></i></button>
                                <?php if ((int)$task['created_by'] === $me): ?>
                                    <form method="POST" action="<?= $self ?>" onsubmit="return confirm('حذف هذه المهمة نهائياً؟')">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int)$task['id'] ?>">
                                        <button title="حذف"><i class="fas fa-trash"></i></button>
                                    </form>
                                <?php endif; ?>
                            </footer>
                        </article>
                    <?php endforeach; ?>
                    <?php if (!$board[$status]): ?><div class="tk-empty">لا توجد مهام</div><?php endif; ?>
                </section>
            <?php endforeach; ?>
        </div>
        <p class="tk-hint">اسحب البطاقة إلى عمود آخر، أو استخدم السهمين. المهام المنجزة تختفي من اللوحة بعد 30 يوماً.</p>
    </main>

    <dialog id="taskDialog" class="tk-dialog" aria-label="بيانات المهمة">
        <form method="POST" action="<?= $self ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id">
            <h2></h2>
            <label>العنوان
                <input type="text" name="title" maxlength="200" required>
            </label>
            <label>التفاصيل
                <textarea name="description" rows="3" maxlength="2000"></textarea>
            </label>
            <div class="tk-row">
                <label>المسؤول
                    <select name="assignee_id">
                        <option value="">غير مسندة</option>
                        <?php foreach ($doctors as $id => $name): ?><option value="<?= $id ?>"><?= $e($name) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label>موعد الإنجاز
                    <input type="date" name="due_date">
                </label>
                <label>المريض (اختياري)
                    <select name="patient_id">
                        <option value="">بدون</option>
                        <?php foreach ($patients as $id => $name): ?><option value="<?= $id ?>"><?= $e($name) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label>الأولوية
                    <select name="priority">
                        <option value="normal">عادية</option>
                        <option value="urgent">عاجلة</option>
                    </select>
                </label>
            </div>
            <div class="tk-actions">
                <button type="submit" class="tk-add">حفظ</button>
                <button type="button" data-close>تراجع</button>
            </div>
        </form>
    </dialog>

    <form id="moveForm" method="POST" action="<?= $self ?>" hidden>
        <input type="hidden" name="action" value="move">
        <input type="hidden" name="id">
        <input type="hidden" name="status">
    </form>

    <script>
    (function () {
        const dialog = document.getElementById('taskDialog'), form = dialog.querySelector('form');

        function open(task) {
            form.reset();
            form.elements.id.value = task ? task.id : '';
            dialog.querySelector('h2').textContent = task ? 'تعديل المهمة' : 'مهمة جديدة';
            const patient = form.elements.patient_id;
            // مريض أُرشف بعد ربطه بالمهمة يبقى مرتبطاً بها
            if (task && task.patient_id && !patient.querySelector('option[value="' + task.patient_id + '"]')) {
                patient.add(new Option(task.patient_name, task.patient_id));
            }
            if (task) ['title', 'description', 'priority', 'assignee_id', 'patient_id', 'due_date'].forEach(name => form.elements[name].value = task[name] ?? '');
            else form.elements.assignee_id.value = '<?= $who ?: $me ?>';
            dialog.showModal();
        }

        document.querySelector('[data-new]').addEventListener('click', () => open(null));
        dialog.querySelector('[data-close]').addEventListener('click', () => dialog.close());
        document.querySelectorAll('[data-edit]').forEach(b => b.addEventListener('click', () => open(JSON.parse(b.closest('.tk-card').dataset.task))));

        // السحب والإفلات (بالفأرة)؛ على الهاتف تُستخدم الأسهم
        let dragged = null;
        document.querySelectorAll('.tk-card').forEach(card => {
            card.addEventListener('dragstart', e => { dragged = card; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', ''); });
            card.addEventListener('dragend', () => { dragged = null; document.querySelectorAll('.tk-column').forEach(c => c.classList.remove('is-over')); });
        });
        document.querySelectorAll('.tk-column').forEach(column => {
            column.addEventListener('dragover', e => { if (dragged) { e.preventDefault(); column.classList.add('is-over'); } });
            column.addEventListener('dragleave', e => { if (!column.contains(e.relatedTarget)) column.classList.remove('is-over'); });
            column.addEventListener('drop', e => {
                e.preventDefault();
                if (!dragged || dragged.closest('.tk-column') === column) return;
                const move = document.getElementById('moveForm');
                move.elements.id.value = JSON.parse(dragged.dataset.task).id;
                move.elements.status.value = column.dataset.status;
                move.submit();
            });
        });
    })();
    </script>
</body>
</html>
