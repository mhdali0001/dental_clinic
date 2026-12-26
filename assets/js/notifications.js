// جرس الإشعارات: يتحدّث كل 30 ثانية، وينبّه (صوت + بطاقة) عند وصول شيء عاجل أو مريض جديد
(function () {
    var box = document.getElementById('edsmNotify');
    if (!box) return;
    var api = box.dataset.api, list = box.querySelector('.ntf-list'), badge = box.querySelector('.edsm-badge');
    var items = [], fresh = {}, audio = null;
    var LEVELS = { urgent: 'عاجل', today: 'اليوم', info: 'للعلم' };

    function el(tag, cls, text) {
        var node = document.createElement(tag);
        if (cls) node.className = cls;
        if (text) node.textContent = text;
        return node;
    }

    function send(body) {
        var options = { credentials: 'same-origin', headers: { 'X-EDSM-Notify': '1' } };
        if (body) { options.method = 'POST'; options.body = JSON.stringify(body); }
        return fetch(api, options).then(function (res) { return res.json(); }).then(function (data) {
            if (!data.ok) { list.replaceChildren(el('div', 'edsm-menu-empty', data.error)); return; }
            items = data.items;
            render();
            alertNew();
        }).catch(function () { /* دون اتصال: تبقى آخر قائمة */ });
    }

    function render() {
        var unread = items.filter(function (i) { return i.unread; }).length;
        badge.textContent = Math.min(unread, 99);
        badge.hidden = !unread;
        var nodes = [], level = '';
        items.forEach(function (item) {
            if (item.level !== level) { level = item.level; nodes.push(el('div', 'ntf-group is-' + level, LEVELS[level])); }
            var row = el('div', 'ntf-row is-' + item.level + (item.unread || fresh[item.key] ? ' is-unread' : ''));
            var link = el('a', 'ntf-link');
            link.href = item.url;
            link.append(el('i', item.icon));
            var text = el('span');
            text.append(el('strong', '', item.title));
            if (item.body) text.append(el('small', '', item.body));
            link.append(text);
            row.append(link);
            if (item.whatsapp) {
                var wa = el('a', 'ntf-wa');
                wa.href = item.whatsapp;
                wa.target = '_blank';
                wa.rel = 'noopener noreferrer';
                wa.title = 'تذكير عبر واتساب';
                wa.setAttribute('aria-label', 'تذكير عبر واتساب');
                wa.append(el('i', 'fab fa-whatsapp'));
                row.append(wa);
            }
            if (item.call) {
                var done = el('button', 'ntf-done', 'تم');
                done.type = 'button';
                done.addEventListener('click', function (e) { e.stopPropagation(); send({ action: 'done', id: item.call }); });
                row.append(done);
            }
            nodes.push(row);
        });
        if (!nodes.length) nodes.push(el('div', 'edsm-menu-empty', 'لا توجد تنبيهات'));
        list.replaceChildren.apply(list, nodes);
    }

    function beep(times) {
        try {
            audio = audio || new (window.AudioContext || window.webkitAudioContext)();
            audio.resume();
            for (var i = 0; i < times; i++) {
                var osc = audio.createOscillator(), gain = audio.createGain(), at = audio.currentTime + i * 0.28;
                osc.frequency.value = times > 1 ? 880 : 620;
                gain.gain.setValueAtTime(0.15, at);
                gain.gain.exponentialRampToValueAtTime(0.001, at + 0.22);
                osc.connect(gain).connect(audio.destination);
                osc.start(at);
                osc.stop(at + 0.23);
            }
        } catch (e) { /* المتصفح يمنع الصوت قبل أول نقرة في الصفحة */ }
    }

    // كل إشعار ينبّه مرة واحدة في التبويب، لا مع كل تنقّل بين الصفحات
    function alertNew() {
        var seen;
        try { seen = JSON.parse(sessionStorage.getItem('edsmAlerted') || '[]'); } catch (e) { seen = []; }
        var news = items.filter(function (i) { return i.unread && (i.level === 'urgent' || i.sound) && seen.indexOf(i.key) < 0; });
        if (!news.length) return;
        sessionStorage.setItem('edsmAlerted', JSON.stringify(seen.concat(news.map(function (i) { return i.key; })).slice(-200)));
        var top = news[0];
        beep(top.level === 'urgent' ? 3 : 1);
        var old = document.querySelector('.ntf-toast');
        if (old) old.remove();
        var toast = el('div', 'ntf-toast is-' + top.level);
        toast.setAttribute('role', 'alert');
        var link = el('a');
        link.href = top.url;
        link.append(el('strong', '', top.title), el('small', '', top.body + (news.length > 1 ? ' (+' + (news.length - 1) + ')' : '')));
        var close = el('button', '', '×');
        close.type = 'button';
        close.setAttribute('aria-label', 'إغلاق');
        close.addEventListener('click', function () { toast.remove(); });
        toast.append(link, close);
        document.body.append(toast);
        setTimeout(function () { toast.remove(); }, 12000);
    }

    // فتح القائمة = اطّلاع: يختفي الرقم، وتبقى الجديدة مميّزة ما دامت مفتوحة
    box.addEventListener('toggle', function () {
        if (!box.open) { fresh = {}; render(); return; }
        var keys = items.filter(function (i) { return i.unread; }).map(function (i) { return i.key; });
        keys.forEach(function (k) { fresh[k] = true; });
        if (keys.length) send({ action: 'read', keys: keys });
    });

    var call = box.querySelector('.ntf-call');
    if (call) call.addEventListener('click', function () {
        call.disabled = true;
        send({ action: 'call' }).then(function () {
            call.textContent = 'تم إبلاغ الممرضة';
            setTimeout(function () { call.disabled = false; call.textContent = 'استدعاء المريض التالي'; }, 5000);
        });
    });

    send();
    setInterval(send, 30000);
})();
