<?php

namespace App\Providers;

use Anthropic\Client;
use App\Domain\Notifications\Channels\LogSmsSender;
use App\Domain\Notifications\Channels\SmsSender;
use App\Domain\Notifications\DomainEventNotifier;
use App\Domain\Payments\Gateways\FakeGateway;
use App\Domain\Payments\Gateways\GatewayRegistry;
use App\Domain\Payments\Gateways\Tezcheck\TezcheckGateway;
use App\Domain\Telegram\AnalyticsAssistant;
use App\Domain\Telegram\ClaudeAnalyticsAssistant;
use App\Domain\Telegram\HttpTelegramClient;
use App\Domain\Telegram\TelegramClient;
use App\Domain\Telegram\UnconfiguredAnalyticsAssistant;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Adding a payment provider = one more register() line here.
        $this->app->singleton(FakeGateway::class);
        $this->app->singleton(GatewayRegistry::class, function ($app) {
            $registry = new GatewayRegistry;
            $registry->register(new TezcheckGateway(config('payments.tezcheck.base_url'), (int) config('payments.tezcheck.timeout')));
            if (! $app->isProduction()) {
                $registry->register($app->make(FakeGateway::class));
            }

            return $registry;
        });

        $this->app->singleton(TelegramClient::class, fn () => new HttpTelegramClient(config('telegram.api_base')));
        $this->app->bind(SmsSender::class, LogSmsSender::class);
        $this->app->bind(AnalyticsAssistant::class, fn () => filled(config('services.anthropic.key'))
            ? new ClaudeAnalyticsAssistant(new Client(apiKey: config('services.anthropic.key')), config('services.anthropic.model'))
            : new UnconfiguredAnalyticsAssistant);
    }

    public function boot(): void
    {
        Event::subscribe(DomainEventNotifier::class);
    }
}
