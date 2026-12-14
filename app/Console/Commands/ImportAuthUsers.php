<?php

namespace App\Console\Commands;

use App\Models\Profile;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Brings the login accounts of Supabase (auth.users) into the users table, so existing members keep
 * their email and password. Supabase and Laravel both use bcrypt, only the prefix differs ($2a$ and $2y$).
 */
class ImportAuthUsers extends Command
{
    protected $signature = 'rishtahub:import-users
        {--file=auth_users_rows.csv : CSV file name}
        {--path=storage/app/import : Folder that holds the CSV file}
        {--include-orphans : Also import accounts that have no profile row}';

    protected $description = 'Import Supabase login accounts (id, email, password hash) into the users table';

    public function handle(): int
    {
        $file = base_path($this->option('path')) . DIRECTORY_SEPARATOR . $this->option('file');

        if (! is_file($file)) {
            $this->error("File not found: {$file}");
            return self::FAILURE;
        }

        $fh = fopen($file, 'r');
        $header = fgetcsv($fh, 0, ',', '"', '');

        if ($header === false) {
            $this->error('The CSV is empty.');
            fclose($fh);
            return self::FAILURE;
        }

        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);

        foreach (['id', 'email', 'encrypted_password'] as $needed) {
            if (! in_array($needed, $header, true)) {
                $this->error("The CSV needs a column named {$needed}.");
                fclose($fh);
                return self::FAILURE;
            }
        }

        $includeOrphans = (bool) $this->option('include-orphans');
        $profiles = Profile::query()->pluck('id')->flip();

        $count = ['imported' => 0, 'already_there' => 0, 'no_profile' => 0, 'no_password' => 0, 'bad_hash' => 0, 'invalid' => 0, 'profile_email_filled' => 0];

        DB::beginTransaction();

        try {
            while (($line = fgetcsv($fh, 0, ',', '"', '')) !== false) {
                if ($line === [null]) {
                    continue;
                }

                $row = array_combine($header, array_pad($line, count($header), null));

                $id = trim((string) $row['id']);
                $email = strtolower(trim((string) $row['email']));
                $hash = trim((string) $row['encrypted_password']);

                if ($id === '' || $email === '') {
                    $count['invalid']++;
                    continue;
                }

                if ($hash === '') {
                    $count['no_password']++; // for example an account that only signed in with Google
                    continue;
                }

                if (! preg_match('/^\$2[aby]\$\d{2}\$.{53}$/', $hash)) {
                    $count['bad_hash']++;
                    continue;
                }

                if (! $includeOrphans && ! isset($profiles[$id])) {
                    $count['no_profile']++;
                    continue;
                }

                if (DB::table('users')->where('id', $id)->orWhere('email', $email)->exists()) {
                    $count['already_there']++;
                    continue;
                }

                DB::table('users')->insert([
                    'id' => $id,
                    'email' => $email,
                    'email_verified_at' => $this->time($row['email_confirmed_at'] ?? null),
                    'password' => '$2y$' . substr($hash, 4),
                    'role' => 'user',
                    'created_at' => $this->time($row['created_at'] ?? null) ?? now()->format('Y-m-d H:i:s'),
                    'updated_at' => now()->format('Y-m-d H:i:s'),
                ]);

                $count['imported']++;

                // The profiles of the CSV export have no email, so fill it from the account
                $count['profile_email_filled'] += DB::table('profiles')->where('id', $id)->whereNull('email')->update(['email' => $email]);
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            fclose($fh);
            $this->error('Failed, nothing was imported: ' . substr(\App\Support\ApiError::scrub($e->getMessage()), 0, 300));
            return self::FAILURE;
        }

        fclose($fh);

        $this->info("imported: {$count['imported']}");
        $this->line("already there (same id or email): {$count['already_there']}");
        $this->line("skipped, no profile row (use --include-orphans to bring them): {$count['no_profile']}");
        $this->line("skipped, no password (social login): {$count['no_password']}");
        $this->line("skipped, not a bcrypt hash: {$count['bad_hash']}");
        $this->line("skipped, id or email missing: {$count['invalid']}");
        $this->line("profile emails filled: {$count['profile_email_filled']}");

        return self::SUCCESS;
    }

    // "2026-07-01 10:00:00.123+00" -> "2026-07-01 10:00:00" (UTC), empty -> null
    private function time(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        $value = preg_replace('/([+-]\d{2})$/', '$1:00', $value);

        return Carbon::parse($value)->utc()->format('Y-m-d H:i:s');
    }
}
