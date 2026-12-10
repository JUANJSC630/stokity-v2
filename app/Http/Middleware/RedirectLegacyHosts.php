<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends people who arrive on an old host (the Railway domain, `www.`) to the
 * canonical one, so a domain change never leaves a dead link behind.
 *
 * It does nothing at all until `APP_CANONICAL_HOST` is set, so deploying the
 * code is safe on its own. The target is always built from that setting, never
 * from the request, so it cannot be turned into an open redirect.
 *
 * Only page loads (GET/HEAD) move. Writes keep being served where they land so
 * a sale in progress on an old tab is not lost, and these paths are never
 * redirected: `/up` (health check) and `/api/v1/store/*`, which the storefront
 * calls server to server with a bearer key that a cross-host redirect would
 * drop. The redirect is temporary (307) on purpose: browsers cache permanent
 * ones for a long time, which would make a rollback impossible.
 */
class RedirectLegacyHosts
{
    /** @var list<string> */
    private const EXEMPT_PATHS = ['up', 'api/v1/store', 'api/v1/store/*'];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $canonicalHost = config('app.canonical_host');

        if (! is_string($canonicalHost) || $canonicalHost === '' || ! $this->shouldRedirect($request, $canonicalHost)) {
            return $next($request);
        }

        $target = 'https://'.$canonicalHost.$request->getRequestUri();

        if ($request->header('X-Inertia')) {
            return Inertia::location($target);
        }

        return redirect()->away($target, 307);
    }

    private function shouldRedirect(Request $request, string $canonicalHost): bool
    {
        return in_array($request->method(), ['GET', 'HEAD'], true)
            && $this->isLegacyHost($request->getHost(), $canonicalHost)
            && ! $request->is(self::EXEMPT_PATHS);
    }

    private function isLegacyHost(string $host, string $canonicalHost): bool
    {
        return $host !== strtolower($canonicalHost)
            && in_array($host, config('app.legacy_hosts', []), true);
    }
}
