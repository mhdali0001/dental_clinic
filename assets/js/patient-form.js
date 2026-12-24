// سلوك مشترك لنموذجي إضافة المريض وتعديله (nurse/patients.php?action=add، doctor/patient_edit.php):
// أزرار الإضافة السريعة للنصوص الطبية، معاينة بطاقة المريض، ورسائل الخطأ تحت الحقول.
//
// الاستخدام:
//   const pf = PatientForm.init(form, { formatters: { date_of_birth: v => ... }, onUpdate: () => {...} });
//
// المعاينة: كل عنصر [data-preview="اسم الحقل"] يعرض قيمة الحقل (أو data-empty إن كان فارغاً)،
// والعنصر الأب [data-preview-row] يُخفى عندما تكون القيمة فارغة. [data-avatar] تُظهر صورة الجنس المختار.
// الأزرار السريعة: حاوية [data-chips-for="معرّف الحقل"] فيها أزرار [data-term].
// الأخطاء: رسالة الحقل في العنصر #<معرّف الحقل>Error (ولمجموعة .edsm-seg: #<معرّف المجموعة>Error).
(function (window, document) {
    function parseDate(value) {
        const [y, m, d] = value.split('-').map(Number);
        return new Date(y, m - 1, d);
    }

    function formatDate(date) {
        try {
            return date.toLocaleDateString('ar-u-nu-latn', { day: 'numeric', month: 'long', year: 'numeric' });
        } catch (e) {
            return date.toISOString().slice(0, 10);
        }
    }

    function ageLabel(years) {
        if (years === 0) return 'أقل من عام';
        if (years === 1) return 'عام واحد';
        if (years === 2) return 'عامان';
        if (years >= 3 && years <= 10) return years + ' أعوام';
        return years + ' عاماً';
    }

    function ageFromBirthDate(birthDate) {
        const today = new Date();
        let age = today.getFullYear() - birthDate.getFullYear();
        const monthDiff = today.getMonth() - birthDate.getMonth();
        if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < birthDate.getDate())) {
            age--;
        }
        return age;
    }

    // عيد الميلاد القادم؛ todayCounts: هل يُحسب اليوم نفسه (كما في حساب الخادم لكل صفحة)
    function nextBirthday(birthDate, todayCounts) {
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const next = new Date(today.getFullYear(), birthDate.getMonth(), birthDate.getDate());
        if (next < today || (!todayCounts && next.getTime() === today.getTime())) {
            next.setFullYear(next.getFullYear() + 1);
        }
        return next;
    }

    // نفس قواعد normalizePhone() في includes/functions.php؛ تعيد نصاً فارغاً إن لم يكن الرقم صالحاً
    function normalizePhone(value) {
        const phone = latinDigits(value).replace(/[\s\-().\/\p{Cf}]+/gu, '').replace(/^00/, '+');
        return /^(\+[1-9][0-9]{6,14}|09[0-9]{8}|(?!09)[0-9]{6,15})$/.test(phone) ? phone : '';
    }

    function latinDigits(value) {
        return String(value).replace(/[٠-٩]/g, d => String(d.charCodeAt(0) - 0x0660));
    }

    const PHONE_ERROR = 'رقم الهاتف غير صالح: 10 أرقام تبدأ بـ 09، أو رقم أجنبي مع رمز الدولة مثل \u200E+4915123456789';

    // خانات الهاتف تقبل الأرقام و+ والفواصل بينها فقط (رقم منسوخ مثل "+49 151 2345678" مقبول)
    document.querySelectorAll('input[type="tel"]').forEach(input => {
        input.addEventListener('input', () => {
            const value = latinDigits(input.value).replace(/[^\d+\s\-()]/g, '');
            if (value !== input.value) input.value = value;
        });
    });

    const defaultFormatters = {
        gender: v => (v === 'male' ? 'ذكر' : v === 'female' ? 'أنثى' : ''),
        age: v => (v !== '' && !isNaN(parseInt(v, 10)) ? ageLabel(parseInt(v, 10)) : ''),
        date_of_birth: v => (v ? formatDate(parseDate(v)) : ''),
    };

    function init(form, options) {
        options = options || {};
        const formatters = Object.assign({}, defaultFormatters, options.formatters || {});

        function value(field) {
            const el = form.elements.namedItem(field);
            return el ? String(el.value || '').trim() : ''; // RadioNodeList.value = الخيار المحدد
        }

        function update() {
            document.querySelectorAll('[data-preview]').forEach(el => {
                const field = el.dataset.preview;
                const raw = value(field);
                const shown = formatters[field] ? formatters[field](raw) : raw;
                el.textContent = shown || el.dataset.empty || '';
                el.classList.toggle('is-empty', !shown);
                const row = el.closest('[data-preview-row]');
                if (row) row.hidden = !shown;
            });

            const gender = value('gender');
            document.querySelectorAll('[data-avatar]').forEach(el => { el.hidden = el.dataset.avatar !== gender; });

            if (options.onUpdate) options.onUpdate();
        }

        // ---------- الأزرار السريعة ----------
        document.querySelectorAll('[data-chips-for]').forEach(container => {
            const target = document.getElementById(container.dataset.chipsFor);
            const chips = container.querySelectorAll('button[data-term]');
            const sync = () => chips.forEach(chip => chip.classList.toggle('is-on', target.value.includes(chip.dataset.term)));

            chips.forEach(chip => {
                chip.addEventListener('click', () => {
                    const term = chip.dataset.term;
                    const current = target.value.trim();
                    if (!current.includes(term)) {
                        target.value = current ? current.replace(/[،,\s]+$/, '') + '، ' + term : term;
                        target.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                    target.focus();
                });
            });
            target.addEventListener('input', sync);
            sync();
        });

        // ---------- الأخطاء ----------
        function errorBox(el) {
            return document.getElementById(el.id + 'Error');
        }

        function setError(el, message) {
            el.classList.add('is-invalid');
            const box = errorBox(el);
            if (box) {
                box.textContent = message;
                box.hidden = false;
            }
        }

        function clearError(el) {
            el.classList.remove('is-invalid');
            const box = errorBox(el);
            if (box) box.hidden = true;
        }

        function onEdit(e) {
            clearError(e.target.closest('.edsm-seg') || e.target);
            update();
        }
        form.addEventListener('input', onEdit);
        form.addEventListener('change', onEdit);

        update();
        return { update, value, setError, clearError };
    }

    window.PatientForm = { init, normalizePhone, PHONE_ERROR, parseDate, formatDate, ageLabel, ageFromBirthDate, nextBirthday };
})(window, document);
