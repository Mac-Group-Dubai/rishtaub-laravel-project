<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\ApiTestCase;

class ErrorHandlingTest extends ApiTestCase
{
    private function makeMember(): User
    {
        $u = User::factory()->create();

        $p = new Profile();
        $p->id = $u->id;
        $p->email = $u->email;
        $p->fill(['first_name' => 'Test', 'last_name' => 'Member', 'gender' => 'male', 'dob' => '1995-01-01']);
        $p->save();

        return $u;
    }

    private function as(User $user)
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('test')->plainTextToken);
    }

    // ---------- one format for every error ----------

    public function test_unknown_route_is_a_clean_404_even_without_a_json_header(): void
    {
        $response = $this->get('/api/v1/nothing-here')
            ->assertStatus(404)
            ->assertJsonPath('message', 'Not found.')
            ->assertJsonPath('code', 'not_found')
            ->assertJsonStructure(['message', 'code', 'request_id']);

        $this->assertSame($response->json('request_id'), $response->headers->get('X-Request-Id'));
    }

    public function test_wrong_method_is_405_with_the_allow_header(): void
    {
        $response = $this->getJson('/api/v1/auth/register')
            ->assertStatus(405)
            ->assertJsonPath('message', 'Method not allowed.')
            ->assertJsonPath('code', 'method_not_allowed');

        $this->assertStringContainsString('POST', (string) $response->headers->get('Allow'));
    }

    public function test_unauthenticated_and_forbidden_answers_have_codes(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertStatus(401)->assertJsonPath('code', 'unauthenticated')->assertJsonStructure(['message', 'code', 'request_id']);

        $this->as($this->makeMember())->getJson('/api/v1/admin/ping')
            ->assertStatus(403)->assertJsonPath('code', 'forbidden')->assertJsonStructure(['message', 'code', 'request_id']);
    }

    public function test_validation_errors_keep_their_list_and_get_a_code(): void
    {
        $this->postJson('/api/v1/auth/register', [])
            ->assertStatus(422)
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonStructure(['message', 'code', 'request_id', 'errors' => ['email']]);
    }

    public function test_a_code_set_by_the_controller_is_kept(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'wrong-password'])
            ->assertStatus(401)
            ->assertJsonPath('code', 'invalid_credentials')
            ->assertJsonPath('message', 'Email or password is incorrect.')
            ->assertJsonStructure(['request_id']);
    }

    public function test_too_many_requests_is_429_with_retry_after(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'wrong-password'])->assertStatus(401);
        }

        $response = $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'wrong-password'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'too_many_requests');

        $this->assertStringContainsString('Too many requests', $response->json('message'));
        $this->assertNotNull($response->headers->get('Retry-After'));
    }

    // ---------- request id ----------

    public function test_every_api_answer_has_a_request_id_and_a_harmless_client_id_is_kept(): void
    {
        $this->getJson('/api/v1/plans')->assertOk()->assertHeader('X-Request-Id');

        $this->withHeaders(['X-Request-Id' => 'client-request-12345'])->getJson('/api/v1/plans')
            ->assertOk()->assertHeader('X-Request-Id', 'client-request-12345');

        $response = $this->withHeaders(['X-Request-Id' => 'bad id with spaces <script>'])->getJson('/api/v1/plans')->assertOk();
        $this->assertNotSame('bad id with spaces <script>', $response->headers->get('X-Request-Id'));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]{8,64}$/', (string) $response->headers->get('X-Request-Id'));
    }

    // ---------- unexpected errors ----------

    public function test_an_unexpected_error_is_a_short_500_without_details(): void
    {
        config(['app.debug' => false]);
        Route::get('api/v1/_test/boom', fn () => throw new \RuntimeException('secret password hunter2 and token abc123'));

        $response = $this->getJson('/api/v1/_test/boom')
            ->assertStatus(500)
            ->assertJsonPath('code', 'server_error')
            ->assertJsonPath('message', 'Something went wrong on our side. Please try again later.')
            ->assertJsonStructure(['message', 'code', 'request_id'])
            ->assertJsonMissingPath('debug');

        $this->assertStringNotContainsString('hunter2', $response->getContent());
        $this->assertStringNotContainsString('abc123', $response->getContent());
    }

    public function test_a_database_error_hides_the_sql_and_is_logged_without_values(): void
    {
        config(['app.debug' => false]);

        Route::get('api/v1/_test/db', function () {
            throw new QueryException(
                'mysql',
                'insert into users (email, password) values (?, ?)',
                ['leak@example.com', 'secret-hash-value'],
                new \PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'leak@example.com' for key 'users_email_unique'")
            );
        });

        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) {
                $logged = json_encode($context);

                return $message === 'Database query failed'
                    && ! str_contains($logged, 'leak@example.com')
                    && ! str_contains($logged, 'secret-hash-value')
                    && ! str_contains($logged, 'insert into');
            });

        $response = $this->getJson('/api/v1/_test/db')->assertStatus(500)->assertJsonPath('code', 'server_error');

        $this->assertStringNotContainsString('leak@example.com', $response->getContent());
        $this->assertStringNotContainsString('insert into', $response->getContent());
        $this->assertStringNotContainsString('secret-hash-value', $response->getContent());
    }

    public function test_debug_mode_shows_the_exception_but_never_sql_or_values(): void
    {
        config(['app.debug' => true]);

        Route::get('api/v1/_test/debug', function () {
            throw new QueryException(
                'mysql',
                'insert into users (email) values (?)',
                ['leak@example.com'],
                new \PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'leak@example.com' for key 'users_email_unique'")
            );
        });

        Log::shouldReceive('error')->once();

        $response = $this->getJson('/api/v1/_test/debug')
            ->assertStatus(500)
            ->assertJsonPath('debug.exception', QueryException::class);

        $this->assertStringNotContainsString('leak@example.com', $response->getContent());
        $this->assertStringNotContainsString('insert into', $response->getContent());
    }

    // ---------- security log ----------

    public function test_a_failed_login_is_logged_without_the_email_or_password(): void
    {
        Log::shouldReceive('warning')
            ->once()
            ->withArgs(function (string $message, array $context) {
                $logged = json_encode($context);

                return $message === 'auth.login_failed'
                    && $context['reason'] === 'invalid_credentials'
                    && strlen($context['email_fingerprint']) === 12
                    && ! str_contains($logged, 'nobody@example.com')
                    && ! str_contains($logged, 'wrong-password');
            });

        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'wrong-password'])->assertStatus(401);
    }
}
