<?php

namespace App\Providers;

use App\Http\Middleware\EnsureAccountActive;
use App\Support\RealtimeBridge;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\ServiceProvider;

class RealtimeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RealtimeBridge::register();

        // Broadcasting is installed with: composer require laravel/reverb && php artisan reverb:install
        if (config('broadcasting.connections') === null) {
            return;
        }

        // The browser proves who it is with the same Bearer token as the rest of the API: POST /api/v1/broadcasting/auth
        Broadcast::routes([
            'prefix' => 'api/v1',
            'middleware' => ['api', 'auth:sanctum', EnsureAccountActive::class, 'throttle:120,1'],
        ]);

        Broadcast::channel('user.{id}', fn ($user, string $id) => (string) $user->id === $id);

        Broadcast::channel('conversation.{id}', fn ($user, string $id) => RealtimeBridge::inConversation((string) $user->id, $id));

        // Presence channel, the browser joins "presence-online"
        Broadcast::channel('online', fn ($user) => ['id' => (string) $user->id]);
    }
}
