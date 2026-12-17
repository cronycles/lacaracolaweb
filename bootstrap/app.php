<?php

use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\RequireStagingAuthentication;
use App\Http\Middleware\ResolveLocaleFromRoute;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Load admin routes separately (auth-protected)
            Route::middleware('web')
                ->group(base_path('routes/admin.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(RequireStagingAuthentication::class);

        // Apply locale detection (from route prefix or session/header) to all web requests
        $middleware->web(append: [
            ResolveLocaleFromRoute::class,
        ]);

        // Unauthenticated users on admin routes => redirect to admin login
        $middleware->redirectGuestsTo(fn () => route('admin.login'));

        // Permission-based authorization for admin route groups
        $middleware->alias([
            'permission' => RequirePermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
