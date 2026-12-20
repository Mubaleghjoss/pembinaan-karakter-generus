<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 14mm 13mm 17mm; }
    body { font: 10pt/1.35 DejaVu Sans, sans-serif; color: #172331; margin: 0; }
    h1 { font-size: 15pt; margin: 0 0 5pt; }
    h2 { font-size: 12pt; margin: 12pt 0 4pt; page-break-after: avoid; }
    p { margin: 4pt 0; }
    table { border-collapse: collapse; width: 100%; font-size: 9pt; }
    thead { display: table-header-group; }
    tr { page-break-inside: avoid; }
    th, td { border: .6pt solid #87929e; padding: 4pt; text-align: center; vertical-align: top; overflow-wrap: break-word; }
    th { background: #dce4eb; }
    tbody tr:nth-child(even) { background: #f2f5f7; }
    th:first-child, td:first-child { text-align: left; }
    footer { position: fixed; bottom: -11mm; width: 100%; border-top: .6pt solid #87929e; padding-top: 3pt; font-size: 8pt; }
    .page:after { content: counter(page); }
</style>
</head>
<body>
<footer>KBM · Dokumen internal @isset($verified) · Versi {{ $verified['version'] }} · ID {{ $verified['id'] }} @endisset · Halaman <span class="page"></span></footer>
<h1>{{ $heading }}</h1>
@isset($verified)
    <p><strong>{{ $verified['identity'] }}</strong> · Versi {{ $verified['version'] }}</p>
@endisset
<p>Tanda - berarti tidak ada bukti, bukan nilai nol. Nilai hanya dari sesi selesai. Saran bukan keputusan kelulusan.</p>
@isset($tables['Tugas terjadwal'])
    <p>Tugas terjadwal bukan presensi. Menit-kelas dihitung terpisah untuk setiap kelas asal.</p>
@endisset
@foreach($tables as $title => $table)
    <h2>{{ $title }}</h2>
    <table>
        <thead><tr>
            @foreach($table['head'] as $label)
                <th>{{ $label }}</th>
            @endforeach
        </tr></thead>
        <tbody>
            @foreach($table['body'] as $row)
                <tr>
                    @foreach($row['cells'] as $value)
                        <td>{{ $value }}</td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>
    </table>
@endforeach
</body>
</html>
