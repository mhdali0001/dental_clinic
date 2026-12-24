<?php
require_once __DIR__ . '/env.php';

// إعدادات قاعدة البيانات (تُقرأ من ملف .env)
define('DB_HOST', env('DB_HOST', 'localhost'));
define('DB_NAME', env('DB_NAME', 'dental_clinic'));
define('DB_USER', env('DB_USER', 'root'));
define('DB_PASS', env('DB_PASS', ''));
define('DB_CHARSET', env('DB_CHARSET', 'utf8mb4'));

// توقيت العيادة: يُطبق على PHP وعلى جلسة MySQL معاً
if (!in_array(env('APP_TIMEZONE'), timezone_identifiers_list(), true) || !date_default_timezone_set(env('APP_TIMEZONE'))) {
    date_default_timezone_set('Asia/Damascus');
}

class Database {
    private $pdo;
    private static $instance = null;

    private function __construct() {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4, time_zone = '" . date('P') . "'"
            ];
            
            $this->pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log('فشل في الاتصال بقاعدة البيانات: ' . $e->getMessage());
            die('فشل في الاتصال بقاعدة البيانات');
        }
    }

    public static function getInstance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function getConnection() {
        return $this->pdo;
    }

    // دالة لتنفيذ استعلام SELECT
    public function select($query, $params = []) {
        try {
            $stmt = $this->pdo->prepare($query);
            $stmt->execute($params);
            return $stmt->fetchAll();
        } catch (PDOException $e) {
            error_log('خطأ في استعلام SELECT: ' . $e->getMessage());
            return false;
        }
    }

    // دالة لتنفيذ استعلام SELECT لصف واحد
    public function selectOne($query, $params = []) {
        try {
            $stmt = $this->pdo->prepare($query);
            $stmt->execute($params);
            return $stmt->fetch();
        } catch (PDOException $e) {
            error_log('خطأ في استعلام SELECT: ' . $e->getMessage());
            return false;
        }
    }

    // دالة لتنفيذ استعلامات INSERT, UPDATE, DELETE
    public function execute($query, $params = []) {
        try {
            $stmt = $this->pdo->prepare($query);
            return $stmt->execute($params);
        } catch (PDOException $e) {
            error_log('خطأ في تنفيذ الاستعلام: ' . $e->getMessage());
            return false;
        }
    }

    // دالة للحصول على آخر ID مدرج
    public function lastInsertId() {
        return $this->pdo->lastInsertId();
    }

    // دالة لبدء transaction
    public function beginTransaction() {
        return $this->pdo->beginTransaction();
    }

    // دالة لتأكيد transaction
    public function commit() {
        return $this->pdo->commit();
    }

    // دالة لإلغاء transaction
    public function rollback() {
        return $this->pdo->rollback();
    }
}

// دالة مساعدة للحصول على instance قاعدة البيانات
function getDB() {
    return Database::getInstance();
}
?>