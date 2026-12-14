<?php

namespace App\Console\Commands;

use App\Support\ProfilePhotos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Copies the old photos from the Supabase bucket "profile-photos" to the photo disk and points profiles.photo
 * to the new files. Safe to run again: files that are already copied are skipped.
 */
class ImportPhotos extends Command
{
    protected $signature = 'rishtahub:import-photos
        {--url= : Supabase project url, for example https://abcd.supabase.co}
        {--key= : Supabase service role key (needed to list the gallery folders). Keep it out of git}
        {--base-url= : Public site url put inside the new photo links (default APP_URL)}
        {--only= : Only this profile id}
        {--dry-run : Show what would be copied, change nothing}';

    protected $description = 'Copy profile photos from the Supabase bucket to this server';

    public function handle(): int
    {
        $base = rtrim((string) $this->option('url'), '/');
        $key = (string) $this->option('key');
        $dry = (bool) $this->option('dry-run');

        if ($base === '' || $key === '') {
            $this->error('Give --url and --key.');
            return self::FAILURE;
        }

        $disk = ProfilePhotos::disk();
        $count = ['avatars' => 0, 'gallery' => 0, 'skipped' => 0, 'failed' => 0];

        $query = DB::table('profiles')->select('id', 'photo');
        if ($this->option('only')) {
            $query->where('id', $this->option('only'));
        }

        foreach ($query->get() as $row) {
            $id = (string) $row->id;

            // ----- avatar -----
            if ($row->photo && preg_match('#/storage/v1/object/public/profile-photos/([^?]+)#', $row->photo, $m)) {
                $rest = urldecode($m[1]);

                if (str_starts_with($rest, $id . '/') && ! str_contains($rest, '..')) {
                    $path = ProfilePhotos::DIR . '/' . $rest;

                    if ($dry) {
                        $this->line("avatar: {$path}");
                    } else {
                        $ok = $disk->exists($path) || $this->download(explode('?', $row->photo)[0], $path);

                        if ($ok) {
                            DB::table('profiles')->where('id', $id)->update(['photo' => $this->newUrl($path) . '?t=' . time()]);
                            $count['avatars']++;
                        } else {
                            $count['failed']++;
                            $this->warn("avatar failed: {$id}");
                        }
                    }
                }
            }

            // ----- gallery -----
            $res = Http::withHeaders(['apikey' => $key])->withToken($key)->timeout(60)
                ->post("{$base}/storage/v1/object/list/profile-photos", ['prefix' => "{$id}/gallery", 'limit' => 100, 'offset' => 0]);

            if (! $res->successful()) {
                $count['failed']++;
                $this->warn("gallery list failed: {$id} (HTTP {$res->status()})");
                continue;
            }

            foreach ((array) $res->json() as $f) {
                $name = (string) ($f['name'] ?? '');

                if (empty($f['id']) || ! ProfilePhotos::validName($name)) {
                    continue; // a folder, or a strange file name
                }

                $path = ProfilePhotos::DIR . "/{$id}/gallery/{$name}";

                if ($dry) {
                    $this->line("gallery: {$path}");
                    continue;
                }

                if ($disk->exists($path)) {
                    $count['skipped']++;
                    continue;
                }

                if ($this->download("{$base}/storage/v1/object/public/profile-photos/{$id}/gallery/" . rawurlencode($name), $path)) {
                    $count['gallery']++;
                } else {
                    $count['failed']++;
                    $this->warn("gallery failed: {$path}");
                }
            }
        }

        $this->info("avatars copied: {$count['avatars']}");
        $this->line("gallery photos copied: {$count['gallery']}");
        $this->line("already there: {$count['skipped']}");
        $this->line("failed: {$count['failed']}");

        return $count['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function download(string $url, string $path): bool
    {
        $res = Http::timeout(120)->get($url);

        if (! $res->successful() || $res->body() === '') {
            return false;
        }

        ProfilePhotos::disk()->put($path, $res->body());

        return true;
    }

    private function newUrl(string $path): string
    {
        $base = (string) $this->option('base-url');

        return $base !== '' ? rtrim($base, '/') . '/storage/' . $path : ProfilePhotos::url($path);
    }
}
