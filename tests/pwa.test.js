// تطبيق الويب: ملف التعريف والأيقونات، ولا تُخزَّن صفحات المرضى، وصفحة «لا يوجد اتصال»
const { test, before, after } = require('node:test'), assert = require('node:assert/strict');
const { start } = require('./lib/harness');
let env;
before(async () => { env = await start('pwa'); env.patient(); });
after(() => env?.stop());

test('ملف التعريف وأيقوناته متاحة', async () => {
  const c = await env.client(null);
  const m = (await c.get('/manifest.webmanifest')).json;
  assert.equal(m.display, 'standalone');
  assert.ok(m.icons.some(i => i.purpose === 'maskable'));
  for (const i of m.icons) assert.equal((await c.get('/' + i.src)).type, 'image/png', i.src);
});

test('يعمل الـ Service Worker ولا يخزّن صفحات PHP ويعرض صفحة عدم الاتصال', async () => {
  const s = await env.login('doctor1'), { page, ctx } = s;
  await page.evaluate(() => navigator.serviceWorker.ready);
  await page.goto(env.base + '/doctor/patients.php');
  await page.waitForFunction(() => !!navigator.serviceWorker.controller);
  await page.reload({ waitUntil: 'load' });
  assert.equal(await page.locator('link[rel="manifest"]').count(), 1);
  const cached = await page.evaluate(async () => {
    const all = [];
    for (const k of await caches.keys()) all.push(...(await (await caches.open(k)).keys()).map(r => new URL(r.url).pathname));
    return all;
  });
  assert.ok(cached.includes('/offline.html'));
  assert.ok(cached.some(p => p.startsWith('/assets/')), 'الملفات الثابتة تُخزَّن');
  assert.deepEqual(cached.filter(p => p !== '/offline.html' && !p.startsWith('/assets/')), []);

  await ctx.setOffline(true);
  await page.goto(env.base + '/doctor/patients.php');
  assert.match(await page.textContent('h1'), /لا يوجد اتصال/);
  await ctx.setOffline(false);
  await page.goto(env.base + '/doctor/patients.php');
  assert.doesNotMatch(await page.textContent('body'), /لا يوجد اتصال بالخادم/);
  assert.deepEqual(s.errors, []);
  await s.close();
});
