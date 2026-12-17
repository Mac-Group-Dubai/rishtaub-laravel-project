<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\ProfilePhotos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Run on the server before and after a deploy: php artisan rishtahub:preflight
 * [FAIL] must be fixed before going live, [WARN] should be looked at. Exit code 1 when anything fails.
 */
class Preflight extends Command
{
    protected $signature = 'rishtahub:preflight';

    protected $description = 'Check this server is ready for production (config, security, storage, realtime)';

    private int $fails = 0;
    private int $warns = 0;

    public function handle(): int
    {
        $this->line('RishtaHub production check');
        $this->line('');

        // ----- app and security -----
        $this->check('APP_ENV is production', config('app.env') === 'production', 'warn', 'set APP_ENV=production');
        $this->check('APP_DEBUG is off', ! config('app.debug'), 'fail', 'set APP_DEBUG=false, debug pages leak secrets');
        $this->check('APP_KEY is set', (string) config('app.key') !== '', 'fail', 'run php artisan key:generate');

        $url = (string) config('app.url');
        $this->check('APP_URL is a real https address', str_starts_with($url, 'https://') && ! str_contains($url, 'localhost'), 'fail', "now: {$url}");

        $this->check('Real mail is configured', ! in_array(config('mail.default'), ['log', 'array'], true), 'fail', 'set MAIL_* to a real SMTP, members cannot verify email otherwise');
        $this->check('Email verification is required', (bool) config('rishtahub.require_email_verification'), 'fail', 'set REQUIRE_EMAIL_VERIFICATION=true');
        $this->check('Login rate limit is strict', (int) config('rishtahub.auth_attempts', 5) <= 10, 'warn', 'remove AUTH_RATE_LIMIT from .env (default is 5)');
        $this->check('CORS is not open to everyone', ! in_array('*', (array) config('cors.allowed_origins', []), true), 'fail', 'allow only the website in config/cors.php');
        $this->check('Tokens expire', config('sanctum.expiration') !== null, 'warn', 'set an expiration in config/sanctum.php');

        // ----- database and admins -----
        try {
            DB::connection()->getPdo();
            $name = (string) DB::connection()->getDatabaseName();
            $this->check('Database connects', true, 'fail', '');
            $this->check('Database is not a test database', ! str_contains($name, 'test'), 'fail', "now: {$name}");
            $this->adminChecks();
            $local = DB::table('profiles')->where('photo', 'like', '%localhost%')->count();
            $this->check('No photo link points to localhost', $local === 0, 'warn', "{$local} profiles, run rishtahub:import-photos with --base-url or fix the links with SQL");
        } catch (\Throwable $e) {
            $this->check('Database connects', false, 'fail', get_class($e));
        }

        // ----- storage -----
        $this->check('public/storage link exists', file_exists(public_path('storage')), 'fail', 'run php artisan storage:link');
        $this->check('Photo folder is writable', $this->canWritePhotos(), 'fail', 'check folder permissions on storage/app/public');
        $csv = glob(storage_path('app/import/*.csv')) ?: [];
        $this->check('No import CSV files left on the server', count($csv) === 0, 'warn', 'delete storage/app/import/*.csv, they hold password hashes');

        // ----- speed -----
        $this->check('Config is cached', app()->configurationIsCached(), 'warn', 'run php artisan config:cache');
        $this->check('Routes are cached', app()->routesAreCached(), 'warn', 'run php artisan route:cache');

        // ----- php limits (10 gallery photos of 5 MB) -----
        $post = $this->bytes((string) ini_get('post_max_size'));
        $up = $this->bytes((string) ini_get('upload_max_filesize'));
        $this->check('post_max_size fits a gallery upload (50M)', $post === 0 || $post >= 50 * 1048576, 'warn', 'now: ' . ini_get('post_max_size'));
        $this->check('upload_max_filesize fits a photo (6M)', $up === 0 || $up >= 6 * 1048576, 'warn', 'now: ' . ini_get('upload_max_filesize'));

        // ----- realtime -----
        $reverb = config('broadcasting.default') === 'reverb';
        $this->check('BROADCAST_CONNECTION is reverb', $reverb, 'warn', 'without it chat works only by polling');

        if ($reverb) {
            $key = (string) config('reverb.apps.apps.0.key');
            $this->check('Reverb key is not the local one', strlen($key) >= 16 && $key !== 'rishtahub-local-key', 'warn', 'use long random REVERB_APP_KEY and REVERB_APP_SECRET');
            $this->check('Reverb allows only the website', ! in_array('*', (array) config('reverb.apps.apps.0.allowed_origins', ['*']), true), 'warn', 'set allowed_origins in config/reverb.php');
        }

        $this->line('');
        $this->line("failed: {$this->fails}, warnings: {$this->warns}");

        return $this->fails > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function adminChecks(): void
    {
        $admins = User::where('role', 'admin')->get();

        $this->check('At least one admin exists', $admins->count() > 0, 'fail', 'run php artisan rishtahub:make-admin you@example.com');

        $weak = $admins->contains(fn ($a) => Hash::check('admin123', (string) $a->password) || $a->email === 'admin@rishtahub.local');
        $this->check('No admin uses the default password', ! $weak, 'fail', 'create a real admin, then remove admin@rishtahub.local');
    }

    private function canWritePhotos(): bool
    {
        try {
            $path = ProfilePhotos::DIR . '/.preflight-' . bin2hex(random_bytes(4));
            ProfilePhotos::disk()->put($path, 'x');
            $ok = ProfilePhotos::disk()->exists($path);
            ProfilePhotos::disk()->delete($path);

            return $ok;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function check(string $label, bool $ok, string $level, string $hint): void
    {
        if ($ok) {
            $this->line("[ OK ] {$label}");
            return;
        }

        $level === 'fail' ? $this->fails++ : $this->warns++;
        $this->line(($level === 'fail' ? '[FAIL] ' : '[WARN] ') . $label . ($hint !== '' ? " - {$hint}" : ''));
    }

    private function bytes(string $value): int
    {
        $n = (int) trim($value);

        return match (strtolower(substr(trim($value), -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
