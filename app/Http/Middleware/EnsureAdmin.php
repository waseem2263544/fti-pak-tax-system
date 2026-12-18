<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Administrators only (see EnsureWhtAdmin for why this is a class). */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless($request->user()?->hasRole('admin'), 403, 'Only administrators can do this.');

        return $next($request);
    }
}
