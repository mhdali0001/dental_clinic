<?php
session_start();
require_once 'config/database.php';
require_once 'includes/functions.php';

// تحويل المستخدمين المسجلين إلى الصفحة المناسبة
if (sessionUserActive()) {
    if ($_SESSION['user_role'] == 'doctor') {
        header('Location: doctor/dashboard.php');
        exit;
    } elseif ($_SESSION['user_role'] == 'nurse') {
        header('Location: nurse/dashboard.php');
        exit;
    } elseif ($_SESSION['user_role'] == 'admin') {
        header('Location: admin/dashboard.php');
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#06326B">
    <title>EDSM - نظام إدارة عيادة الأسنان</title>
    <link rel="icon" type="image/png" href="assets/img/favicon.png">
    <link rel="apple-touch-icon" href="assets/img/apple-touch-icon.png">
    <link rel="manifest" href="manifest.webmanifest">
    <script src="assets/js/pwa.js?v=<?= filemtime(__DIR__ . '/assets/js/pwa.js') ?>"></script>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@500;600;700;800&family=Almarai:wght@400;700;800&display=swap" rel="stylesheet">
    <link href="assets/css/login.css?v=<?= filemtime(__DIR__ . '/assets/css/login.css') ?>" rel="stylesheet">
</head>
<body>
    <div class="login">
        <main class="login-side">
            <div class="login-box">
                <div class="brand" dir="ltr">
                    <img src="assets/img/edsm-icon.png" alt="">
                    <div>
                        <div class="wordmark">EDS<span>M</span></div>
                        <div class="wordmark-sub">Dental Clinic Management System</div>
                    </div>
                </div>

                <h1>تسجيل الدخول</h1>
                <p class="lead">أهلاً بعودتك، أدخل بيانات حسابك للمتابعة.</p>

                <?php if (isset($_SESSION['error'])): ?>
                    <div class="alert is-error" role="alert">
                        <i class="fas fa-exclamation-circle"></i>
                        <span><?php echo $_SESSION['error']; unset($_SESSION['error']); ?></span>
                    </div>
                <?php endif; ?>

                <?php if (isset($_SESSION['success'])): ?>
                    <div class="alert is-success" role="status">
                        <i class="fas fa-check-circle"></i>
                        <span><?php echo $_SESSION['success']; unset($_SESSION['success']); ?></span>
                    </div>
                <?php endif; ?>

                <form id="loginForm" action="auth/login.php" method="POST">
                    <label class="label" for="username">اسم المستخدم</label>
                    <div class="input">
                        <i class="far fa-user" aria-hidden="true"></i>
                        <input type="text" id="username" name="username" required autocomplete="username" autocapitalize="off" spellcheck="false" autofocus placeholder="اكتب اسم المستخدم">
                    </div>

                    <label class="label" for="password">كلمة المرور</label>
                    <div class="input">
                        <i class="fas fa-lock" aria-hidden="true"></i>
                        <input type="password" id="password" name="password" required autocomplete="current-password" placeholder="اكتب كلمة المرور">
                        <button type="button" id="togglePassword" aria-label="إظهار كلمة المرور" aria-pressed="false" title="إظهار كلمة المرور"><i class="far fa-eye"></i></button>
                    </div>
                    <p class="caps" id="capsHint" hidden><i class="fas fa-exclamation-triangle"></i> مفتاح الأحرف الكبيرة (Caps Lock) مفعّل</p>

                    <!-- يحفظ اسم المستخدم في هذا المتصفح فقط -->
                    <label class="remember"><input type="checkbox" id="remember"> تذكّر اسم المستخدم</label>

                    <!-- نوع الحساب يُحدَّد تلقائياً من قاعدة البيانات -->
                    <button type="submit" class="submit" id="submitBtn">
                        <span>دخول</span>
                        <i class="fas fa-arrow-left" aria-hidden="true"></i>
                    </button>
                </form>

                <button type="button" class="install" data-pwa-install hidden><i class="fas fa-download"></i> تثبيت التطبيق على الجهاز</button>

                <details class="forgot">
                    <summary>نسيت كلمة المرور؟</summary>
                    <p>لإعادة تعيين كلمة المرور يرجى التواصل مع مدير النظام.</p>
                </details>
            </div>

            <footer>
                <span dir="ltr">© <?= date('Y') ?> EDSM</span> · جميع الحقوق محفوظة
            </footer>
        </main>

        <aside class="hero" aria-hidden="true">
            <img class="hero-photo" src="assets/img/login-clinic.jpg" alt="">
            <div class="hero-text">
                <h2>إدارة أسهل.. لابتسامات أكثر</h2>
                <p>المرضى والمواعيد والعلاجات والحسابات في مكان واحد.</p>
                <ul>
                    <li><i class="fas fa-tooth"></i>إدارة متكاملة</li>
                    <li><i class="fas fa-mobile-alt"></i>من أي جهاز</li>
                    <li><i class="fas fa-shield-alt"></i>صلاحيات آمنة</li>
                </ul>
            </div>
        </aside>
    </div>

    <script>
        (function () {
            var key = 'edsm_login_username';
            var form = document.getElementById('loginForm');
            var username = document.getElementById('username');
            var password = document.getElementById('password');
            var remember = document.getElementById('remember');
            var button = document.getElementById('submitBtn');

            // تذكّر: اسم المستخدم فقط في هذا المتصفح (كلمة المرور لا تُحفظ)
            try {
                var saved = localStorage.getItem(key);
                if (saved) {
                    username.value = saved;
                    remember.checked = true;
                    password.focus();
                }
            } catch (e) {}

            var toggle = document.getElementById('togglePassword');
            toggle.addEventListener('click', function () {
                var show = password.type === 'password';
                password.type = show ? 'text' : 'password';
                toggle.setAttribute('aria-pressed', show);
                toggle.title = show ? 'إخفاء كلمة المرور' : 'إظهار كلمة المرور';
                toggle.setAttribute('aria-label', toggle.title);
                toggle.firstElementChild.className = show ? 'far fa-eye-slash' : 'far fa-eye';
                password.focus();
            });

            var caps = document.getElementById('capsHint');
            ['keydown', 'keyup'].forEach(function (type) {
                password.addEventListener(type, function (e) {
                    if (e.getModifierState) caps.hidden = !e.getModifierState('CapsLock');
                });
            });
            password.addEventListener('blur', function () { caps.hidden = true; });

            form.addEventListener('submit', function () {
                try {
                    if (remember.checked) localStorage.setItem(key, username.value.trim());
                    else localStorage.removeItem(key);
                } catch (e) {}
                // منع الإرسال المكرر
                button.disabled = true;
                button.innerHTML = '<i class="fas fa-circle-notch fa-spin"></i><span>جارٍ الدخول...</span>';
            });
            // الرجوع بزر المتصفح يعيد الزر إلى حاله
            window.addEventListener('pageshow', function (e) { if (e.persisted) location.reload(); });
        })();
    </script>
</body>
</html>
