<?php

namespace App\Support;

use App\Models\Profile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Profile photos live on a disk (default: public) with the same layout as the Supabase bucket "profile-photos":
 *   profile-photos/<user id>/avatar-<ms>.<ext>      the avatar, its URL is saved in profiles.photo
 *   profile-photos/<user id>/gallery/<ms>-<rand>.<ext>   gallery photos, no table, the folder is the list
 */
class ProfilePhotos
{
    public const DIR = 'profile-photos';

    public static function disk()
    {
        return Storage::disk(config('rishtahub.photos_disk', 'public'));
    }

    public static function maxGallery(): int
    {
        return (int) config('rishtahub.gallery_max', 10);
    }

    public static function maxKb(): int
    {
        return (int) config('rishtahub.photo_max_kb', 5120);
    }

    public static function imageRules(): array
    {
        return ['required', 'file', 'mimes:jpg,jpeg,png,webp,gif', 'max:' . self::maxKb()];
    }

    public static function url(string $path): string
    {
        $url = self::disk()->url($path);

        return preg_match('#^https?://#', $url) ? $url : \url($url);
    }

    public static function validName(string $name): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,119}$/', $name) && ! str_contains($name, '..');
    }

    /** @return array<int, array{name: string, url: string}> */
    public static function gallery(string $uid): array
    {
        if (! Str::isUuid($uid)) {
            return [];
        }

        $dir = self::DIR . "/{$uid}/gallery";
        $names = collect(self::disk()->files($dir))
            ->map(fn ($p) => basename($p))
            ->reject(fn ($n) => str_starts_with($n, '.'))
            ->sort()
            ->values();

        return $names->map(fn ($n) => ['name' => $n, 'url' => self::url("{$dir}/{$n}")])->all();
    }

    public static function addGallery(string $uid, UploadedFile $file): array
    {
        $dir = self::DIR . "/{$uid}/gallery";
        $name = self::stamp() . '-' . Str::lower(Str::random(6)) . '.' . self::ext($file);

        self::disk()->putFileAs($dir, $file, $name);

        return ['name' => $name, 'url' => self::url("{$dir}/{$name}")];
    }

    public static function deleteGallery(string $uid, string $name): bool
    {
        if (! Str::isUuid($uid) || ! self::validName($name)) {
            return false;
        }

        $path = self::DIR . "/{$uid}/gallery/{$name}";

        if (! self::disk()->exists($path)) {
            return false;
        }

        self::disk()->delete($path);

        return true;
    }

    public static function setAvatar(Profile $profile, UploadedFile $file): string
    {
        $old = self::ownPath($profile->id, $profile->photo);
        $path = self::DIR . "/{$profile->id}/avatar-" . self::stamp() . '.' . self::ext($file);

        self::disk()->putFileAs(dirname($path), $file, basename($path));

        $url = self::url($path) . '?t=' . self::stamp();
        $profile->photo = $url;
        $profile->save();

        if ($old && $old !== $path) {
            self::disk()->delete($old);
        }

        return $url;
    }

    public static function removeAvatar(Profile $profile): void
    {
        $old = self::ownPath($profile->id, $profile->photo);

        $profile->photo = null;
        $profile->save();

        if ($old) {
            self::disk()->delete($old);
        }
    }

    /** The disk path behind a saved photo URL, only if it belongs to this user (never trust a URL blindly). */
    private static function ownPath(string $uid, ?string $photo): ?string
    {
        $marker = '/' . self::DIR . '/';

        if (! $photo || ! str_contains($photo, $marker)) {
            return null;
        }

        $rest = Str::before(Str::after($photo, $marker), '?');

        if (! str_starts_with($rest, $uid . '/') || str_contains($rest, '..')) {
            return null;
        }

        return self::DIR . '/' . $rest;
    }

    private static function ext(UploadedFile $file): string
    {
        $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension() ?: 'jpg');

        return $ext === 'jpeg' ? 'jpg' : $ext;
    }

    private static function stamp(): int
    {
        return (int) round(microtime(true) * 1000);
    }
}
