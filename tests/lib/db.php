<?php
// قاعدة بيانات الاختبار: php db.php create|drop <db>   |   php db.php sql <db>  (يقرأ {"sql","params"} من stdin)
// تُنسخ بنية الجداول وجداول الإعدادات فقط؛ لا تُنسخ بيانات المرضى ولا المستخدمين ولا يُكتب شيء في القاعدة الأصلية
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
[, $cmd, $db] = $argv + [1 => '', 2 => ''];
if (!preg_match('/^edsm_test_[a-z0-9_]+$/', $db)) { fwrite(STDERR, "اسم قاعدة الاختبار يجب أن يبدأ بـ edsm_test_\n"); exit(1); }

require getenv('EDSM_ROOT') . '/config/env.php';
$src = env('DB_NAME', 'dental_clinic');
$pdo = new PDO('mysql:host=' . env('DB_HOST', 'localhost') . ';charset=utf8mb4', env('DB_USER', 'root'), env('DB_PASS', ''), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
]);

if ($cmd === 'sql') {
    $pdo->exec("USE `$db`");
    $in = json_decode(stream_get_contents(STDIN), true);
    $st = $pdo->prepare($in['sql']);
    $st->execute($in['params'] ?? []);
    echo json_encode($st->columnCount() ? $st->fetchAll() : ['id' => (int) $pdo->lastInsertId(), 'rows' => $st->rowCount()], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo->exec("DROP DATABASE IF EXISTS `$db`");
if ($cmd === 'drop') exit;
if ($cmd !== 'create') { fwrite(STDERR, "أمر غير معروف\n"); exit(1); }

$config = ['teeth_info', 'tooth_types', 'treatment_colors', 'treatment_options', 'treatment_stages', 'treatment_stages_config', 'treatment_templates', 'treatment_types'];
$ddl = [];
foreach ($pdo->query("SHOW FULL TABLES FROM `$src` WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $ddl[$t] = $pdo->query("SHOW CREATE TABLE `$src`.`$t`")->fetch(PDO::FETCH_NUM)[1];
}
$pdo->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `$db`");
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($ddl as $t => $sql) {
    $pdo->exec($sql);
    if (in_array($t, $config, true)) $pdo->exec("INSERT INTO `$t` SELECT * FROM `$src`.`$t`");
}
// كلمة مرور كل المستخدمين: password
$hash = password_hash('password', PASSWORD_BCRYPT, ['cost' => 4]);
$add = $pdo->prepare('INSERT INTO users (id, username, password, full_name, role, is_active) VALUES (?, ?, ?, ?, ?, 1)');
foreach ([[1, 'doctor1', 'د. اختبار الأول', 'doctor'], [2, 'nurse1', 'سكرتيرة الاختبار', 'nurse'], [3, 'doctor2', 'د. اختبار الثاني', 'doctor'], [4, 'admin1', 'مدير الاختبار', 'admin']] as [$id, $u, $n, $r]) {
    $add->execute([$id, $u, $hash, $n, $r]);
}
