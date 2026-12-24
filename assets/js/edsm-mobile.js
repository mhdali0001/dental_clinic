/* EDSM — سلوك واجهة الموبايل: لوحة «المزيد»، الجداول كبطاقات، وإخفاء القائمة السفلية مع لوحة المفاتيح */
(function () {
    'use strict';

    /* ---------- لوحة «المزيد» ---------- */
    var sheet = document.getElementById('edsmSheet');
    var more = document.getElementById('edsmMore');
    if (sheet && more) {
        var close = function () { if (sheet.close) sheet.close(); else sheet.removeAttribute('open'); };
        more.addEventListener('click', function () {
            if (sheet.showModal) sheet.showModal(); else sheet.setAttribute('open', '');
            more.setAttribute('aria-expanded', 'true');
        });
        sheet.addEventListener('close', function () { more.setAttribute('aria-expanded', 'false'); });
        sheet.addEventListener('click', function (e) { // النقر على الخلفية أو زر الإغلاق
            if (e.target === sheet || e.target.closest('[data-sheet-close]')) close();
        });
        // السحب لأسفل يغلق اللوحة
        var startY = null;
        sheet.addEventListener('touchstart', function (e) { startY = sheet.scrollTop <= 0 ? e.touches[0].clientY : null; }, { passive: true });
        sheet.addEventListener('touchend', function (e) {
            if (startY !== null && e.changedTouches[0].clientY - startY > 70) close();
            startY = null;
        }, { passive: true });
        // عند تكبير النافذة تعود قائمة سطح المكتب
        if (window.matchMedia) {
            var wide = matchMedia('(min-width: 1024px)');
            var onWide = function (m) { if (m.matches && sheet.open) close(); };
            if (wide.addEventListener) wide.addEventListener('change', onWide);
        }
    }

    /* ---------- الجداول ----------
       يُنسخ عنوان كل عمود إلى خلاياه (data-label) لتظهر الصفوف كبطاقات على الهاتف (edsm-mobile.css).
       الجداول الصغيرة (3 أعمدة فأقل) تبقى جداول. */
    var WIDE_TEXT = 26;
    function text(el) { return (el.textContent || '').replace(/\s+/g, ' ').trim(); }
    function labelTable(table) {
        var head = table.tHead && table.tHead.rows[table.tHead.rows.length - 1];
        if (!head || head.cells.length < 4 || table.hasAttribute('data-no-cards')) return; // صفحة لها تصميم بطاقات خاص
        var labels = Array.prototype.map.call(head.cells, function (th) { return th.getAttribute('data-short') || text(th); });
        table.classList.add('m-cards');
        Array.prototype.forEach.call(table.querySelectorAll('tbody > tr, tfoot > tr'), function (tr) {
            var col = 0;
            Array.prototype.forEach.call(tr.cells, function (td) {
                var label = labels[col] || '';
                if (td.colSpan > 1) td.classList.add('m-span');
                else {
                    if (td.getAttribute('data-label') !== label) td.setAttribute('data-label', label);
                    var value = text(td);
                    var action = /^(ال)?إجراءات$|^تعديل$|^عرض$/.test(label);
                    td.classList.toggle('m-actions', action);
                    td.classList.toggle('m-empty', !value && !td.querySelector('i, img, svg, a, button, input'));
                    td.classList.toggle('m-wide', !action && col > 0 && (value.length > WIDE_TEXT || !!td.querySelector('.edsm-row-note')));
                }
                col += td.colSpan;
            });
        });
    }
    function labelTables(root) {
        if (root.nodeName === 'TABLE') labelTable(root);
        else if (root.querySelectorAll) Array.prototype.forEach.call(root.querySelectorAll('table'), labelTable);
    }
    labelTables(document);
    // البحث المباشر يستبدل الجدول أو صفوفه
    if (window.MutationObserver) {
        new MutationObserver(function (list) {
            var done = [];
            list.forEach(function (m) {
                if (!m.addedNodes.length) return;
                var t = m.target.closest && m.target.closest('table');
                if (t) { if (done.indexOf(t) < 0) { done.push(t); labelTable(t); } }
                else Array.prototype.forEach.call(m.addedNodes, function (n) { if (n.nodeType === 1) labelTables(n); });
            });
        }).observe(document.body, { childList: true, subtree: true });
    }

    /* ---------- لوحة المفاتيح ----------
       في المتصفحات التي تصغّر الصفحة عند ظهور لوحة المفاتيح تُخفى القائمة السفلية حتى لا تغطي الحقول */
    var tallest = window.innerHeight, width = window.innerWidth;
    window.addEventListener('resize', function () {
        if (window.innerWidth !== width) { width = window.innerWidth; tallest = window.innerHeight; }
        tallest = Math.max(tallest, window.innerHeight);
        var el = document.activeElement;
        var typing = !!el && /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName) && window.innerHeight < tallest - 150;
        document.documentElement.classList.toggle('edsm-typing', typing);
    });
})();
