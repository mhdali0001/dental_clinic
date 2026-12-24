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
  assert.match(await page.textContent('h1'), /إدخال دون اتصال/);
  await ctx.setOffline(false);
  await page.goto(env.base + '/doctor/patients.php');
  assert.doesNotMatch(await page.textContent('body'), /إدخال دون اتصال/);
  assert.deepEqual(s.errors, []);
  await s.close();
});

test('كل الصفحات تعمل بدون إنترنت: لا طلبات خارج خادم العيادة', async () => {
  const fs = require('fs'), path = require('path'), { ROOT } = require('./lib/harness');
  const p = env.patient(), t = env.treatment(p); env.payment(p, t, 40000);
  const external = [], failed = [];
  for (const [dir, user] of [['doctor', 'doctor1'], ['nurse', 'nurse1'], ['admin', 'admin1']]) {
    const s = await env.login(null);
    // قطع الإنترنت: كل طلب لغير الخادم يُسجَّل ويُرفض
    await s.ctx.route(u => /^https?:$/.test(u.protocol) && u.hostname !== '127.0.0.1', r => { external.push(r.request().url()); return r.abort(); });
    s.page.on('response', r => { if (r.url().includes('/assets/') && r.status() >= 400) failed.push(r.url()); });
    await s.page.goto(env.base + '/index.php');
    await s.page.fill('#username', user); await s.page.fill('#password', 'password');
    await Promise.all([s.page.waitForURL(/dashboard/), s.page.press('#password', 'Enter')]);
    for (const f of fs.readdirSync(path.join(ROOT, dir)).filter(f => f.endsWith('.php'))) {
      await s.page.goto(`${env.base}/${dir}/${f}?id=${/treatment_/.test(f) ? t : p}&patient_id=${p}`);
      if (await s.page.locator('.edsm-topbar').count()) {
        const icons = await s.page.evaluate(async () => (await document.fonts.load('900 16px "Font Awesome 6 Free"')).length);
        assert.ok(icons > 0, 'الأيقونات لم تُحمَّل في ' + f);
      }
    }
    assert.deepEqual(s.errors, [], dir);
    await s.close();
  }
  assert.deepEqual([...new Set(external)], []);
  assert.deepEqual([...new Set(failed)], []);
});

test('الإدخال دون اتصال: يُحفظ على الجهاز ثم يُرسل مرة واحدة، والمرفوض يبقى مع سببه', async () => {
  const s = await env.login('nurse1', { width: 390, height: 760 }), { page, ctx } = s;
  const count = sql => Number(env.q(`SELECT COUNT(*) n FROM ${sql}`)[0].n);
  await page.evaluate(() => navigator.serviceWorker.ready);
  await page.reload();
  env.phpErrors();

  await ctx.setOffline(true);
  await page.goto(env.base + '/nurse/patients.php?action=add');
  assert.match(page.url(), /offline\.html$/);
  const save = () => page.click('#form button[type=submit]');
  await page.fill('[name=name]', 'مريض دون نت'); await page.fill('[name=phone]', '0933 111 222');
  await page.selectOption('[name=gender]', 'female'); await page.fill('[name=date_of_birth]', '1990-05-10');
  await save();
  await page.click('[data-tab=appointment]');
  const first = await page.locator('#pick option').nth(1).getAttribute('value');
  await page.selectOption('#pick', first);
  await page.fill('[name=appointment_date]', env.day(1)); await page.fill('[name=appointment_time]', '10:00');
  await page.selectOption('[name=treatment_type]', 'فحص عام');
  await save();
  await page.click('[data-tab=waiting]');
  await page.selectOption('#pick', first);
  await save();
  // موعد ثانٍ في الوقت نفسه: سيرفضه الخادم
  await page.click('[data-tab=appointment]');
  await page.selectOption('#pick', first);
  await page.fill('[name=appointment_date]', env.day(1)); await page.fill('[name=appointment_time]', '10:00');
  await page.selectOption('[name=treatment_type]', 'حشو أسنان');
  await save();
  assert.equal(await page.textContent('#count'), '4');
  await page.reload();
  assert.equal(await page.textContent('#count'), '4', 'يبقى بعد إعادة الفتح');
  const sent = await page.evaluate(() => EdsmQueue.items()[0]);

  await ctx.setOffline(false);
  await page.waitForFunction(() => document.getElementById('count').textContent === '1');
  assert.match(await page.textContent('#list li.error'), /يتعارض/);
  assert.equal(count("patients WHERE name = 'مريض دون نت' AND phone = '0933111222' AND created_by = 2"), 1);
  assert.equal(count('appointments'), 1);
  assert.equal(count("waiting_list WHERE status = 'waiting'"), 1);
  assert.equal(count("follow_ups WHERE follow_up_type = 'birthday'"), 1);

  // إعادة إرسال الإدخال نفسه لا تكرره
  const again = await page.evaluate(async item => (await fetch('api/offline_sync.php', { method: 'POST', headers: { 'X-EDSM-Offline': '1' }, body: JSON.stringify(item) })).json(), sent);
  assert.equal(again.ok, true);
  assert.equal(count("patients WHERE phone = '0933111222'"), 1);

  // صفحات البرنامج تنبّه إلى ما لم يُرسل
  await page.goto(env.base + '/nurse/dashboard.php');
  assert.match(await page.textContent('#edsmPending'), /1/);
  assert.deepEqual(env.phpErrors(), []);
  assert.deepEqual(s.errors, []);
  await s.close();
});

test('استقبال الإدخالات يتطلب الدخول وصلاحية والترويسة الخاصة', async () => {
  const item = { id: 'abcdefgh-12345678', type: 'patient', data: { name: 'x', phone: '0933000000', gender: 'male' } };
  const send = async (user, headers = { 'x-edsm-offline': '1' }) => (await (await env.client(user)).json('/api/offline_sync.php', item, headers)).status;
  assert.equal(await send(null), 401);
  assert.equal(await send('admin1'), 403);
  assert.equal(await send('nurse1', {}), 400);
});
