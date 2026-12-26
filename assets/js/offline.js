// شاشة الإدخال دون اتصال (offline.html). القائمة والإرسال في pwa.js
(function () {
    var queue = window.EdsmQueue;
    var form = document.getElementById('form');
    var pick = document.getElementById('pick');
    var names = { patient: 'مريض جديد', appointment: 'موعد', waiting: 'قائمة الانتظار' };
    var tab = 'patient';

    function el(tag, text, cls) {
        var node = document.createElement(tag);
        if (text) node.textContent = text;
        if (cls) node.className = cls;
        return node;
    }

    function today() {
        var d = new Date();
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    // حقول الأقسام الأخرى تُعطَّل كي لا تمنع الحفظ ولا تُرسل
    function show(name) {
        tab = name;
        document.getElementById('saved').hidden = true;
        document.querySelectorAll('[data-tab]').forEach(function (b) { b.setAttribute('aria-pressed', b.dataset.tab === tab); });
        form.querySelectorAll('[data-for]').forEach(function (box) {
            var on = box.dataset.for.split(' ').indexOf(tab) >= 0;
            box.hidden = !on;
            box.querySelectorAll('input, select, textarea').forEach(function (f) { f.disabled = !on; });
        });
        form.elements.appointment_date.min = today();
        render();
    }

    function button(text, cls, action) {
        var b = el('button', text, 'btn ' + cls);
        b.type = 'button';
        b.addEventListener('click', action);
        return b;
    }

    function render() {
        var items = queue.items();
        var list = document.getElementById('list');
        list.textContent = '';
        document.getElementById('count').textContent = items.length;
        document.getElementById('send').hidden = !items.length;
        items.forEach(function (item) {
            var d = item.data;
            var row = el('li', '', item.error ? 'error' : '');
            row.appendChild(el('strong', names[item.type] + ': ' + d.name));
            row.appendChild(el('small', [d.phone, d.appointment_date, d.appointment_time, d.treatment_type].filter(Boolean).join(' · ')));
            if (item.error) row.appendChild(el('small', item.error, 'why'));
            var actions = el('div');
            actions.appendChild(button('تعديل', 'light', function () { edit(item); }));
            actions.appendChild(button('حذف', 'light', function () {
                if (confirm('حذف هذا الإدخال قبل إرساله؟')) queue.remove(item.id);
            }));
            row.appendChild(actions);
            list.appendChild(row);
        });

        var chosen = pick.value;
        pick.textContent = '';
        pick.add(new Option('— مريض مسجل (اكتب اسمه ورقمه) —', ''));
        items.filter(function (i) { return i.type === 'patient'; }).forEach(function (i) {
            pick.add(new Option(i.data.name + ' - ' + i.data.phone, i.id));
        });
        pick.value = chosen;
        if (pick.selectedIndex < 0) pick.selectedIndex = 0;
        if (tab !== 'patient') pick.closest('label').hidden = pick.options.length < 2;
    }

    // يعود الإدخال إلى النموذج، ويُحفظ من جديد بعد تصحيحه
    function edit(item) {
        show(item.type);
        form.reset();
        Object.keys(item.data).forEach(function (key) {
            if (form.elements[key]) form.elements[key].value = item.data[key];
        });
        queue.remove(item.id);
        form.scrollIntoView();
    }

    function state() {
        document.getElementById('state').textContent = navigator.onLine
            ? 'ما تحفظه هنا يُرسل إلى العيادة عند توفر الاتصال.'
            : 'لا يوجد اتصال. ما تحفظه يبقى على هذا الجهاز حتى يُرسل، فلا تمسح بيانات المتصفح.';
    }

    function send(retry) {
        document.getElementById('login').hidden = true;
        queue.sync(retry);
    }

    document.querySelectorAll('[data-tab]').forEach(function (b) {
        b.addEventListener('click', function () { show(b.dataset.tab); });
    });
    pick.addEventListener('change', function () {
        var item = queue.items().filter(function (i) { return i.id === pick.value; })[0];
        form.elements.name.value = item ? item.data.name : '';
        form.elements.phone.value = item ? item.data.phone : '';
    });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var data = {};
        new FormData(form).forEach(function (value, key) { data[key] = value.trim(); });
        var saved = document.getElementById('saved');
        var ok = queue.add(tab, data, today());
        saved.textContent = ok ? 'حُفظ على الجهاز: ' + data.name : 'تعذر الحفظ على هذا الجهاز. سجّل البيانات على ورقة.';
        saved.classList.toggle('warn', !ok);
        saved.hidden = false;
        if (ok) {
            form.reset();
            render();
            if (navigator.onLine) send();
        }
    });
    document.getElementById('send').addEventListener('click', function () { send(true); });
    document.addEventListener('edsm:queue', render);
    document.addEventListener('edsm:login', function () { document.getElementById('login').hidden = false; });
    window.addEventListener('online', state);
    window.addEventListener('offline', state);

    // هل يفتح هذا الجهاز البرنامج دون اتصال؟
    async function ready() {
        var box = document.getElementById('ready');
        var ok = false;
        if (window.isSecureContext && 'serviceWorker' in navigator && window.caches) {
            await navigator.serviceWorker.ready;
            ok = !!(await caches.match(new URL('offline.html', location.href).href));
        }
        box.textContent = ok
            ? '✓ هذا الجهاز جاهز للعمل دون اتصال. للتجربة: فعّل وضع الطيران ثم افتح البرنامج.'
            : 'هذا الجهاز غير جاهز للعمل دون اتصال: افتح البرنامج عبر رابط يبدأ بـ https وأنت متصل، ثم أعد فتح هذه الصفحة.';
        box.classList.toggle('warn', !ok);
    }

    state();
    ready();
    show('patient');
})();
