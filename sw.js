// Service Worker لتطبيق EDSM
// لا تُخزَّن أي صفحة PHP ولا أي رد من الـ API: فيها بيانات المرضى والحسابات ويجب أن تأتي من الخادم دائماً.
// يُخزَّن فقط: ملفات assets الثابتة وشاشة الإدخال دون اتصال (لا تحتوي بيانات من الخادم).
const CACHE = 'edsm-v3';
const OFFLINE = new URL('offline.html', self.location).href;
const PRECACHE = ['offline.html', 'assets/js/pwa.js', 'assets/js/offline.js'].map(p => new URL(p, self.location).href);
const ASSETS = new URL('assets/', self.location).pathname;

self.addEventListener('install', e => {
    e.waitUntil(caches.open(CACHE).then(c => c.addAll(PRECACHE.map(u => new Request(u, { cache: 'reload' })))).then(() => self.skipWaiting()));
});

self.addEventListener('activate', e => {
    e.waitUntil(caches.keys()
        .then(keys => Promise.all(keys.filter(k => k.startsWith('edsm-') && k !== CACHE).map(k => caches.delete(k))))
        .then(() => self.clients.claim()));
});

self.addEventListener('fetch', e => {
    const req = e.request;
    if (req.method !== 'GET') return; // الحفظ والدفع يذهبان إلى الخادم مباشرة
    const url = new URL(req.url);
    if (req.mode === 'navigate') {
        // التحويل (بدل الرد المباشر) يبقي الروابط النسبية داخل الشاشة صحيحة
        e.respondWith(fetch(req).catch(() => url.href === OFFLINE ? caches.match(OFFLINE) : Response.redirect(OFFLINE)));
        return;
    }
    if (url.origin === self.location.origin && url.pathname.startsWith(ASSETS)) e.respondWith(asset(e, url));
});

// الملف ذو ?v= لا يتغير محتواه: من المخزن مباشرة. غيره: من المخزن مع تحديثه في الخلفية.
async function asset(e, url) {
    const cache = await caches.open(CACHE);
    const hit = await cache.match(e.request);
    if (hit && url.searchParams.has('v')) return hit;
    const fresh = fetch(e.request).then(async res => {
        if (res.status === 200) {
            const copy = res.clone();
            await cache.delete(e.request, { ignoreSearch: true }); // النسخ القديمة من الملف نفسه
            await cache.put(e.request, copy);
        }
        return res;
    });
    // دون اتصال: أي نسخة من الملف أفضل من لا شيء
    if (!hit) return fresh.catch(async err => (await cache.match(e.request, { ignoreSearch: true })) || Promise.reject(err));
    e.waitUntil(fresh.catch(() => {}));
    return hit;
}
