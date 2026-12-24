// البحث الفوري في القوائم: تتحدّث النتائج أثناء الكتابة بدون إعادة تحميل الصفحة، فلا ينقطع التركيز ولا الكتابة.
//
//   <form method="GET"> … <input name="search" data-live-search> … </form>   داخل عنصر position: relative
//   <div data-live-region="list"> … </div>      كل جزء يتغيّر مع البحث (القائمة، الترقيم، روابط التصفية)
//   <span data-hl> … </span>                    نص تُلوَّن فيه الكلمات المطابقة
//
// تُطلب الصفحة نفسها بمعاملات النموذج، وتُستبدل الأجزاء التي تحمل الاسم نفسه، ويُحدَّث عنوان الصفحة
// ليبقى البحث عند التحديث أو الرجوع. قوائم <select> في النموذج نفسه تُطبَّق مباشرة عند تغييرها.
// يعتمد على assets/js/patient-search.js (التطبيع والتلوين)، ويُحمَّل بعد أي مستمع submit خاص بالصفحة.
(function (document) {
    const DELAY = 250;

    const style = document.createElement('style');
    style.textContent =
        'button.live-search-clear.live-search-clear{position:absolute;top:0;bottom:0;left:0;right:auto;width:38px;border:0;background:none;color:#94A3B8;cursor:pointer;}' +
        'button.live-search-clear.live-search-clear:hover{color:#DC2626;}' +
        '[data-live-region]{transition:opacity .15s;}' +
        '[data-live-region].is-loading{opacity:.5;transition-delay:.2s;}'; // الرد السريع لا يُومض القائمة
    document.head.appendChild(style);

    const regions = (root = document) => Array.from(root.querySelectorAll('[data-live-region]'));

    function attach(input) {
        const form = input.form;
        let timer, request;

        input.autocomplete = 'off';
        input.style.paddingLeft = '38px';
        const clearBtn = document.createElement('button');
        clearBtn.type = 'button';
        clearBtn.className = 'live-search-clear';
        clearBtn.title = 'مسح البحث';
        clearBtn.setAttribute('aria-label', clearBtn.title);
        clearBtn.innerHTML = '<i class="fas fa-times"></i>';
        input.after(clearBtn);

        function decorate() {
            clearBtn.hidden = !input.value;
            const words = PatientSearch.words(input.value);
            document.querySelectorAll('[data-live-region] [data-hl]').forEach(el => PatientSearch.highlight(el, words));
        }

        function setLoading(loading) {
            clearBtn.firstElementChild.className = loading ? 'fas fa-spinner fa-spin' : 'fas fa-times';
            regions().forEach(region => region.classList.toggle('is-loading', loading));
        }

        function url() {
            const params = new URLSearchParams();
            new FormData(form).forEach((value, key) => { if (String(value).trim() !== '') params.append(key, String(value).trim()); });
            const query = params.toString();
            return location.pathname + (query ? '?' + query : '');
        }

        async function search() {
            clearTimeout(timer);
            request?.abort();
            const current = request = new AbortController();
            const target = url();
            setLoading(true);
            try {
                const response = await fetch(target, { signal: current.signal, credentials: 'same-origin' });
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const updates = regions().map(region => [region, page.querySelector(`[data-live-region="${region.dataset.liveRegion}"]`)]);
                // انتهت الجلسة أو حدث خطأ في الخادم: تُفتح الصفحة كاملة لتظهر رسالتها
                if (!response.ok || !updates.length || updates.some(([, fresh]) => !fresh)) {
                    location.href = target;
                    return;
                }
                updates.forEach(([region, fresh]) => {
                    fresh.querySelectorAll('.fade-in').forEach(el => el.classList.remove('fade-in'));
                    region.replaceChildren(...fresh.childNodes);
                });
                history.replaceState(null, '', target);
                decorate();
                setLoading(false);
            } catch (error) {
                if (error.name !== 'AbortError') location.href = target;
            }
        }

        input.addEventListener('input', () => {
            clearBtn.hidden = !input.value;
            clearTimeout(timer);
            timer = setTimeout(() => form.requestSubmit(), DELAY);
        });
        input.addEventListener('keydown', e => {
            if (e.key === 'Escape' && input.value) { e.preventDefault(); clear(); }
        });
        clearBtn.addEventListener('click', () => clear());
        form.addEventListener('change', e => { if (e.target.matches('select')) form.requestSubmit(); });
        form.addEventListener('submit', e => { e.preventDefault(); search(); });

        function clear() {
            input.value = '';
            input.focus();
            form.requestSubmit();
        }

        decorate();
    }

    document.querySelectorAll('input[data-live-search]').forEach(attach);
})(document);
