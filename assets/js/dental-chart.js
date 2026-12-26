// مخطط الأسنان التفاعلي وفق نظام FDI (design/dental-chart.html)
// يُستخدم في doctor/treatment_new.php (تحديد الأسنان) و doctor/treatment_details.php (عرض فقط).
// العناصر: #dentalChart > svg#dcSvg، واختيارياً #dcQuads و #dcList و #dcCount و .actions
// الواجهة: window.DentalChart.get() / set(arr) / dentition('perm'|'mixed'|'prim') / readonly(bool)
// ويُطلق الحدث teeth-change على #dentalChart عند تغيّر التحديد.
(function () {
    const root = document.getElementById('dentalChart');
    const svg = document.getElementById('dcSvg');
    if (!root || !svg) return;
    const quadsEl = document.getElementById('dcQuads');
    const listEl = document.getElementById('dcList');
    const countEl = document.getElementById('dcCount');
    const actionsEl = root.querySelector('.actions');

    /* عرض التاج بالمليمتر (تقريبي) لكل موضع */
    const WIDTH = {
        perm: { u: { 1: 8.5, 2: 6.5, 3: 7.5, 4: 7, 5: 6.5, 6: 10, 7: 9, 8: 8.5 }, l: { 1: 5.3, 2: 5.9, 3: 6.9, 4: 7, 5: 7.1, 6: 11, 7: 10.5, 8: 10 } },
        prim: { u: { 1: 6.5, 2: 5.1, 3: 7, 4: 7.3, 5: 8.2 }, l: { 1: 4.2, 2: 4.7, 3: 5, 4: 7.7, 5: 9.9 } }
    };
    const TYPE = { perm: { 1: 'inc', 2: 'inc', 3: 'can', 4: 'pre', 5: 'pre', 6: 'mol', 7: 'mol', 8: 'mol' },
                   prim: { 1: 'inc', 2: 'inc', 3: 'can', 4: 'mol', 5: 'mol' } };
    const NAME = {
        perm: { 1: 'القاطعة المركزية', 2: 'القاطعة الجانبية', 3: 'الناب', 4: 'الضاحك الأول', 5: 'الضاحك الثاني', 6: 'الرحى الأولى', 7: 'الرحى الثانية', 8: 'الرحى الثالثة (العقل)' },
        prim: { 1: 'القاطعة المركزية اللبنية', 2: 'القاطعة الجانبية اللبنية', 3: 'الناب اللبني', 4: 'الرحى اللبنية الأولى', 5: 'الرحى اللبنية الثانية' }
    };
    const QNAME = { 1: 'علوي أيمن', 2: 'علوي أيسر', 3: 'سفلي أيسر', 4: 'سفلي أيمن' };
    /* تسلسل الأسنان في كل ربع حسب نوع الإطباق */
    const SEQ = {
        perm: [1, 2, 3, 4, 5, 6, 7, 8].map(p => ({ k: 'perm', p })),
        prim: [1, 2, 3, 4, 5].map(p => ({ k: 'prim', p })),
        mixed: [{ k: 'perm', p: 1 }, { k: 'perm', p: 2 }, { k: 'prim', p: 3 }, { k: 'prim', p: 4 }, { k: 'prim', p: 5 }, { k: 'perm', p: 6 }]
    };
    const ARCH = { perm: { u: [285, 215], l: [272, 205] }, mixed: { u: [258, 188], l: [246, 180] }, prim: { u: [205, 145], l: [196, 138] } };

    let set = 'perm';
    let readonly = false;
    const selected = new Set();
    let teeth = []; // {n, q}
    let colors = {}; // لون كل سن حسب نوع علاجه
    let color = ''; // لون التحديد في نموذج العلاج

    const fdi = (q, k, p) => (k === 'prim' ? q + 4 : q) * 10 + p;
    const baseQ = n => { const q = Math.floor(n / 10); return q > 4 ? q - 4 : q; };
    const info = n => {
        const q = Math.floor(n / 10), k = q > 4 ? 'prim' : 'perm', p = n % 10;
        return { name: NAME[k][p] || ('السن ' + n), loc: QNAME[baseQ(n)] || '', k };
    };

    /* أشكال التيجان (منظر إطباقي) — المحور y السالب = الجهة الدهليزية */
    const f = v => v.toFixed(1);
    function rrect(hw, hd, r) {
        return `M${f(-hw + r)} ${f(-hd)}H${f(hw - r)}Q${f(hw)} ${f(-hd)} ${f(hw)} ${f(-hd + r)}V${f(hd - r)}Q${f(hw)} ${f(hd)} ${f(hw - r)} ${f(hd)}H${f(-hw + r)}Q${f(-hw)} ${f(hd)} ${f(-hw)} ${f(hd - r)}V${f(-hd + r)}Q${f(-hw)} ${f(-hd)} ${f(-hw + r)} ${f(-hd)}Z`;
    }
    function shape(type, w, d) {
        const hw = w / 2, hd = d / 2;
        if (type === 'inc') return {
            crown: `M${f(-hw)} ${f(-hd * .3)}C${f(-hw)} ${f(-hd * 1.08)} ${f(hw)} ${f(-hd * 1.08)} ${f(hw)} ${f(-hd * .3)}C${f(hw)} ${f(hd * .35)} ${f(hw * .42)} ${f(hd)} 0 ${f(hd)}C${f(-hw * .42)} ${f(hd)} ${f(-hw)} ${f(hd * .35)} ${f(-hw)} ${f(-hd * .3)}Z`,
            groove: `M${f(-hw * .68)} ${f(-hd * .42)}Q0 ${f(-hd * .62)} ${f(hw * .68)} ${f(-hd * .42)}M0 ${f(hd * .25)}v${f(hd * .35)}` };
        if (type === 'can') return {
            crown: `M0 ${f(-hd)}C${f(hw * .8)} ${f(-hd)} ${f(hw)} ${f(-hd * .25)} ${f(hw * .88)} ${f(hd * .25)}C${f(hw * .62)} ${f(hd * .95)} ${f(-hw * .62)} ${f(hd * .95)} ${f(-hw * .88)} ${f(hd * .25)}C${f(-hw)} ${f(-hd * .25)} ${f(-hw * .8)} ${f(-hd)} 0 ${f(-hd)}Z`,
            groove: `M${f(-hw * .55)} ${f(-hd * .05)}L0 ${f(-hd * .55)}L${f(hw * .55)} ${f(-hd * .05)}M0 ${f(-hd * .55)}V${f(hd * .45)}` };
        if (type === 'pre') return {
            crown: rrect(hw, hd, Math.min(hw, hd) * .85),
            groove: `M${f(-hw * .55)} ${f(hd * .02)}Q0 ${f(hd * .16)} ${f(hw * .55)} ${f(hd * .02)}` };
        return { /* mol */
            crown: rrect(hw, hd, Math.min(hw, hd) * .5),
            groove: `M${f(-hw * .66)} ${f(hd * .08)}C${f(-hw * .2)} ${f(-hd * .12)} ${f(hw * .2)} ${f(hd * .18)} ${f(hw * .66)} ${f(-hd * .06)}M${f(-hw * .06)} ${f(-hd * .68)}C${f(hw * .12)} ${f(-hd * .2)} ${f(-hw * .12)} ${f(hd * .22)} ${f(hw * .06)} ${f(hd * .68)}` };
    }
    const DEPTH = { inc: { u: .92, l: 1.15 }, can: { u: 1.1, l: 1.1 }, pre: { u: 1.28, l: 1.12 }, mol: { u: 1.08, l: 1.0 } };

    /* القوس السني: نصف قطع ناقص نوزّع عليه الأسنان حسب عرضها */
    function arcTable(a, b) {
        const N = 360, th = [0], s = [0];
        let px = 0, py = 0;
        for (let i = 1; i <= N; i++) {
            const t = (Math.PI / 2) * i / N, x = a * Math.sin(t), y = b * (1 - Math.cos(t));
            s.push(s[i - 1] + Math.hypot(x - px, y - py)); th.push(t); px = x; py = y;
        }
        return { th, s, L: s[N] };
    }
    function thetaAt(tab, len) {
        let i = 1;
        while (i < tab.s.length - 1 && tab.s[i] < len) i++;
        const r = (len - tab.s[i - 1]) / (tab.s[i] - tab.s[i - 1] || 1);
        return tab.th[i - 1] + r * (tab.th[i] - tab.th[i - 1]);
    }

    function render() {
        const seq = SEQ[set], cx = 380, mid = 350, gap = 38;
        let html = '', idx = 0;
        teeth = [];
        ['u', 'l'].forEach(jaw => {
            const [a, b] = ARCH[set][jaw];
            const tab = arcTable(a, b);
            const up = jaw === 'u';
            const apexY = up ? mid - gap - b : mid + gap + b;
            const widths = seq.map(t => WIDTH[t.k][jaw][t.p]);
            const g = 1.6, sum = widths.reduce((x, y) => x + y, 0);
            const scale = (tab.L * .985 - g * (seq.length - .5)) / sum;

            // اللثة
            const gumPts = [];
            for (let i = 0; i <= 40; i++) { const t = (Math.PI / 2) * i / 40; gumPts.push([a * Math.sin(t), b * (1 - Math.cos(t))]); }
            const pts = [...gumPts.slice().reverse().map(([x, y]) => [cx - x, y]), ...gumPts.slice(1).map(([x, y]) => [cx + x, y])]
                .map(([x, y]) => `${f(x)},${f(up ? apexY + y : apexY - y)}`).join(' ');
            html += `<polyline class="gum" points="${pts}" stroke-width="${f(Math.min(scale, 7) * 9)}"/>`;

            [-1, 1].forEach(sx => {
                // sx=-1 : يسار الشاشة = يمين المريض (الربع 1 علوياً، 4 سفلياً)
                const q = up ? (sx < 0 ? 1 : 2) : (sx < 0 ? 4 : 3);
                let run = g / 2;
                seq.forEach((t, i) => {
                    const w = widths[i] * scale, type = TYPE[t.k][t.p];
                    const d = w * DEPTH[type][jaw];
                    const th = thetaAt(tab, run + w / 2);
                    run += w + g;
                    const x = cx + sx * a * Math.sin(th);
                    const y = up ? apexY + b * (1 - Math.cos(th)) : apexY - b * (1 - Math.cos(th));
                    const phi = Math.atan2(b * Math.sin(th), a * Math.cos(th)) * 180 / Math.PI;
                    const sy = up ? 1 : -1;
                    const rad = phi * Math.PI / 180;
                    const nx = sx * Math.sin(rad), ny = -sy * Math.cos(rad);
                    const off = d / 2 + 13;
                    const n = fdi(q, t.k, t.p), sh = shape(type, w, d), inf = info(n);
                    teeth.push({ n, q });
                    html += `<g class="tooth ${t.k === 'prim' ? 'prim' : ''} ${selected.has(n) ? 'on' : ''}" data-n="${n}" tabindex="${readonly ? -1 : 0}" role="checkbox"
                               aria-checked="${selected.has(n)}" aria-label="${n} ${inf.name} ${inf.loc}" style="--i:${idx++}${colors[n] || color ? ';--c:' + (colors[n] || color) : ''}">
                               <title>${n} — ${inf.name} (${inf.loc})</title>
                               <g transform="translate(${f(x)} ${f(y)}) scale(${sx} ${sy}) rotate(${f(phi)})">
                                 <path class="crown" d="${sh.crown}"/><path class="groove" d="${sh.groove}"/>
                               </g>
                               <text class="num" x="${f(x + nx * off)}" y="${f(y + ny * off)}">${n}</text>
                             </g>`;
                });
            });
        });

        // خط المنتصف والتسميات
        html = `<line class="mid" x1="380" y1="20" x2="380" y2="680"/>
                <text class="side" x="18" y="${mid + 4}">يمين المريض</text>
                <text class="side" x="742" y="${mid + 4}" text-anchor="end">يسار المريض</text>
                <text class="jaw" x="380" y="${mid - 8}">الفك العلوي</text>
                <text class="jaw" x="380" y="${mid + 20}">الفك السفلي</text>` + html;
        svg.innerHTML = html;

        // إبقاء المحدد الموجود فقط في الإطباق الحالي (عدا عرض علاج محفوظ)
        if (!readonly) {
            const valid = new Set(teeth.map(t => t.n));
            [...selected].forEach(n => { if (!valid.has(n)) selected.delete(n); });
        }
        renderQuads();
        sync();
    }

    function renderQuads() {
        const order = [1, 2, 4, 3]; // يطابق ترتيب المخطط بصرياً
        if (!quadsEl) return;
        quadsEl.innerHTML = order.map(q => {
            const ns = teeth.filter(t => t.q === q).map(t => t.n);
            const sorted = [...ns].sort((x, y) => x - y), runs = [];
            sorted.forEach(n => { const r = runs[runs.length - 1]; (r && n === r[1] + 1) ? r[1] = n : runs.push([n, n]); });
            const range = runs.map(([x, y]) => x === y ? `${x}` : `${x}-${y}`).join(', ');
            return `<button type="button" class="quad" data-q="${q}" dir="rtl">
                      <span><b>الربع ${q} <bdi dir="ltr">(${range})</bdi></b><small>${QNAME[q]}</small></span>
                      <span class="cnt" data-cnt="${q}">0/${ns.length}</span></button>`;
        }).join('');
    }

    function sync() {
        svg.querySelectorAll('.tooth').forEach(g => {
            const on = selected.has(+g.dataset.n);
            g.classList.toggle('on', on);
            g.setAttribute('aria-checked', on);
        });
        [1, 2, 3, 4].forEach(q => {
            const ns = teeth.filter(t => t.q === q).map(t => t.n);
            const c = ns.filter(n => selected.has(n)).length;
            const el = document.querySelector(`[data-cnt="${q}"]`);
            if (el) { el.textContent = `${c}/${ns.length}`; el.parentElement.classList.toggle('full', c === ns.length); }
        });
        const list = [...selected].sort((a, b) => a - b);
        if (countEl) countEl.textContent = list.length;
        if (listEl) listEl.innerHTML = list.length ? list.map(n => {
            const i = info(n);
            return `<li><span class="n ${i.k === 'prim' ? 'm' : ''}">${n}</span>
                    <span class="t">${i.name}<small>${i.loc}${i.k === 'prim' ? '، لبني' : ''}</small></span>
                    <button type="button" class="chip-x" data-rm="${n}" aria-label="إزالة السن ${n}">×</button></li>`;
        }).join('') : `<p class="empty">${readonly ? 'لم تُسجَّل أسنان لهذا العلاج.' : 'اضغط على أي سن في المخطط لإضافته، أو اختر ربعاً كاملاً من الأزرار أسفل المخطط.'}</p>`;
        root.dispatchEvent(new CustomEvent('teeth-change', { detail: { dentition: set, teeth: list } }));
    }

    function toggleGroup(ns) {
        const all = ns.every(n => selected.has(n));
        ns.forEach(n => all ? selected.delete(n) : selected.add(n));
        sync();
    }

    svg.addEventListener('click', e => {
        const g = e.target.closest('.tooth');
        if (!g || readonly) return;
        const n = +g.dataset.n;
        selected.has(n) ? selected.delete(n) : selected.add(n);
        sync();
    });
    svg.addEventListener('keydown', e => {
        if ((e.key === 'Enter' || e.key === ' ') && e.target.classList.contains('tooth')) {
            e.preventDefault();
            e.target.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        }
    });
    quadsEl?.addEventListener('click', e => {
        const b = e.target.closest('.quad');
        if (b && !readonly) toggleGroup(teeth.filter(t => t.q === +b.dataset.q).map(t => t.n));
    });
    actionsEl?.addEventListener('click', e => {
        const a = e.target.closest('[data-act]')?.dataset.act;
        if (!a || readonly) return;
        if (a === 'clear') { selected.clear(); sync(); return; }
        const pick = a === 'all' ? teeth : teeth.filter(t => a === 'upper' ? t.q <= 2 : t.q >= 3);
        pick.forEach(t => selected.add(t.n));
        sync();
    });
    listEl?.addEventListener('click', e => {
        const n = e.target.dataset.rm;
        if (n && !readonly) { selected.delete(+n); sync(); }
    });

    /* واجهة الدمج مع باقي الصفحة */
    window.DentalChart = {
        get: () => [...selected].sort((a, b) => a - b),
        set: arr => { selected.clear(); arr.forEach(n => selected.add(+n)); render(); },
        dentition: t => { set = t; render(); },
        all: () => { if (!readonly) { teeth.forEach(t => selected.add(t.n)); sync(); } },
        color: c => { color = c || ''; svg.querySelectorAll('.tooth').forEach(g => color ? g.style.setProperty('--c', color) : g.style.removeProperty('--c')); },
        readonly: v => { readonly = !!v; root.classList.toggle('is-readonly', readonly); render(); }
    };
    // إعداد أولي اختياري من خصائص العنصر: data-dentition و data-teeth و data-readonly
    if (['perm', 'mixed', 'prim'].includes(root.dataset.dentition)) set = root.dataset.dentition;
    if (root.hasAttribute('data-readonly')) { readonly = true; root.classList.add('is-readonly'); }
    try { JSON.parse(root.dataset.teeth || '[]').forEach(n => selected.add(+n)); } catch (err) { /* قائمة أسنان غير صالحة */ }
    try { colors = JSON.parse(root.dataset.colors || '{}'); } catch (err) { colors = {}; }
    render();
})();
