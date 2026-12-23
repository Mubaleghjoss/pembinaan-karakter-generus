<dialog id="desk-search" aria-labelledby="desk-search-label" data-endpoint="{{ route('desk.search', [], false) }}"
        class="pkg-panel p-4 text-gray-900 dark:text-white" style="width:min(36rem,94vw);max-height:80dvh;margin:8vh auto;overflow:auto">
    <form method="dialog" class="mb-2 flex items-center justify-between gap-2">
        <label for="desk-term" id="desk-search-label" class="font-bold">Cari orang atau agenda</label>
        <button class="btn-secondary" type="submit">Tutup</button>
    </form>
    <input autofocus type="search" id="desk-term" class="pkg-field w-full" autocomplete="off" maxlength="64" aria-controls="desk-matches">
    <p role="status" class="mt-2 text-sm">Ketik minimal dua karakter.</p>
    <div id="desk-matches"></div>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('desk-search');
    const field = dialog.querySelector('input');
    const status = dialog.querySelector('[role=status]');
    const results = document.getElementById('desk-matches');
    let timer, pending;
    function open() {
        if (!dialog.open) dialog.showModal();
        field.focus();
        field.select();
    }
    document.querySelectorAll('[data-desk-open]').forEach(button => button.addEventListener('click', open));
    document.addEventListener('keydown', event => {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k' && !event.altKey && !event.shiftKey) {
            event.preventDefault();
            open();
        }
    });
    dialog.addEventListener('keydown', event => {
        const links = [...results.querySelectorAll('a')];
        if (!links.length || event.isComposing) return;
        if (event.key === 'Enter' && event.target === field) {
            event.preventDefault();
            links[0].click();
        } else if (['ArrowDown','ArrowUp'].includes(event.key)) {
            event.preventDefault();
            const index = links.indexOf(event.target) + (event.key === 'ArrowDown' ? 1 : -1);
            (links[index] || field).focus();
        }
    });
    function reset() {
        clearTimeout(timer);
        pending?.abort();
        results.replaceChildren();
        status.textContent = 'Ketik minimal dua karakter.';
    }
    dialog.addEventListener('close', () => { field.value = ''; reset(); });
    field.addEventListener('input', () => {
        reset();
        const q = field.value.trim();
        if (q.length < 2) return;
        status.textContent = 'Mencari…';
        timer = setTimeout(async () => {
            const controller = pending = new AbortController();
            try {
                const response = await fetch(dialog.dataset.endpoint + '?' + new URLSearchParams({q}), {
                    signal: controller.signal, cache: 'no-store', headers: {Accept: 'application/json'}
                });
                if (!response.ok) throw new Error();
                const {groups} = await response.json();
                if (controller.signal.aborted) return;
                let count = 0;
                for (const [title, rows] of Object.entries(groups)) {
                    const heading = document.createElement('h3');
                    heading.className = 'mt-3 font-bold';
                    heading.textContent = title;
                    results.append(heading);
                    for (const row of rows) {
                        const link = document.createElement('a');
                        link.className = 'desk-link';
                        link.href = row.url;
                        link.textContent = row.label;
                        results.append(link);
                        count++;
                    }
                }
                status.textContent = count ? `${count} hasil · Gunakan tombol panah atau Tab.` : 'Tidak ada hasil.';
            } catch {
                if (!controller.signal.aborted) status.textContent = 'Pencarian gagal. Coba lagi.';
            }
        }, 300);
    });
})();
</script>
