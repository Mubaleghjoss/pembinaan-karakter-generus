<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\KbmController;
use App\Http\Controllers\Api\MobileSelfProfileController;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;

final class RestrictGuruApi
{
    public function handle(Request $request, Closure $next)
    {
        $actor = $request->user('sanctum');
        if ($actor instanceof User) {
            $token = $actor->currentAccessToken();
            $restricted = in_array('kbm:guru', $token->abilities ?? [], true);
            if ($restricted || $actor->isGuru()) {
                $action = $request->route()->getActionName();
                abort_unless($actor->isGuru() && ($restricted || $actor->tokenCan('*')), 403);
                if ($action !== AuthController::class.'@logout') {
                    $allowed = [AuthController::class.'@me', AuthController::class.'@changePassword'];
                    if (! $actor->must_change_password) {
                        $allowed[] = AuthController::class.'@refresh';
                        $allowed[] = MobileSelfProfileController::class.'@show';
                        $allowed[] = MobileSelfProfileController::class.'@update';
                        $allowed[] = \App\Http\Controllers\Api\MobileAvailabilityController::class.'@show';
                        $allowed[] = \App\Http\Controllers\Api\MobileAvailabilityController::class.'@update';
                        $allowed[] = \App\Http\Controllers\Api\MobileDutyController::class.'@respond';
                        $allowed[] = \App\Http\Controllers\Api\MobileKbmInboxController::class.'@index';
                        $allowed[] = \App\Http\Controllers\Api\CalendarController::class.'@events';
                        $allowed[] = KbmController::class.'@sessions';
                        $allowed[] = KbmController::class.'@schedule';
                        $allowed[] = KbmController::class.'@reports';
                        $allowed[] = KbmController::class.'@reminders';
                        $allowed[] = KbmController::class.'@room';
                        $allowed[] = KbmController::class.'@duty';
                        $allowed[] = KbmController::class.'@attendance';
                        $allowed[] = KbmController::class.'@attendanceSubmit';
                        $allowed[] = KbmController::class.'@journal';
                    }
                    abort_unless(in_array($action, $allowed, true), 403);
                    abort_unless($actor->isActive() && ! $actor->isLocked() && $actor->teacherProfile?->is_active, 403);
                }
            }
        }

        return $next($request);
    }
}
