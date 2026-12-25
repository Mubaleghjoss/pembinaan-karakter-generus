export const keyOf = event => [event.event_source, event.event_id, event.event_version].join(':');
export const live = (event, now) => now >= event.open && now <= event.close;

export function selection(events, now, choice) {
    const active = events.filter(event => live(event, now) && event.methods.length);
    const selected = active.length === 1 ? active[0] : active.find(event => keyOf(event) === choice);
    return { active, selected };
}

// null blocks the scan. Only an empty active set permits the unscoped legacy body.
export function selector({ active, selected }, method) {
    if (!active.length) return {};
    if (!selected?.methods.includes(method)) return null;
    const { event_source, event_id, event_version } = selected;
    if (!['activity', 'kbm'].includes(event_source) || !event_id || !/^[a-f0-9]{64}$/.test(event_version)) return null;
    return { event_source, event_id, event_version };
}

export function countdown(event, now) {
    if (now > event.close) return 'Ditutup';
    const early = now < event.open;
    const seconds = Math.ceil(((early ? event.open : event.close) - now) / 1000);
    const time = [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60]
        .map(n => String(n).padStart(2, '0')).join(':');
    if (early) return `Dibuka dalam ${time}`;
    const status = now >= event.cutoff + 1000 ? 'Terlambat' : 'Tepat waktu';
    return `Aktif · ${status} · Ditutup dalam ${time}`;
}

export function receipt(data) {
    const row = data.student || data.pamong;
    const masked = /^\p{L}?\*{3}$/u.test(row?.nama) ? row.nama : '';
    const status = ['hadir', 'terlambat', 'checkout'].includes(row?.status) ? row.status : '';
    return [masked, status === 'checkout' ? 'Jam keluar tercatat' : status,
        /^\d{2}:\d{2}$/.test(row?.jam) ? `${row.jam} WIB` : ''].filter(Boolean).join(' · ') || 'Presensi berhasil dicatat.';
}

export function failure(status) {
    if (status === 409) return 'Jadwal berubah atau presensi sudah tercatat. Periksa kegiatan sebelum memindai ulang.';
    if (status === 419) return 'Sesi berakhir. Muat ulang halaman.';
    if (status === 429) return 'Terlalu banyak percobaan. Tunggu sebentar.';
    return 'Presensi gagal. Periksa jadwal, identitas, serta lokasi untuk scan wajah.';
}
