// أقسام الإدارة: المستخدمون، المصروفات، المستحقات، المخبر، المخزون، سجل النشاط، النسخ الاحتياطي
const { test, before, after } = require('node:test'), assert = require('node:assert/strict');
const fs = require('node:fs'), zlib = require('node:zlib'), { execFileSync } = require('node:child_process');
const { start } = require('./lib/harness');
let env, a, doctorId, patient;
const PAGES = ['users', 'expenses', 'dues', 'lab', 'inventory', 'activity', 'backup'];
const one = (sql, p) => env.q(sql, p)[0];
const n = (sql, p) => Number(Object.values(one(sql, p))[0]);

before(async () => {
    env = await start('sections'); a = await env.client('admin1');
    doctorId = one("SELECT id FROM users WHERE username='doctor1'").id;
    patient = env.patient({ name: 'مريض المخبر' });
});
after(() => env?.stop());

// يرسل نموذجاً كما تفعل الصفحة (مع رمز الحماية) ويعيد نص رسالة النتيجة
const send = async (page, fields, query = '') => {
    const url = `/admin/${page}.php${query}`;
    const csrf = (await a.get(url)).text.match(/name="csrf" value="([a-f0-9]+)"/)[1];
    const res = await a.form(url, { csrf, ...fields });
    assert.equal(res.status, 302, page + ' ' + res.text.slice(0, 300));
    return (await a.get(url)).text.match(/ak-flash is-(\w+)" role="alert">(?:<i[^>]*><\/i>)?([^<]*)/)?.slice(1).join(':');
};

test('الصفحات للمدير فقط، وتعمل دون أخطاء', async () => {
    const d = await env.client('doctor1'), guest = await env.client();
    for (const p of PAGES) {
        const res = await a.get(`/admin/${p}.php`);
        assert.equal(res.status, 200, p); assert.match(res.text, /ak-tabs/, p);
        for (const other of [d, guest]) assert.equal((await other.get(`/admin/${p}.php`)).status, 302, p);
    }
    assert.deepEqual(env.phpErrors(), []);
});

test('النماذج ترفض طلباً دون رمز الحماية', async () => {
    await a.form('/admin/expenses.php', { action: 'save', category: 'rent', description: 'x', amount: '5', expense_date: env.day(0), payment_method: 'cash' });
    assert.equal(n('SELECT COUNT(*) FROM expenses'), 0);
});

test('المستخدمون: إنشاء ممرضة تدخل، وتعطيلها، وحماية المدير', async () => {
    assert.match(await send('users', { action: 'save', username: 'nurse_new', full_name: 'هبة', role: 'nurse', password: 'secret12' }), /^ok:/);
    await env.client('nurse_new', 'secret12');
    assert.match(await send('users', { action: 'save', username: 'nurse_new', full_name: 'x', role: 'nurse', password: 'secret12' }), /^error:.*مستخدم/);
    assert.match(await send('users', { action: 'save', username: 'u2', full_name: 'x', role: 'nurse', password: '1' }), /^error:/);
    const id = one("SELECT id FROM users WHERE username='nurse_new'").id;
    await send('users', { action: 'toggle', id });
    await assert.rejects(env.client('nurse_new', 'secret12'));
    const me = one("SELECT id FROM users WHERE username='admin1'").id;
    assert.match(await send('users', { action: 'toggle', id: me }), /^error:/);
    assert.match(await send('users', { action: 'save', id: me, username: 'admin1', full_name: 'المدير', role: 'nurse' }), /^error:/);
    assert.deepEqual(env.phpErrors(), []);
});

test('المصروفات: إضافة بالفواصل، صافي الربح، حذف مع بقاء الأثر، وتصدير آمن', async () => {
    const t = env.treatment(patient, { cost: 1000000, status: 'completed' });
    env.payment(patient, t, 800000);
    assert.match(await send('expenses', { action: 'save', category: 'rent', description: '=HYPERLINK(1)', amount: '150,000', expense_date: env.day(0), payment_method: 'cash' }), /^ok:/);
    const page = (await a.get('/admin/expenses.php')).text;
    assert.match(page, /650,000 ل\.س/);
    assert.match((await a.get('/admin/expenses.php?export=csv')).text, /'=HYPERLINK/);
    assert.match(await send('expenses', { action: 'save', category: 'rent', description: 'x', amount: '-5', expense_date: env.day(0), payment_method: 'cash' }), /^error:/);
    assert.match(await send('expenses', { action: 'save', category: 'rent', description: 'x', amount: '5', expense_date: env.day(3), payment_method: 'cash' }), /^error:/);
    await send('expenses', { action: 'delete', id: one('SELECT id FROM expenses').id });
    assert.equal(n('SELECT COUNT(*) FROM expenses WHERE deleted_at IS NOT NULL'), 1);
    assert.doesNotMatch((await a.get('/admin/expenses.php')).text, /HYPERLINK/);
    assert.deepEqual(env.phpErrors(), []);
});

test('المخبر: تسجيل، الانتقالات المسموحة، ولا يقبل مريضاً أو تاريخاً خاطئاً', async () => {
    const order = { action: 'save', patient_id: patient, doctor_id: doctorId, lab_name: 'مخبر الشام', work_type: 'تاج زيركون', sent_date: env.day(0), due_date: env.day(5), cost: '100,000' };
    assert.match(await send('lab', order), /^ok:/);
    assert.match(await send('lab', { ...order, patient_id: '999999' }), /^error:/);
    assert.match(await send('lab', { ...order, due_date: env.day(-2) }), /^error:/);
    const id = one('SELECT id FROM lab_orders').id;
    assert.match(await send('lab', { action: 'status', id, to: 'delivered' }), /^error:/);
    await send('lab', { action: 'status', id, to: 'received' });
    await send('lab', { action: 'status', id, to: 'delivered' });
    const o = one('SELECT status, received_date, delivered_date FROM lab_orders');
    assert.deepEqual([o.status, !!o.received_date, !!o.delivered_date], ['delivered', true, true]);
    assert.deepEqual(env.phpErrors(), []);
});

test('المستحقات: نسبة من المقبوض بعد المخبر، صرف لا يتجاوز المتبقي، ويظهر في المصروفات', async () => {
    assert.match(await send('dues', { action: 'contract', doctor_id: doctorId, type: 'collected', rate: '150' }), /^error:/);
    assert.match(await send('dues', { action: 'contract', doctor_id: doctorId, type: 'collected', rate: '40', deduct_lab: '1' }), /^ok:/);
    // (800,000 مقبوض − 100,000 مخبر) × 40% = 280,000
    assert.match((await a.get('/admin/dues.php')).text, /280,000 ل\.س/);
    assert.match(await send('dues', { action: 'pay', doctor_id: doctorId, amount: '300,000', payment_method: 'cash' }), /^error:/);
    assert.match(await send('dues', { action: 'pay', doctor_id: doctorId, amount: '200,000', payment_method: 'cash' }), /^ok:/);
    assert.match(await send('dues', { action: 'pay', doctor_id: doctorId, amount: '80,001', payment_method: 'cash' }), /^error:/);
    assert.match(await send('dues', { action: 'pay', doctor_id: doctorId, amount: '80,000', payment_method: 'cash' }), /^ok:/);
    assert.equal(n("SELECT SUM(amount) FROM expenses WHERE category='doctor_dues'"), 280000);
    // صافي الربح: 800,000 − (280,000 مستحقات + 100,000 مخبر)
    assert.match((await a.get('/admin/expenses.php')).text, /420,000 ل\.س/);
    assert.deepEqual(env.phpErrors(), []);
});

test('المخزون: إدخال بكلفة يصبح مصروفاً، لا صرف فوق الرصيد، والجرد والتنبيه', async () => {
    await send('inventory', { action: 'save', name: 'قفازات', unit: 'علبة', min_quantity: '5' });
    const id = one('SELECT id FROM inventory_items').id, qty = () => n('SELECT quantity FROM inventory_items');
    assert.match(await send('inventory', { action: 'move', id, kind: 'in', quantity: '10', cost: '50,000' }), /مصروفات/);
    assert.equal(n("SELECT amount FROM expenses WHERE category='materials'"), 50000);
    assert.match(await send('inventory', { action: 'move', id, kind: 'out', quantity: '11' }), /^error:/);
    await send('inventory', { action: 'move', id, kind: 'out', quantity: '7' });
    assert.equal(qty(), 3);
    assert.match((await a.get('/admin/inventory.php?filter=low')).text, /قفازات/);
    await send('inventory', { action: 'move', id, kind: 'count', quantity: '0' });
    assert.equal(qty(), 0);
    assert.equal(n('SELECT COUNT(*) FROM inventory_moves'), 3);
    assert.deepEqual(env.phpErrors(), []);
});

test('سجل النشاط يعرض العمليات ويفلترها', async () => {
    const page = (await a.get('/admin/activity.php?type=delete')).text;
    assert.match(page, /حذف مصروف/); assert.doesNotMatch(page, /طلب مخبر:/);
    assert.match((await a.get('/admin/activity.php?search=' + encodeURIComponent('زيركون'))).text, /طلب مخبر/);
    assert.deepEqual(env.phpErrors(), []);
});

test('النسخة الاحتياطية تُسترجع كاملة إلى قاعدة فارغة', async () => {
    env.q("UPDATE patients SET address = ? WHERE id = ?", ["سطر أول\nسطر 'ثانٍ' \\ \"ثالث\" ; --", patient]);
    const s = await env.login('admin1');
    await s.page.goto(env.base + '/admin/backup.php');
    const [download] = await Promise.all([s.page.waitForEvent('download'), s.page.click('form[data-download] button')]);
    const sql = zlib.gunzipSync(fs.readFileSync(await download.path())).toString();
    await s.close();
    assert.match(sql, /-- نهاية النسخة/);
    const file = env.app + '/../restore.sql';
    fs.writeFileSync(file, sql);
    const php = env.app + '/../restore.php';
    fs.writeFileSync(php, `<?php require '${env.app.replace(/\\/g, '/')}/config/env.php';
        $p = new PDO('mysql:host=' . env('DB_HOST','localhost') . ';charset=utf8mb4', env('DB_USER','root'), env('DB_PASS',''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]);
        $p->exec('DROP DATABASE IF EXISTS edsm_test_restore'); $p->exec('CREATE DATABASE edsm_test_restore CHARACTER SET utf8mb4'); $p->exec('USE edsm_test_restore');
        $s = $p->query(file_get_contents($argv[1])); while ($s->nextRowset());
        $out = [];
        foreach (['users','patients','payments','treatments','expenses','activity_log'] as $t) $out[$t] = (int)$p->query("SELECT COUNT(*) FROM $t")->fetchColumn();
        $out['address'] = $p->query('SELECT address FROM patients WHERE id = ${patient}')->fetchColumn();
        $p->exec('DROP DATABASE edsm_test_restore'); echo json_encode($out);`);
    const { PHP } = require('./lib/harness');
    const got = JSON.parse(execFileSync(PHP, [php, file]).toString());
    for (const t of ['users', 'patients', 'payments', 'treatments', 'expenses']) assert.equal(got[t], n(`SELECT COUNT(*) FROM ${t}`), t);
    assert.equal(got.address, one('SELECT address FROM patients WHERE id = ?', [patient]).address);
    assert.deepEqual(env.phpErrors(), []);
});

test('الأقسام في المتصفح: النوافذ تفتح وتمتلئ وتحفظ، ولا تمرير أفقي على الهاتف', async () => {
    for (const [width, height] of [[1366, 768], [390, 760]]) {
        const s = await env.login('admin1', { width, height }), { page } = s;
        for (const p of PAGES) {
            await page.goto(`${env.base}/admin/${p}.php`);
            const over = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
            assert.ok(over <= 1, `${p} ${width}: تمرير أفقي ${over}px`);
            if (process.env.SHOTS) await page.screenshot({ path: `${process.env.SHOTS}/adm-${p}-${width}.png`, fullPage: true });
        }
        await page.goto(env.base + '/admin/expenses.php');
        await page.click('[data-dialog="expenseDialog"].is-primary');
        const d = page.locator('#expenseDialog[open]');
        await d.locator('[name=description]').fill('كهرباء ' + width);
        await d.locator('[name=amount]').pressSequentially('25000');
        assert.equal(await d.locator('[name=amount]').inputValue(), '25,000');
        if (process.env.SHOTS) await page.screenshot({ path: `${process.env.SHOTS}/adm-dialog-${width}.png` });
        await d.locator('[type=submit]').click();
        await page.locator('.ak-flash.is-ok').waitFor();
        // التعديل: النافذة تمتلئ ببيانات السجل
        await page.locator('tr', { hasText: 'كهرباء ' + width }).locator('[data-dialog="expenseDialog"]').click();
        assert.equal(await d.locator('[name=amount]').inputValue(), '25,000');
        assert.equal(await d.locator('h3').textContent(), 'تعديل المصروف');
        await d.locator('.ak-x').click();
        assert.deepEqual(s.errors, []);
        await s.close();
    }
    assert.deepEqual(env.phpErrors(), []);
});
