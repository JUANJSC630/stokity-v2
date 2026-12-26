<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectLegacyHosts;
use App\Http\Middleware\TrustRailwayProxy;
use App\Support\LockedTransaction;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->replace(TrustProxies::class, TrustRailwayProxy::class);

        $middleware->prepend(RedirectLegacyHosts::class);

        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->web(append: [
            \App\Http\Middleware\EnsureUserIsActive::class,
            \App\Http\Middleware\IdentifyTenant::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        // Run IdentifyTenant BEFORE route-model binding so the tenant scope
        // applies when {product}, {sale}, etc. are resolved (cross-tenant
        // access then 404s instead of leaking). It still runs after StartSession
        // so $request->user() is available.
        $middleware->prependToPriorityList(
            before: \Illuminate\Routing\Middleware\SubstituteBindings::class,
            prepend: \App\Http\Middleware\IdentifyTenant::class,
        );

        // Also available as route-level aliases.
        $middleware->alias([
            'tenant' => \App\Http\Middleware\IdentifyTenant::class,
            'super_admin' => \App\Http\Middleware\EnsureSuperAdmin::class,
            'module' => \App\Http\Middleware\EnsureModuleEnabled::class,
            'store.api.key' => \App\Http\Middleware\ResolveTenantFromApiKey::class,
            'store.api.etag' => \App\Http\Middleware\AddStoreConditionalEtag::class,
            'store.api.read_catalog' => \App\Http\Middleware\EnsureStoreApiKeyCanReadCatalog::class,
            'store.api.manage_media' => \App\Http\Middleware\EnsureStoreApiKeyCanManageMedia::class,
            'store.api.generate_order_references' => \App\Http\Middleware\EnsureStoreApiKeyCanGenerateOrderReferences::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // The public storefront API is consumed by server-side integrations
        // that don't reliably send `Accept: application/json`; without this
        // a 429/404 would come back as an HTML error page.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $e) => $request->is('api/v1/store/*') || $request->expectsJson()
        );

        // Whatever does not catch a lost deadlock itself: nothing was saved, so say so instead of showing the SQL.
        $exceptions->render(fn (PDOException $e, Request $request) => LockedTransaction::isConcurrencyError($e) && ! $request->expectsJson() && ! $request->isMethodSafe()
            ? back(303)->with('error', LockedTransaction::BUSY_MESSAGE)
            : null);

        // Inertia would open the 419 page in a window over the screen, with everything behind it lost.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            if ($response->getStatusCode() !== 419 || ! $request->hasHeader('X-Inertia')) {
                return $response;
            }

            return $request->user() !== null
                ? back(303)->with('warning', 'Tu sesión se renovó y no se guardó lo último que enviaste. Inténtalo de nuevo.')
                : redirect()->guest(route('login'), 303)->with('status', 'Tu sesión venció. Inicia sesión para continuar donde ibas.');
        });
    })->create();
