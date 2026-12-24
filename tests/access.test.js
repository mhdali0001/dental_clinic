// الدخول والصلاحيات وملفات api والمنطقة الزمنية
const { test, before, after } = require('node:test'), assert = require('node:assert/strict'), fs = require('fs'), path = require('path');
const { start, ROOT } = require('./lib/harness');
let env, p, t, guest, doctor, nurse, admin;

before(async () => {
  env = await start('access'); p = env.patient(); t = env.treatment(p);
  [guest, doctor, nurse, admin] = await Promise.all([null, 'doctor1', 'nurse1', 'admin1'].map(u => env.client(u)));
});
after(() => env?.stop());

const one = (sql, a) => env.q(sql, a)[0];
// لا يصل نص خطأ SQL أو PHP إلى المستخدم
const clean = r => { assert.doesNotMatch(r.text, /SQLSTATE|Fatal error|Warning<|Warning:|Stack trace/); return r.json; };
const ok = r => { assert.equal(clean(r)?.success, true, r.text); return r.json; };
const no = r => assert.equal(clean(r)?.success, false, r.text);
const send = (c, method, url, data) => c.call(method, url, new URLSearchParams(data).toString(), { 'content-type': 'application/x-www-form-urlencoded' });

test('الدخول: الصحيح يوجّه حسب الدور، والخاطئ والفارغ والموقوف والحقول الناقصة تُرفض', async () => {
  env.q("INSERT INTO users (username,password,full_name,role,is_active) SELECT 'off1',password,'موقوف','doctor',0 FROM users WHERE id=1");
  for (const d of [{ username: 'doctor1', password: 'x' }, { username: '', password: '' }, { username: 'off1', password: 'password' }, {}, { username: 'doctor1' }]) {
    const r = await guest.form('/auth/login.php', d);
    assert.equal(r.location, '../index.php'); assert.equal(r.text, '');
  }
  assert.equal((await guest.get('/doctor/dashboard.php')).location, '../index.php');
  assert.equal(one("SELECT COUNT(*) n FROM activity_log WHERE action='failed_login' AND user_id=1").n, 1);
  assert.deepEqual(env.phpErrors().filter(l => /Warning|Deprecated|Fatal/.test(l)), []);
  const old = 'PHPSESSID=aaaaaaaaaaaaaaaaaaaaaaaaaa';
  const r = await fetch(env.base + '/auth/login.php', { method: 'POST', redirect: 'manual', headers: { cookie: old }, body: new URLSearchParams({ username: 'doctor1', password: 'password' }) });
  const sid = r.headers.getSetCookie().map(c => c.split(';')[0]).filter(c => c.startsWith('PHPSESSID=')).pop();
  assert.ok(sid && sid !== old, 'لم يتغيّر رقم الجلسة');
  const c = await env.client('doctor1');
  await c.get('/auth/logout.php');
  assert.equal((await c.get('/doctor/dashboard.php')).location, '../index.php');
});

test('كل صفحة تفتح لأصحاب دورها فقط', async () => {
  const roles = f => f.startsWith('admin/') ? ['admin'] : f.startsWith('doctor/') ? ['doctor']
    : /nurse\/(dashboard|follow_ups)/.test(f) ? ['nurse'] : /patient_balance/.test(f) ? ['doctor'] : ['nurse', 'doctor'];
  const bad = [];
  for (const d of ['admin', 'doctor', 'nurse']) for (const name of fs.readdirSync(path.join(ROOT, d)).filter(n => n.endsWith('.php'))) {
    const f = `${d}/${name}`;
    for (const [role, c] of Object.entries({ guest, doctor, nurse, admin })) {
      const r = await c.get(`/${f}?id=${/treatment_/.test(name) ? t : p}&patient_id=${p}`);
      const denied = r.status === 302 && r.location === '../index.php';
      if (denied === roles(f).includes(role)) bad.push(`${f} ${role} ${r.status} ${r.location}`);
    }
  }
  assert.deepEqual(bad, []);
  const urls = [...fs.readdirSync(path.join(ROOT, 'api')).map(f => 'api/' + f), 'doctor/includes/get_notification_counts.php', 'doctor/includes/remove_from_waiting_list.php'];
  for (const u of urls) {
    const r = await guest.get('/' + u);
    assert.ok(r.status === 302 || r.status === 401 || r.json?.success === false, `${u} ${r.status} ${r.text.slice(0, 80)}`);
  }
  assert.equal((await nurse.get('/api/payments.php')).status, 302);
  env.payment(p, t, 1000);
  for (const u of [`api/patients.php?id=${p}&details=1`, `api/treatments.php?patient_id=${p}`, `api/treatments.php?id=${t}`, 'api/treatments.php', `api/patient_info.php?action=get_dental_history&id=${p}`]) {
    const r = await nurse.get('/' + u); ok(r);
    assert.doesNotMatch(r.text, /"(cost|total_paid|payment_status|agreed_cost_note)"/, u);
    assert.match((await doctor.get('/' + u)).text, /"cost"/, u);
  }
});

test('api المرضى: إضافة وتعديل وحذف مع توحيد الهاتف وحفظ النص كما هو', async () => {
  const d = { name: 'سامر "أبو علي"', phone: '٠٩٩٩ ١٢٣-٤٥٦', age: 20, gender: 'male' };
  const id = ok(await nurse.form('/api/patients.php', d)).patient_id;
  assert.deepEqual(one('SELECT name,phone FROM patients WHERE id=?', [id]), { name: d.name, phone: '0999123456' });
  no(await nurse.form('/api/patients.php', { ...d, phone: '0999123456' }));
  no(await nurse.form('/api/patients.php', { ...d, phone: '12' }));
  no(await nurse.form('/api/patients.php', {}));
  ok(await send(nurse, 'PUT', '/api/patients.php', { id, ...d, phone: '0049 151 2345678' }));
  assert.equal(one('SELECT phone FROM patients WHERE id=?', [id]).phone, '+491512345678');
  no(await send(nurse, 'PUT', '/api/patients.php', { id, ...d, phone: 'abc' }));
  no(await send(nurse, 'DELETE', '/api/patients.php', { id })); // الحذف ليس من صلاحية السكرتيرة
  ok(await send(doctor, 'DELETE', '/api/patients.php', { id }));
  assert.equal(one('SELECT status FROM patients WHERE id=?', [id]).status, 'inactive');
  no(await send(doctor, 'DELETE', '/api/patients.php', { id: 999999 }));
});

test('api المواعيد: حجز وتعديل، والإلغاء يزيل من الانتظار', async () => {
  const d = { patient_id: p, appointment_date: env.day(1), appointment_time: '09:00', treatment_type: 'فحص' };
  const id = ok(await nurse.form('/api/appointments.php', d)).appointment_id;
  no(await nurse.form('/api/appointments.php', d));
  no(await nurse.form('/api/appointments.php', {}));
  ok(await send(nurse, 'PUT', '/api/appointments.php', { id, status: 'confirmed' }));
  no(await send(nurse, 'PUT', '/api/appointments.php', { id, status: 'x' }));
  env.insert('waiting_list', { patient_id: p, appointment_id: id });
  ok(await send(nurse, 'DELETE', '/api/appointments.php', { id }));
  assert.equal(one('SELECT status FROM appointments WHERE id=?', [id]).status, 'cancelled');
  assert.equal(one("SELECT COUNT(*) n FROM waiting_list WHERE appointment_id=? AND status='waiting'", [id]).n, 0);
});

test('api العلاجات: الطبيب فقط، والمبالغ بفواصل الآلاف تُحفظ كاملة', async () => {
  let d = { patient_id: p, treatment_date: env.day(0), treatment_type: 'fillings', diagnosis: 'د', treatment_details: 'ت', cost: '1,500,000' };
  no(await nurse.form('/api/treatments.php', d));
  no(await doctor.form('/api/treatments.php', {}));
  let id = ok(await doctor.form('/api/treatments.php', d)).treatment_id;
  assert.equal(Number(one('SELECT cost FROM treatments WHERE id=?', [id]).cost), 1500000);
  ok(await send(doctor, 'PUT', '/api/treatments.php', { ...d, id, cost: '٢٬٠٠٠' }));
  assert.equal(Number(one('SELECT cost FROM treatments WHERE id=?', [id]).cost), 2000);
  ok(await send(doctor, 'DELETE', '/api/treatments.php', { id }));
  no(await send(doctor, 'DELETE', '/api/treatments.php', { id }));
  const tid = env.treatment(p, { cost: 2000000 });
  d = { patient_id: p, treatment_id: tid, amount: '1,500,000', payment_method: 'cash' };
  id = ok(await doctor.form('/api/payments.php', d)).payment_id;
  assert.equal(Number(one('SELECT amount FROM payments WHERE id=?', [id]).amount), 1500000);
  no(await doctor.form('/api/payments.php', { ...d, amount: '-5' }));
  no(await doctor.form('/api/payments.php', {}));
  ok(await send(doctor, 'PUT', '/api/payments.php', { id, amount: '2,000,000', payment_method: 'cash' }));
  assert.equal(one('SELECT payment_status s FROM treatments WHERE id=?', [tid]).s, 'paid');
  ok(await doctor.get('/api/payments.php?summary=1'));
  ok(await send(doctor, 'DELETE', '/api/payments.php', { id }));
  no(await send(doctor, 'DELETE', '/api/payments.php', { id }));
});

test('api الانتظار وأزرار الطبيب: إضافة واستدعاء وإزالة وعدّادات', async () => {
  env.q('DELETE FROM waiting_list');
  ok(await nurse.json('/api/waiting_list.php', { action: 'add', patient_id: p }));
  no(await nurse.json('/api/waiting_list.php', { action: 'add', patient_id: p }));
  const { id } = one('SELECT id FROM waiting_list');
  ok(await nurse.json('/api/waiting_list.php', { action: 'call', waiting_id: id, patient_id: p }));
  ok(await nurse.call('PUT', '/api/waiting_list.php', { id, priority: 'urgent' }));
  no(await nurse.call('PUT', '/api/waiting_list.php', { id, status: 'x' }));
  const counts = await doctor.get('/doctor/includes/get_notification_counts.php');
  assert.equal(counts.status, 200); assert.ok('total' in counts.json);
  no(await nurse.json('/doctor/includes/remove_from_waiting_list.php', { waiting_list_id: id }));
  ok(await doctor.json('/doctor/includes/remove_from_waiting_list.php', { waiting_list_id: id }));
  assert.equal(one('SELECT COUNT(*) n FROM waiting_list').n, 0);
  no(await doctor.json('/doctor/includes/remove_from_waiting_list.php', { waiting_list_id: id }));
  ok(await doctor.get(`/api/patient_info.php?id=${p}`));
  ok(await doctor.form('/api/patient_info.php', { action: 'add_note', patient_id: p, note_text: 'ملاحظة' }));
  assert.equal(one('SELECT note_content c FROM patient_notes WHERE patient_id=?', [p]).c, 'ملاحظة');
  no(await doctor.form('/api/patient_info.php', { action: 'add_note', patient_id: 999999, note_text: 'x' }));
  ok(await doctor.get(`/api/patient_info.php?action=get_patient_statistics&id=${p}`));
  clean(await doctor.get(`/api/patient_info.php?action=get_tooth_status&id=${p}`));
  no(await doctor.get('/api/patient_info.php?action=nope'));
});

test('توقيت PHP وMySQL واحد من APP_TIMEZONE ومن دونه', async () => {
  fs.writeFileSync(path.join(env.app, 'auth', '_tz.php'), "<?php require '../config/database.php'; echo json_encode([date_default_timezone_get(), date('Y-m-d H:i'), getDB()->selectOne(\"SELECT DATE_FORMAT(NOW(),'%Y-%m-%d %H:%i') n\")['n']]);");
  const file = path.join(env.app, '.env'), base = fs.readFileSync(file, 'utf8').replace(/^APP_TIMEZONE=.*$/m, '');
  for (const [value, zone] of [['', 'Asia/Damascus'], ['Pacific/Auckland', 'Pacific/Auckland'], ['bad/zone', 'Asia/Damascus']]) {
    fs.writeFileSync(file, base + (value ? `\nAPP_TIMEZONE=${value}\n` : ''));
    const [z, php, sql] = (await guest.get('/auth/_tz.php')).json;
    assert.equal(z, zone); assert.equal(php, sql);
  }
  fs.writeFileSync(file, base);
});
