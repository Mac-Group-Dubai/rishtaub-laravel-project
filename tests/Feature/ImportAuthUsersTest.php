<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\ApiTestCase;

class ImportAuthUsersTest extends ApiTestCase
{
    private string $dir = 'storage/framework/testing/import';

    protected function tearDown(): void
    {
        @unlink(base_path($this->dir . '/auth_users_rows.csv'));
        parent::tearDown();
    }

    private function profile(): string
    {
        $p = new Profile();
        $p->id = (string) Str::uuid();
        $p->fill(['first_name' => 'Old', 'last_name' => 'Member', 'gender' => 'male', 'dob' => '1990-01-01']);
        $p->save();

        return $p->id;
    }

    // A hash as Supabase writes it: bcrypt with the $2a$ prefix
    private function supabaseHash(string $password): string
    {
        return '$2a$' . substr(password_hash($password, PASSWORD_BCRYPT), 4);
    }

    private function writeCsv(array $rows): void
    {
        @mkdir(base_path($this->dir), 0777, true);

        $lines = ['id,email,encrypted_password,email_confirmed_at,created_at'];
        foreach ($rows as $r) {
            $lines[] = implode(',', $r);
        }

        file_put_contents(base_path($this->dir . '/auth_users_rows.csv'), implode("\n", $lines) . "\n");
    }

    public function test_existing_members_keep_their_email_and_password(): void
    {
        $confirmed = $this->profile();
        $unconfirmed = $this->profile();
        $noPassword = $this->profile();
        $taken = $this->profile();
        $orphan = (string) Str::uuid();

        User::factory()->create(['email' => 'taken@example.com']);

        $this->writeCsv([
            [$confirmed, 'Ali@Example.com', $this->supabaseHash('secret123'), '"2026-07-01 10:00:00.123456+00"', '"2026-06-01 09:00:00+00"'],
            [$unconfirmed, 'unconfirmed@example.com', $this->supabaseHash('secret123'), '', '"2026-06-02 09:00:00+00"'],
            [$noPassword, 'google@example.com', '', '"2026-07-01 10:00:00+00"', '"2026-06-03 09:00:00+00"'],
            [$taken, 'taken@example.com', $this->supabaseHash('secret123'), '"2026-07-01 10:00:00+00"', '"2026-06-04 09:00:00+00"'],
            [$orphan, 'orphan@example.com', $this->supabaseHash('secret123'), '"2026-07-01 10:00:00+00"', '"2026-06-05 09:00:00+00"'],
        ]);

        $this->artisan('rishtahub:import-users', ['--path' => $this->dir])
            ->expectsOutputToContain('imported: 2')
            ->assertSuccessful();

        // the same id as before, lowercase email, verified, a normal member
        $user = User::find($confirmed);
        $this->assertSame('ali@example.com', $user->email);
        $this->assertSame('user', $user->role);
        $this->assertNotNull($user->email_verified_at);
        $this->assertStringStartsWith('$2y$', $user->password);
        $this->assertNull(User::find($unconfirmed)->email_verified_at);

        // skipped on purpose
        $this->assertNull(User::find($noPassword));
        $this->assertNull(User::find($taken));
        $this->assertNull(User::find($orphan));

        // the profile got its email
        $this->assertSame('ali@example.com', Profile::find($confirmed)->email);

        // the old password works through the API
        $this->postJson('/api/v1/auth/login', ['email' => 'ali@example.com', 'password' => 'secret123'])
            ->assertOk()->assertJsonPath('data.user.id', $confirmed)->assertJsonPath('data.user.profile.first_name', 'Old');

        $this->postJson('/api/v1/auth/login', ['email' => 'ali@example.com', 'password' => 'wrong-password'])->assertStatus(401);

        // an account whose email was never confirmed has to verify first, as on the live site
        $this->postJson('/api/v1/auth/login', ['email' => 'unconfirmed@example.com', 'password' => 'secret123'])
            ->assertStatus(403)->assertJsonPath('code', 'email_not_verified');

        // running it again changes nothing
        $this->artisan('rishtahub:import-users', ['--path' => $this->dir])->expectsOutputToContain('imported: 0')->assertSuccessful();
    }

    public function test_orphans_can_be_included_and_a_missing_file_is_reported(): void
    {
        $orphan = (string) Str::uuid();
        $this->writeCsv([[$orphan, 'orphan@example.com', $this->supabaseHash('secret123'), '"2026-07-01 10:00:00+00"', '"2026-06-05 09:00:00+00"']]);

        $this->artisan('rishtahub:import-users', ['--path' => $this->dir, '--include-orphans' => true])
            ->expectsOutputToContain('imported: 1')->assertSuccessful();
        $this->assertNotNull(User::find($orphan));

        $this->artisan('rishtahub:import-users', ['--path' => $this->dir, '--file' => 'missing.csv'])->assertFailed();
    }
}
