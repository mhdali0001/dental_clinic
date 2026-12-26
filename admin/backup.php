<?php
// النسخ الاحتياطي: تنزيل قاعدة البيانات كاملة (بنية وبيانات) دون الحاجة إلى mysqldump
require __DIR__ . '/includes/admin_kit.php';

function writeBackup(PDO $pdo, callable $write) {
    $write("-- EDSM backup " . date('Y-m-d H:i:s') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n");
    // لقطة واحدة متسقة لكل الجداول
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->beginTransaction();
    foreach ($pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $ddl = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
        $write("\nDROP TABLE IF EXISTS `$table`;\n$ddl;\n");
        $columns = [];
        foreach ($pdo->query("SHOW COLUMNS FROM `$table`") as $c) {
            if (!preg_match('/VIRTUAL GENERATED|STORED GENERATED/i', $c['Extra'])) $columns[] = "`{$c['Field']}`";
        }
        $head = "INSERT INTO `$table` (" . implode(',', $columns) . ") VALUES\n";
        $batch = [];
        $stmt = $pdo->query('SELECT ' . implode(',', $columns) . " FROM `$table`");
        while ($r = $stmt->fetch(PDO::FETCH_NUM)) {
            $batch[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $r)) . ')';
            if (count($batch) === 200) { $write($head . implode(",\n", $batch) . ";\n"); $batch = []; }
        }
        if ($batch) $write($head . implode(",\n", $batch) . ";\n");
    }
    $pdo->commit();
    $write("\nSET FOREIGN_KEY_CHECKS = 1;\n-- نهاية النسخة\n");
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && input('action') === 'download' && hash_equals($_SESSION['csrf'], input('csrf', 64))) {
    session_write_close();
    set_time_limit(0);
    $gzip = function_exists('gzopen') && !empty($_POST['compress']);
    $file = tempnam(sys_get_temp_dir(), 'edsm');
    // تُبنى في ملف مؤقت أولاً: إن فشلت لا يصل ملف ناقص يبدو سليماً
    try {
        $handle = $gzip ? gzopen($file, 'wb6') : fopen($file, 'wb');
        writeBackup($pdo, function ($text) use ($handle, $gzip) {
            if (($gzip ? gzwrite($handle, $text) : fwrite($handle, $text)) !== strlen($text)) throw new RuntimeException('تعذّرت الكتابة على القرص');
        });
        $gzip ? gzclose($handle) : fclose($handle);
        logAdmin('backup', null, null, 'تنزيل نسخة احتياطية');
        header('Content-Type: ' . ($gzip ? 'application/gzip' : 'application/sql'));
        header('Content-Disposition: attachment; filename="edsm-' . date('Y-m-d-Hi') . '.sql' . ($gzip ? '.gz' : '') . '"');
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: no-store');
        readfile($file);
    } finally {
        @unlink($file);
    }
    exit;
}

$last = row("SELECT a.created_at, u.full_name FROM activity_log a LEFT JOIN users u ON u.id = a.user_id WHERE a.action = 'backup' ORDER BY a.id DESC LIMIT 1");
$age = $last ? (int)value('SELECT DATEDIFF(CURDATE(), ?)', [$last['created_at']]) : null;
$tables = rows("SELECT table_name AS name, data_length + index_length AS size FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'");
$history = rows("SELECT a.created_at, u.full_name, a.ip_address FROM activity_log a LEFT JOIN users u ON u.id = a.user_id WHERE a.action = 'backup' ORDER BY a.id DESC LIMIT 10");

pageStart('النسخ الاحتياطي', 'fas fa-database', 'حماية بيانات العيادة', 'system');
$stale = $age === null || $age > 7;
echo '<section class="fin-kpis">';
kpi('آخر نسخة', $age === null ? 'لا توجد' : ($age === 0 ? 'اليوم' : "منذ $age يوم"), $last ? date('d/m/Y H:i', strtotime($last['created_at'])) . ' — ' . $last['full_name'] : 'نزّل أول نسخة الآن', $stale ? 'is-due' : 'is-main', $stale ? 'exclamation-triangle' : 'shield-alt');
kpi('المرضى', number_format((int)value('SELECT COUNT(*) FROM patients')), 'ملف', 'is-good', 'users');
kpi('العلاجات', number_format((int)value('SELECT COUNT(*) FROM treatments')), 'سجل', 'is-warn', 'tooth');
kpi('حجم البيانات', number_format(array_sum(array_column($tables, 'size')) / 1048576, 1) . ' MB', count($tables) . ' جدول', '', 'hdd');
echo '</section>';
?>
<section class="fin-card ak-backup">
    <?= icon('cloud-download-alt') ?>
    <div>
        <h2>تنزيل نسخة كاملة</h2>
        <p class="ak-note" style="margin:0">الملف يحتوي كل بيانات المرضى والحسابات. احفظه في مكان آمن خارج هذا الجهاز، ولا ترسله لأحد.</p>
    </div>
    <form method="POST" data-download>
        <?= csrfField('download') ?>
        <label class="ak-note" style="margin:0"><input type="checkbox" name="compress" value="1" checked> ضغط الملف (.sql.gz)</label>
        <button type="submit" class="ak-btn is-primary"><?= icon('download') ?> تنزيل الآن</button>
    </form>
</section>
<section class="fin-card">
    <?php cardHead('كيف تسترجع نسخة', 'undo'); ?>
    <ol class="ak-steps"><li>افتح phpMyAdmin واختر قاعدة البيانات</li><li>من تبويب Import ارفع ملف النسخة</li><li>انتظر رسالة النجاح ثم سجّل الدخول</li></ol>
    <p class="ak-callout" style="margin:14px 0 0"><?= icon('exclamation-triangle') ?><span>الاسترجاع <b>يستبدل</b> البيانات الحالية ببيانات النسخة.</span></p>
</section>
<?php if ($history): ?>
<section class="fin-card">
    <?php cardHead('آخر عمليات التنزيل', 'clock', count($history)); ?>
    <div class="fin-table"><table><thead><tr><th>الوقت</th><th>المستخدم</th><th>العنوان</th></tr></thead><tbody>
        <?php foreach ($history as $h): ?><tr><td><?= date('d/m/Y H:i', strtotime($h['created_at'])) ?></td><td><?= person((string)$h['full_name']) ?></td><td dir="ltr" style="text-align:right"><?= e($h['ip_address']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>
<?php pageEnd();
