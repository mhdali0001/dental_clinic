// Service Worker لتطبيق EDSM
// لا تُخزَّن أي صفحة PHP ولا أي رد من الـ API: فيها بيانات المرضى والحسابات ويجب أن تأتي من الخادم دائماً.
// يُخزَّن فقط: ملفات assets الثابتة وصفحة «لا يوجد اتصال».
const CACHE = 'edsm-v1';
const OFFLINE = new URL('offline.html', self.location).href;
const ASSETS = new URL('assets/', self.location).pathname;

self.addEventListener('install', e => {
    e.waitUntil(caches.open(CACHE).then(c => c.add(new Request(OFFLINE, { cache: 'reload' }))).then(() => self.skipWaiting()));
});

self.addEventListener('activate', e => {
    e.waitUntil(caches.keys()
        .then(keys => Promise.all(keys.filter(k => k.startsWith('edsm-') && k !== CACHE).map(k => caches.delete(k))))
        .then(() => self.clients.claim()));
});

self.addEventListener('fetch', e => {
    const req = e.request;
    if (req.method !== 'GET') return; // الحفظ والدفع يذهبان إلى الخادم مباشرة
    if (req.mode === 'navigate') {
        e.respondWith(fetch(req).catch(() => caches.match(OFFLINE)));
        return;
    }
    const url = new URL(req.url);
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
    if (!hit) return fresh;
    e.waitUntil(fresh.catch(() => {}));
    return hit;
}
