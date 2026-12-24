// صفحات مجلد nurse: الأرقام، المرضى، المواعيد، الانتظار، المتابعات، الدفعات
const { test, before, after } = require('node:test'), assert = require('node:assert/strict');
const { start } = require('./lib/harness');
let env, n, d, p, p2, t, t2;
before(async () => {
  env = await start('nurse');
  n = await env.client('nurse1'); d = await env.client('doctor1');
  p = env.patient({ name: 'سامر الأول', phone: '0999111222' }); p2 = env.patient({ name: 'ليلى الثانية', phone: '0999333444', medical_history: 'ارتفاع ضغط الدم المزمن منذ سنوات' });
  t = env.treatment(p, { cost: 2000000 }); t2 = env.treatment(p2, { cost: 300000 });
});
after(() => env?.stop());

const one = (sql, a) => Object.values(env.q(sql, a)[0])[0];
const count = (table, where = '1', a = []) => Number(one(`SELECT COUNT(*) FROM ${table} WHERE ${where}`, a));
const clean = () => assert.deepEqual(env.phpErrors(), []);
// الرقم المعروض تحت عنوان بطاقة
const card = (html, label) => Number(html.match(new RegExp(label + '</div>\\s*<div[^>]*>\\s*([\\d,.]+)'))[1].replace(/,/g, ''));
const follow = (o = {}) => env.insert('follow_ups', { patient_id: p, follow_up_type: 'manual', follow_up_date: env.day(0), created_by: 2, ...o });

test('لوحة التحكم تطابق قاعدة البيانات مع عدة صفوف للمريض نفسه', async () => {
  env.appointment(p, { appointment_time: '08:00:00' }); env.appointment(p, { appointment_time: '08:30:00' });
  env.insert('waiting_list', { patient_id: p }); env.insert('waiting_list', { patient_id: p2 });
  follow(); follow(); follow({ follow_up_date: env.day(-3) });
  const h = (await n.get('/nurse/dashboard.php')).text;
  assert.equal(card(h, 'مواعيد اليوم'), count('appointments', 'appointment_date = CURDATE()'));
  assert.equal(card(h, 'في الانتظار'), count('waiting_list', "status='waiting'"));
  assert.equal(card(h, 'متابعات اليوم'), 2);
  assert.equal(card(h, 'متابعات متأخرة'), 1);
  clean(); env.q('DELETE FROM follow_ups'); env.q('DELETE FROM waiting_list');
});

const form = { name: 'مريض جديد', phone: '٠٩٩٩ ٥٥٥-٦٦٦', gender: 'male', age: '' };
test('إضافة مريض: هاتف موحّد، وتحديث الصفحة أو الإرسال مرتين لا يكرره', async () => {
  const r = await n.form('/nurse/patients.php?action=add', form);
  assert.equal(r.status, 302);
  assert.match((await n.get('/nurse/' + r.location)).text, /تم إضافة المريض بنجاح/);
  await n.form('/nurse/patients.php?action=add', form);
  assert.equal(count('patients', "phone='0999555666'"), 1);
  await n.form('/nurse/patients.php?action=add', { ...form, name: 'أجنبي', phone: '0049 151 2345-6789' });
  assert.equal(count('patients', "phone='+4915123456789'"), 1);
  clean();
});

test('تعديل مريض والبحث، ولا أرصدة في القوائم', async () => {
  await n.form(`/nurse/patient_details.php?id=${p2}&action=edit`, { action: 'update', name: 'ليلى المعدلة', phone: '0999 333 555', age: '40', gender: 'female', medical_history: 'ارتفاع ضغط الدم المزمن منذ سنوات' });
  assert.equal(one('SELECT phone FROM patients WHERE id=?', [p2]), '0999333555');
  const h = (await n.get('/nurse/patients.php?search=' + encodeURIComponent('ليلي'))).text;
  assert.match(h, /ليلى المعدلة/); assert.doesNotMatch(h, /سامر الأول/);
  for (const u of ['/nurse/patients.php', `/nurse/patient_details.php?id=${p}`]) assert.doesNotMatch((await n.get(u)).text, /2,000,000/);
  clean();
});

const appt = (o = {}) => ({ patient_id: p, appointment_date: env.day(2), appointment_time: '11:00', treatment_type: 'فحص عام', estimated_duration: '30', ...o });
const status = id => one('SELECT status FROM appointments WHERE id=?', [id]);
test('حجز موعد: مرة واحدة، والتحديث لا يعرض تعارضًا، والوقت المشغول مرفوض', async () => {
  const r = await n.form('/nurse/appointments.php?action=add', appt());
  assert.equal(r.status, 302);
  assert.match((await n.get('/nurse/' + r.location)).text, /تم حجز الموعد بنجاح/);
  assert.match((await n.form('/nurse/appointments.php?action=add', appt({ patient_id: p2 }))).text, /يوجد موعد آخر/);
  assert.equal(count('appointments', 'appointment_date=?', [env.day(2)]), 1);
  clean();
});



test('الانتظار: إضافة دون تكرار، استدعاء، حذف', async () => {
  const add = () => n.form('/nurse/waiting_list.php?action=add', { patient_id: p2, priority: 'urgent' });
  await add(); assert.match((await add()).text, /موجود بالفعل/);
  assert.equal(count('waiting_list', 'patient_id=?', [p2]), 1);
  const h = (await n.get('/nurse/waiting_list.php')).text;
  assert.doesNotMatch(h, /\uFFFD/); // التاريخ الطبي لا يُقص في منتصف حرف
  const id = one('SELECT id FROM waiting_list WHERE patient_id=?', [p2]);
  await n.get(`/nurse/waiting_list.php?action=call&id=${id}`);
  assert.equal(one('SELECT status FROM waiting_list WHERE id=?', [id]), 'called');
  await n.get(`/nurse/waiting_list.php?action=remove&id=${id}`);
  assert.equal(count('waiting_list', 'id=?', [id]), 0);
  clean();
});


test('المتابعة المعاد جدولتها تبقى ظاهرة، ثم تُكمل أو تُلغى', async () => {
  env.q('DELETE FROM follow_ups');
  const f = follow({ follow_up_reason: 'خياطة' }), g = follow(), old = follow({ status: 'rescheduled', follow_up_reason: 'قديمة', follow_up_date: env.day(-1) });
  const post = data => n.form('/nurse/follow_ups.php', data);
  const st = id => one('SELECT status FROM follow_ups WHERE id=?', [id]);
  await post({ action: 'reschedule_followup', followup_id: f, new_date: env.day(5) });
  const h = (await n.get('/nurse/follow_ups.php')).text;
  assert.match(h, /خياطة/); assert.match(h, /قديمة/);
  assert.equal(card((await n.get('/nurse/dashboard.php')).text, 'متابعات متأخرة'), 1);
  await post({ action: 'reschedule_followup', followup_id: f, new_date: '' });
  assert.equal(one('SELECT follow_up_date FROM follow_ups WHERE id=?', [f]), env.day(5));
  await post({ action: 'complete_followup', followup_id: f }); assert.equal(st(f), 'completed');
  await post({ action: 'cancel_followup', followup_id: g }); assert.equal(st(g), 'cancelled');
  await post({ action: 'complete_followup', followup_id: old }); assert.equal(st(old), 'completed');
  clean();
});

const pay = (o = {}) => d.form('/nurse/patient_balance.php?action=add_payment', { patient_id: p, treatment_id: t, amount: '1,500,000', payment_method: 'cash', payment_date: env.day(0), ...o });
const paid = () => Number(one('SELECT COALESCE(SUM(amount),0) FROM payments WHERE patient_id=?', [p]));
const pstatus = () => one('SELECT payment_status FROM treatments WHERE id=?', [t]);

test('دفعة جزئية بفواصل الآلاف، والإرسال مرتين لا يكررها', async () => {
  assert.equal((await pay()).status, 302);
  assert.equal((await pay()).status, 302);
  assert.equal(paid(), 1500000); assert.equal(pstatus(), 'partial');
  clean();
});


test('إكمال الدفع ثم تعديل وحذف، ودفعة اليوم ومجموعه وتفاصيل الرصيد', async () => {
  await pay({ amount: '500,000' }); assert.equal(pstatus(), 'paid');
  await pay({ amount: '100,000' }); assert.equal(paid(), 2100000);
  let day = (await d.get('/nurse/patient_balance.php')).text;
  assert.match(day, /المجموع<\/span><strong[^>]*>2,100,000 /);
  const det = (await d.get(`/nurse/patient_balance_details.php?id=${p}`)).text;
  for (const v of ['2,000,000.00', '2,100,000.00', '-100,000.00']) assert.ok(det.includes(v), v);
  const id = one('SELECT id FROM payments WHERE amount=100000 AND patient_id=?', [p]);
  await d.form(`/nurse/patient_balance.php?action=edit_payment&payment_id=${id}`, { treatment_id: t, amount: '50,000', payment_method: 'card', payment_date: env.day(-1) });
  assert.equal(paid(), 2050000);
  day = (await d.get('/nurse/patient_balance.php?day=' + env.day(-1))).text;
  assert.match(day, /المجموع<\/span><strong[^>]*>50,000 /);
  assert.equal((await n.call('DELETE', `/api/payments.php?id=${id}`)).status, 302);
  assert.equal((await d.call('DELETE', '/api/payments.php', new URLSearchParams({ id }))).status, 200);
  assert.equal(paid(), 2000000); assert.equal(pstatus(), 'paid');
  clean();
});
