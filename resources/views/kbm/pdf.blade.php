<!doctype html><html lang="id"><head><meta charset="utf-8">
<style>body{font:9pt DejaVu Sans}table{border-collapse:collapse;width:100%}th,td{border:1px solid #888;padding:3px;overflow-wrap:break-word}th{background:#eee}h3{page-break-after:avoid}</style></head><body>
<h2>{{ $heading }}</h2>
<p>Tanda - berarti tidak ada bukti. Tugas terjadwal bukan presensi. Nilai hanya dari sesi selesai. Saran bukan keputusan kelulusan.</p>
@foreach($tables as $title => $table)
<h3>{{ $title }}</h3>
<table><thead><tr>@foreach($table['head'] as $label)<th>{{ $label }}</th>@endforeach</tr></thead>
<tbody>@foreach($table['body'] as $row)<tr>@foreach($row['cells'] as $value)<td>{{ $value }}</td>@endforeach</tr>@endforeach</tbody></table>
@endforeach
</body></html>
