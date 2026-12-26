<?php

namespace App\Http\Middleware;

use App\Services\Portal;
use Closure;
use Illuminate\Http\Request;

class ActiveEmployee
{
    public function handle(Request $request, Closure $next)
    {
        $profile = app(Portal::class)->profile($request->user());
        abort_unless($profile, 401, 'Sign in required.');
        if ($profile['mustChangePassword'] || $request->session()->get('temporary_login')) {
            abort_unless($profile['mustChangePassword'], 401, 'Sign in required.');
            abort_unless($request->routeIs('portal.session', 'portal.password'), 403, 'Change your temporary password first.');
        }
        $request->attributes->set('actor', $profile);

        return $next($request);
    }
}
