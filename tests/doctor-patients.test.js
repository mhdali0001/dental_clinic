// صفحات الطبيب: لوحة التحكم، المرضى، ملف المريض، المواعيد، المتابعات، التقارير
const test = require('node:test'), assert = require('node:assert');
const zlib = require('zlib');
const { start } = require('./lib/harness');

let env, doc, A, B, apt, tA1, tA2, tB;
const page = async u => { const r = await doc.get(u); assert.equal(r.status, 200, u); return r.text; };
const post = (u, d) => doc.form(u, d);
// قيمة بطاقة إحصائية بالترتيب في لوحة التحكم
const stats = html => [...html.matchAll(/edsm-stat-value">\s*([\d,]+)/g)].map(m => +m[1].replace(/,/g, ''));

// قراءة أوراق ملف xlsx (zip)
async function xlsx(url) {
  const c = await env.client(null);
  const login = await c.form('/auth/login.php', { username: 'doctor1', password: 'password' });
  assert.ok(login.location);
  const jar = await fetch(env.base + '/auth/login.php', { method: 'POST', body: new URLSearchParams({ username: 'doctor1', password: 'password' }), redirect: 'manual' });
  const r = await fetch(env.base + url, { headers: { cookie: jar.headers.getSetCookie().map(v => v.split(';')[0]).join('; ') } });
  const b = Buffer.from(await r.arrayBuffer());
  assert.equal(b.subarray(0, 2).toString(), 'PK');
  let text = '';
  for (let i = 0; (i = b.indexOf('PK\x01\x02', i)) >= 0; i += 46) {
    const method = b.readUInt16LE(i + 10), size = b.readUInt32LE(i + 20), local = b.readUInt32LE(i + 42);
    const from = local + 30 + b.readUInt16LE(local + 26) + b.readUInt16LE(local + 28);
    const data = b.subarray(from, from + size);
    text += (method === 8 ? zlib.inflateRawSync(data) : data).toString();
  }
  return text;
}

test.before(async () => {
  env = await start('doctor-patients');
  A = env.patient({ name: 'أحمد التجريبي', phone: '0999111222' });
  B = env.patient({ name: 'سلمى التجريبية', phone: '0999333444', gender: 'female' });
  apt = env.appointment(A);
  env.appointment(A, { appointment_time: '12:00:00' });
  tA1 = env.treatment(A, { appointment_id: apt, cost: 100000 });
  tA2 = env.treatment(A, { appointment_id: apt, cost: 50000 });
  tB = env.treatment(B, { cost: 70000 });
  env.payment(A, tA1, 30000); env.payment(A, tA1, 20000); env.payment(B, tB, 70000);
  doc = await env.client('doctor1');
});
test.after(async () => { await env?.stop(); });

test('لوحة التحكم: الموعد يظهر مرة واحدة ولو له عدة علاجات', async () => {
  const h = await page('/doctor/dashboard.php');
  assert.deepEqual(stats(h).slice(0, 4), [2, 3, 0, 2]);
  const today = h.slice(h.indexOf('مواعيد اليوم</h3>'), h.indexOf('قائمة الانتظار</h3>'));
  assert.equal(today.split('class="edsm-row"').length - 1, 2);

  // لوحة التحكم: المتابعة المعاد
  {
    const id = env.insert('follow_ups', { patient_id: B, follow_up_type: 'manual', follow_up_date: env.day(0), follow_up_reason: 'متابعة حشو', status: 'rescheduled', created_by: 1 });
    const h = await page('/doctor/dashboard.php');
    assert.match(h, /<strong>1<\/strong><small>اليوم/);
    assert.match(h, /<strong>1<\/strong><small>المجموع/);
    env.q('DELETE FROM follow_ups WHERE id=?', [id]);
  }

  // التحليلات
  {
    env.q("UPDATE treatments SET created_at = CONCAT(CURDATE(), ' 14:05:00')");
    const h = await page('/doctor/analytics.php');
    assert.match(h, /<strong>220,000 <small>ل\.س/);
    assert.match(h, /3 علاج · متوسط/);
    assert.ok(h.includes('الساعة 14:00 — '), 'ساعة العلاج');
  }
});

test('المرضى: البحث بالاسم وبجزء من الهاتف والرصيد', async () => {
  const byName = await page('/doctor/patients.php?search=' + encodeURIComponent('احمد'));
  assert.ok(byName.includes('أحمد التجريبي') && byName.includes('عرض <strong class="edsm-num">1<'));
  assert.ok(byName.includes('100,000</span> ل.س'), 'الرصيد 150000-50000');
  const byPhone = await page('/doctor/patients.php?search=33344');
  assert.ok(byPhone.includes('عرض <strong class="edsm-num">1<') && byPhone.includes('سلمى'));

  // تعديل المريض
  {
    const token = (await page(`/doctor/patient_edit.php?id=${B}`)).match(/name="token" value="(\w+)"/)[1];
    const data = { token, name: 'سلمى التجريبية', phone: '٠٩٩٩ ٥٥٥-٦٦٦', gender: 'female', age: '30', status: 'active' };
    const r = await post(`/doctor/patient_edit.php?id=${B}`, data);
    assert.equal(r.status, 302);
    assert.equal(env.q('SELECT phone FROM patients WHERE id=?', [B])[0].phone, '0999555666');
    const bad = await post(`/doctor/patient_edit.php?id=${B}`, { ...data, phone: '09123' });
    assert.equal(bad.status, 200);
    assert.equal(env.q('SELECT phone FROM patients WHERE id=?', [B])[0].phone, '0999555666');
  }
});

test('ملف المريض: التكلفة والمدفوع والمتبقي', async () => {
  const h = await page(`/doctor/patient_profile.php?id=${A}`);
  assert.match(h, /إجمالي التكاليف<\/span><strong class="edsm-num">150,000/);
  assert.match(h, /المدفوع<\/span><strong class="edsm-num">50,000/);
  assert.match(h, /المتبقي<\/span>\s*<strong class="edsm-num">100,000/);

  // ملف المريض: إضافة دفعة
  {
    const url = `/nurse/patient_balance.php?action=add_payment&patient_id=${A}`;
    await page(url);
    const r = await post(url, { action: 'add_payment', patient_id: A, treatment_id: tA2, amount: '10,000', payment_method: 'cash' });
    assert.ok(r.status < 400);
    assert.equal(+env.q('SELECT SUM(amount) s FROM payments WHERE patient_id=?', [A])[0].s, 60000);
    assert.match(await page(`/doctor/patient_profile.php?id=${A}`), /المتبقي<\/span>\s*<strong class="edsm-num">90,000/);
  }
});

test('المواعيد: حجز وتعارض وتأكيد وإلغاء', async () => {
  const day = env.day(3), data = { action: 'add', patient_id: B, appointment_date: day, appointment_time: '09:00', treatment_type: 'فحص عام', estimated_duration: 30 };
  await post(`/nurse/appointments.php?action=add&date=${day}`, data);
  await post(`/nurse/appointments.php?action=add&date=${day}`, data);
  const rows = env.q('SELECT id,status FROM appointments WHERE appointment_date=?', [day]);
  assert.equal(rows.length, 1);
  const url = `/doctor/appointments.php?date=${day}`;
  assert.ok((await page(url)).includes('سلمى'));
  await post(url, { action: 'confirm', appointment_id: rows[0].id });
  assert.equal(env.q('SELECT status FROM appointments WHERE id=?', [rows[0].id])[0].status, 'confirmed');
  await post(url, { action: 'cancel', appointment_id: rows[0].id });
  await post(url, { action: 'confirm', appointment_id: rows[0].id });
  assert.equal(env.q('SELECT status FROM appointments WHERE id=?', [rows[0].id])[0].status, 'cancelled');
});

test('المتابعات: إنشاء وإعادة جدولة وإكمال وإلغاء ورفض التاريخ الماضي', async () => {
  const url = '/doctor/follow_ups.php';
  const data = { action: 'add_manual_followup', patient_id: A, kind: 'checkup', follow_up_date: env.day(2), priority: 'normal', doctor_id: 1, notes: '' };
  await post(url, data);
  await post(url, { ...data, follow_up_date: env.day(-2) });
  let rows = env.q('SELECT * FROM follow_ups WHERE patient_id=?', [A]);
  assert.equal(rows.length, 1);
  const id = rows[0].id, get = () => env.q('SELECT * FROM follow_ups WHERE id=?', [id])[0];
  await post(url, { ...data, action: 'update_followup', followup_id: id, follow_up_date: env.day(5) });
  assert.equal(get().follow_up_date, env.day(5));
  await post(url, { action: 'complete_followup', followup_id: id });
  assert.equal(get().status, 'completed');
  await post(url, { action: 'cancel_followup', followup_id: id });
  assert.equal(get().status, 'completed');
  await post(url, data);
  const id2 = env.q("SELECT id FROM follow_ups WHERE status='pending'")[0].id;
  await post(url, { action: 'cancel_followup', followup_id: id2 });
  assert.equal(env.q('SELECT status FROM follow_ups WHERE id=?', [id2])[0].status, 'cancelled');
});

test('التقارير: مجاميع اليوم والدفعات', async () => {
  const h = await page('/doctor/reports.php?period=today');
  assert.ok(h.includes('220,000'), 'الإيرادات');
  assert.ok(h.includes('130,000'), 'المحصل');

  // التقارير: تاريخ مخصص
  {
    const h = await page('/doctor/reports.php?period=custom&start_date=' + encodeURIComponent('"><script>x1()</script>') + '&end_date=abc');
    assert.ok(!h.includes('<script>x1()'));
  }
});

test('تصدير Excel للمرضى وللتقرير', async () => {
  const p = await xlsx('/doctor/patients.php?export=1');
  assert.ok(p.includes('أحمد التجريبي') && p.includes('0999111222'));
  const r = await xlsx('/doctor/reports.php?period=today&export=excel');
  assert.ok(r.includes('<v>220000</v>') && r.includes('<v>130000</v>') && r.includes('سلمى'));
});

test('لا أخطاء PHP، والسكرتيرة لا تفتح صفحات الطبيب', async () => {
  assert.deepEqual(env.phpErrors(), []);
  const nurse = await env.client('nurse1');
  for (const p of ['dashboard', 'patients', 'patient_profile', 'patient_edit', 'analytics', 'appointments', 'follow_ups', 'reports'])
    assert.equal((await nurse.get(`/doctor/${p}.php?id=${A}&export=1`)).status, 302, p);
});
