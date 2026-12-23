<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTeacherPortalAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user()?->load('role');
        abort_unless($user, 401);
        $profile = $user->teacherProfile()->first();
        $user->setRelation('teacherProfile', $profile);
        if ($profile?->pendingStatement()) {
            abort_unless($user->isGuru() && $user->role?->is_active && $user->isActive() && !$user->isLocked(), 403);
            if ($user->must_change_password) {
                return $request->routeIs('guru.password.initial', 'guru.password.initial.update')
                    ? $next($request) : redirect()->route('guru.password.initial');
            }
            if ($request->routeIs('guru.onboard', 'guru.onboard.store')) {
                return $next($request);
            }
            abort_unless($request->isMethod('GET') || $request->isMethod('HEAD'), 403);
            return redirect()->route('guru.onboard');
        }
        abort_if($request->routeIs('guru.onboard', 'guru.onboard.store'), 403);
        abort_unless(
            $user->hasAnyRole([
                User::ROLE_ADMIN,
                User::ROLE_TEACHER,
                User::ROLE_PKG_MANAGER,
                User::ROLE_GURU,
            ]) && $user->teacherProfile?->is_active,
            403,
            'Akun belum ditautkan ke profil Guru aktif.'
        );

        return $next($request);
    }
}
