import { countdown, keyOf, live, selection, selector } from './public-event.mjs';

const byId = id => document.getElementById(id);
const format = options => new Intl.DateTimeFormat('id-ID', { timeZone: 'Asia/Jakarta', ...options });
const clock = format({ hour: '2-digit', minute: '2-digit' });
const fullDate = format({ weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
const monthName = format({ month: 'long', year: 'numeric' });
const labels = { kbm: 'KBM', pkg_monthly: 'PKG bulanan', extra_activity: 'Kegiatan tambahan' };
const hours = event => `${clock.format(event.start)}–${clock.format(event.end)} WIB`;
const methods = event => event.methods.map(method => method === 'qr' ? 'QR' : 'Wajah').join(' / ') || 'Melalui petugas';
const dayWib = ms => new Date(ms + 7 * 3600000).toISOString().slice(0, 10);

export function mountAgenda(currentMode) {
    const root = byId('agenda');
    if (!root) return;
    const view = byId('agenda-view');
    const filter = byId('agenda-filter');
    const picker = byId('live-event');
    const tabs = document.querySelector('[data-public-scan-mode-root]');
    const controls = byId('scan-controls');
    let snapshot = JSON.parse(root.dataset.snapshot);
    let reference = performance.getEntriesByType('navigation')[0]?.responseStart || performance.now();
    let requestedMonth = null;
    let date = '';
    let choice = '';
    let lastState;
    let request;
    let cards = [];
    let pending = false;
    let failed = false;
    const now = () => snapshot.server_ms + performance.now() - reference;
    const state = () => selection(snapshot.events, now(), choice);
    const stale = () => performance.now() - reference > 90000;

    function stop() {
        window.stopScanning();
        window.stopFaceAttendance?.();
        window.clearScannerMessages();
    }

    function syncScanner() {
        const { active, selected } = state();
        if (active.length < 2 || !active.some(event => keyOf(event) === choice)) choice = '';
        const signature = JSON.stringify([active.map(keyOf), selected && keyOf(selected), stale()]);
        if (signature !== lastState) {
            if (lastState !== undefined) stop();
            lastState = signature;
            const legacy = !active.length;
            picker.replaceChildren(new Option(legacy ? 'Jadwal reguler' : 'Pilih kegiatan aktif', ''));
            for (const event of active) picker.add(new Option(`${event.title} · ${hours(event)} · ${methods(event)}`, keyOf(event)));
            picker.value = selected ? keyOf(selected) : '';
            picker.disabled = active.length < 2;
            byId('legacy-schedules').classList.toggle('hidden', !legacy);
            controls.disabled = stale() || (!legacy && !selected);
            const allowed = selected?.methods ?? (legacy ? ['qr', 'face'] : []);
            document.querySelectorAll('[data-scanner-mode-button]').forEach(button => {
                button.disabled = !allowed.includes(button.dataset.scannerModeButton);
            });
            if (allowed.length && !allowed.includes(currentMode())) window.showScannerMode(allowed[0]);
            document.querySelectorAll('[data-scanner-panel]').forEach(panel => {
                panel.classList.toggle('hidden', controls.disabled || panel.dataset.scannerPanel !== currentMode());
            });
            byId('live-status').textContent = stale() ? 'Jadwal belum tersambung. Menunggu pembaruan…'
                : selected ? `${selected.title} · ${methods(selected)}`
                : legacy ? 'Tidak ada kegiatan khusus yang dapat dipindai. Periksa jadwal reguler di bawah.'
                : 'Pilih satu kegiatan sebelum memindai.';
        }
        const next = snapshot.events.filter(event => event.open > now() && event.methods.length)
            .sort((a, b) => a.open - b.open)[0];
        byId('live-countdown').textContent = stale() ? '' : selected ? countdown(selected, now())
            : !active.length && next ? `${next.title} · ${countdown(next, now())}` : '';
    }

    window.publicScanSelector = method => {
        if (stale() || byId('presence').classList.contains('hidden') || currentMode() !== method) return null;
        return selector(state(), method);
    };

    function calendar(events) {
        const month = snapshot.month;
        byId('agenda-month').textContent = monthName.format(new Date(`${month}-01T00:00:00Z`));
        byId('agenda-prev').disabled = pending || month <= snapshot.min;
        byId('agenda-next').disabled = pending || month >= snapshot.max;
        const grid = byId('agenda-days');
        grid.replaceChildren();
        const first = new Date(`${month}-01T00:00:00Z`);
        for (let i = 0; i < (first.getUTCDay() + 6) % 7; i++) grid.append(document.createElement('span'));
        const days = new Set(events.map(event => event.date));
        for (let d = new Date(first); d.getUTCMonth() === first.getUTCMonth(); d.setUTCDate(d.getUTCDate() + 1)) {
            const value = d.toISOString().slice(0, 10);
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'min-h-11 rounded-lg hover:underline';
            if (days.has(value)) button.className += ' bg-emerald-100 font-bold text-emerald-900 dark:bg-emerald-900 dark:text-emerald-100';
            button.textContent = String(d.getUTCDate());
            button.setAttribute('aria-label', fullDate.format(d) + (days.has(value) ? ', ada kegiatan' : ''));
            button.setAttribute('aria-pressed', String(date === value));
            if (value === dayWib(now())) button.setAttribute('aria-current', 'date');
            button.onclick = () => {
                date = date === value ? '' : value;
                draw();
                grid.querySelector(`[aria-label="${button.getAttribute('aria-label')}"]`)?.focus();
            };
            grid.append(button);
        }
    }

    function draw() {
        const monthly = view.value === 'month';
        const events = snapshot.events.filter(event => (!filter.value || filter.value === event.type)
            && (monthly ? event.date.startsWith(snapshot.month) : event.close >= now()));
        byId('agenda-calendar').classList.toggle('hidden', !monthly);
        if (monthly) calendar(events);
        const list = byId('agenda-list');
        list.replaceChildren();
        cards = [];
        for (const event of events) {
            if (date && date !== event.date) continue;
            const card = byId('agenda-card').content.firstElementChild.cloneNode(true);
            card.querySelector('[data-date]').textContent = `${labels[event.type]} · ${fullDate.format(event.start)}`;
            card.querySelector('[data-title]').textContent = event.title;
            card.querySelector('[data-hours]').textContent = `${hours(event)} · Presensi ${clock.format(event.open)}–${clock.format(event.close)} WIB`;
            card.querySelector('[data-methods]').textContent = `${methods(event)} · Batas tepat waktu ${clock.format(event.cutoff)} WIB`;
            const button = card.querySelector('button');
            button.onclick = () => {
                if (!live(event, now()) || stale()) return;
                choice = keyOf(event);
                syncScanner();
                tabs.querySelector('[data-public-scan-mode="presence"]').click();
                byId('presence').scrollIntoView();
            };
            cards.push({ event, button, label: card.querySelector('[data-countdown]') });
            list.append(card);
        }
        byId('agenda-status').textContent = failed ? 'Gagal memperbarui agenda. Mencoba lagi secara otomatis…'
            : pending ? 'Memuat agenda…' : `${date ? fullDate.format(new Date(date)) + ' · ' : ''}${cards.length ? `${cards.length} kegiatan` : 'Belum ada kegiatan.'}`;
        tick();
    }

    function tick() {
        const time = now();
        syncScanner();
        byId('agenda-clock').textContent = `${clock.format(time)} WIB`;
        for (const { event, button, label } of cards) {
            label.textContent = countdown(event, time);
            button.classList.toggle('hidden', stale() || !live(event, time) || !event.methods.length);
        }
    }

    async function refresh(month = requestedMonth) {
        request?.abort();
        const controller = new AbortController();
        request = controller;
        const url = new URL(root.dataset.url);
        if (month) url.searchParams.set('month', month);
        pending = pending || month !== requestedMonth;
        requestedMonth = month;
        try {
            const response = await fetch(url, { cache: 'no-store', signal: controller.signal, headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error();
            const data = await response.json();
            if (controller.signal.aborted) return;
            const unchanged = !failed && !pending
                && (view.value === 'month' || cards.every(({ event }) => event.close >= data.server_ms))
                && snapshot.month === data.month && dayWib(snapshot.server_ms) === dayWib(data.server_ms)
                && JSON.stringify(snapshot.events) === JSON.stringify(data.events);
            snapshot = data;
            reference = performance.now();
            failed = false;
            if (unchanged) return;
        } catch {
            if (controller.signal.aborted) return;
            failed = true;
        }
        pending = false;
        draw();
    }

    picker.onchange = () => { choice = picker.value; syncScanner(); };
    filter.onchange = draw;
    byId('agenda-clear').onclick = () => { date = ''; draw(); };
    view.onchange = () => {
        date = '';
        refresh(view.value === 'month' ? dayWib(now()).slice(0, 7) : null);
        draw();
    };
    for (const [id, delta] of [['agenda-prev', -1], ['agenda-next', 1]]) {
        byId(id).onclick = () => {
            const d = new Date(`${snapshot.month}-01T00:00:00Z`);
            d.setUTCMonth(d.getUTCMonth() + delta);
            date = '';
            refresh(d.toISOString().slice(0, 7));
            draw();
        };
    }
    tabs.addEventListener('click', e => {
        const tab = e.target.closest('[data-public-scan-mode]');
        if (!tab) return;
        if (tab.dataset.publicScanMode !== 'presence') stop();
        // When Quran scanning is disabled its tab script is absent.
        if (tabs.dataset.modeReady !== 'true') {
            e.preventDefault();
            tabs.querySelectorAll('a').forEach(a => a.setAttribute('aria-selected', String(a === tab)));
            document.querySelectorAll('[data-public-scan-panel]').forEach(panel => {
                panel.classList.toggle('hidden', panel.dataset.publicScanPanel !== tab.dataset.publicScanMode);
            });
            history.replaceState({}, '', tab.href);
        }
    });
    window.addEventListener('pagehide', stop);
    window.addEventListener('pageshow', event => { if (event.persisted) refresh(); });
    document.addEventListener('visibilitychange', () => { if (document.hidden) stop(); else refresh(); });
    window.addEventListener('public-scan-conflict', () => refresh());
    setInterval(() => { if (!document.hidden) refresh(); }, 30000);
    setInterval(() => { if (!document.hidden) tick(); }, 1000);
    draw();
}
