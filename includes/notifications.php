<?php
// الإشعارات تُحسب من حالة البيانات الحالية (الانتظار، المواعيد، المتابعات) فلا تحتاج صفحات الحفظ أي تعديل،
// وتختفي وحدها عند انتهاء سببها. المحفوظ فقط: ما قرأه كل مستخدم، واستدعاءات الطبيب.

// رقم واتساب دولي (سوريا افتراضياً)، أو '' إذا كان الرقم غير صالح
function whatsappNumber($phone) {
    $digits = preg_replace('/\D+/', '', latinDigits((string)$phone));
    if (strpos($digits, '00') === 0) $digits = substr($digits, 2);
    if (preg_match('/^09\d{8}$/', $digits)) return '963' . substr($digits, 1);
    if (preg_match('/^9\d{8}$/', $digits)) return '963' . $digits;
    return preg_match('/^[1-9]\d{9,14}$/', $digits) ? $digits : '';
}

function whatsappLink($phone, $message) {
    $number = whatsappNumber($phone);
    return $number === '' ? '' : 'https://wa.me/' . $number . '?text=' . rawurlencode($message);
}

// اسم الطبيب بلقب واحد، سواء كُتب اللقب في اسم الحساب أم لا
function doctorTitle($name) {
    return 'د. ' . preg_replace('/^\s*(?:د\s*\.|دكتورة?\s)\s*/u', '', (string)$name);
}

// $level: urgent | today | info
function notificationItem($key, $level, $icon, $title, $body, $url, $extra = []) {
    return ['key' => $key, 'level' => $level, 'icon' => $icon, 'title' => $title, 'body' => $body, 'url' => $url] + $extra;
}

function buildNotifications(PDO $pdo, $user_id, $role) {
    $rows = function ($sql, $args = []) use ($pdo) {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };
    $nurse = $role === 'nurse';
    $base = '../' . ($nurse ? 'nurse' : 'doctor') . '/';
    $waitingUrl = $base . ($nurse ? 'waiting_list.php' : 'dashboard.php');
    $items = [];

    $waiting = $rows("SELECT w.id, w.priority, w.patient_id, p.name, GREATEST(0, TIMESTAMPDIFF(MINUTE, w.arrival_time, NOW())) AS minutes
                      FROM waiting_list w JOIN patients p ON p.id = w.patient_id
                      WHERE w.status = 'waiting' AND DATE(w.arrival_time) = CURDATE()
                      ORDER BY FIELD(w.priority, 'emergency', 'urgent', 'normal'), w.arrival_time, w.id");

    // استدعاءات الطبيب المفتوحة (للممرضة)
    if ($nurse) {
        foreach ($rows("SELECT c.id, u.full_name FROM staff_calls c JOIN users u ON u.id = c.doctor_id
                        WHERE c.done_at IS NULL AND DATE(c.created_at) = CURDATE() ORDER BY c.id") as $call) {
            $items[] = notificationItem('call:' . $call['id'], 'urgent', 'fas fa-bullhorn',
                'أدخل المريض التالي — ' . doctorTitle($call['full_name']),
                $waiting ? 'التالي: ' . $waiting[0]['name'] : 'لا يوجد أحد في قائمة الانتظار',
                $waitingUrl, ['call' => (int)$call['id']]);
        }
    }

    foreach ($waiting as $w) {
        $labels = ['emergency' => 'حالة طارئة', 'urgent' => 'حالة مستعجلة'];
        $items[] = notificationItem('wait:' . $w['id'], isset($labels[$w['priority']]) ? 'urgent' : 'today', 'fas fa-user-clock',
            ($labels[$w['priority']] ?? 'في الانتظار') . ': ' . $w['name'],
            (int)$w['minutes'] ? 'وصل منذ ' . (int)$w['minutes'] . ' دقيقة' : 'وصل الآن', $waitingUrl,
            ['sound' => $w['priority'] === 'emergency' ? 'emergency' : 'soft']);
    }

    // مواعيد اليوم والغد، مع تذكير واتساب
    foreach ($rows("SELECT a.id, a.appointment_time, p.name, p.phone, DATEDIFF(a.appointment_date, CURDATE()) AS days,
                           DATE_FORMAT(a.appointment_date, '%d/%m/%Y') AS day
                    FROM appointments a JOIN patients p ON p.id = a.patient_id
                    WHERE a.status IN ('scheduled', 'confirmed')
                      AND a.appointment_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 1 DAY)
                    ORDER BY a.appointment_date, a.appointment_time LIMIT 40") as $a) {
        $today = (int)$a['days'] === 0;
        $time = substr($a['appointment_time'], 0, 5);
        $items[] = notificationItem('appt:' . $a['id'] . ':' . $a['day'] . ':' . $time, $today ? 'today' : 'info', 'fas fa-calendar-check',
            ($today ? 'موعد اليوم ' : 'موعد الغد ') . $time . ': ' . $a['name'], $today ? '' : 'أرسل تذكيراً للمريض',
            $base . 'appointments.php',
            ['whatsapp' => whatsappLink($a['phone'], "مرحباً {$a['name']}، نذكّركم بموعدكم في العيادة يوم {$a['day']} الساعة {$time}.")]);
    }

    foreach ($rows("SELECT f.id, f.follow_up_date, f.follow_up_reason, p.name, p.phone, DATEDIFF(CURDATE(), f.follow_up_date) AS late
                    FROM follow_ups f JOIN patients p ON p.id = f.patient_id
                    WHERE f.status = 'pending' AND f.follow_up_date <= CURDATE() AND p.status = 'active'
                    ORDER BY f.follow_up_date DESC, f.id DESC LIMIT 20") as $f) {
        $late = (int)$f['late'];
        $items[] = notificationItem('fu:' . $f['id'] . ':' . $f['follow_up_date'], 'today', 'fas fa-phone',
            ($late ? "متابعة متأخرة {$late} يوم: " : 'متابعة اليوم: ') . $f['name'], (string)$f['follow_up_reason'],
            $base . 'follow_ups.php',
            ['whatsapp' => whatsappLink($f['phone'], "مرحباً {$f['name']}، نرجو التواصل مع العيادة لتحديد موعد المتابعة.")]);
    }

    if ($nurse) {
        foreach ($rows("SELECT a.id, p.name, DATE_FORMAT(a.appointment_date, '%d/%m') AS day, a.appointment_time
                        FROM appointments a JOIN patients p ON p.id = a.patient_id
                        WHERE a.status = 'cancelled' AND a.appointment_date >= CURDATE() AND a.updated_at >= NOW() - INTERVAL 2 DAY
                        ORDER BY a.updated_at DESC LIMIT 10") as $a) {
            $items[] = notificationItem('cancel:' . $a['id'], 'info', 'fas fa-calendar-times',
                'أُلغي موعد: ' . $a['name'], $a['day'] . ' الساعة ' . substr($a['appointment_time'], 0, 5), $base . 'appointments.php');
        }
        foreach ($rows("SELECT f.id, f.follow_up_reason, p.name, u.full_name, DATE_FORMAT(f.follow_up_date, '%d/%m') AS day
                        FROM follow_ups f JOIN patients p ON p.id = f.patient_id JOIN users u ON u.id = f.created_by AND u.role = 'doctor'
                        WHERE f.status = 'pending' AND f.follow_up_date > CURDATE() AND f.created_at >= NOW() - INTERVAL 2 DAY
                        ORDER BY f.id DESC LIMIT 10") as $f) {
            $items[] = notificationItem('newfu:' . $f['id'], 'info', 'fas fa-user-plus',
                'طلب متابعة من ' . doctorTitle($f['full_name']) . ': ' . $f['name'], trim($f['day'] . ' — ' . $f['follow_up_reason'], ' —'), $base . 'follow_ups.php');
        }
    }

    $read = array_flip(array_column($rows('SELECT ref_key FROM notification_reads WHERE user_id = ?', [$user_id]), 'ref_key'));
    foreach ($items as &$item) $item['unread'] = !isset($read[$item['key']]);
    unset($item);

    $order = ['urgent' => 0, 'today' => 1, 'info' => 2];
    usort($items, fn($a, $b) => $order[$a['level']] <=> $order[$b['level']]); // الفرز مستقر منذ PHP 8
    return $items;
}
