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

    // ---------- الإدخالات المحفوظة دون اتصال (offline.html) ----------
    var KEY = 'edsm_offline_queue';
    function items() {
        try { return JSON.parse(localStorage.getItem(KEY)) || []; } catch (e) { return []; }
    }
    function store(list) {
        try { localStorage.setItem(KEY, JSON.stringify(list)); } catch (e) { return false; }
        document.dispatchEvent(new Event('edsm:queue'));
        return true;
    }
    function remove(id) {
        store(items().filter(function (i) { return i.id !== id; }));
    }
    function add(type, data, date) {
        var id = Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12) + Math.random().toString(36).slice(2, 8);
        return store(items().concat({ id: id.slice(0, 36), type: type, data: data, date: date }));
    }
    function fail(id, message) {
        store(items().map(function (i) { if (i.id === id) i.error = message; return i; }));
    }

    // يرسل بالترتيب. المرفوض يبقى مع سببه ولا يُعاد إلا بطلب المستخدم (retry)
    var busy = false;
    async function sync(retry) {
        if (busy) return;
        busy = true;
        var list = items();
        for (var n = 0; n < list.length; n++) {
            var item = list[n];
            if (item.error && !retry) continue;
            try {
                var response = await fetch(new URL('api/offline_sync.php', root).href, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'X-EDSM-Offline': '1' },
                    body: JSON.stringify(item)
                });
                var result = await response.json();
                if (response.ok && result.ok) remove(item.id);
                else if (response.status === 401) { document.dispatchEvent(new Event('edsm:login')); break; }
                else if (response.status === 422 || response.status === 403) fail(item.id, result.error);
                else break;
            } catch (e) {
                break; // لا اتصال: تُعاد المحاولة لاحقاً
            }
        }
        busy = false;
    }
    window.EdsmQueue = { items: items, add: add, remove: remove, sync: sync };

    // تنبيه في صفحات البرنامج ما دام هناك إدخال لم يُرسل
    function notice() {
        if (!document.querySelector('.edsm-topbar')) return;
        var link = document.getElementById('edsmPending');
        var count = items().length;
        if (!link) {
            link = document.createElement('a');
            link.id = 'edsmPending';
            link.className = 'edsm-pending';
            link.href = new URL('offline.html', root).href;
            document.body.appendChild(link);
        }
        link.hidden = !count;
        link.textContent = 'إدخالات لم تُرسل: ' + count;
    }
    // شريط أحمر ما دام الجهاز بلا اتصال
    function connection() {
        if (!document.querySelector('.edsm-topbar')) return;
        var bar = document.getElementById('edsmOffline');
        if (!bar) {
            bar = document.createElement('div');
            bar.id = 'edsmOffline';
            bar.className = 'edsm-offline';
            bar.setAttribute('role', 'alert');
            var link = document.createElement('a');
            link.href = new URL('offline.html', root).href;
            link.textContent = 'افتح شاشة الإدخال';
            bar.append('لا يوجد اتصال، لن يُحفظ ما تدخله هنا. ', link);
            document.body.appendChild(bar);
        }
        bar.hidden = navigator.onLine;
    }
    window.addEventListener('offline', connection);
    window.addEventListener('online', connection);
    document.addEventListener('DOMContentLoaded', connection);

    document.addEventListener('edsm:queue', notice);
    window.addEventListener('online', function () { sync(); });
    window.addEventListener('storage', function (e) { if (e.key === KEY) document.dispatchEvent(new Event('edsm:queue')); });
    document.addEventListener('DOMContentLoaded', function () {
        // الإرسال من صفحات البرنامج ومن شاشة الإدخال فقط (صفحة الدخول ليس فيها مستخدم بعد)
        if (!document.querySelector('.edsm-topbar, #list')) return;
        notice();
        sync();
    });

    // حفظ نموذج والاتصال مقطوع يُضيّع ما كُتب: نمنع الإرسال ونبقي النموذج
    window.addEventListener('submit', function (e) {
        if (navigator.onLine || e.defaultPrevented || (e.target.getAttribute('method') || '').toLowerCase() !== 'post') return;
        e.preventDefault();
        alert('لا يوجد اتصال، لم يُحفظ شيء بعد.\nبياناتك باقية في النموذج: احفظ عند رجوع الاتصال.');
    });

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
