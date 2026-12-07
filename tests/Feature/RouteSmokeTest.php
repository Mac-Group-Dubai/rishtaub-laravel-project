<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use App\Models\UserQuota;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\ApiTestCase;

/**
 * A safety net for every endpoint at once: each /api/v1 route is called as a guest, as a member and as an admin,
 * with an empty body and with an unknown id. Whatever the answer is (401, 403, 404, 422 ...), it must never be a 5xx.
 * A 500 here means a real bug (a missing relation, a typo, a wrong type) that a normal test did not reach.
 */
class RouteSmokeTest extends ApiTestCase
{
    private function apiRoutes(): array
    {
        $found = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();

            // the emailed verification link is signed, so it is tested in AuthTest
            if (! str_starts_with($uri, 'api/v1/') || str_contains($uri, 'email/verify')) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $found[] = [$method, $uri];
                }
            }
        }

        return $found;
    }

    private function url(string $uri): string
    {
        return '/' . preg_replace_callback('/\{[^}]+\}/', fn () => (string) Str::uuid(), $uri);
    }

    private function member(): User
    {
        $u = User::factory()->create();

        $p = new Profile();
        $p->id = $u->id;
        $p->email = $u->email;
        $p->fill(['first_name' => 'Smoke', 'last_name' => 'Member', 'gender' => 'male', 'dob' => '1995-01-01']);
        $p->save();

        UserQuota::create(['user_id' => $u->id, 'quota_reset_at' => now()->addDays(30)]);

        return $u;
    }

    private function call(string $method, string $uri, ?User $as): int
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $client = $as ? $this->withToken($as->createToken('smoke')->plainTextToken) : $this;

        return $client->json($method, $this->url($uri), [])->getStatusCode();
    }

    public function test_no_endpoint_crashes_for_a_guest_a_member_or_an_admin(): void
    {
        // the rate limit is tested elsewhere, here it would only hide real answers behind a 429
        $this->withoutMiddleware(ThrottleRequests::class);

        $routes = $this->apiRoutes();
        $this->assertGreaterThan(100, count($routes), 'The route list looks too short.');

        $actors = [
            'guest' => null,
            'member' => $this->member(),
            'admin' => User::factory()->admin()->create(),
        ];

        $crashes = [];

        foreach ($actors as $name => $user) {
            foreach ($routes as [$method, $uri]) {
                $status = $this->call($method, $uri, $user);

                if ($status >= 500) {
                    $crashes[] = "{$name}: {$method} /{$uri} -> {$status}";
                }
            }
        }

        $this->assertSame([], $crashes, "These calls ended in a server error:\n" . implode("\n", $crashes));
    }

    public function test_every_private_endpoint_refuses_a_guest_with_401(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);

        $public = [
            'POST api/v1/auth/register', 'POST api/v1/auth/login', 'POST api/v1/auth/email/resend',
            'GET api/v1/plans', 'GET api/v1/plans/{plan}', 'GET api/v1/blogs', 'GET api/v1/blogs/{blog}',
            'GET api/v1/success-stories', 'GET api/v1/success-stories/{story}', 'GET api/v1/faqs', 'GET api/v1/faqs/{faq}',
            'POST api/v1/contact-submissions',
        ];

        $wrong = [];

        foreach ($this->apiRoutes() as [$method, $uri]) {
            if (in_array("{$method} {$uri}", $public, true)) {
                continue;
            }

            $status = $this->call($method, $uri, null);

            if ($status !== 401) {
                $wrong[] = "{$method} /{$uri} -> {$status}";
            }
        }

        $this->assertSame([], $wrong, "These private routes did not answer a guest with 401:\n" . implode("\n", $wrong));
    }

    public function test_every_admin_endpoint_refuses_a_member_with_403(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);

        $member = $this->member();
        $wrong = [];

        foreach ($this->apiRoutes() as [$method, $uri]) {
            if (! str_starts_with($uri, 'api/v1/admin/')) {
                continue;
            }

            $status = $this->call($method, $uri, $member);

            if ($status !== 403) {
                $wrong[] = "{$method} /{$uri} -> {$status}";
            }
        }

        $this->assertSame([], $wrong, "These admin routes did not answer a member with 403:\n" . implode("\n", $wrong));
    }
}
