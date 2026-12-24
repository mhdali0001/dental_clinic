// علاجات الطبيب: الإضافة والدفعات والتعديل والإكمال والحذف والقائمة والتفاصيل
const { test, before, after } = require('node:test'), assert = require('node:assert/strict');
const { start } = require('./lib/harness');
let env, d1, d2, tooth, jaw;

before(async () => {
  env = await start('doctor-treatments');
  const opts = env.q("SELECT id, treatment_type_code type, price_unit unit FROM treatment_options WHERE is_active = 1 ORDER BY id");
  tooth = opts.find(o => o.unit !== 'jaw'); jaw = opts.find(o => o.unit === 'jaw');
  env.q('UPDATE treatment_options SET price = 100000 WHERE id = ?', [tooth.id]);
  env.q('UPDATE treatment_options SET price = 700000 WHERE id = ?', [jaw.id]);
  d1 = await env.client('doctor1'); d2 = await env.client('doctor2');
});
after(() => env?.stop());

const one = (sql, p) => env.q(sql, p)[0];
const row = id => one('SELECT * FROM treatments WHERE id = ?', [id]);
const last = p => one('SELECT * FROM treatments WHERE patient_id = ? ORDER BY id DESC LIMIT 1', [p]);
const count = (table, p) => Number(one(`SELECT COUNT(*) n FROM ${table} WHERE patient_id = ?`, [p]).n);
const form = (p, o = {}) => ({ action: 'save_treatment', patient_id: p, treatment_type: tooth.type, treatment_date: env.day(0), selected_teeth: '["11","12"]',
  treatment_stages: '[]', cost: '200,000', diagnosis: 'تشخيص', payment_mode: '', payment_method: 'cash', ...o });
const edit = (id, o = {}) => d1.form(`/doctor/treatments.php?action=edit&id=${id}`, { treatment_date: env.day(0), treatment_type: 'fillings', doctor_id: 1, teeth: '11', cost: '100,000', ...o });
const clean = () => assert.deepEqual(env.phpErrors(), []);

test('المتصفح: التكلفة = السعر × الأسنان، وللفك × الفكوك، واليدوية تُحفظ', async () => {
  const s = await env.login('doctor1'), { page } = s;
  for (const [o, teeth, manual, expected] of [[tooth, [11, 12, 13], null, 300000], [jaw, [11, 12, 31], null, 1400000], [tooth, [21], '1,234,567', 1234567]]) {
    const p = env.patient();
    await page.goto(`${env.base}/doctor/treatment_new.php?patient_id=${p}`);
    await page.click(`.type[data-t="${o.type}"]`);
    for (const box of await page.locator('#opts input').all()) await box.setChecked(await box.getAttribute('value') === String(o.id));
    await page.evaluate(t => { for (const n of t) document.querySelector(`.tooth[data-n="${n}"]`).dispatchEvent(new MouseEvent('click', { bubbles: true })); }, teeth);
    if (manual) await page.fill('#costInput', manual);
    assert.equal((await page.inputValue('#costInput')).replace(/,/g, ''), String(expected));
    await Promise.all([page.waitForURL(/treatments\.php\?new_treatment/), page.click('#saveBtn')]);
    const t = last(p);
    assert.equal(Number(t.cost), expected);
    assert.deepEqual(JSON.parse(t.teeth_numbers).map(Number), teeth);
  }
  assert.deepEqual(s.errors, []); clean(); await s.close();
});

test('الدفعة الجزئية والكاملة تحدد حالة الدفع، والمتابعة والملاحظة تُحفظان', async () => {
  for (const [mode, amount, status, paid] of [['partial', '50,000', 'partial', 50000], ['full', '', 'paid', 200000]]) {
    const p = env.patient();
    await d1.form('/doctor/treatment_new.php', form(p, { payment_mode: mode, payment_amount: amount, next_appointment_date: env.day(30), agreed_cost_note: 'اتفاق 100%' }));
    const t = last(p);
    assert.equal(t.payment_status, status);
    assert.equal(Number(one('SELECT SUM(amount) s FROM payments WHERE treatment_id = ?', [t.id]).s), paid);
    assert.equal(t.agreed_cost_note, 'اتفاق 100%');
    assert.equal(one('SELECT follow_up_date d FROM follow_ups WHERE treatment_id = ?', [t.id]).d.slice(0, 10), env.day(30));
  }
  clean();
  {
  const p = env.patient();
  const r = await d1.form('/doctor/treatment_new.php', form(p, { payment_mode: 'partial', payment_amount: '900,000', diagnosis: 'نص-باق', agreed_cost_note: 'ملاحظة-باقية' }));
  assert.equal(r.status, 200);
  assert.match(r.text, /نص-باق/); assert.match(r.text, /ملاحظة-باقية/); assert.match(r.text, /900000|900,000/);
  assert.equal(count('treatments', p) + count('payments', p), 0);
  clean();
  }
});

test('إرسال النموذج نفسه مرتين لا يكرر العلاج ولا الدفعة', async () => {
  const p = env.patient();
  const page = await d1.get(`/doctor/treatment_new.php?patient_id=${p}`);
  const token = page.text.match(/name="form_token" value="(\w+)"/)?.[1] ?? '';
  const data = form(p, { form_token: token, payment_mode: 'partial', payment_amount: '1000' });
  await d1.form('/doctor/treatment_new.php', data);
  const again = await d1.form('/doctor/treatment_new.php', data);
  assert.match(again.location || '', /treatments\.php/);
  assert.equal(count('treatments', p), 1); assert.equal(count('payments', p), 1);
  // الرجوع ثم تغيير البيانات علاج جديد فعلاً
  await d1.form('/doctor/treatment_new.php', { ...data, diagnosis: 'آخر' });
  assert.equal(count('treatments', p), 2);
  clean();
});

test('التعديل من القائمة والتفاصيل يحفظ التكلفة والأسنان والنوع', async () => {
  const p = env.patient(), t = env.treatment(p, { teeth_numbers: '["11"]' });
  env.payment(p, t, 100000);
  for (const back of ['', '&back=details']) {
    const r = await d1.form(`/doctor/treatments.php?action=edit&id=${t}${back}`, { treatment_date: env.day(0), treatment_type: tooth.type, doctor_id: 1, teeth: '٢١، 22', cost: '٣٠٠,٠٠٠' });
    assert.equal(r.status, 302);
  }
  const x = row(t);
  assert.equal(Number(x.cost), 300000); assert.equal(x.treatment_type, tooth.type); assert.equal(x.payment_status, 'partial');
  assert.deepEqual(JSON.parse(x.teeth_numbers), ['21', '22']);
  const bad = await edit(t, { teeth: '99', diagnosis: 'يبقى-النص' });
  assert.match(bad.text, /يبقى-النص/); assert.equal(Number(row(t).cost), 300000);
  clean();
});

test('حفظ المراحل ثم الإكمال مع دفعة وبدونها، والتكرار لا يضاعف', async () => {
  for (const mode of ['', 'full']) {
    const p = env.patient(), t = env.treatment(p, { status: 'in_progress' });
    const stages = JSON.stringify([{ title_ar: 'أولى', completed: true }, { title_ar: 'ثانية', completed: false }]);
    await d2.form('/doctor/treatment_new.php', { action: 'save_progress', treatment_id: t, treatment_stages: stages, ajax: 1 });
    assert.equal(JSON.parse(row(t).treatment_stages).length, 2);
    const data = { action: 'complete_treatment', treatment_id: t, treatment_stages: stages, payment_mode: mode, payment_method: 'cash' };
    await d1.form('/doctor/treatment_new.php', data);
    assert.equal(row(t).status, 'in_progress');
    await d1.form('/doctor/treatment_new.php', { ...data, force_complete: 1 });
    await d1.form('/doctor/treatment_new.php', { ...data, force_complete: 1 });
    assert.equal(row(t).status, 'completed');
    assert.equal(count('payments', p), mode ? 1 : 0);
    assert.equal(row(t).payment_status, mode ? 'paid' : 'unpaid');
  }
  clean();
  {
  const p = env.patient(), t = env.treatment(p), paid = env.treatment(p);
  env.payment(p, paid, 1000);
  const del = (c, id) => c.form(`/doctor/patient_profile.php?id=${p}`, { action: 'delete_treatment', treatment_id: id });
  await del(d2, t); await del(d1, paid);
  assert.ok(row(t)); assert.ok(row(paid));
  await del(d1, t);
  assert.equal(row(t), undefined);
  clean();
  }
});

test('القائمة: البحث والفلاتر وأعداد البطاقات تطابق القاعدة', async () => {
  const p = env.patient({ name: 'فريد القائمة' });
  env.treatment(p, { status: 'completed' });
  env.treatment(p, { status: 'in_progress', completed_at: env.day(0) + ' 10:00:00' });
  env.treatment(p, { status: 'completed', treatment_stages: '[{"title":"أ","completed":false}]' });
  const list = async q => {
    const r = await d1.get('/doctor/treatments.php?' + q);
    return { text: r.text, total: Number(r.text.match(/إجمالي العلاجات: ([\d,]+)/)[1].replace(/,/g, '')) };
  };
  assert.equal((await list('search=' + encodeURIComponent('فريد القائمة'))).total, 3);
  assert.equal((await list('search=%25zzz')).total, 0);
  const card = text => Number(text.split('علاجات مكتملة')[1].match(/>\s*(\d+)\s*</)[1]);
  const done = await list('filter=completed');
  assert.equal(card(done.text), done.total, 'بطاقة المكتملة تخالف قائمتها');
  const n = sql => Number(one('SELECT COUNT(*) n FROM treatments WHERE ' + sql).n);
  assert.equal((await list('filter=unpaid')).total, n("payment_status = 'unpaid' AND cost > 0"));
  assert.equal((await list('filter=today')).total, n('treatment_date = CURDATE()'));
  assert.equal(done.total + (await list('filter=in_progress')).total, n('1'));
  clean();
});

test('قيم JSON الغريبة لا تعطل القائمة ولا التفاصيل ولا التعديل', async () => {
  const p = env.patient();
  for (const v of [null, '[]', '{}', '{"a":"11"}', '11', '"abc"', '[["1"]]']) {
    const t = env.treatment(p, { teeth_numbers: v, treatment_stages: v });
    for (const u of [`treatment_details.php?id=${t}`, `treatments.php?action=edit&id=${t}`, 'treatments.php', `treatment_new.php?complete_id=${t}`]) {
      const r = await d1.get('/doctor/' + u);
      assert.equal(r.status, 200, `${v} ${u}`);
      assert.match(r.text, /<\/html>\s*$/, `${v} ${u}`);
      assert.deepEqual(env.phpErrors(), [], `${v} ${u}`);
    }
  }
  for (const u of ['treatment_details.php?id=999999', 'treatments.php?action=edit&id=999999']) assert.match((await d1.get('/doctor/' + u)).location || '', /treatments\.php/);
});

test('التفاصيل: مخطط الأسنان بترقيم FDI', async () => {
  const t = env.treatment(env.patient(), { teeth_numbers: '["36","55"]' });
  const { text } = await d1.get(`/doctor/treatment_details.php?id=${t}`);
  const on = [...text.matchAll(/tooth-treated">\s*(\d+)/g)].map(m => m[1]);
  assert.deepEqual(on.sort(), ['36', '55']);
  {
  const x = '<script>x()</script>';
  const p = env.patient({ phone: '<b>1</b>', emergency_contact: '<i>2</i>' }), t = env.treatment(p);
  env.payment(p, t, 1000, { receipt_number: x, notes: x });
  const { text } = await d1.get(`/doctor/treatment_details.php?id=${t}`);
  assert.ok(!text.includes(x) && !text.includes('<b>1</b>') && !text.includes('<i>2</i>'));
  }
});
