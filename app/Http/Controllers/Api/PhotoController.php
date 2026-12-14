<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Profile;
use App\Support\ProfilePhotos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PhotoController extends Controller
{
    // ---------- my avatar ----------

    public function storeAvatar(Request $request): JsonResponse
    {
        $profile = $this->myProfile($request);
        $request->validate(['photo' => ProfilePhotos::imageRules()]);

        return response()->json(['data' => ['photo' => ProfilePhotos::setAvatar($profile, $request->file('photo'))]]);
    }

    public function destroyAvatar(Request $request): Response
    {
        ProfilePhotos::removeAvatar($this->myProfile($request));

        return response()->noContent();
    }

    // ---------- my gallery ----------

    public function myGallery(Request $request): JsonResponse
    {
        return response()->json(['data' => ProfilePhotos::gallery($request->user()->id)]);
    }

    public function storeGallery(Request $request): JsonResponse
    {
        $profile = $this->myProfile($request);
        $max = ProfilePhotos::maxGallery();

        $request->validate([
            'photos' => ['required', 'array', 'min:1', 'max:' . $max],
            'photos.*' => ProfilePhotos::imageRules(),
        ]);

        $files = $request->file('photos');

        if (count(ProfilePhotos::gallery($profile->id)) + count($files) > $max) {
            return response()->json(['message' => "Max {$max} photos allowed", 'code' => 'gallery_limit'], 422);
        }

        $added = [];
        foreach ($files as $file) {
            $added[] = ProfilePhotos::addGallery($profile->id, $file);
        }

        return response()->json(['data' => $added], 201);
    }

    public function destroyGallery(Request $request, string $name): Response
    {
        $profile = $this->myProfile($request);

        abort_unless(ProfilePhotos::deleteGallery($profile->id, $name), 404, 'Photo not found');

        return response()->noContent();
    }

    // ---------- another member's gallery (accepted interest only, like the live site) ----------

    public function memberGallery(Request $request, string $id): JsonResponse
    {
        $me = $request->user();

        $allowed = $me->id === $id
            || $me->role === 'admin'
            || (Str::isUuid($id) && DB::table('interests')
                ->where('status', 'accepted')
                ->where(function ($q) use ($me, $id) {
                    $q->where(fn ($w) => $w->where('sender_id', $me->id)->where('receiver_id', $id))
                        ->orWhere(fn ($w) => $w->where('sender_id', $id)->where('receiver_id', $me->id));
                })
                ->exists());

        return response()->json(['data' => $allowed ? ProfilePhotos::gallery($id) : []]);
    }

    // ---------- admin ----------

    public function adminDestroyAvatar(Request $request, string $id): Response
    {
        $this->adminOnly($request);

        $profile = Profile::find($id);
        abort_unless($profile, 404, 'Profile not found');

        ProfilePhotos::removeAvatar($profile);

        return response()->noContent();
    }

    public function adminDestroyGallery(Request $request, string $id, string $name): Response
    {
        $this->adminOnly($request);

        abort_unless(ProfilePhotos::deleteGallery($id, $name), 404, 'Photo not found');

        return response()->noContent();
    }

    // ---------- helpers ----------

    private function adminOnly(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Admins only');
    }

    private function myProfile(Request $request): Profile
    {
        $profile = Profile::find($request->user()->id);

        abort_unless($profile, 404, 'Profile not found');
        abort_if($profile->is_active !== null && ! $profile->is_active, 403, 'This account is blocked');

        return $profile;
    }
}
