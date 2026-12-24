// الصلاحيات، وتعارض المواعيد بحسب المدة، وتعديل الموعد، وحذف الكود القديم
const { test, before, after } = require('node:test'), assert = require('node:assert/strict');
const { start } = require('./lib/harness');
let env, nurse, p, a;
before(async () => {
  env = await start('fixes'); p = env.patient();
  a = env.appointment(p, { appointment_date: env.day(2), appointment_time: '10:00:00', estimated_duration: 60 });
  nurse = await env.client('nurse1');
});
after(() => env?.stop());

const book = (time, extra = {}, url = '/nurse/appointments.php?action=add') =>
  nurse.form(url, { patient_id: p, appointment_date: env.day(2), appointment_time: time, treatment_type: 'فحص', estimated_duration: 30, ...extra });
const count = () => env.q('SELECT COUNT(*) c FROM appointments')[0].c;

test('موعد داخل مدة موعد آخر يُرفض، وبعد انتهائه يُقبل', async () => {
  assert.match((await book('10:30')).text, /يتعارض/); assert.equal(count(), 1);
  assert.equal((await book('11:00')).status, 302); assert.equal(count(), 2);
});

test('السكرتيرة تعدّل الموعد دون إنشاء موعد جديد', async () => {
  const url = `/nurse/appointments.php?action=edit&id=${a}`;
  assert.match((await nurse.get(url)).text, /حفظ التعديل/);
  assert.match((await book('10:45', {}, url)).text, /يتعارض/); // مع موعد 11:00
  assert.equal((await book('09:30', { estimated_duration: 45, notes: 'معدَّل' }, url)).status, 302);
  assert.deepEqual(env.q('SELECT appointment_time t, estimated_duration d, notes n FROM appointments WHERE id = ?', [a])[0], { t: '09:30:00', d: 45, n: 'معدَّل' });
  assert.equal(count(), 2); assert.deepEqual(env.phpErrors(), []);
});

test('شبكة الأوقات في المتصفح تحسب المدة وتستثني الموعد المعدَّل', async () => {
  const s = await env.login('nurse1');
  await s.page.goto(`${env.base}/nurse/appointments.php?action=edit&id=${a}`);
  await s.page.waitForSelector('.edsm-slot[data-time="11:00"].is-booked');
  assert.equal(await s.page.inputValue('#bkTime'), '09:30');
  assert.equal(await s.page.locator('.edsm-slot.is-selected').getAttribute('data-time'), '09:30');
  await s.page.selectOption('#bkDuration', '120'); // 09:30 + ساعتان تتعارض مع 11:00
  assert.match(await s.page.locator('.edsm-slot[data-time="10:00"]').getAttribute('class'), /is-booked/);
  assert.deepEqual(s.errors, []); await s.close();
});

test('السكرتيرة لا تحذف مريضًا عبر الـ API', async () => {
  const r = await nurse.call('DELETE', '/api/patients.php', `id=${p}`);
  assert.equal(r.json?.success, false);
  assert.notEqual(env.q('SELECT status FROM patients WHERE id = ?', [p])[0].status, 'deleted');
});

test('روابط الإضافة والإكمال القديمة تُحوَّل ولا تحفظ شيئًا', async () => {
  const d = await env.client('doctor1');
  assert.match((await d.form('/doctor/treatments.php?action=add', { patient_id: p })).location, /treatment_new\.php/);
  assert.match((await d.get('/doctor/treatments.php?action=complete&id=5')).location, /complete_id=5/);
  assert.equal(env.q('SELECT COUNT(*) c FROM treatments')[0].c, 0);
});

test('المستخدم المعطَّل يُطرد من جلسته المفتوحة', async () => {
  env.q("UPDATE users SET is_active = 0 WHERE username = 'nurse1'");
  assert.match((await nurse.get('/nurse/dashboard.php')).location, /index\.php/);
  assert.equal((await nurse.get('/index.php')).status, 200); // لا حلقة تحويل
});
