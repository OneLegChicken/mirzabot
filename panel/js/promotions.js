(() => {
    const fa = document.querySelector('[data-club]').lang === 'fa';
    const message = fa ? 'انتخاب‌ها را بررسی و دوباره تلاش کنید' : 'Check the selections and retry';
    const forms = new Set(Array.from(document.querySelectorAll('[data-picker]'), el => el.closest('form')));
    for (const form of forms) {
        const boxes = Object.fromEntries(Array.from(form.querySelectorAll('[data-picker]'), box => [box.dataset.picker, box]));
        const select = kind => boxes[kind].querySelector('select');
        const preview = form.elements.action.value === 'promo_preview';
        const result = form.parentElement.querySelector('[data-price]');
        const jobs = {};
        // Never send password or OTP fields to the lookup endpoint.
        function request(key, action, params, render, fail) {
            jobs[key]?.abort();
            const job = jobs[key] = new AbortController();
            const body = new URLSearchParams({action, _csrf: form.elements._csrf.value, ...params});
            fetch('settings.php?tab=promotions', {method:'POST', body, signal:job.signal})
                .then(r => { if (!r.ok) throw Error(); return r.json(); })
                .then(data => { if (!job.signal.aborted) render(data); })
                .catch(() => { if (!job.signal.aborted) fail(); });
        }
        function price() {
            if (!preview) return;
            jobs.price?.abort();
            result.textContent = '';
            if (!form.checkValidity()) return;
            const params = {};
            for (const key of ['uid','server','sku','at','operation','campaign']) params[key] = form.elements[key].value;
            result.textContent = '…';
            request('price','promo_quote',params,data => result.textContent = data.price,() => result.textContent = message);
        }
        function search(kind) {
            const box = boxes[kind], input = box.querySelector('input'), list = select(kind), hint = box.querySelector('small');
            jobs[kind]?.abort();
            clearTimeout(box.timer);
            list.length = 1;
            list.value = '';
            hint.textContent = '';
            if (kind !== 'product') {
                boxes.product.querySelector('input').value = '';
                search('product');
            }
            price();
            if (kind === 'product' && preview && (!select('user').value || !select('server').value)) {
                hint.textContent = fa ? 'ابتدا کاربر و سرور را انتخاب کنید' : 'Choose customer and server first';
                return;
            }
            hint.textContent = '…';
            box.timer = setTimeout(() => {
                request(kind,'promo_options',{kind,q:input.value,uid:select('user').value,server:select('server').value},rows => {
                    for (const row of rows) list.add(new Option(row.label + (kind === 'user' ? '' : ' · ' + row.id),row.id));
                    hint.textContent = !rows.length ? (fa?'موردی پیدا نشد':'No matches') :
                        rows.length === 50 ? (fa?'۵۰ نتیجه اول · دقیق‌تر جست‌وجو کنید':'First 50 matches · refine search') : '';
                },() => hint.textContent = message);
            },230);
        }
        for (const [kind,box] of Object.entries(boxes)) {
            box.querySelector('input').addEventListener('keydown',e => {
                if (e.key === 'Enter') { e.preventDefault(); select(kind).focus(); }
            });
            box.querySelector('input').addEventListener('input',() => search(kind));
            select(kind).addEventListener('change',() => {
                if (kind !== 'product') {
                    boxes.product.querySelector('input').value = '';
                    search('product');
                } else price();
            });
        }
        if (preview) {
            form.addEventListener('submit',e => { e.preventDefault(); price(); });
            for (const key of ['operation','campaign','at']) form.elements[key].addEventListener('change',price);
        } else {
            form.addEventListener('submit',e => {
                for (const [kind,box] of Object.entries(boxes)) {
                    if (box.querySelector('input').value && !select(kind).value) {
                        e.preventDefault();
                        box.querySelector('small').textContent = fa?'انتخاب کنید یا متن جست‌وجو را پاک کنید':'Select a result or clear the search';
                        select(kind).focus();
                        break;
                    }
                }
            });
        }
        search('user');
        search('server');
    }
})();
