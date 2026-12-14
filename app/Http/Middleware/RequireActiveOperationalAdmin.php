<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;

class RequireActiveOperationalAdmin
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user('web');
        abort_unless($user instanceof User && $user->isActive() && $user->isAdmin(), 403);

        return $next($request);
    }
}
