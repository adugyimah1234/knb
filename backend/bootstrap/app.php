<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->redirectGuestsTo(fn (Request $request): ?string => null);
        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureStaffRole::class,
            'permission' => \App\Http\Middleware\EnsurePermission::class,
            'active.staff' => \App\Http\Middleware\EnsureActiveStaff::class,
            'supplier.portal' => \App\Http\Middleware\EnsureSupplierPortalAccount::class,
            'storefront.enabled' => \App\Http\Middleware\EnsureStorefrontEnabled::class,
            'marketplace.key' => \App\Http\Middleware\ValidateMarketplaceKey::class,
            'integration.client' => \App\Http\Middleware\AuthenticateIntegrationClient::class,
            'integration.scope' => \App\Http\Middleware\EnsureIntegrationScope::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $exception): bool => $request->is('api/*') || $request->expectsJson()
        );
    })->create();
