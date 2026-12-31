<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lowercase any submitted email so lookups are case-insensitive on every
 * database (Postgres compares strings case-sensitively, MySQL does not).
 */
class NormalizeEmail
{
    public function handle(Request $request, Closure $next): Response
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower($request->input('email'))]);
        }

        return $next($request);
    }
}
