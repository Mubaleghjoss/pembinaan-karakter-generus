@extends('layouts.app')
@section('title', 'Pusat laporan operasional')
@push('styles')
<style>
.desk-reports{min-width:0;overflow-wrap:anywhere}.desk-reports .tools{display:flex;flex-wrap:wrap;align-items:center;gap:.75rem;margin-block:.75rem}.desk-reports .cards{display:grid;gap:.75rem;grid-template-columns:repeat(auto-fit,minmax(min(100%,15rem),1fr));margin-block:1rem}.desk-reports .cards a{display:grid;gap:.4rem;padding:1rem}.desk-reports a[aria-current]{outline:2px solid currentColor}.desk-reports a:focus-visible{outline:3px dashed currentColor;outline-offset:3px}.desk-reports table{width:100%;text-align:left}.desk-reports :is(th,td){padding:.75rem .5rem;border-bottom:1px solid #8095aa55}.desk-reports td a,.desk-reports .jump{text-decoration:underline;text-underline-offset:3px;display:inline-block;padding:.35rem}.desk-reports #rincian{scroll-margin-top:6rem}
@media(max-width:850px){.desk-reports :is(table,tbody,tr){display:block}.desk-reports thead{position:absolute;clip-path:inset(50%);width:1px;height:1px;overflow:hidden}.desk-reports tr{border:1px solid #8095aa66;border-radius:.75rem;margin-bottom:1rem}.desk-reports td{display:grid;grid-template-columns:40% 1fr;gap:.5rem}.desk-reports td:before{content:attr(data-label);font-weight:600}.desk-reports td:last-child{border:0}}
</style>
@endpush
@section('content')
<div class="desk-reports">
    <a class="jump" href="{{ url('admin/kerja') }}">Kembali ke meja kerja</a>
    <header class="pkg-page-header">
        <div><h1 class="pkg-page-heading">Pusat laporan operasional</h1>
        <p class="pkg-page-subheading">{{ $first->translatedFormat('F Y') }} · Waktu Indonesia Barat</p></div>
        <div class="pkg-page-actions tools">
            <a class="btn-secondary" href="{{ route('desk.reports', ['month'=>$month, 'export'=>'pdf']) }}">Unduh semua PDF</a>
            <a class="btn-secondary" href="{{ route('desk.reports', ['month'=>$month, 'export'=>'xlsx']) }}">Unduh semua Excel</a>
        </div>
    </header>
    <form class="pkg-filter-bar tools" action="{{ route('desk.reports') }}" method="get">
        <input type="hidden" name="section" value="{{ $section }}">
        <label for="report-month">Bulan laporan</label>
        <div><input class="pkg-field" type="month" name="month" id="report-month" value="{{ $month }}" required></div>
        <button class="btn-primary">Tampilkan</button>
        <a class="jump" href="{{ route('desk.reports', ['month'=>$first->subMonth()->format('Y-m'),'section'=>$section]) }}">Bulan sebelumnya</a>
        <a class="jump" href="{{ route('desk.reports', ['month'=>$first->addMonth()->format('Y-m'),'section'=>$section]) }}">Bulan berikutnya</a>
    </form>
    <p>Presensi harian dihitung satu kali per Generus per hari. Presensi sesi mengikuti waktu pencatatan dan tidak dijumlahkan dengan presensi harian. Cakupan Pamong mengikuti penugasan aktif saat ini.</p>
    <nav class="cards" aria-label="Pilih rincian laporan">
        @foreach($tables as $key => $table)
            <a class="pkg-card" href="{{ route('desk.reports', ['month'=>$month,'section'=>$key]) }}#rincian" @if($section === $key) aria-current="true" @endif>
                <strong>{{ $table['title'] }}</strong><span>{{ $table['summary'] }}</span>
            </a>
        @endforeach
    </nav>
    <section id="rincian" class="pkg-panel" aria-labelledby="report-title">
        <div class="tools"><h2 id="report-title" class="text-lg font-bold">{{ $selected['title'] }} ({{ $rows->total() }})</h2>
            <a class="jump" href="{{ route('desk.reports', compact('month','section') + ['export'=>'pdf']) }}">PDF bagian ini</a>
            <a class="jump" href="{{ route('desk.reports', compact('month','section') + ['export'=>'xlsx']) }}">Excel bagian ini</a>
        </div>
        @if($section === 'actions')<p>Tenggat yang terlewat pada bulan ini, sesi tanpa guru utama atau jurnal, dan Generus tanpa Pamong aktif.</p>@endif
        @if($section === 'guru')<p>Jurnal pribadi dihitung untuk sesi tertugas. Kekurangan jurnal utama hanya dihitung pada sesi tertaut yang sudah berakhir.</p>@endif
        @if($rows->isEmpty())
            <div class="pkg-empty-state"><p class="pkg-empty-title">Tidak ada data pada halaman ini.</p></div>
        @else
            <table class="pkg-mobile-table" aria-labelledby="report-title"><thead><tr>
                @foreach($selected['head'] as $label)<th scope="col">{{ $label }}</th>@endforeach<th scope="col">Aksi</th>
            </tr></thead><tbody>
                @foreach($rows as $row)
                    <tr>
                        @foreach($row['cells'] as $i => $cell)<td data-label="{{ $selected['head'][$i] }}">{{ $cell }}</td>@endforeach
                        <td data-label="Aksi"><div><a href="{{ $row['url'] }}">Tinjau</a>
                            @if($row['attendance'])<a href="{{ $row['attendance'] }}">Presensi</a>@endif
                        </div></td>
                    </tr>
                @endforeach
            </tbody></table>
        @endif
        @if($rows->hasPages())
            <nav class="tools" aria-label="Halaman rincian">
                @if($rows->previousPageUrl())<a class="btn-secondary" href="{{ $rows->previousPageUrl() }}">Sebelumnya</a>@endif
                Halaman {{ $rows->currentPage() }} dari {{ $rows->lastPage() }}
                @if($rows->nextPageUrl())<a class="btn-secondary" href="{{ $rows->nextPageUrl() }}">Berikutnya</a>@endif
            </nav>
        @endif
    </section>
</div>
@endsection
