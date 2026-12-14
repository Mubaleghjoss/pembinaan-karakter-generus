<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;

class MobileAdminOperationController extends Controller
{
    private const TARGETS = [
        'attendance' => 'attendance-schedule.index',
        'agenda' => 'schedule-reminder.index',
        'student-qr' => 'qr.generate',
        'rpp' => 'materi.index',
        'quran' => 'quran.index',
    ];

    public function __invoke(string $operation): RedirectResponse
    {
        abort_unless(isset(self::TARGETS[$operation]), 404);

        // Only named destinations; never forward client-supplied paths or parameters.
        return redirect()->route(self::TARGETS[$operation])->header('Cache-Control', 'no-store');
    }
}
