// خانات المبالغ: <input type="text" inputmode="decimal" data-money> تُظهر فاصلة الآلاف أثناء الكتابة (1,500,000).
// تُرسل القيمة إلى الخادم بفواصلها، ويزيلها parseMoney() في includes/functions.php
//
//   MoneyInput.value(input)  // القيمة رقماً، أو NaN إذا كانت الخانة فارغة أو غير صالحة
(function (window, document) {
    const DECIMALS = 2;

    // أرقام لاتينية ونقطة عشرية واحدة فقط
    function clean(text) {
        const plain = String(text ?? '')
            .replace(/[٠-٩]/g, d => String(d.charCodeAt(0) - 0x0660))
            .replace(/٫/g, '.')
            .replace(/[^\d.]/g, '');
        const [whole, ...rest] = plain.split('.');
        return rest.length ? whole + '.' + rest.join('').slice(0, DECIMALS) : whole;
    }

    function format(text) {
        const [whole, fraction] = clean(text).split('.');
        const grouped = whole.replace(/^0+(?=\d)/, '').replace(/\B(?=(\d{3})+$)/g, ',');
        return fraction === undefined ? grouped : (grouped || '0') + '.' + fraction;
    }

    function value(input) {
        return parseFloat(clean(input.value));
    }

    // بعد إعادة التنسيق يبقى المؤشر بعد الرقم نفسه الذي كان بعده
    function reformat(input) {
        const tail = clean(input.value.slice(input.selectionStart)).length;
        input.value = format(input.value);
        let caret = input.value.length;
        for (let left = tail; left > 0 && caret > 0; caret--) {
            if (input.value[caret - 1] !== ',') left--;
        }
        input.setSelectionRange(caret, caret);
    }

    // 1500000.00 و 1,500. تُعرض بدون كسور فارغة
    function tidy(input) {
        input.value = format(input.value).replace(/\.0*$/, '');
    }

    function attach(input) {
        tidy(input);
        input.addEventListener('input', () => reformat(input));
        input.addEventListener('blur', () => tidy(input));
        // الحذف عند الفاصلة يحذف الرقم المجاور لها، لا الفاصلة وحدها
        input.addEventListener('keydown', e => {
            const at = input.selectionStart;
            if (at !== input.selectionEnd) return;
            if (e.key === 'Backspace' && input.value[at - 1] === ',') input.setSelectionRange(at - 1, at - 1);
            if (e.key === 'Delete' && input.value[at] === ',') input.setSelectionRange(at + 1, at + 1);
        });
    }

    document.querySelectorAll('input[data-money]').forEach(attach);
    window.MoneyInput = { attach, format, value };
})(window, document);
