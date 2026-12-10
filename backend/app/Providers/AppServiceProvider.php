<?php

namespace App\Providers;

use App\Modules\Bills\Gateway\BillerGateway;
use App\Modules\Bills\Gateway\FakeBillerGateway;
use App\Modules\Cards\Issuer\CardIssuer;
use App\Modules\Cards\Issuer\FakeCardIssuer;
use App\Modules\Identity\Events\PhoneVerified;
use App\Modules\Merchants\Services\Webhooks;
use App\Modules\Notifications\Sms\ArraySmsSender;
use App\Modules\Notifications\Sms\LogSmsSender;
use App\Modules\Notifications\Sms\SmsSender;
use App\Modules\Wallets\Listeners\OpenWalletOnPhoneVerified;
use App\Shared\Audit\Audit;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Audit::class);
        // Collects webhook deliveries made during a request; sent after the response.
        $this->app->singleton(Webhooks::class);

        // Adapters for services we don't have a provider for yet (ADR-4).
        $this->app->singleton(BillerGateway::class, fn () => match (config('bank.biller_driver')) {
            'fake' => new FakeBillerGateway,
            default => throw new InvalidArgumentException('Unknown BILLER_DRIVER ['.config('bank.biller_driver').'].'),
        });
        $this->app->singleton(CardIssuer::class, fn () => match (config('bank.cards.issuer_driver')) {
            'fake' => new FakeCardIssuer,
            default => throw new InvalidArgumentException('Unknown CARD_ISSUER_DRIVER ['.config('bank.cards.issuer_driver').'].'),
        });
        $this->app->singleton(SmsSender::class, fn () => match (config('services.sms.driver')) {
            'log' => new LogSmsSender,
            'array' => new ArraySmsSender,
            default => throw new InvalidArgumentException('Unknown SMS_DRIVER ['.config('services.sms.driver').'].'),
        });
    }

    public function boot(): void
    {
        Event::listen(PhoneVerified::class, OpenWalletOnPhoneVerified::class);
        $this->app->terminating(fn () => $this->app->make(Webhooks::class)->flush());
    }
}
