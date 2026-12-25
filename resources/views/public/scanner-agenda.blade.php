<section id="agenda" class="pkg-panel-lg space-y-5 p-4 sm:p-6 {{ $publicScanMode === 'agenda' ? '' : 'hidden' }}"
         role="tabpanel" data-public-scan-panel="agenda" data-url="{{ url('/scan-presensi/agenda') }}"
         data-snapshot="{{ json_encode($agenda, JSON_THROW_ON_ERROR) }}">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-xl font-bold">Agenda presensi</h2>
        <span id="agenda-clock" class="text-sm tabular-nums"></span>
    </div>
    <div class="flex flex-wrap gap-3">
        <select id="agenda-view" aria-label="Tampilan agenda" class="pkg-field min-w-0 flex-1">
            <option value="upcoming">30 hari ke depan</option>
            <option value="month">Kalender bulanan</option>
        </select>
        <select id="agenda-filter" aria-label="Jenis kegiatan" class="pkg-field min-w-0 flex-1">
            <option value="">Semua kegiatan</option>
            <option value="kbm">KBM</option>
            <option value="pkg_monthly">PKG bulanan</option>
            <option value="extra_activity">Kegiatan tambahan</option>
        </select>
    </div>
    <div id="agenda-calendar" class="hidden space-y-3">
        <div class="flex items-center justify-between gap-2">
            <button id="agenda-prev" class="btn-secondary disabled:opacity-40" type="button" aria-label="Bulan sebelumnya">&larr;</button>
            <strong id="agenda-month"></strong>
            <button id="agenda-next" class="btn-secondary disabled:opacity-40" type="button" aria-label="Bulan berikutnya">&rarr;</button>
        </div>
        <div class="grid grid-cols-7 gap-1 text-center text-xs font-bold">
            @foreach(['Sen','Sel','Rab','Kam','Jum','Sab','Min'] as $day)
                <span>{{ $day }}</span>
            @endforeach
        </div>
        <div id="agenda-days" class="grid grid-cols-7 gap-1 text-sm"></div>
        <button id="agenda-clear" type="button" class="pkg-tab-link text-sm">Semua tanggal</button>
    </div>
    <p role="status" id="agenda-status" class="text-sm"></p>
    <div id="agenda-list" class="grid gap-4 sm:grid-cols-2"></div>
    <template id="agenda-card">
        <article class="pkg-card min-w-0 space-y-2 break-words p-4 text-sm">
            <p class="font-semibold" data-date></p>
            <h3 class="text-lg font-bold" data-title></h3>
            <p data-hours></p>
            <p data-methods></p>
            <p class="font-semibold tabular-nums" data-countdown></p>
            <button class="btn-primary hidden w-full" type="button">Pilih untuk presensi</button>
        </article>
    </template>
</section>
