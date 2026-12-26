<?php
// GET: قائمة الإشعارات. POST (action=read|call|done): تعليم كمقروء، استدعاء المريض التالي، إغلاق الاستدعاء.
session_start();
require_once '../config/database.php';
require_once '../includes/functions.php';
require_once '../includes/notifications.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply($code, $body) {
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!sessionUserActive()) reply(401, ['ok' => false, 'error' => 'سجّل الدخول']);
$user_id = (int)$_SESSION['user_id'];
$role = $_SESSION['user_role'];
if (!in_array($role, ['doctor', 'nurse'], true)) reply(403, ['ok' => false, 'error' => 'غير مسموح']);
session_write_close(); // الطلب يتكرر كل نصف دقيقة: لا يحجز الجلسة عن باقي الصفحات

try {
    $pdo = getDB()->getConnection();
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // الترويسة الخاصة لا يستطيع موقع آخر إرسالها باسم المستخدم (CSRF)
        if (($_SERVER['HTTP_X_EDSM_NOTIFY'] ?? '') !== '1') reply(400, ['ok' => false, 'error' => 'طلب غير صالح']);
        $in = json_decode(file_get_contents('php://input'), true) ?: [];
        $action = $in['action'] ?? '';
        if ($action === 'read') {
            $insert = $pdo->prepare('INSERT IGNORE INTO notification_reads (user_id, ref_key) VALUES (?, ?)');
            foreach (array_slice((array)($in['keys'] ?? []), 0, 200) as $key) {
                if (is_string($key) && preg_match('#^[a-z]+:[0-9:/-]{1,56}$#D', $key)) $insert->execute([$user_id, $key]);
            }
            $pdo->exec('DELETE FROM notification_reads WHERE read_at < NOW() - INTERVAL 90 DAY');
        } elseif ($action === 'call' && $role === 'doctor') {
            // استدعاء واحد مفتوح لكل طبيب
            $open = $pdo->prepare('SELECT COUNT(*) FROM staff_calls WHERE doctor_id = ? AND done_at IS NULL AND DATE(created_at) = CURDATE()');
            $open->execute([$user_id]);
            if (!$open->fetchColumn()) $pdo->prepare('INSERT INTO staff_calls (doctor_id) VALUES (?)')->execute([$user_id]);
        } elseif ($action === 'done' && $role === 'nurse') {
            $pdo->prepare('UPDATE staff_calls SET done_at = NOW() WHERE id = ? AND done_at IS NULL')->execute([(int)($in['id'] ?? 0)]);
        } else {
            reply(400, ['ok' => false, 'error' => 'طلب غير صالح']);
        }
    }
    reply(200, ['ok' => true, 'items' => buildNotifications($pdo, $user_id, $role)]);
} catch (PDOException $e) {
    error_log('Notifications error: ' . $e->getMessage());
    reply(500, ['ok' => false, 'error' => 'تعذّر تحميل الإشعارات. تأكد من تشغيل database/2026-12-26_notifications.sql']);
}
