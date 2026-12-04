<?php

namespace App\Support;

use App\Http\Resources\ProfileResource;
use App\Http\Resources\PublicProfileResource;

class ProfileShape
{
    // A nested profile: admins see all of it, members see the public part, and a blocked profile is null (like the live RLS)
    public static function for($profile, bool $admin)
    {
        if (! $profile) {
            return null;
        }

        if ($admin) {
            return new ProfileResource($profile);
        }

        return $profile->is_active ? new PublicProfileResource($profile) : null;
    }
}
