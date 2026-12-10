<?php

use App\Modules\Identity\Http\Middleware\EnsureAccountActive;
use App\Modules\Identity\Http\Middleware\EnsurePhoneVerified;
use App\Modules\Identity\Http\Middleware\RequirePermission;
use App\Modules\Identity\Http\Middleware\RequireRole;
use App\Modules\Merchants\Http\AuthenticateMerchantKey;
use App\Shared\Http\ApiExceptionRenderer;
use App\Shared\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // Platform routes (health). Module routes are mounted under the
        // same /api/v1 prefix by App\Providers\ModuleServiceProvider.
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind the deploy reverse proxy (deploy/Caddyfile): trust its
        // X-Forwarded-* headers so client IPs (rate limits) and https URLs
        // are right. Unset locally. TRUSTED_PROXIES is a real env variable.
        if ($proxies = env('TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: $proxies === '*' ? '*' : explode(',', $proxies));
        }
        $middleware->alias([
            'active' => EnsureAccountActive::class,
            'phone.verified' => EnsurePhoneVerified::class,
            'role' => RequireRole::class,
            'permission' => RequirePermission::class,
            'idempotent' => RequireIdempotencyKey::class,
            'merchant.key' => AuthenticateMerchantKey::class,
        ]);
        $middleware->throttleApi();
        // Check who the caller is before loading {seller}/{store}/... from
        // the URL: someone without the permission gets 403 whether the record
        // exists or not, so ids can't be probed.
        foreach ([EnsureAccountActive::class, RequireRole::class, RequirePermission::class] as $check) {
            $middleware->prependToPriorityList(SubstituteBindings::class, $check);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(new ApiExceptionRenderer);
        // Never keep passwords or tokens in flashed input.
        $exceptions->dontFlash(['password', 'password_confirmation', 'token', 'current_password', 'code', 'pin', 'pin_confirmation', 'current_pin', 'id_number']);
    })->create();
