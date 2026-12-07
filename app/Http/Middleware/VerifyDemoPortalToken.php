<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The demo portal's credential (config demo_portal.token), as
 * Authorization: Bearer <token>. With no token configured the API is off.
 */
class VerifyDemoPortalToken
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! self::matches($request)) {
            return response()->json(['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Invalid credential.']], 401);
        }
        $request->attributes->set('client', 'demo-portal');
        return $next($request);
    }

    public static function matches(Request $request): bool
    {
        $expected = (string) config('demo_portal.token');
        $auth = (string) $request->header('Authorization', '');
        $given = str_starts_with(strtolower($auth), 'bearer ') ? trim(substr($auth, 7)) : '';
        return $expected !== '' && $given !== '' && hash_equals($expected, $given);
    }
}
