<?php
// الأساس المشترك لأقسام الإدارة: الدخول، حماية النماذج، الرسائل، التنسيق، وهيكل الصفحة.
session_start();
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
checkLogin('admin');

$pdo = getDB()->getConnection();
$me = (int)$_SESSION['user_id'];
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));

// خطأ يُعرض للمستخدم كما هو
class FormError extends Exception {}

function e($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function money($value) { return number_format((float)$value) . ' ل.س'; }
function dmy($date) { return $date ? date('d/m/Y', strtotime($date)) : '—'; }
function num($value) { return rtrim(rtrim(number_format((float)$value, 2), '0'), '.'); }

function query($sql, array $params = []) {
    global $pdo;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
function rows($sql, array $params = []) { return query($sql, $params)->fetchAll(PDO::FETCH_ASSOC); }
function row($sql, array $params = []) { return query($sql, $params)->fetch(PDO::FETCH_ASSOC) ?: null; }
function value($sql, array $params = []) { return query($sql, $params)->fetchColumn(); }

// ---------- قراءة المدخلات ----------
function input($name, $max = 255) {
    $v = $_POST[$name] ?? '';
    return is_string($v) ? mb_substr(trim($v), 0, $max) : '';
}
function required($name, $label, $max = 255) {
    $v = input($name, $max);
    if ($v === '') throw new FormError("الحقل «{$label}» مطلوب");
    return $v;
}
function amount($name, $label, $allow_zero = false) {
    $v = parseMoney(input($name));
    if ($v === '' && $allow_zero) return 0;
    if (!is_numeric($v) || $v < 0 || (!$allow_zero && $v == 0) || $v > 999999999999) throw new FormError("قيمة «{$label}» غير صالحة");
    return round((float)$v, 2);
}
function isDate($v) {
    $d = is_string($v) ? DateTime::createFromFormat('!Y-m-d', $v) : false;
    return $d && $d->format('Y-m-d') === $v;
}
function dateInput($name, $label, $optional = false) {
    $v = input($name);
    if ($v === '' && $optional) return null;
    if (!isDate($v)) throw new FormError("تاريخ «{$label}» غير صالح");
    return $v;
}
function choice($name, array $allowed, $label) {
    $v = input($name);
    if (!isset($allowed[$v])) throw new FormError("اختر «{$label}»");
    return $v;
}
function dateParam($name, $default) { return isDate($_GET[$name] ?? null) ? $_GET[$name] : $default; }
function textParam($name) { return is_string($_GET[$name] ?? null) ? trim($_GET[$name]) : ''; }
function periodParams() {
    $from = dateParam('date_from', date('Y-m-01'));
    $to = dateParam('date_to', date('Y-m-d'));
    return $from > $to ? [$to, $from] : [$from, $to];
}

// ---------- معالجة النماذج: تحقق CSRF ثم إعادة توجيه (لا يتكرر الإرسال عند التحديث) ----------
function handlePost(array $actions) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    try {
        if (!hash_equals($_SESSION['csrf'], input('csrf', 64))) throw new FormError('انتهت صلاحية الصفحة، أعد المحاولة');
        $action = input('action', 30);
        if (!isset($actions[$action])) throw new FormError('طلب غير معروف');
        $_SESSION['flash'] = ['ok', $actions[$action]() ?: 'تم الحفظ'];
    } catch (FormError $ex) {
        $_SESSION['flash'] = ['error', $ex->getMessage()];
    } catch (PDOException $ex) {
        error_log('admin: ' . $ex->getMessage());
        $_SESSION['flash'] = ['error', $ex->getCode() === '23000' ? 'القيمة مستخدمة مسبقاً' : 'تعذّر الحفظ'];
    }
    header('Location: ' . basename($_SERVER['PHP_SELF']) . (empty($_SERVER['QUERY_STRING']) ? '' : '?' . $_SERVER['QUERY_STRING']));
    exit;
}

function csrfField($action = null) {
    return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'
         . ($action === null ? '' : '<input type="hidden" name="action" value="' . e($action) . '">');
}
function logAdmin($action, $table, $id, $text) { global $me; logActivity($me, $action, $table, $id, $text); }

// ملف CSV يفتحه Excel بالعربية. الخلايا التي تبدأ برمز معادلة تُسبق بفاصلة عليا
function sendCsv($name, array $head, array $lines) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    foreach (array_merge([$head], $lines) as $line) {
        fputcsv($out, array_map(fn($c) => is_string($c) && preg_match('/^[=+\-@\t\r]/', $c) ? "'" . $c : $c, $line), ',', '"', '');
    }
    exit;
}

// زر يفتح نافذة <dialog> ويملؤها ببيانات السجل (للتعديل)
function dialogButton($dialog, $label, array $data = [], $class = 'ak-btn', $title = '') {
    $tip = $title === '' ? '' : ' title="' . e($title) . '" aria-label="' . e($title) . '"';
    return '<button type="button" class="' . $class . '"' . $tip . ' data-dialog="' . e($dialog) . '" data-fill="' . e(json_encode($data ?: new stdClass, JSON_UNESCAPED_UNICODE)) . '">' . $label . '</button>';
}

// نموذج صغير بزر واحد (حذف، تعطيل، تغيير حالة)
function actionButton($action, array $fields, $label, $class = 'ak-btn', $confirm = '', $title = '') {
    $html = '<form method="POST" class="ak-inline"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrfField($action);
    foreach ($fields as $k => $v) $html .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    $tip = $title === '' ? '' : ' title="' . e($title) . '" aria-label="' . e($title) . '"';
    return $html . '<button type="submit" class="' . $class . '"' . $tip . '>' . $label . '</button></form>';
}

function icon($name) { return '<i class="fas fa-' . $name . '" aria-hidden="true"></i>'; }

// رأس البطاقة: أيقونة وعنوان وعدد، وأزرار على الطرف الآخر
function cardHead($title, $icon, $count = null, $actions = '') {
    echo '<div class="ak-head"><h2><span class="ak-h-icon">' . icon($icon) . '</span>' . e($title)
       . ($count === null ? '' : ' <span class="ak-count">' . e($count) . '</span>') . '</h2>'
       . ($actions ? '<div>' . $actions . '</div>' : '') . '</div>';
}

// خلية شخص: الحرف الأول في دائرة، ثم الاسم وسطر ثانوي
function person($name, $sub = '') {
    $plain = preg_replace('/^\s*(?:د\s*\.|دكتورة?\s)\s*/u', '', (string)$name);
    return '<div class="ak-person"><span class="ak-avatar tone-' . (crc32((string)$name) % 4) . '" aria-hidden="true">' . e(mb_substr($plain, 0, 1)) . '</span>'
         . '<div><b>' . e($name) . '</b>' . ($sub === '' ? '' : '<small>' . e($sub) . '</small>') . '</div></div>';
}

function miniBar($percent, $class = '') {
    return '<i class="ak-bar-mini ' . $class . '"><u style="width:' . round(max(0, min(100, $percent)), 1) . '%"></u></i>';
}

function emptyRow($columns, $icon, $title, $hint = '') {
    echo '<tr><td colspan="' . $columns . '" class="ak-empty">' . icon($icon) . '<strong>' . e($title) . '</strong><span>' . e($hint) . '</span></td></tr>';
}

// رأس النافذة وذيلها
function dialogStart($id, $action, $icon, $title, $edit_title = '') {
    echo '<dialog class="ak-dialog" id="' . $id . '" aria-label="' . e($title) . '"><form method="POST">' . csrfField($action)
       . '<div class="ak-dialog-head"><span class="ak-h-icon">' . icon($icon) . '</span>'
       . '<h3 data-add="' . e($title) . '" data-edit="' . e($edit_title) . '">' . e($title) . '</h3>'
       . '<button type="button" class="ak-x" data-close aria-label="إغلاق">' . icon('times') . '</button></div><div class="ak-dialog-body">';
}
function dialogEnd($submit = 'حفظ') {
    echo '</div><div class="ak-dialog-foot"><button type="submit" class="ak-btn is-primary">' . icon('check') . ' ' . e($submit) . '</button>'
       . '<button type="button" class="ak-btn" data-close>إلغاء</button></div></form></dialog>';
}

// إن لم يُشغَّل ملف قاعدة البيانات بعد: رسالة واضحة بدل خطأ 500
set_exception_handler(function ($ex) {
    error_log('admin: ' . $ex->getMessage());
    if (!headers_sent()) http_response_code(500);
    echo '<!DOCTYPE html><meta charset="utf-8"><p dir="rtl" style="font:16px sans-serif;padding:32px">'
       . ($ex instanceof PDOException && $ex->getCode() === '42S02'
            ? 'هذا القسم يحتاج تشغيل الملف <b>database/2026-12-27_admin_sections.sql</b> على قاعدة البيانات.'
            : 'حدث خطأ غير متوقع.')
       . ' <a href="dashboard.php">العودة للرئيسية</a></p>';
});

function pageStart($title, $icon, $subtitle, $currentPage) {
    $asset = fn($f) => '../assets/' . $f . '?v=' . filemtime(__DIR__ . '/../../assets/' . $f);
    ?><!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($title) ?> - EDSM</title>
    <script src="../assets/vendor/tailwind-play.js"></script>
    <link rel="stylesheet" href="../assets/vendor/fontawesome/css/all.min.css">
    <link rel="stylesheet" href="<?= $asset('css/financial.css') ?>">
    <link rel="stylesheet" href="<?= $asset('css/admin-kit.css') ?>">
    <script src="<?= $asset('js/money-input.js') ?>" defer></script>
    <script src="<?= $asset('js/admin-kit.js') ?>" defer></script>
</head>
<body class="bg-gray-50">
<?php
    $pageTitle = $title;
    $pageIcon = $icon;
    $pageSubtitle = $subtitle;
    include __DIR__ . '/admin_header.php';
    echo '<main class="fin ak max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-6">';
    if (!empty($_SESSION['flash'])) {
        [$kind, $text] = $_SESSION['flash'];
        unset($_SESSION['flash']);
        echo '<p class="ak-flash is-' . $kind . '" role="alert">' . icon($kind === 'ok' ? 'check-circle' : 'exclamation-circle') . e($text) . '</p>';
    }
}

function pageEnd() { echo '</main></body></html>'; }

// حقول الفترة (من/إلى) مع أي حقول إضافية
function periodForm($from, $to, $extra = '') {
    echo '<form method="GET" class="fin-filters">'
       . '<label>من تاريخ <input type="date" name="date_from" value="' . e($from) . '"></label>'
       . '<label>إلى تاريخ <input type="date" name="date_to" value="' . e($to) . '"></label>'
       . $extra . '<button type="submit"><i class="fas fa-filter"></i> عرض</button></form>';
}

function kpi($label, $number, $note = '', $class = '', $icon = 'chart-bar') {
    echo '<article class="fin-kpi ' . $class . '">' . icon($icon) . '<span>' . e($label) . '</span><strong>' . e($number) . '</strong><small>' . e($note) . '</small></article>';
}
