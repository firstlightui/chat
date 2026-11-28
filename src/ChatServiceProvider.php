<?php

namespace FirstlightUI\Chat;

use FirstlightUI\Facades\Connectivity;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Native\Mobile\Events\PushNotification\TokenGenerated;

class ChatServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/firstlight-chat.php', 'firstlight-chat');

        $this->app->singleton(Store::class);
        $this->app->singleton(ChatApi::class);
        $this->app->singleton(ChatManager::class);
        $this->app->singleton(Sync::class);
        $this->app->singleton(Outbox::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->publishes([__DIR__.'/../config/firstlight-chat.php' => config_path('firstlight-chat.php')], 'firstlight-chat-config');

        if (config('firstlight-chat.connectivity')) {
            Connectivity::pendingUsing(Outbox::class);
        }

        Event::listen(TokenGenerated::class, fn (TokenGenerated $event) => app(ChatManager::class)->registerDevice($event->token));
    }
}
