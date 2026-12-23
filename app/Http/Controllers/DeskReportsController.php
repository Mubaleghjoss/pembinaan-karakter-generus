<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DeskAttendance;
use App\Services\DeskReports;
use App\Services\DeskReportsExport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Validator;

final class DeskReportsController extends Controller
{
    public function __invoke(Request $request, DeskReports $reports, DeskReportsExport $exporter)
    {
        $user = auth('web')->user();
        abort_unless($user instanceof User && $user === $request->user() && $user->isAdmin() && $user->isActive()
            && !$user->isLocked() && !$user->must_change_password && !auth('siswa')->check() && !auth('ortu')->check(), 403);
        $input = Validator::make($request->query(), [
            'month'=>'sometimes|string|date_format:Y-m|regex:/^[1-9][0-9]{3}-[0-9]{2}$/',
            'export'=>'sometimes|string|in:pdf,xlsx', 'section'=>'sometimes|string|max:20',
            'page'=>'sometimes|integer|between:1,100000',
        ]);
        abort_if($input->fails(), 422, 'Periksa bulan atau format laporan.');
        $filters = $input->validated();
        $month = $filters['month'] ?? now(DeskAttendance::ZONE)->format('Y-m');
        $first = CarbonImmutable::parse($month.'-01', DeskAttendance::ZONE)->locale('id');
        $tables = $reports->build($first);
        $section = $filters['section'] ?? 'actions';
        abort_unless(isset($tables[$section]), 422, 'Bagian laporan tidak dikenal.');
        if (isset($filters['export'])) {
            return $exporter->download($month, $filters['export'], isset($filters['section']) ? [$section=>$tables[$section]] : $tables);
        }
        $page = (int) ($filters['page'] ?? 1);
        $selected = $tables[$section];
        $rows = new LengthAwarePaginator(array_slice($selected['rows'], ($page-1)*25, 25), count($selected['rows']), 25, $page,
            ['path'=>route('desk.reports'), 'query'=>compact('month','section'), 'fragment'=>'rincian']);

        return response()->view('desk.reports.index', compact('first','month','tables','section','selected','rows'))
            ->header('Cache-Control', 'private, no-store');
    }
}
