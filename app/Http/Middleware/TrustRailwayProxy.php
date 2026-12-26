<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

/**
 * Tells who is on the other side of Railway's proxy, for the limits by IP and the audit trail. The app only sees the
 * address of the edge, which changes between requests. Railway puts the client's in X-Real-IP and always overwrites
 * it, so nobody can make one up; X-Forwarded-For may end with an address of its own, so it is not read.
 *
 * Trusted proxies have to be set here: Laravel's middleware clears on every request whatever a provider sets.
 */
class TrustRailwayProxy extends TrustProxies
{
    /** The host is left out on purpose: it always comes from the request itself. */
    protected $headers = Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO;

    /**
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $clientIp = $request->headers->get('X-Real-IP');

        if (filter_var($clientIp, FILTER_VALIDATE_IP) !== false) {
            $request->headers->set('X-Forwarded-For', $clientIp);
        } else {
            $request->headers->remove('X-Forwarded-For');
        }

        return parent::handle($request, $next);
    }

    /**
     * @return string|null
     */
    protected function proxies()
    {
        return app()->environment('production') ? '*' : null;
    }
}
