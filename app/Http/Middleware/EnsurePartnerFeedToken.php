<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks the partner feed (shootingsports.co.za calendar imports) behind a
 * shared bearer token. The feed data is published elsewhere on the site,
 * so this is a gate against casual scraping, not a secrecy boundary.
 *
 * A missing or empty `services.partner_feed.token` is treated as "the
 * gate is closed": every request is rejected rather than silently
 * leaving the feed open. Set `PARTNER_FEED_TOKEN` on the server before
 * flipping the route behind this middleware.
 */
class EnsurePartnerFeedToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.partner_feed.token');

        if ($expected === '') {
            return $this->unauthenticated();
        }

        $header = (string) $request->bearerToken();

        if ($header === '' || ! hash_equals($expected, $header)) {
            return $this->unauthenticated();
        }

        return $next($request);
    }

    private function unauthenticated(): Response
    {
        return response()->json(['message' => 'Unauthenticated.'], 401);
    }
}
