<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the business modules (app/Modules/*) into the app. Each module may
 * ship routes/api.php; they are mounted under /api/v1 with the `api`
 * middleware group, so modules don't know about versioning.
 */
class ModuleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->configureRateLimits();

        foreach (glob(app_path('Modules/*/routes/api.php')) ?: [] as $file) {
            Route::prefix('api/v1')->middleware('api')->group($file);
        }
    }

    private function configureRateLimits(): void
    {
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));
        // Sign-in, registration, password recovery: per IP, and per phone (or
        // sign-in challenge) so one account can't be brute-forced from many IPs.
        // The code service adds its own per-number cooldown, hourly cap and
        // 5 tries per code on top. The per-IP limit is loose on purpose: mobile
        // carriers put many phones behind one address (carrier-grade NAT).
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(30)->by('ip:'.$request->ip()),
            Limit::perMinute(5)->by('who:'.(string) ($request->input('phone') ?? $request->input('challenge_id'))),
        ]);
        // Moving money (transfers, cash-outs, agent operations, previews):
        // generous for real use, tight against scripted recipient lookups.
        RateLimiter::for('money', fn (Request $request) => Limit::perMinute(30)->by('money:'.($request->user()?->id ?: $request->ip())));
        // Merchants' servers, per API key.
        RateLimiter::for('merchant-api', fn (Request $request) => Limit::perMinute(300)->by('mkey:'.$request->attributes->get('merchant_key')?->id));
        // Setting and resetting the transaction PIN. Wrong PINs are also
        // counted per account by PinService (locks after 5).
        RateLimiter::for('pin', fn (Request $request) => [
            Limit::perMinute(10)->by('pin:'.($request->user()?->id ?: $request->ip())),
            Limit::perMinute(30)->by('pin-ip:'.$request->ip()),
        ]);
    }
}
