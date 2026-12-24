// كل صفحة تفتح لصاحب الدور بلا خطأ PHP وبلا خطأ JavaScript
const { test, before, after } = require('node:test'), assert = require('node:assert/strict'), fs = require('fs'), path = require('path');
const { start, ROOT } = require('./lib/harness');
let env, p, t;
before(async () => { env = await start('smoke'); p = env.patient(); t = env.treatment(p); env.payment(p, t, 40000); env.appointment(p); });
after(() => env?.stop());

for (const [dir, user] of [['doctor', 'doctor1'], ['nurse', 'nurse1'], ['admin', 'admin1']]) {
  test(`صفحات ${dir}`, async sub => {
    const s = await env.login(user);
    for (const f of fs.readdirSync(path.join(ROOT, dir)).filter(f => f.endsWith('.php'))) {
      await sub.test(f, async () => {
        s.errors.length = 0; env.phpErrors();
        const r = await s.page.goto(`${env.base}/${dir}/${f}?id=${/treatment_/.test(f) ? t : p}&patient_id=${p}`);
        assert.equal(r.status(), 200); assert.match(await s.page.content(), /<\/html>\s*$/);
        assert.deepEqual(env.phpErrors(), []); assert.deepEqual(s.errors, []);
      });
    }
    await s.close();
  });
}
