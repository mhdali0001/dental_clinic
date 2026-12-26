// الإشعارات: من ماذا يرى، القراءة، استدعاء المريض التالي، تذكير واتساب، والجرس في المتصفح
const { test, before, after } = require('node:test'), assert = require('node:assert/strict');
const { start } = require('./lib/harness');
let env, d, n;
before(async () => { env = await start('notify'); d = await env.client('doctor1'); n = await env.client('nurse1'); });
after(() => env?.stop());

const API = '/api/notifications.php';
const items = async who => (await who.get(API)).json.items;
const post = (who, body) => who.json(API, body, { 'x-edsm-notify': '1' });
const day = offset => env.day(offset);
const waiting = (patient, priority) => env.q("INSERT INTO waiting_list (patient_id, priority, status, arrival_time) VALUES (?, ?, 'waiting', NOW())", [patient, priority]);

test('الأحداث: الانتظار والمواعيد والمتابعات، مرتبة حسب الأهمية، ورابط واتساب', async () => {
    const a = env.patient({ name: 'أحمد المنتظر' }), b = env.patient({ name: 'سارة الطارئة' }), c = env.patient({ name: 'ليلى الغد', phone: '0933 123 456' });
    waiting(a, 'normal'); waiting(b, 'emergency');
    env.appointment(c, { appointment_date: day(1), appointment_time: '10:30:00' });
    env.appointment(a, { appointment_date: day(2), appointment_time: '11:00:00', status: 'cancelled' });
    env.q("INSERT INTO follow_ups (patient_id, follow_up_type, follow_up_date, follow_up_reason, status, created_by) VALUES (?, 'manual', ?, 'خياطة', 'pending', 1)", [c, day(-3)]);

    const list = await items(d);
    assert.match(list[0].title, /حالة طارئة: سارة/);
    assert.deepEqual([list[0].level, list[0].url], ['urgent', '../doctor/dashboard.php']);
    const tomorrow = list.find(i => /موعد الغد 10:30/.test(i.title));
    assert.match(tomorrow.whatsapp, /^https:\/\/wa\.me\/963933123456\?text=/);
    assert.ok(list.some(i => /متابعة متأخرة 3 يوم: ليلى/.test(i.title)));
    assert.ok(!list.some(i => /أُلغي موعد/.test(i.title)), 'الإلغاء للممرضة فقط');
    assert.ok((await items(n)).some(i => /أُلغي موعد: أحمد/.test(i.title)));
    assert.deepEqual(env.phpErrors(), []);
});

test('المقروء لكل مستخدم على حدة', async () => {
    const keys = (await items(d)).map(i => i.key);
    await post(d, { action: 'read', keys });
    assert.equal((await items(d)).filter(i => i.unread).length, 0);
    assert.ok((await items(n)).every(i => i.unread));
});

test('استدعاء المريض التالي: مرة واحدة، يصل للممرضة باسم الأشد أولوية، وتغلقه', async () => {
    await post(d, { action: 'call' }); await post(d, { action: 'call' });
    assert.equal(Number(env.q('SELECT COUNT(*) n FROM staff_calls')[0].n), 1);
    const call = (await items(n))[0];
    assert.match(call.title, /أدخل المريض التالي/);
    assert.match(call.body, /سارة الطارئة/);
    await post(n, { action: 'done', id: call.call });
    assert.ok(!(await items(n)).some(i => i.call));
});

test('الصلاحيات: بلا دخول، الأدمن، وطلب دون الترويسة الخاصة', async () => {
    assert.equal((await (await env.client()).get(API)).status, 401);
    assert.equal((await (await env.client('admin1')).get(API)).status, 403);
    assert.equal((await d.json(API, { action: 'call' })).status, 400);
    assert.equal((await post(n, { action: 'call' })).status, 400);
});

test('الجرس في المتصفح: الرقم، البطاقة العاجلة، القائمة، والاستدعاء (لابتوب وموبايل)', async () => {
    for (const [user, width, height] of [['doctor1', 1366, 768], ['nurse1', 390, 760]]) {
        env.q('DELETE FROM notification_reads'); env.q('DELETE FROM staff_calls');
        if (user === 'nurse1') await post(d, { action: 'call' });
        const s = await env.login(user, { width, height }), { page } = s;
        await page.locator('#edsmNotify .edsm-badge:not([hidden])').waitFor();
        await page.locator('.ntf-toast').waitFor();
        await page.click('#edsmNotify > summary');
        const box = await page.locator('.ntf-panel').boundingBox();
        assert.ok(box.x >= 0 && box.x + box.width <= width, `القائمة خارج الشاشة ${user}: ${JSON.stringify(box)}`);
        assert.ok(await page.locator('.ntf-row').count() >= 4);
        await page.locator('#edsmNotify .edsm-badge[hidden]').waitFor({ state: 'attached' });
        if (process.env.SHOTS) await page.screenshot({ path: `${process.env.SHOTS}/ntf-${user}.png` });
        if (user === 'doctor1') {
            await page.click('.ntf-call');
            await page.getByText('تم إبلاغ الممرضة').waitFor();
        } else {
            await page.click('.ntf-done');
            await page.locator('.ntf-done').waitFor({ state: 'detached' });
        }
        assert.deepEqual(s.errors, []);
        await s.close();
    }
    assert.deepEqual(env.phpErrors(), []);
});
