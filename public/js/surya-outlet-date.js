(() => {
    'use strict';
    let currentInput, dispose;
    function init() {
    const input = document.getElementById('sales-cutoff');
    if (input === currentInput) return;
    dispose?.();
    currentInput = input;
    if (!input) return;
    const events = new AbortController();
    let picker;
    dispose = () => {
        events.abort();
        picker?.destroy();
    };
    const parse = value => { const [y,m,d = 1] = value.split('-').map(Number); return new Date(y,m-1,d,12); };
    const iso = date => [date.getFullYear(),String(date.getMonth()+1).padStart(2,'0')].join('-');
    const caption = document.querySelector('[data-period-caption]');
    const updateCaption = date => {
        if (!date || !caption) return;
        const today = parse(input.max);
        const lastDay = new Date(date.getFullYear(),date.getMonth()+1,0).getDate();
        const closed = input.type === 'month' ? date < new Date(today.getFullYear(),today.getMonth(),1) : date.getDate() === lastDay && date < new Date(today.getFullYear(),today.getMonth(),1);
        caption.textContent = closed
            ? 'Bulan penuh · ' + new Intl.DateTimeFormat('id-ID',{month:'long',year:'numeric'}).format(date)
            : 'MTD 1–' + new Intl.DateTimeFormat('id-ID',{day:'numeric',month:'long',year:'numeric'}).format(date);
    };
    if (input.type === 'month') {
        const submitPeriod = () => input.form?.requestSubmit ? input.form.requestSubmit() : input.form?.submit();
        document.querySelector('[data-open-outlet-date]')?.addEventListener('click', () => input.showPicker ? input.showPicker() : input.focus());
        document.querySelectorAll('.insight-mode-switch a').forEach(link => link.addEventListener('click', () => {
            const url = new URL(link.href, location.href);
            if (input.value) {
                url.searchParams.set('period_month', input.value);
                url.searchParams.delete('sales_cutoff');
            }
            link.href = url.toString();
        }));
        document.querySelectorAll('[data-period-preset]').forEach(button => button.addEventListener('click', () => {
            const today = parse(input.max);
            const date = button.dataset.periodPreset === 'latest' ? today : new Date(today.getFullYear(),today.getMonth()-1,1,12);
            input.value = iso(date);
            updateCaption(date);
            submitPeriod();
        }));
        input.addEventListener('change', () => { if (input.value) { updateCaption(parse(input.value)); submitPeriod(); } });
        return;
    }
    const display = document.getElementById('sales-cutoff-display');
    const monthPicker = document.querySelector('[data-month-picker]');
    if (input.type === 'hidden' && display && monthPicker) {
        const monthNames = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
        const submitPeriod = () => input.form?.requestSubmit ? input.form.requestSubmit() : input.form?.submit();
        let year = Number(input.value.slice(0,4));
        const max = input.dataset.max || new Date().toISOString().slice(0,7);
        const render = () => {
            monthPicker.innerHTML = `<div class="month-picker-head"><button type="button" data-month-prev aria-label="Tahun sebelumnya">‹</button><strong>${year}</strong><button type="button" data-month-next aria-label="Tahun berikutnya">›</button></div><div class="month-picker-grid"></div>`;
            const grid = monthPicker.querySelector('.month-picker-grid');
            monthNames.forEach((name, index) => { const value = `${year}-${String(index + 1).padStart(2,'0')}`; const button = document.createElement('button'); button.type='button'; button.textContent=name; button.dataset.month=value; button.className=value===input.value?'selected':''; button.disabled=value>max; button.addEventListener('click',()=>{ input.value=value; display.value=`${name} ${year}`; monthPicker.hidden=true; submitPeriod(); }); grid.appendChild(button); });
            monthPicker.querySelector('[data-month-prev]').addEventListener('click',()=>{year--;render();});
            monthPicker.querySelector('[data-month-next]').addEventListener('click',()=>{if(`${year+1}-01`<=max){year++;render();}});
        };
        const toggle = input.form.querySelector('[data-open-outlet-date]');
        const close = () => {
            monthPicker.hidden = true;
            toggle?.setAttribute('aria-expanded', 'false');
        };
        const open = () => {
            year = Number(input.value.slice(0,4));
            render();
            monthPicker.hidden = false;
            toggle?.setAttribute('aria-expanded', 'true');
            monthPicker.querySelector('.selected')?.focus({preventScroll:true});
        };
        toggle?.addEventListener('click', () => monthPicker.hidden ? open() : close());
        display.addEventListener('click', open);
        input.form.querySelectorAll('[data-period-preset]').forEach(button => {
            button.addEventListener('click', () => {
                const latest = parse(max);
                input.value = button.dataset.periodPreset === 'latest'
                    ? max
                    : iso(new Date(latest.getFullYear(), latest.getMonth() - 1, 1, 12));
                close();
                submitPeriod();
            });
        });
        document.addEventListener('click', event => {
            if (!event.target.closest('.outlet-date-control')) close();
        }, {signal: events.signal});
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !monthPicker.hidden) {
                close();
                toggle?.focus();
            }
        }, {signal: events.signal});
        return;
    }
    if (typeof window.flatpickr === 'function') {
        picker = window.flatpickr(input, {
            locale: window.flatpickr.l10ns.id,
            dateFormat: 'Y-m-d', altInput: true, altFormat: 'j F Y', ariaDateFormat: 'j F Y',
            maxDate: input.max, disableMobile: true, position: 'auto right',
            onReady: (_, __, instance) => {
                instance.calendarContainer.classList.add('outlet-date-calendar');
                instance.currentYearElement.setAttribute('aria-label','Tahun');
                instance.monthsDropdownContainer?.setAttribute('aria-label','Bulan');
                instance.altInput.id = 'sales-cutoff-display';
                instance.altInput.setAttribute('aria-label','Tanggal cutoff laporan');
                instance.altInput.setAttribute('aria-describedby','outlet-period-caption');
                document.querySelector('label[for="sales-cutoff"]').htmlFor = instance.altInput.id;
                instance.altInput.setAttribute('inputmode','none');
            },
            onChange: dates => updateCaption(dates[0]),
        });
    }
    document.querySelector('[data-open-outlet-date]')?.addEventListener('click', () => {
        if (picker) picker.open();
        else if (input.showPicker) input.showPicker();
        else input.focus();
    });
    document.querySelectorAll('[data-period-preset]').forEach(button => button.addEventListener('click', () => {
        const today = parse(input.max);
        const date = button.dataset.periodPreset === 'latest' ? parse(input.dataset.latest) : new Date(today.getFullYear(),today.getMonth(),0,12);
        if (picker) picker.setDate(date,true);
        else { input.value = iso(date); updateCaption(date); }
    }));
    input.addEventListener('change', () => { if (input.value) updateCaption(parse(input.value)); });
    window.addEventListener('scroll', event => {
        if (picker?.isOpen && !picker.calendarContainer.contains(event.target)) picker.close();
    }, {passive:true,capture:true,signal:events.signal});
    }
    window.addEventListener('surya:outlet-tab-loaded', init);
    init();
})();
