/* صفحة العلاج على الهاتف: شريط خطوات للتنقل بين الأقسام، وقص هوامش مخطط الأسنان ليظهر أكبر */
(function () {
    'use strict';
    var form = document.getElementById('treatmentForm');
    if (!form || !window.matchMedia) return;
    var phone = matchMedia('(max-width: 767px)');
    var $ = function (s) { return form.querySelector(s); };
    var card = function (s) { var el = $(s); return el && el.closest('section'); };
    var value = function (s) { var el = $(s); return el ? el.value : ''; };
    var completing = value('#txAction') === 'complete_treatment';

    var steps = [
        { label: 'المريض', el: $('#patientPick') && $('#patientPick').closest('section'), done: function () { return !!value('#patientSelect'); } },
        { label: 'الأسنان', el: $('#dentalChart'), done: function () { return value('#selectedTeeth') !== '[]'; } },
        { label: 'العلاج', el: card('#types'), done: function () { return !!value('#treatmentType'); } },
        { label: 'التكلفة', el: card('#costInput') },
        { label: 'الدفعة', el: card('#payModes') },
        { label: 'المعلومات', el: card('#tDate') },
        { label: 'المتابعة', el: card('#fDate') },
        { label: 'المراحل', el: $('.stages-card') }
    ].filter(function (s) { return s.el; });

    var nav = document.createElement('nav');
    nav.className = 'tx-steps';
    nav.setAttribute('aria-label', 'أقسام صفحة العلاج');
    steps.forEach(function (s, i) {
        var b = document.createElement('button');
        b.type = 'button';
        b.innerHTML = '<b>' + (i + 1) + '</b>' + s.label;
        b.addEventListener('click', function () { s.el.scrollIntoView({ behavior: 'smooth', block: 'start' }); });
        nav.appendChild(b);
        s.button = b;
    });
    form.insertBefore(nav, form.querySelector('section'));

    var current;
    function update() {
        var active = steps[0], top = Infinity;
        // آخر قسم (بترتيب الصفحة) وصل أعلى الشاشة
        var best = -Infinity;
        steps.forEach(function (s) {
            var y = s.el.getBoundingClientRect().top;
            if (y <= 160 && y > best) { best = y; active = s; }
            if (best === -Infinity && y < top) { top = y; active = s; }
        });
        steps.forEach(function (s) {
            s.button.classList.toggle('on', s === active);
            if (s.done && !completing) {
                var done = s.done();
                s.button.classList.toggle('done', done);
                s.button.firstChild.textContent = done ? '✓' : steps.indexOf(s) + 1;
            }
        });
        if (current !== active && nav.offsetParent) {
            current = active;
            var b = active.button.getBoundingClientRect(), n = nav.getBoundingClientRect();
            nav.scrollBy({ left: (b.left + b.width / 2) - (n.left + n.width / 2), behavior: 'smooth' });
        }
    }
    var queued = false;
    function later() {
        if (queued) return;
        queued = true;
        requestAnimationFrame(function () { queued = false; update(); });
    }
    window.addEventListener('scroll', later, { passive: true });
    form.addEventListener('change', later);
    form.addEventListener('click', function () { setTimeout(update, 50); });
    form.addEventListener('teeth-change', later, true);

    var svg = document.getElementById('dcSvg');
    var full = svg && svg.getAttribute('viewBox');
    function crop() { if (svg) svg.setAttribute('viewBox', phone.matches ? '40 44 680 596' : full); }
    if (phone.addEventListener) phone.addEventListener('change', crop);
    window.addEventListener('beforeprint', function () { if (svg) svg.setAttribute('viewBox', full); });
    window.addEventListener('afterprint', crop);
    crop();
    update();
})();
