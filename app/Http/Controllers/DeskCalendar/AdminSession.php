<?php

namespace App\Http\Controllers\DeskCalendar;

use App\Models\User;
use Illuminate\Http\Request;

// Only web subclasses use this gate. Never bind these classes to the API controllers.
trait AdminSession
{
    final protected function actor(Request $request): User
    {
        $user = auth('web')->user();
        abort_unless($request->hasSession() && $request->routeIs('desk.calendar', 'desk.calendar.*')
            && $user instanceof User && $request->user() === $user && $user->isAdmin()
            && !auth('siswa')->check() && !auth('ortu')->check(), 403);
        return $user;
    }

    final protected function role(Request $request): string
    {
        abort_unless($this->staffRole($this->actor($request)) === 'admin', 403);
        return 'admin';
    }
}
