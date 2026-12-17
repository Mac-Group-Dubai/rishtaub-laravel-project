<?php

namespace Tests\Feature;

use Closure;
use Illuminate\Support\Facades\Route;
use Tests\ApiTestCase;

// "php artisan route:cache" is part of every deploy, so no route of ours may be a Closure
class RouteCacheTest extends ApiTestCase
{
    public function test_our_routes_can_be_cached(): void
    {
        $closures = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();

            // routes of the framework itself (health check, storage link) are not ours
            if (! str_starts_with($uri, 'api/') && $uri !== '/') {
                continue;
            }

            if ($route->getAction('uses') instanceof Closure) {
                $closures[] = implode('|', $route->methods()) . ' /' . ltrim($uri, '/');
            }
        }

        $this->assertSame([], $closures, "These routes use a Closure and break route:cache:\n" . implode("\n", $closures));
    }
}
