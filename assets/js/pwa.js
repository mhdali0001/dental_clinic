// تطبيق الويب (PWA): ربط ملف التعريف، تسجيل الـ Service Worker، وزر «تثبيت التطبيق»
(function () {
    var root = new URL('../../', document.currentScript.src);

    function head(tag, attrs) {
        var el = document.createElement(tag);
        for (var k in attrs) el.setAttribute(k, attrs[k]);
        document.head.appendChild(el);
    }
    if (!document.querySelector('link[rel="manifest"]')) head('link', { rel: 'manifest', href: new URL('manifest.webmanifest', root).href });
    if (!document.querySelector('link[rel="apple-touch-icon"]')) head('link', { rel: 'apple-touch-icon', href: new URL('assets/img/apple-touch-icon.png', root).href });
    head('meta', { name: 'mobile-web-app-capable', content: 'yes' });
    head('meta', { name: 'apple-mobile-web-app-title', content: 'EDSM' });

    // يعمل على https أو localhost فقط
    if ('serviceWorker' in navigator) navigator.serviceWorker.register(new URL('sw.js', root).href).catch(function () {});

    // أزرار [data-pwa-install] مخفية، وتظهر فقط عندما يسمح المتصفح بالتثبيت
    var prompt = null;
    function toggle() {
        document.querySelectorAll('[data-pwa-install]').forEach(function (b) { b.hidden = !prompt; });
    }
    window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); prompt = e; toggle(); });
    window.addEventListener('appinstalled', function () { prompt = null; toggle(); });
    document.addEventListener('DOMContentLoaded', toggle);
    document.addEventListener('click', function (e) {
        if (!prompt || !e.target.closest('[data-pwa-install]')) return;
        prompt.prompt();
        prompt = null;
        toggle();
    });
})();
