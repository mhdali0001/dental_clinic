// أقسام الإدارة: فتح النوافذ وملؤها، وتأكيد العمليات، ومنع الإرسال المزدوج
document.addEventListener('click', function (e) {
    var open = e.target.closest('[data-dialog]');
    if (open) {
        var dialog = document.getElementById(open.dataset.dialog), form = dialog.querySelector('form');
        form.reset();
        form.querySelectorAll('input[type="hidden"][data-record]').forEach(function (i) { i.value = ''; });
        var data = JSON.parse(open.dataset.fill || '{}');
        Object.keys(data).forEach(function (name) {
            var field = form.elements[name];
            if (!field) return;
            if (field.type === 'checkbox') field.checked = !!Number(data[name]);
            else field.value = data[name] === null ? '' : data[name];
            if (field.hasAttribute && field.hasAttribute('data-money')) field.dispatchEvent(new Event('input', { bubbles: true }));
        });
        var title = dialog.querySelector('h3');
        title.textContent = data.id && title.dataset.edit ? title.dataset.edit : title.dataset.add || title.textContent;
        dialog.showModal();
    }
    if (e.target.closest('[data-close]')) e.target.closest('dialog').close();
});

document.addEventListener('submit', function (e) {
    var form = e.target;
    if (form.dataset.confirm && !confirm(form.dataset.confirm)) { e.preventDefault(); return; }
    if (form.method === 'post' && !form.hasAttribute('data-download')) {
        setTimeout(function () { form.querySelectorAll('[type="submit"]').forEach(function (b) { b.disabled = true; }); }, 0);
    }
});
