<!doctype html>
<html lang="id"><head><meta charset="utf-8">
<style>
body{font:9pt 'DejaVu Sans',sans-serif;color:#16344a}h1{font-size:16pt}h2{font-size:12pt;margin:16pt 0 4pt}table{border-collapse:collapse;width:100%;table-layout:fixed}th,td{border:1px solid #becbd6;padding:4pt;text-align:left;vertical-align:top;word-wrap:break-word}th{background:#e9eff4}tr{page-break-inside:avoid}
</style></head><body>
<h1>Laporan operasional · {{ $month }} WIB</h1>
<p>Presensi harian dan catatan sesi dihitung terpisah. Cakupan Pamong mengikuti penugasan aktif saat ini.</p>
@foreach($tables as $table)
    <h2>{{ $table['title'] }} · {{ $table['summary'] }}</h2>
    <table><thead><tr>@foreach($table['head'] as $label)<th>{{ $label }}</th>@endforeach</tr></thead>
    <tbody>
    @forelse($table['rows'] as $row)
        <tr>@foreach($row['cells'] as $cell)<td>{{ $cell }}</td>@endforeach</tr>
    @empty
        <tr><td colspan="{{ count($table['head']) }}">Tidak ada data.</td></tr>
    @endforelse
    </tbody></table>
@endforeach
</body></html>
