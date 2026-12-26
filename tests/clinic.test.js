// الدفعة بدون ملف، إيقاف العلاج واستئنافه، السعر للفم كاملاً، ألوان المخطط، الملفات غير النشطة، فترة المالية
const { test, before, after } = require('node:test'), assert = require('node:assert/strict');
const { start } = require('./lib/harness');
let env, d;
const one = (sql, a) => env.q(sql, a)[0];
before(async () => { env = await start('clinic'); d = await env.client('doctor1'); });
after(() => env?.stop());

test('دفعة بدون ملف مريض: علاج مكتمل ومسدد، مرة واحدة، ولا يظهر الملف في المرضى', async () => {
  const form = { service: 'recement', details: 'جسر ذهبي', amount: '75,000', payment_method: 'cash', doctor_id: 1, name: 'أبو أحمد', form_token: 't1' };
  await d.form('/doctor/walkin.php', form); await d.form('/doctor/walkin.php', form);
  assert.equal(Number(one('SELECT COUNT(*) n FROM payments').n), 1);
  const t = one('SELECT * FROM treatments');
  assert.deepEqual([t.status, t.payment_status, Number(t.cost), t.treatment_type], ['completed', 'paid', 75000, 'crown']);
  assert.match((await d.get('/doctor/walkin.php')).text, /أبو أحمد/);
  for (const u of ['/doctor/patients.php', '/doctor/patients.php?filter=inactive']) assert.doesNotMatch((await d.get(u)).text, /زيارة عابرة \(بدون ملف\)/, u);
  assert.deepEqual(env.phpErrors(), []);
});

test('إيقاف علاج: يخرج من الجارية، وإسقاط المتبقي، ثم استئنافه', async () => {
  const p = env.patient({ name: 'مريض اختفى' }), t = env.treatment(p, { cost: 100000, status: 'in_progress' });
  env.payment(p, t, 30000);
  const row = () => one('SELECT status, cost, payment_status FROM treatments WHERE id=?', [t]);
  const names = async f => (await d.get('/doctor/treatments.php?filter=' + f)).text.includes('مريض اختفى');
  assert.equal(await names('in_progress'), true);
  await d.form('/doctor/treatments.php', { action: 'stop_treatment', treatment_id: t, write_off: 1 });
  assert.deepEqual([row().status, Number(row().cost), row().payment_status], ['cancelled', 30000, 'paid']);
  assert.equal(await names('in_progress'), false); assert.equal(await names('cancelled'), true);
  await d.form('/doctor/treatments.php', { action: 'resume_treatment', treatment_id: t });
  assert.equal(row().status, 'in_progress');
  assert.equal((await (await env.client('nurse1')).form('/doctor/treatments.php', { action: 'stop_treatment', treatment_id: t })).status, 302);
  assert.equal(row().status, 'in_progress');
  assert.deepEqual(env.phpErrors(), []);
});

test('الملف غير النشط يظهر في «غير النشطة» ويعاد تنشيطه', async () => {
  const p = env.patient({ name: 'ملف معطل', status: 'inactive' });
  assert.doesNotMatch((await d.get('/doctor/patients.php')).text, /ملف معطل/);
  assert.match((await d.get('/doctor/patients.php?filter=inactive')).text, /ملف معطل/);
  await d.form('/doctor/patients.php', { action: 'reactivate', patient_id: p });
  assert.equal(one('SELECT status FROM patients WHERE id=?', [p]).status, 'active');
});

test('السعر للفم كاملاً: يحدد كل الأسنان بسعر ثابت، ويلوّن المخطط حسب النوع', async () => {
  const opt = one("SELECT id, treatment_type_code code FROM treatment_options WHERE price_unit = 'mouth' AND is_active = 1 LIMIT 1");
  assert.ok(opt, 'نفّذ database/2026-12-26_mouth_price_and_dentures.sql');
  env.q('UPDATE treatment_options SET price = 250000 WHERE id = ?', [opt.id]);
  const p = env.patient();
  const s = await env.login('doctor1'), { page } = s;
  await page.goto(`${env.base}/doctor/treatment_new.php?patient_id=${p}`);
  await page.click(`.type[data-t="${opt.code}"]`);
  const box = page.locator(`#opts input[value="${opt.id}"]`);
  if (!(await box.isChecked())) await box.check({ force: true });
  assert.equal(await page.evaluate(() => DentalChart.get().length), 32);
  assert.equal(await page.inputValue('#costInput'), '250,000');
  assert.notEqual(await page.evaluate(() => document.querySelector('.tooth.on').style.getPropertyValue('--c')), '');
  await box.uncheck({ force: true });
  assert.equal(await page.evaluate(() => DentalChart.get().length), 0, 'يعود التحديد السابق');

  env.treatment(p, { treatment_type: 'filling', teeth_numbers: '["11"]' });
  env.treatment(p, { treatment_type: 'root_canal', teeth_numbers: '["36"]' });
  await page.goto(`${env.base}/doctor/patient_profile.php?id=${p}`);
  const colors = await page.evaluate(() => [11, 36].map(n => document.querySelector(`.tooth[data-n="${n}"]`).style.getPropertyValue('--c')));
  assert.ok(colors[0] && colors[1] && colors[0] !== colors[1], String(colors));
  assert.deepEqual(s.errors, []);
  await s.close();
});

test('المالية: المجموع يتبع الفترة المختارة', async () => {
  env.q('DELETE FROM payments');
  const p = env.patient(), t = env.treatment(p, { cost: 900000 });
  env.payment(p, t, 111000, { payment_date: '2020-03-05 10:00:00' });
  env.payment(p, t, 222000, { payment_date: '2020-03-20 23:30:00' });
  env.payment(p, t, 444000, { payment_date: '2020-04-01 09:00:00' });
  const a = await env.client('admin1');
  for (const view of ['overview', 'daily', 'detailed']) {
    const h = (await a.get(`/admin/financial.php?date_from=2020-03-01&date_to=2020-03-20&view_type=${view}`)).text;
    assert.match(h, /333,000 ل\.س/, view); assert.doesNotMatch(h, /777,000/, view);
  }
  assert.match((await a.get('/admin/financial.php?date_from=2020-04-01&date_to=2020-04-01')).text, /444,000 ل\.س/);
  assert.equal((await a.get('/admin/financial.php?date_from=xx&date_to[]=1')).status, 200);
  assert.deepEqual(env.phpErrors(), []);
});
