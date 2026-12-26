// بيئة اختبار معزولة: نسخة مؤقتة من ملفات الموقع + قاعدة بيانات edsm_test_* + خادم PHP + متصفح
// الاستخدام: const env = await start('nurse');  ...  await env.stop();
const fs = require('fs'), os = require('os'), path = require('path'), crypto = require('crypto');
const { spawn, execFileSync } = require('child_process');

const ROOT = path.resolve(process.env.EDSM_ROOT || path.join(__dirname, '..', '..'));
const PORTS = { access: 8981, 'doctor-patients': 8982, 'doctor-treatments': 8983, nurse: 8984, admin: 8985, smoke: 8986, fixes: 8987, pwa: 8988, clinic: 8989, notify: 8990, sections: 8991 };
const APP = ['admin', 'api', 'assets', 'auth', 'config', 'doctor', 'includes', 'nurse', 'index.php', 'logout.php', 'manifest.webmanifest', 'sw.js', 'offline.html', '.env'];
const CACHE = path.join(os.tmpdir(), 'edsm_test_cdn');

function findPhp() {
  if (process.env.PHP_BIN) return process.env.PHP_BIN;
  const dir = 'C:/laragon/bin/php';
  if (fs.existsSync(dir)) for (const d of fs.readdirSync(dir).sort().reverse()) if (fs.existsSync(`${dir}/${d}/php.exe`)) return `${dir}/${d}/php.exe`;
  return 'php';
}
const PHP = findPhp();

async function start(area) {
  const port = PORTS[area]; if (!port) throw new Error('منطقة اختبار غير معروفة: ' + area);
  const db = 'edsm_test_' + area.replace(/-/g, '_'), base = `http://127.0.0.1:${port}`;
  const dir = path.join(os.tmpdir(), db), app = path.join(dir, 'app'), log = path.join(dir, 'php.log');
  const dbCli = (cmd, input) => execFileSync(PHP, [path.join(__dirname, 'db.php'), cmd, db], { input, env: { ...process.env, EDSM_ROOT: ROOT } }).toString();

  if (await fetch(base).then(() => true, () => false)) throw new Error(`المنفذ ${port} مستخدم: اختبار ${area} يعمل الآن في مكان آخر`);
  fs.rmSync(dir, { recursive: true, force: true });
  fs.mkdirSync(path.join(dir, 'sessions'), { recursive: true });
  for (const f of APP) fs.cpSync(path.join(ROOT, f), path.join(app, f), { recursive: true });
  const envFile = path.join(app, '.env');
  fs.writeFileSync(envFile, fs.readFileSync(envFile, 'utf8').replace(/^\s*DB_NAME\s*=.*$/m, 'DB_NAME=' + db));
  if (!fs.readFileSync(envFile, 'utf8').includes('DB_NAME=' + db)) throw new Error('تعذر توجيه الاختبار إلى قاعدة الاختبار');
  dbCli('create');
  fs.writeFileSync(log, '');
  const server = spawn(PHP, ['-d', 'opcache.enable=0', '-d', 'error_reporting=32767', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', `error_log=${log}`,
    '-d', `session.save_path=${path.join(dir, 'sessions')}`, '-S', `127.0.0.1:${port}`, '-t', app], { cwd: app, stdio: 'ignore' });
  const kill = () => { try { server.kill(); } catch {} };
  process.once('exit', kill);
  for (let i = 0; !(await fetch(base).then(() => true, () => false)); i++) { if (i > 50) { kill(); throw new Error('لم يعمل خادم PHP'); } await new Promise(r => setTimeout(r, 100)); }

  let browser;
  const env = {
    base, db, app, root: ROOT,
    // استعلام على قاعدة الاختبار فقط. SELECT يعيد صفوفًا، وغيره يعيد { id, rows }
    q: (sql, params = []) => JSON.parse(dbCli('sql', JSON.stringify({ sql, params }))),
    insert(table, row) { const k = Object.keys(row); return env.q(`INSERT INTO \`${table}\` (${k.map(c => `\`${c}\``)}) VALUES (${k.map(() => '?')})`, Object.values(row)).id; },
    // بيانات وهمية جاهزة
    patient: (o = {}) => env.insert('patients', { name: 'مريض اختبار', phone: '0999000001', age: 30, gender: 'male', registration_date: env.day(0), created_by: 1, ...o }),
    treatment: (patient_id, o = {}) => env.insert('treatments', { patient_id, treatment_date: env.day(0), treatment_type: 'fillings', diagnosis: 'تشخيص', treatment_details: 'تفاصيل', cost: 100000, doctor_id: 1, ...o }),
    payment: (patient_id, treatment_id, amount, o = {}) => env.insert('payments', { patient_id, treatment_id, amount, payment_method: 'cash', created_by: 1, ...o }),
    appointment: (patient_id, o = {}) => env.insert('appointments', { patient_id, appointment_date: env.day(0), appointment_time: '10:00:00', treatment_type: 'فحص', status: 'scheduled', created_by: 1, ...o }),
    day: n => { const d = new Date(); d.setDate(d.getDate() + n); return [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-'); },
    // أخطاء PHP وتحذيراته منذ آخر استدعاء
    phpErrors() { const t = fs.readFileSync(log, 'utf8'); fs.writeFileSync(log, ''); return t.split(/\r?\n/).filter(l => /PHP (Fatal|Parse|Warning|Notice|Deprecated|Recoverable)|خطأ/.test(l)); },

    // عميل HTTP بلا متصفح: للصلاحيات والـ API (أسرع بكثير من المتصفح). user = null لزائر غير مسجل
    async client(user, password = 'password') {
      const jar = {};
      const call = async (method, url, body, headers = {}) => {
        const h = { ...headers, cookie: Object.entries(jar).map(([k, v]) => `${k}=${v}`).join('; ') };
        if (body && typeof body === 'object' && !(body instanceof URLSearchParams)) { h['content-type'] = 'application/json'; body = JSON.stringify(body); }
        const r = await fetch(new URL(url, base + '/'), { method, body, headers: h, redirect: 'manual' });
        for (const c of r.headers.getSetCookie()) { const [k, v] = c.split(';')[0].split('='); jar[k] = v; }
        const text = await r.text(); let json = null; try { json = JSON.parse(text); } catch {}
        return { status: r.status, location: r.headers.get('location'), type: r.headers.get('content-type'), text, json };
      };
      const c = { get: (u, h) => call('GET', u, undefined, h), form: (u, data, h) => call('POST', u, new URLSearchParams(data), h), json: (u, data, h) => call('POST', u, data, h), call };
      if (user) { const r = await c.form('/auth/login.php', { username: user, password }); if (!/dashboard/.test(r.location || '')) throw new Error('فشل دخول ' + user); }
      return c;
    },

    // صفحة متصفح مسجلة الدخول. errors = أخطاء JavaScript، dialogs = رسائل confirm/alert (تُقبل تلقائيًا إلا إذا acceptDialogs = false)
    async login(user, { width = 1366, height = 900, acceptDialogs = true } = {}) {
      browser ||= await require('playwright-core').chromium.launch({ channel: 'chrome', headless: true });
      const ctx = await browser.newContext({ viewport: { width, height }, acceptDownloads: true, locale: 'ar' });
      await ctx.route(u => u.hostname !== '127.0.0.1', cached);
      const page = await ctx.newPage(); page.setDefaultTimeout(15000);
      const s = { page, ctx, errors: [], dialogs: [], acceptDialogs, close: () => ctx.close() };
      page.on('pageerror', e => s.errors.push(e.message));
      page.on('dialog', d => { s.dialogs.push(d.message()); return s.acceptDialogs ? d.accept() : d.dismiss(); });
      if (user) {
        await page.goto(base + '/index.php'); await page.fill('#username', user); await page.fill('#password', 'password');
        await Promise.all([page.waitForURL(/dashboard/), page.press('#password', 'Enter')]);
      }
      return s;
    },

    async stop() {
      if (browser) await browser.close().catch(() => {});
      const closed = new Promise(r => server.once('exit', r)); kill(); await closed;
      dbCli('drop');
      fs.rmSync(dir, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
    },
  };
  return env;
}

// ملفات CDN (Tailwind والأيقونات والخطوط) تُحفظ محليًا بعد أول طلب حتى لا تعتمد سرعة الاختبار على الشبكة
async function cached(route) {
  const url = route.request().url(), f = path.join(CACHE, crypto.createHash('sha1').update(url).digest('hex'));
  try {
    if (!fs.existsSync(f + '.json')) {
      const r = await route.fetch({ timeout: 20000 }); if (!r.ok()) return route.fulfill({ response: r });
      fs.mkdirSync(CACHE, { recursive: true });
      fs.writeFileSync(f, await r.body()); fs.writeFileSync(f + '.json', JSON.stringify({ 'content-type': r.headers()['content-type'] || '', 'access-control-allow-origin': '*' }));
    }
    await route.fulfill({ status: 200, headers: JSON.parse(fs.readFileSync(f + '.json', 'utf8')), body: fs.readFileSync(f) });
  } catch { await route.abort().catch(() => {}); }
}

module.exports = { start, ROOT, PHP };
