<section class="pkg-card-soft space-y-3 p-3" id="cakupan">
    <h3 class="font-bold">Cakupan kurikulum · {{ $coverage['meeting_days'] }} hari belajar</h3>
    <p>{{ $coverage['schedule_ready'] ? 'Jadwal tersusun saat pratinjau dibuat.' : 'Jadwal belum siap. Periksa kendala di bawah.' }}
        {{ $coverage['needs_review'] ? 'Tinjau catatan materi per kelas.' : 'Tidak ada catatan struktur materi.' }}</p>
    <details>
        <summary class="cursor-pointer underline">Cara membaca cakupan</summary>
        <p>Terisi/tersedia dihitung per kelas asal dan pos, bukan jumlah rombel. Beberapa bagian bisa berbagi satu pertemuan. Pertemuan tanpa target dapat dipakai untuk latihan.</p>
    </details>
    <p>Rujukan manual belum diverifikasi. Jeda atau pengulangan bisa disengaja. Cocokkan dengan sumber asli sebelum mengubah draf; bila belum ada sumber, biarkan kosong.</p>
    <a class="inline-block underline" href="{{ route('materi-targets.index') }}">Periksa target aktif, kelas dan semester</a>
    @foreach($coverage['grades'] as $grade)
        @php($reviewCount = collect($grade['positions'])->filter(fn ($pos) => !$pos['meetings'] || !$pos['targets'] || $pos['requires_sharing'] || $pos['issues'])->count())
        <details class="pkg-card space-y-2 p-3" @if($reviewCount) open @endif>
            <summary class="cursor-pointer font-semibold">
                {{ strtoupper(str_replace('_', ' ', $grade['grade'])) }} · {{ $reviewCount ? $reviewCount.' pos perlu ditinjau' : 'Lihat rincian pos' }}
            </summary>
        <div class="grid gap-2 lg:grid-cols-3">
            @foreach($grade['positions'] as $position)
                <div class="pkg-card-soft min-w-0 space-y-2 p-3 text-sm">
                    <strong>{{ $labels[$position['pos']] }}</strong>
                    <p>{{ $position['assigned_meetings'] }}/{{ $position['meetings'] }} pertemuan · {{ $position['minutes'] }} menit tersedia</p>
                    <p>{{ $position['targets'] }} target · {{ $position['parts'] }} bagian</p>
                    @if(!$position['meetings'])
                        <p>Belum ada alokasi. Periksa kalender semester.</p>
                    @elseif(!$position['targets'])
                        <p>Belum ada target bernilai. Periksa target aktif lalu susun ulang.</p>
                    @elseif($position['requires_sharing'])
                        <p>Bagian melebihi jumlah pertemuan. Tinjau beban per sesi.</p>
                    @endif
                    @if($position['issues'])
                        <details>
                            <summary class="cursor-pointer font-semibold">Tinjau {{ count($position['issues']) }} catatan</summary>
                            <ul class="space-y-2">
                                @foreach($position['issues'] as $issue)
                                    <li>
                                        {{ ['missing_reference'=>'Rujukan belum lengkap', 'missing_metadata'=>'Identitas target belum lengkap', 'gap'=>'Jeda nomor', 'duplicate'=>'Rentang sama', 'overlap'=>'Rentang beririsan'][$issue['code']] }}
                                        @isset($issue['from']) {{ $issue['from'] }}–{{ $issue['to'] }} @endisset
                                        <a class="underline" href="#target-{{ $issue['target'] }}">Buka {{ $issue['title'] ?: 'target' }}</a>
                                        @isset($issue['related'])
                                            · <a class="underline" href="#target-{{ $issue['related'] }}">Bandingkan</a>
                                        @endisset
                                    </li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </div>
            @endforeach
        </div>
        </details>
    @endforeach
</section>
