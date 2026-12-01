<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Server-to-server auth for company partner sites (filipinohomes.com, rent.ph,
 * leuteriorealty.com): a static key in the X-API-Key header, checked against
 * PARTNER_API_KEYS (comma-separated, so keys can be issued per site and rotated
 * without breaking the others). Keys must only ever live in the partner site's
 * BACKEND env — never in browser JavaScript.
 */
class VerifyPartnerKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $given = trim((string) $request->header('X-API-Key', ''));
        if ($given === '') {
            return response()->json(['message' => 'Missing X-API-Key header'], 401);
        }

        $keys = array_filter(array_map('trim', explode(',', (string) config('services.partner_api.keys', ''))));
        foreach ($keys as $key) {
            if (hash_equals($key, $given)) {
                return $next($request);
            }
        }

        return response()->json(['message' => 'Invalid API key'], 403);
    }
}
