// صفحات المدير: الأرقام مقابل حساب مستقل، الفلاتر والتصدير، الأطباء، وأنواع العلاج وخياراته ومراحله
const { test, before, after, afterEach } = require('node:test'), assert = require('node:assert/strict'), zlib = require('zlib');
const { start } = require('./lib/harness');

let env, a, p1, p2;
before(async () => {
  env = await start('admin');
  p1 = env.patient({ name: 'مريض ألف', age: 20, blood_type: 'A+' });
  p2 = env.patient({ name: 'مريضة باء', age: 40, gender: 'female', blood_type: 'B+' });
  env.patient({ name: 'قديم خارج الفترة', registration_date: '2001-01-01', blood_type: 'A+', age: 70 });
  const t1 = env.treatment(p1, { cost: 100000 });
  env.treatment(p1, { cost: 200000 });
  env.treatment(p1, { cost: 50000 });
  const t4 = env.treatment(p1, { cost: 300000, doctor_id: 3 });
  const t5 = env.treatment(p2, { cost: 80000, doctor_id: 3 });
  env.payment(p1, t1, 40000, { created_by: 2 });                       // سجلتها السكرتيرة
  env.payment(p1, t1, 10000);
  env.payment(p1, t4, 70000, { created_by: 2 });
  env.payment(p2, t5, 80000, { created_by: 3, payment_method: 'card' });
  for (const [status, i] of [['completed', 0], ['completed', 1], ['cancelled', 2]]) env.appointment(p1, { status, appointment_time: `1${i}:00:00` });
  env.appointment(p2, { created_by: 3 });
  a = await env.client('admin1');
});
after(() => env?.stop());
afterEach(() => assert.deepEqual(env.phpErrors(), []));

const D1 = 'د. اختبار الأول', D2 = 'د. اختبار الثاني';
const strip = h => h.replace(/<(script|style)[\s\S]*?<\/\1>/g, ' ').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
const page = async url => { const r = await a.get('/admin/' + url); assert.equal(r.status, 200); assert.doesNotMatch(r.text, /خطأ في جلب/); return r.text; };
// خلايا أول صف يحوي name بعد العنوان
function row(html, heading, name) {
  const part = html.slice(html.indexOf(heading)); assert.ok(html.includes(heading), 'لا يوجد ' + heading);
  const tr = part.slice(0, part.indexOf('</table>')).match(/<tr[\s\S]*?<\/tr>/g).find(r => r.includes(name));
  assert.ok(tr, 'لا يوجد صف ' + name);
  return tr.match(/<td[\s\S]*?<\/td>/g).map(strip);
}
function sheet(buf) {
  for (let i = 0; (i = buf.indexOf('PK\x01\x02', i, 'latin1')) >= 0; i += 46) {
    const n = buf.readUInt16LE(i + 28), name = buf.toString('utf8', i + 46, i + 46 + n);
    if (name !== 'xl/worksheets/sheet1.xml') continue;
    const at = buf.readUInt32LE(i + 42), from = at + 30 + buf.readUInt16LE(at + 26) + buf.readUInt16LE(at + 28), data = buf.subarray(from, from + buf.readUInt32LE(i + 20));
    return (buf.readUInt16LE(i + 10) === 8 ? zlib.inflateRawSync(data) : data).toString('utf8');
  }
  throw new Error('لا توجد ورقة');
}

test('تحليلات المرضى: عدد مرضى الطبيب لا يتكرر بعدد علاجاتهم', async () => {
  const c = row(await page('patients_analytics.php'), 'المرضى حسب الطبيب', D1);
  const n = env.q('SELECT COUNT(*) n, SUM(gender="male") m, SUM(gender="female") f, AVG(age) g FROM patients WHERE created_by=1 AND registration_date=?', [env.day(0)])[0];
  const t = env.q('SELECT COUNT(*) n, SUM(t.cost) s FROM treatments t JOIN patients p ON p.id=t.patient_id WHERE p.created_by=1 AND p.registration_date=?', [env.day(0)])[0];
  assert.deepEqual(c.slice(1), [String(n.n), String(n.m), String(n.f), Number(n.g).toFixed(1) + ' سنة', String(t.n), Number(t.s).toLocaleString('en') + ' ل.س']);
});

test('لوحة المدير: أداء الأطباء اليوم', async () => {
  const h = strip(await page('dashboard.php'));
  assert.match(h, new RegExp(`${D1} مواعيد: 3 \\| علاجات: 3 50,000 ل\\.س`));
  assert.match(h, new RegExp(`${D2} مواعيد: 1 \\| علاجات: 2 150,000 ل\\.س`));
  assert.match(h, /200,000/);
});

test('المالية: الإيراد للطبيب المعالج ولو سجلت الدفعة السكرتيرة', async () => {
  const h = await page('financial.php');
  assert.deepEqual(row(h, 'الإيرادات حسب الطبيب', D1).slice(1, 3), ['2', '50,000 ل.س']);
  assert.deepEqual(row(h, 'الإيرادات حسب الطبيب', D2).slice(1, 3), ['2', '150,000 ل.س']);
  assert.match(strip(h), /200,000/);
  const one = strip(await page('financial.php?doctor_id=1&view_type=detailed'));
  assert.match(one, /40,000/); assert.match(one, /10,000/); assert.doesNotMatch(one, /70,000 ل|80,000 ل\.س (?!.*تكلفة)/);
  assert.match((await page('financial.php?doctor_id=1&view_type=daily')), /50,000 ل\.س/);
});

test('التقارير: الملخص وفلتر الطبيب في التقرير المالي', async () => {
  const h = await page('reports.php');
  assert.deepEqual(row(h, 'تقرير حسب الأطباء', D1).slice(1), ['1', '3', '350,000 ل.س', '50,000 ل.س', '300,000 ل.س']);
  assert.match(strip(h), /730,000/);
  const f = strip(await page('reports.php?report_type=financial&doctor_id=1'));
  assert.match(f, /50,000/); assert.doesNotMatch(f, /70,000|80,000 ل/);
});

test('تصدير Excel من التحليلات: ملف صالح بصفوف الفترة والطبيب', async () => {
  for (const [kind, rows] of [['payment', 3], ['appointment', 3], ['treatment', 3]]) {
    const r = await a.get(`/admin/analytics.php?export=${kind}&date_from=${env.day(0)}&date_to=${env.day(0)}`);
    assert.equal(r.status, 200); assert.match(r.text.slice(0, 2), /PK/);
    // text يفسد البايتات الثنائية: نعيد الطلب بالبايتات
    const res = await fetch(`${env.base}/admin/analytics.php?export=${kind}`, { headers: { cookie: await cookie() } });
    const xml = sheet(Buffer.from(await res.arrayBuffer()));
    assert.equal((xml.match(/<row[ >]/g) || []).length, rows, kind);
  }
});
async function cookie() {
  const r = await fetch(env.base + '/auth/login.php', { method: 'POST', redirect: 'manual', body: new URLSearchParams({ username: 'admin1', password: 'password' }) });
  return r.headers.getSetCookie().map(c => c.split(';')[0]).pop();
}

const doctors = data => a.form('/admin/doctors.php', data);
const user = name => env.q('SELECT * FROM users WHERE username=?', [name])[0];

test('الأطباء: إضافة وتعديل وتغيير كلمة المرور ثم الدخول بها', async () => {
  await doctors({ action: 'add', username: ' newdoc ', password: 'abc12345', full_name: 'طبيب جديد' });
  const d = user('newdoc'); assert.ok(d, 'يحفظ الاسم بلا فراغات');
  await env.client('newdoc', 'abc12345');
  await doctors({ action: 'edit', doctor_id: d.id, username: 'newdoc2', password: 'xyz98765', full_name: 'طبيب معدل' });
  await env.client('newdoc2', 'xyz98765');
  const dup = await doctors({ action: 'add', username: 'doctor1', password: 'abc12345', full_name: 'مكرر' });
  assert.match(dup.text, /اسم المستخدم مستخدم/);
  assert.doesNotMatch((await doctors({ action: 'delete', doctor_id: d.id })).text, /SQLSTATE/);
  assert.equal(user('newdoc2').is_active, 0);
});

const api = async (file, data) => (await a.form(`/admin/treatment_${file}_management.php`, data)).json;
const ok = async (file, data) => { const r = await api(file, data); assert.equal(r.success, true, r.message); return r; };
const doctorForm = async () => (await (await env.client('doctor1')).get(`/doctor/treatment_new.php?patient_id=${p1}`)).text;

test('العلاجات: إضافة نوع وخيار بسعر بفواصل ومرحلة تظهر للطبيب ثم تعديلها وحذفها', async () => {
  await ok('types', { action: 'add', code: 'test_type', name_ar: 'ZZTYPE', is_active: '1' });
  await ok('options', { action: 'add', treatment_type_code: 'test_type', option_code: 'opt1', name_ar: 'ZZOPT', price: '1,500,000', price_unit: 'jaw', is_active: '1' });
  const { id } = env.q('SELECT * FROM treatment_options WHERE treatment_type_code="test_type"')[0];
  await ok('stages', { action: 'add', treatment_option_id: id, title_ar: 'ZZSTAGE1', is_active: '1' });
  await ok('stages', { action: 'add', treatment_option_id: id, title_ar: 'ZZSTAGE2', is_active: '1' });
  let h = await doctorForm();
  assert.match(h, /"price":1500000(\.0)?,"unit":"jaw"/); assert.ok(h.includes('ZZSTAGE2') || h.includes(JSON.stringify('ZZSTAGE2')));
  await ok('options', { action: 'edit', original_treatment_type_code: 'test_type', original_option_code: 'opt1', treatment_type_code: 'test_type', option_code: 'opt1', name_ar: 'ZZOPT', price: '٢,٠٠٠', price_unit: 'tooth', is_active: '1' });
  await ok('stages', { action: 'edit', original_treatment_option_id: id, original_stage_order: 2, treatment_option_id: id, stage_order: 2, title_ar: 'ZZEDITED', is_active: '1' });
  h = await doctorForm();
  assert.match(h, /"price":2000(\.0)?,"unit":"tooth"/); assert.ok(h.includes('ZZEDITED'));
  await ok('stages', { action: 'delete', treatment_option_id: id, stage_order: 1 });
  assert.deepEqual(env.q('SELECT stage_order, title_ar FROM treatment_stages WHERE treatment_option_id=?', [id]), [{ stage_order: 1, title_ar: 'ZZEDITED' }]);
  await ok('types', { action: 'edit', original_code: 'test_type', code: 'test_type2', name_ar: 'ZZTYPE', is_active: '1' });
  env.treatment(p2, { treatment_type: 'test_type2', treatment_date: '1980-01-01', cost: 0 });
  assert.equal((await api('types', { action: 'delete', code: 'test_type2' })).success, false);
  await ok('options', { action: 'delete', treatment_type_code: 'test_type2', option_code: 'opt1' });
  env.q('DELETE FROM treatments WHERE treatment_type="test_type2"');
  await ok('types', { action: 'delete', code: 'test_type2' });
});


test('التحليلات: لا تتكرر العلاجات بعدد المواعيد، والمدير وحده يدخل', async () => {
  const h = strip(await page('analytics.php?doctor_id=1'));
  assert.match(h, /المرضى 1 العلاجات 3 المواعيد 3 قيمة العلاجات 350,000 ل\.س معدل الإنجاز 66\.7%/);
  assert.equal((await (await env.client('doctor1')).get('/admin/dashboard.php')).status, 302);
});
