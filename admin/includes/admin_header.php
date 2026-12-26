<?php
// Professional Admin Header
// Usage: include 'includes/admin_header.php';
// Parameters: $pageTitle, $pageIcon, $pageSubtitle (optional), $currentPage

// Default values if not set
$pageTitle = $pageTitle ?? 'إدارة النظام';
$pageIcon = $pageIcon ?? 'fas fa-shield-alt';
$pageSubtitle = $pageSubtitle ?? 'لوحة تحكم الإدارة';
$currentPage = $currentPage ?? '';

// Ensure session is started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Get user information
$admin_name = $_SESSION['full_name'] ?? 'المدير العام';
$admin_id = $_SESSION['user_id'] ?? 0;

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] !== 'admin') {
    header('Location: ../index.php');
    exit;
}

// Get admin notification counts
$db = getDB();
$pdo = $db->getConnection();

// Define navigation items with professional admin features
$navItems = [
    'dashboard' => [
        'url' => 'dashboard.php',
        'icon' => 'fas fa-home',
        'label' => 'الرئيسية',
        'badge' => null
    ],
    'analytics' => [
        'url' => 'analytics.php',
        'icon' => 'fas fa-chart-line',
        'label' => 'التحليلات',
        'badge' => null
    ],
    'reports' => [
        'url' => 'reports.php',
        'icon' => 'fas fa-file-alt',
        'label' => 'التقارير',
        'badge' => null
    ],
    'financial' => [
        'url' => 'financial.php',
        'icon' => 'fas fa-dollar-sign',
        'label' => 'المالية',
        'badge' => null
    ],
    'patients_analytics' => [
        'url' => 'patients_analytics.php',
        'icon' => 'fas fa-users',
        'label' => 'إحصائيات المرضى',
        'badge' => null
    ],
    'doctors' => [
        'url' => 'doctors.php',
        'icon' => 'fas fa-user-md',
        'label' => 'إدارة الأطباء',
        'badge' => null
    ],
    'settings' => [
        'url' => 'settings.php',
        'icon' => 'fas fa-tags',
        'label' => 'العلاجات والأسعار',
        'badge' => null
    ],
    'clinic' => [
        'url' => 'lab.php',
        'icon' => 'fas fa-flask',
        'label' => 'المخبر والمخزون',
        'badge' => null
    ],
    'system' => [
        'url' => 'users.php',
        'icon' => 'fas fa-shield-alt',
        'label' => 'النظام',
        'badge' => null
    ]
];

// أقسام مجمّعة تحت عنصر واحد في الشريط: [الملف => الاسم]
$adminGroups = [
    'financial' => ['financial.php' => ['المقبوضات', 'coins'], 'expenses.php' => ['المصروفات', 'receipt'], 'dues.php' => ['مستحقات الأطباء', 'hand-holding-usd']],
    'clinic' => ['lab.php' => ['طلبات المخبر', 'flask'], 'inventory.php' => ['المخزون', 'boxes']],
    'system' => ['users.php' => ['المستخدمون', 'users-cog'], 'activity.php' => ['سجل النشاط', 'history'], 'backup.php' => ['النسخ الاحتياطي', 'database']],
];

// Try to get notification counts for badges
try {
    // إحصائيات سريعة للإشعارات
    $pending_appointments = $pdo->query("SELECT COUNT(*) FROM appointments WHERE status = 'scheduled' AND appointment_date = CURDATE()")->fetchColumn();
    $waiting_patients = $pdo->query("SELECT COUNT(*) FROM waiting_list WHERE status = 'waiting'")->fetchColumn();

    // Set badges based on priority
    if ($pending_appointments > 0) {
        $navItems['dashboard']['badge'] = $pending_appointments;
    }

} catch (PDOException $e) {
    // Ignore errors, badges just won't appear
}
try {
    // تنبيه: مواد وصلت حد إعادة الطلب + أعمال مخبر تأخرت
    $lowStock = (int)$pdo->query("SELECT COUNT(*) FROM inventory_items WHERE is_active = 1 AND quantity <= min_quantity")->fetchColumn();
    $lateLab = (int)$pdo->query("SELECT COUNT(*) FROM lab_orders WHERE status = 'sent' AND due_date < CURDATE()")->fetchColumn();
    if ($lowStock + $lateLab > 0) $navItems['clinic']['badge'] = $lowStock + $lateLab;
    if ($lowStock && !$lateLab) $navItems['clinic']['url'] = 'inventory.php?filter=low';
} catch (PDOException $e) {
    // قبل تشغيل database/2026-12-27_admin_sections.sql
}

// Get current page for navigation highlighting
$current_file = basename($_SERVER['PHP_SELF']);
$current_nav = '';
$adminGroup = '';
foreach ($adminGroups as $key => $pages) {
    if (isset($pages[$current_file])) { $adminGroup = $current_nav = $key; }
}
foreach ($navItems as $key => $item) {
    if (!$current_nav && $item['url'] === $current_file) {
        $current_nav = $key;
        break;
    }
}

// الترويسة الموحّدة (includes/app_header.php): الشريط العلوي + التنقل + عنوان الصفحة
$appNav = $navItems;
$appCurrent = $current_nav ?: $currentPage;
$appHomeUrl = 'dashboard.php';
$appUser = ['name' => $admin_name, 'role' => 'مدير النظام', 'icon' => 'fas fa-user-shield'];
$appLogoutUrl = '../auth/logout.php';
$appLogoutConfirm = true;
include __DIR__ . '/../../includes/app_header.php';
// تنسيق صفحات الإدارة الموحّد
echo '<link href="../assets/css/admin.css?v=' . filemtime(__DIR__ . '/../../assets/css/admin.css') . '" rel="stylesheet">';
if ($adminGroup) {
    echo '<link href="../assets/css/admin-kit.css?v=' . filemtime(__DIR__ . '/../../assets/css/admin-kit.css') . '" rel="stylesheet">';
    echo '<nav class="ak-tabs" aria-label="أقسام فرعية">';
    foreach ($adminGroups[$adminGroup] as $file => [$label, $tabIcon]) {
        echo '<a href="' . $file . '"' . ($file === $current_file ? ' class="on" aria-current="page"' : '') . '><i class="fas fa-' . $tabIcon . '" aria-hidden="true"></i>' . $label . '</a>';
    }
    echo '</nav>';
}
